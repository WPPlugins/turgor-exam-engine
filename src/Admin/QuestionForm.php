<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Read\Passages;
use Turgor\LMS\Read\QuestionCategories;
use Turgor\LMS\Schema\Tables;

/**
 * One question, read into the shape the Studio's payload uses.
 *
 * It no longer draws a form: the Studio's editor does that. What is left reads
 * a question - from its rows (fromQuestion()) or from a posted draft
 * (fromRaw()) - and names its type and difficulty for lists and badges. The
 * REST API (QuestionPayload, QuestionMeta) and the quiz builder use these.
 *
 * VALUES ARE IN THE EDITOR'S OWN SHAPE, not the table's: a category is a name,
 * a fill-in-the-blank question is a `template`, and an answer's correctness is
 * `correct`.
 *
 * @phpstan-type FormValues array{
 *   type:string, points:string, partial_marking:bool, negative_points:string,
 *   category:string, difficulty:string, topic:string, subtopic:string,
 *   text:string, template:string, title:string, hint:string,
 *   explanation:string, text_alt:string, explanation_alt:string,
 *   answers:list<array{text:string, text_alt:string, correct:bool, points:string}>
 * }
 */
final class QuestionForm
{
    /**
     * @return array<string, mixed>
     */
    public static function blank(): array
    {
        return [
            'type'            => 'single',
            'points'          => '1',
            'partial_marking' => false,
            'negative_points' => '',
            'category'        => '',
            'difficulty'      => '',
            'topic'           => '',
            'subtopic'        => '',
            'passage'         => '',
            'passage_text'    => '',
            'text'            => '',
            'template'        => '',
            'title'           => '',
            'hint'            => '',
            'explanation'     => '',
            'text_alt'        => '',
            'explanation_alt' => '',
            'answers'         => [],
        ];
    }

    /**
     * What was posted, back in the form's shape - for drawing a form that
     * failed to save exactly as the editor left it.
     *
     * @param array<string, mixed> $raw The QuestionDraft::FIELD array, already kses'd.
     * @return array<string, mixed>
     */
    public static function fromRaw(array $raw): array
    {
        $values = self::blank();

        foreach (['type', 'points', 'negative_points', 'category', 'difficulty', 'topic', 'subtopic',
                  'passage', 'passage_text', 'text', 'template', 'title', 'hint', 'explanation', 'text_alt', 'explanation_alt', 'tf_correct'] as $key) {
            if (isset($raw[$key]) && is_scalar($raw[$key])) {
                $values[$key] = (string) $raw[$key];
            }
        }

        $values['partial_marking'] = ! empty($raw['partial_marking']);

        if (isset($raw['answers']) && is_array($raw['answers'])) {
            foreach ($raw['answers'] as $answer) {
                if (! is_array($answer)) {
                    continue;
                }

                $values['answers'][] = [
                    'text'     => (string) ($answer['text'] ?? ''),
                    'text_alt' => (string) ($answer['text_alt'] ?? ''),
                    'correct'  => ! empty($answer['correct']),
                    'points'   => isset($answer['points']) && is_scalar($answer['points']) ? (string) $answer['points'] : '',
                    'match_text' => (string) ($answer['match_text'] ?? ''),
                ];
            }
        }

        return $values;
    }

