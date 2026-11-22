<?php
declare(strict_types=1);

namespace Turgor\LMS\Api\Handlers;

if (! defined('ABSPATH')) {
    exit;
}

use RuntimeException;
use Turgor\LMS\Read\PaperReader;
use Turgor\LMS\Read\Passages as PassageReader;
use Turgor\LMS\Write\QuestionPassage;
use Turgor\LMS\Write\QuestionWriter;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Question Studio's reading passages: find, read and (Task 2) write.
 *
 * A passage is shared: changing its text changes every question under it.
 * So changing one needs the right to change every one of those questions,
 * the Studio's own rule for a single question.
 */
final class Passages
{
    public static function index(WP_REST_Request $request): WP_REST_Response
    {
        return new WP_REST_Response([
            'rows' => PassageReader::search(sanitize_text_field((string) $request->get_param('search'))),
        ]);
    }

    /** @return WP_REST_Response|WP_Error */
    public static function show(WP_REST_Request $request)
    {
        $payload = self::payload((int) $request['passage_id']);

        return $payload === null ? self::missing() : new WP_REST_Response($payload);
    }

    public static function canChange(WP_REST_Request $request): bool
    {
        return Questions::canManage() && self::mayChange((int) $request['passage_id']);
    }

    /**
     * @return array{id:int, title:string, text:string, questions:list<array{id:int, title:string}>, can_edit:bool}|null
     */
    public static function payload(int $passageId): ?array
    {
        $passage = PassageReader::forIds([$passageId])[$passageId] ?? null;

        if ($passage === null) {
            return null;
        }

        return [
            'id'        => $passage['id'],
            'title'     => html_entity_decode($passage['title'], ENT_QUOTES, 'UTF-8'),
            'text'      => $passage['text'],
            'questions' => PassageReader::questionsOf($passageId),
            'can_edit'  => self::mayChange($passageId),
        ];
    }

    /** @return WP_REST_Response|WP_Error */
    public static function store(WP_REST_Request $request)
    {
        [$title, $text] = self::values($request);
        $problems       = QuestionPassage::problems($title, $text);

        if ($problems !== []) {
            return self::invalid($problems);
        }

        try {
            $passageId = QuestionPassage::create($title, $text);
        } catch (RuntimeException $e) {
            return new WP_Error('turgee_passage_not_saved', $e->getMessage(), ['status' => 500]);
        }

        return new WP_REST_Response(self::payload($passageId), 201);
    }

    /** @return WP_REST_Response|WP_Error */
    public static function update(WP_REST_Request $request)
    {
        $passageId = (int) $request['passage_id'];

        if (self::payload($passageId) === null) {
            return self::missing();
        }

        [$title, $text] = self::values($request);
        $problems       = QuestionPassage::problems($title, $text, $passageId);

        if ($problems !== []) {
            return self::invalid($problems);
        }

        try {
            QuestionPassage::update($passageId, $title, $text);
        } catch (RuntimeException $e) {
            return new WP_Error('turgee_passage_not_saved', $e->getMessage(), ['status' => 500]);
        }

        // Every paper with one of its questions shows the new text.
        foreach (PassageReader::questionsOf($passageId) as $question) {
            foreach (QuestionWriter::quizzesUsing($question['id']) as $quizId) {
                PaperReader::forgetQuiz($quizId);
            }
        }

        return new WP_REST_Response(self::payload($passageId));
    }

    /** @return array{0:string, 1:string} The title and text sent. */
    private static function values(WP_REST_Request $request): array
    {
        $body    = (array) $request->get_json_params();
        $passage = isset($body['passage']) && is_array($body['passage']) ? $body['passage'] : [];

        return [
            sanitize_text_field((string) ($passage['title'] ?? '')),
            wp_kses_post((string) ($passage['text'] ?? '')),
        ];
    }

    /** @param list<array{field:string, message:string}> $problems */
    private static function invalid(array $problems): WP_Error
    {
        return new WP_Error(
            'turgee_passage_invalid',
            $problems[0]['message'],
            ['status' => 422, 'problems' => $problems]
        );
    }

    private static function mayChange(int $passageId): bool
    {
        foreach (PassageReader::questionsOf($passageId) as $question) {
            if (! QuestionWriter::canEdit($question['id'])) {
                return false;
            }
        }

        return true;
    }

    private static function missing(): WP_Error
    {
        return new WP_Error(
            'turgee_passage_missing',
            __('That passage no longer exists.', 'turgor-exam-engine'),
            ['status' => 404]
        );
    }
}
