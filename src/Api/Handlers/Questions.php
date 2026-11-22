<?php
declare(strict_types=1);

namespace Turgor\LMS\Api\Handlers;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\Roles;
use Turgor\LMS\Api\QuestionPayload;
use RuntimeException;
use Turgor\LMS\Read\PaperReader;
use Turgor\LMS\Read\QuestionSearch;
use Turgor\LMS\Write\QuestionWriter;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Question Studio's questions: list, read, write.
 *
 * NO RULES LIVE HERE. Validation and saving are QuestionWriter's, reading
 * is QuestionSearch's and QuestionForm's, and the request shape is
 * QuestionDraft's. This class turns those into HTTP answers and nothing else,
 * so every writer of questions agrees about what a valid question is.
 */
final class Questions
{
    public const PER_PAGE = 30;

    public static function canManage(): bool
    {
        return current_user_can(Roles::MANAGE_QUESTIONS);
    }

    public static function index(WP_REST_Request $request): WP_REST_Response
    {
        $page = max(1, (int) $request->get_param('page'));

        $result = QuestionSearch::browse([
            'search'      => sanitize_text_field((string) $request->get_param('search')),
            'type'        => sanitize_key((string) $request->get_param('type')),
            'category'    => (int) $request->get_param('category'),
            'difficulty'  => sanitize_key((string) $request->get_param('difficulty')),
            'missing_alt' => (bool) $request->get_param('missing_alt'),
            'markable'    => sanitize_key((string) $request->get_param('markable')),
        ], $page, self::PER_PAGE);

        $rows = array_map(
            static fn (array $row): array => ['title' => html_entity_decode($row['title'], ENT_QUOTES, 'UTF-8')] + $row,
            $result['rows']
        );

        return new WP_REST_Response([
            'total'    => $result['total'],
            'page'     => $page,
            'per_page' => self::PER_PAGE,
            'rows'     => $rows,
        ]);
    }

    /** @return WP_REST_Response|WP_Error */
    public static function show(WP_REST_Request $request)
    {
        $payload = QuestionPayload::fromQuestion((int) $request['question_id']);

        return $payload === null ? self::missing() : new WP_REST_Response($payload);
    }

    public static function canChange(WP_REST_Request $request): bool
    {
        return self::canManage() && QuestionWriter::canEdit((int) $request['question_id']);
    }

    /** @return WP_REST_Response|WP_Error */
    public static function store(WP_REST_Request $request)
    {
        $draft    = QuestionPayload::toDraft(self::values($request));
        $problems = QuestionWriter::problemsByField($draft);

        if ($problems !== []) {
            return self::invalid($problems);
        }

        try {
            $questionId = QuestionWriter::create($draft);
        } catch (RuntimeException $e) {
            return self::notSaved($e);
        }

        return new WP_REST_Response(QuestionPayload::fromQuestion($questionId), 201);
    }

    /** @return WP_REST_Response|WP_Error */
    public static function update(WP_REST_Request $request)
    {
        $questionId = (int) $request['question_id'];
        $current    = QuestionPayload::fromQuestion($questionId);

        if ($current === null) {
            return self::missing();
        }

        $body = (array) $request->get_json_params();

        if (! array_key_exists('updated_at', $body)) {
            return new WP_Error(
                'turgee_question_version_missing',
                __('Reload the question and try again.', 'turgor-exam-engine'),
                ['status' => 400]
            );
        }

        // Somebody saved this question after it was loaded. Hand back what
        // they saved; the author chooses whether to keep theirs.
        if ($body['updated_at'] !== $current['updated_at']) {
            return new WP_Error(
                'turgee_question_conflict',
                __('Someone else saved this question after you opened it.', 'turgor-exam-engine'),
                ['status' => 409, 'current' => $current]
            );
        }

        $draft    = QuestionPayload::toDraft(self::values($request));
        $problems = QuestionWriter::problemsByField($draft);

        if ($problems !== []) {
            return self::invalid($problems);
        }

        try {
            QuestionWriter::update($questionId, $draft);
        } catch (RuntimeException $e) {
            return self::notSaved($e);
        }

        self::forgetPapers(QuestionWriter::quizzesUsing($questionId));

        return new WP_REST_Response(QuestionPayload::fromQuestion($questionId));
    }

    public static function validate(WP_REST_Request $request): WP_REST_Response
    {
        return new WP_REST_Response([
            'problems' => QuestionWriter::problemsByField(QuestionPayload::toDraft(self::values($request), false)),
        ]);
    }

    /** @return WP_REST_Response|WP_Error */
    public static function duplicate(WP_REST_Request $request)
    {
        $source = QuestionPayload::fromQuestion((int) $request['question_id']);

        if ($source === null) {
            return self::missing();
        }

        $values          = $source['question'];
        $values['title'] = '';

        $draft    = QuestionPayload::toDraft($values);
        $problems = QuestionWriter::problemsByField($draft);

        if ($problems !== []) {
            return self::invalid($problems);
        }

        try {
            $copyId = QuestionWriter::create($draft);
        } catch (RuntimeException $e) {
            return self::notSaved($e);
        }

        return new WP_REST_Response(QuestionPayload::fromQuestion($copyId), 201);
    }

    /** @return WP_REST_Response|WP_Error */
    public static function destroy(WP_REST_Request $request)
    {
        $questionId = (int) $request['question_id'];

        if (QuestionPayload::fromQuestion($questionId) === null) {
            return self::missing();
        }

        try {
            self::forgetPapers(QuestionWriter::delete($questionId));
        } catch (RuntimeException $e) {
            // Only "students have answered it" is a conflict the author can
            // act on; anything else (a failed transaction) is a server fault.
            if (QuestionWriter::answeredCount($questionId) > 0) {
                return new WP_Error('turgee_question_in_use', $e->getMessage(), ['status' => 409]);
            }

            return self::notSaved($e);
        }

        return new WP_REST_Response(['deleted' => true, 'id' => $questionId]);
    }

    /** @return array<string, mixed> */
    private static function values(WP_REST_Request $request): array
    {
        $body = (array) $request->get_json_params();

        return isset($body['question']) && is_array($body['question']) ? $body['question'] : [];
    }

    /** @param list<array{field:string, message:string}> $problems */
    private static function invalid(array $problems): WP_Error
    {
        return new WP_Error(
            'turgee_question_invalid',
            $problems[0]['message'],
            ['status' => 422, 'problems' => $problems]
        );
    }

    private static function notSaved(RuntimeException $e): WP_Error
    {
        return new WP_Error(
            'turgee_question_not_saved',
            __('Not saved:', 'turgor-exam-engine') . ' ' . $e->getMessage(),
            ['status' => 500]
        );
    }

    /** @param int[] $quizIds */
    private static function forgetPapers(array $quizIds): void
    {
        foreach ($quizIds as $quizId) {
            PaperReader::forgetQuiz($quizId);
        }
    }

    private static function missing(): WP_Error
    {
        return new WP_Error(
            'turgee_question_missing',
            __('That question no longer exists.', 'turgor-exam-engine'),
            ['status' => 404]
        );
    }
}