    /**
     * An existing question, in the form's shape. Null when there is no such
     * question.
     *
     * @return array<string, mixed>|null
     */
    public static function fromQuestion(int $questionId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE id = %d',
            Tables::questions(),
            $questionId
        ));

        if ($row === null) {
            return null;
        }

        $answers = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT text, text_alt, is_correct, points, match_text FROM %i
              WHERE question_id = %d ORDER BY position ASC, id ASC',
            Tables::questionAnswers(),
            $questionId
        ));

        $values = self::blank();

        $values['type']            = (string) $row->type;
        $values['points']          = self::number($row->points);
        $values['partial_marking'] = (int) $row->partial_marking === 1;
        $values['negative_points'] = $row->negative_points === null ? '' : self::number($row->negative_points);
        $values['category']        = QuestionCategories::name($row->category_id === null ? null : (int) $row->category_id);
        $values['difficulty']      = (string) ($row->difficulty ?? '');
        $values['topic']           = (string) ($row->topic ?? '');
        $values['subtopic']        = (string) ($row->subtopic ?? '');

        if ($row->passage_id !== null) {
            $passage = Passages::forIds([(int) $row->passage_id])[(int) $row->passage_id] ?? null;

            $values['passage']      = $passage['title'] ?? '';
            $values['passage_text'] = $passage['text'] ?? '';
        }
        $values['text']            = (string) $row->text;
        $values['title']           = (string) $row->title;
        $values['hint']            = (string) ($row->hint ?? '');
        $values['explanation']     = (string) ($row->explanation ?? '');
        $values['text_alt']        = (string) ($row->text_alt ?? '');
        $values['explanation_alt'] = (string) ($row->explanation_alt ?? '');

        if ($values['type'] === 'cloze_answer') {
            $values['template'] = isset($answers[0]) ? (string) $answers[0]->text : '';
        } else {
            foreach ($answers as $answer) {
                $values['answers'][] = [
                    'text'     => (string) $answer->text,
                    'text_alt' => (string) ($answer->text_alt ?? ''),
                    'correct'    => (int) $answer->is_correct === 1,
                    'points'     => $answer->points === null ? '' : self::number($answer->points),
                    'match_text' => (string) ($answer->match_text ?? ''),
                ];
            }
        }

        return $values;
    }

    /**
     * The type's short name, for lists and badges: "Matching" rather than
     * the stored "matrix_sort_answer". An unknown type is shown as stored.
     */
    public static function shortTypeName(string $type): string
    {
        switch ($type) {
            case 'single':
                return __('Single choice', 'turgor-exam-engine');
            case 'multiple':
                return __('Multiple choice', 'turgor-exam-engine');
            case 'cloze_answer':
                return __('Fill in the blank', 'turgor-exam-engine');
            case 'free_answer':
                return __('Free answer', 'turgor-exam-engine');
            case 'sort_answer':
                return __('Sorting', 'turgor-exam-engine');
            case 'matrix_sort_answer':
                return __('Matching', 'turgor-exam-engine');
            case 'assessment_answer':
                return __('Rating scale', 'turgor-exam-engine');
            case 'essay':
                return __('Essay', 'turgor-exam-engine');
            case QuestionDraft::TRUE_FALSE:
                return __('True or false', 'turgor-exam-engine');
            default:
                return $type;
        }
    }

    public static function typeName(string $type): string
    {
        switch ($type) {
            case QuestionDraft::TRUE_FALSE:
                return __('True or false - the student picks one of two', 'turgor-exam-engine');
            case 'multiple':
                return __('Multiple choice - more than one answer can be right', 'turgor-exam-engine');
            case 'cloze_answer':
                return __('Fill in the blank - the student types the answer', 'turgor-exam-engine');
            case 'free_answer':
                return __('Free answer - the student types a short answer or a number', 'turgor-exam-engine');
            case 'sort_answer':
                return __('Sorting - the student puts items in the right order', 'turgor-exam-engine');
            case 'matrix_sort_answer':
                return __('Matching - the student pairs each item with its match', 'turgor-exam-engine');
            case 'assessment_answer':
                return __('Rating scale - each point on the scale earns its own score', 'turgor-exam-engine');
            case 'essay':
                return __('Essay - the student writes an answer that you mark by hand', 'turgor-exam-engine');
            default:
                return __('Single choice - exactly one answer is right', 'turgor-exam-engine');
        }
    }

    public static function difficultyName(string $difficulty): string
    {
        switch ($difficulty) {
            case 'medium':
                return __('Medium', 'turgor-exam-engine');
            case 'hard':
                return __('Hard', 'turgor-exam-engine');
            default:
                return __('Easy', 'turgor-exam-engine');
        }
    }

    /**
     * A decimal column as a person would type it: "1.0000" is "1".
     */
    private static function number(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
    }
}
