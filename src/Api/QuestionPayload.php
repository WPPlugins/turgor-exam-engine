<?php
declare(strict_types=1);

namespace Turgor\LMS\Api;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Admin\ImportPage;
use Turgor\LMS\Admin\QuestionDraft;
use Turgor\LMS\Admin\QuestionForm;
use Turgor\LMS\Read\Passages;
use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Write\QuestionWriter;

/**
 * One question in the shape Question Studio reads and writes.
 *
 * THE FORM'S SHAPE, NOT THE TABLE'S. Values are QuestionForm's - a category
 * is a name, a cloze question is a `template`, correctness is `correct` - so
 * the same QuestionDraft reading that serves the old form serves the Studio.
 * The one difference is the passage: the Studio names it by id, not by title,
 * because a title typed into a JSON body would quietly create a passage.
 */
final class QuestionPayload
{
    /** @return array<string, mixed>|null */
    public static function fromQuestion(int $questionId): ?array
    {
        $values = QuestionForm::fromQuestion($questionId);

        if ($values === null) {
            return null;
        }

        unset($values['passage'], $values['passage_text'], $values['tf_correct']);

        $values['passage_id'] = self::storedPassageId($questionId);

        return [
            'id'             => $questionId,
            'can_edit'       => QuestionWriter::canEdit($questionId),
            'editable'       => in_array((string) $values['type'], QuestionWriter::CREATABLE, true),
            'updated_at'     => QuestionWriter::updatedAt($questionId),
            'answered'       => QuestionWriter::answeredCount($questionId),
            'quizzes'        => self::quizzes(QuestionWriter::quizzesUsing($questionId)),
            // Re-running the LearnDash question import copies LearnDash's
            // version over this one; the Studio says so before an edit.
            'from_learndash' => self::fromLearnDash($questionId),
            'question'       => $values,
        ];
    }

    /**
     * @param array<string, mixed> $values The `question` object of a request.
     * @param bool $forWriting False to check a question without side effects:
     *                         the category is left out, so none is created.
     * @return array<string, mixed>
     */
    public static function toDraft(array $values, bool $forWriting = true): array
    {
        unset($values['passage'], $values['passage_text']);

        if (! $forWriting) {
            $values['category'] = '';
        }

        $draft = QuestionDraft::fromArray(QuestionDraft::sanitizeRaw($values));

        $draft['passage_id'] = self::knownPassageId($values['passage_id'] ?? null);

        return $draft;
    }

    private static function fromLearnDash(int $questionId): bool
    {
        global $wpdb;

        $ldId = $wpdb->get_var($wpdb->prepare(
            'SELECT ld_question_id FROM %i WHERE id = %d',
            Tables::questions(),
            $questionId
        ));

        return $ldId !== null && ImportPage::relevant();
    }

    private static function storedPassageId(int $questionId): ?int
    {
        global $wpdb;

        $value = $wpdb->get_var($wpdb->prepare(
            'SELECT passage_id FROM %i WHERE id = %d',
            Tables::questions(),
            $questionId
        ));

        return $value === null ? null : (int) $value;
    }

    private static function knownPassageId(mixed $value): ?int
    {
        $id = is_numeric($value) ? (int) $value : 0;

        return $id > 0 && Passages::forIds([$id]) !== [] ? $id : null;
    }

    /**
     * @param int[] $quizIds
     * @return list<array{id:int, title:string, edit_url:string}>
     */
    private static function quizzes(array $quizIds): array
    {
        global $wpdb;

        $quizzes = [];

        foreach ($quizIds as $quizId) {
            $postId = (int) $wpdb->get_var($wpdb->prepare(
                'SELECT quiz_post_id FROM %i WHERE id = %d',
                Tables::quizzes(),
                $quizId
            ));

            $quizzes[] = [
                'id'       => $quizId,
                'title'    => $postId > 0
                    ? html_entity_decode(get_the_title($postId), ENT_QUOTES, 'UTF-8')
                    /* translators: %d: quiz id */
                    : sprintf(__('Quiz #%d', 'turgor-exam-engine'), $quizId),
                'edit_url' => $postId > 0 ? (string) get_edit_post_link($postId, 'raw') : '',
            ];
        }

        return $quizzes;
    }
}
