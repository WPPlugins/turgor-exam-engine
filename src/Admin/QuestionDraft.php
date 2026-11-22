<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Write\QuestionCategoryWriter;
use Turgor\LMS\Write\QuestionPassage;
use Turgor\LMS\Write\QuestionWriter;

/**
 * The "new question" form, read out of $_POST.
 *
 * AN UNTOUCHED FORM IS NOT A FAILED ONE
 *
 * This form is drawn on every quiz edit screen and posts with every save,
 * whether or not anybody typed in it. If a blank form counted as an attempt to
 * create a question, then every ordinary save - reordering the paper, changing
 * the title, pressing Update twice - would come back with "the question needs
 * something to ask" against a form the editor never looked at.
 *
 * So present() decides whether there is an attempt here at all, and it is
 * deliberately generous: any question text, or any answer text, means somebody
 * was writing a question and wants to hear what is wrong with it. Nothing at
 * all means there is nothing to do.
 *
 * The type and points fields are NOT part of that test. They have defaults, so
 * they are filled on a form nobody touched.
 *
 * WHAT IS ALLOWED THROUGH
 *
 * Question and answer text go through wp_kses_post, not sanitize_text_field.
 * The bank is full of WpProQuiz HTML - superscripts, sub-tags, entities in
 * chemical formulae - and a question about C6H12O6 that loses its subscripts
 * is a worse question. wp_kses_post is what WordPress trusts an editor with in
 * the post body, and reaching this code already needs edit_posts plus a nonce.
 */
final class QuestionDraft
{
    public const FIELD = 'turgee_new_question';

    /** The form's true/false shortcut. Never stored as a type. */
    public const TRUE_FALSE = 'true_false';

    /**
     * Whether somebody was actually writing a question.
     *
     * @param array<string, mixed> $post
     */
    public static function present(array $post): bool
    {
        $raw = self::raw($post);

        if ($raw === []) {
            return false;
        }

        // hasContent(), not "has text": a question or answer that is only a
        // picture has started a question just as much as typed words.
        if (QuestionWriter::hasContent((string) ($raw['text'] ?? ''))) {
            return true;
        }

        foreach (self::rawAnswers($raw) as $answer) {
            if (QuestionWriter::hasContent((string) ($answer['text'] ?? ''))) {
                return true;
            }
        }

        // A fill-in-the-blank question keeps its answers in one field of its
        // own, and somebody who typed a sentence with gaps in it has started a
        // question just as much as somebody who filled in option boxes.
        if (trim(wp_strip_all_tags((string) ($raw['template'] ?? ''))) !== '') {
            return true;
        }

        // A title on its own counts too: somebody who typed only a title has
        // started a question, and telling them what else it needs is more use
        // than discarding it without a word.
        return trim((string) ($raw['title'] ?? '')) !== '';
    }

    /**
     * The draft in the shape QuestionWriter::create expects.
     *
     * NOT QUITE PURE: a non-blank category name is resolved to an id via
     * QuestionCategoryWriter::getOrCreate(), which writes a new category
     * row the first time a name is used. That is one small, idempotent
     * write on a request that is about to write a whole question anyway -
     * see QuestionCategoryWriter's own docblock for why a category is
     * identified by its name rather than a number an editor would have to
     * already know.
     *
     * @param array<string, mixed> $post
     * @return array{
     *   type:string, title:string, text:string, points:float,
     *   negative_points:float|null, hint:string, explanation:string,
     *   category_id:int|null, difficulty:string,
     *   answers:list<array{text:string, is_correct:bool}>
     * }
     */
    public static function fromRequest(array $post): array
    {
        return self::fromArray(self::raw($post));
    }

    /**
     * Sanitises form-shaped raw values before fromArray() reads them. The
     * plain-text fields get sanitize_text_field, so "Q&A" stays "Q&A"; every
     * other string, at any depth (answers included), gets wp_kses_post, which
     * would turn that "&" into "&amp;". Non-strings are left alone.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function sanitizeRaw(array $raw): array
    {
        $plain = ['category', 'topic', 'subtopic', 'title', 'passage'];
        $clean = [];

        foreach ($raw as $key => $value) {
            if (is_string($value)) {
                $clean[$key] = in_array($key, $plain, true) ? sanitize_text_field($value) : wp_kses_post($value);
            } elseif (is_array($value)) {
                $clean[$key] = self::sanitizeRawDeep($value);
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private static function sanitizeRawDeep(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($value)) {
                $values[$key] = wp_kses_post($value);
            } elseif (is_array($value)) {
                $values[$key] = self::sanitizeRawDeep($value);
            }
        }

        return $values;
    }

    /**
     * The same reading as fromRequest(), from the form's values directly:
     * what Question Studio sends as JSON is that same shape.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function fromArray(array $raw): array
    {
        $type = isset($raw['type']) ? sanitize_key((string) $raw['type']) : '';

        // True/false is a shortcut in the form, not a type in the bank: it is
        // saved as a single-choice question with two fixed options, so marking,
        // the player, import and export need to know nothing about it.
        $trueFalse = $type === self::TRUE_FALSE;

        if ($trueFalse) {
            $type = 'single';
        }

        $category = isset($raw['category']) ? sanitize_text_field((string) $raw['category']) : '';

        return [
            'type'            => $type,
            // Two shapes, and which one this is decides almost everything
            // downstream: a choice question is one row per option, a cloze
            // question is a single row holding the whole sentence.
            'answers'         => $trueFalse
                ? self::trueFalseAnswers($raw)
                : ($type === 'cloze_answer'
                    ? self::clozeAnswer($raw)
                    : ($type === 'essay' ? [] : self::choiceAnswers($raw))),
            'title'           => isset($raw['title']) ? sanitize_text_field((string) $raw['title']) : '',
            'text'            => wp_kses_post((string) ($raw['text'] ?? '')),
            'points'          => isset($raw['points']) ? (float) $raw['points'] : 0.0,
            // abs(), because negative marking is stored as a positive number
            // that is subtracted. An editor typing "-1" means the same thing
            // as one typing "1", and storing -1 would ADD a mark for a wrong
            // answer.
            //
            // BLANK IS NOT ZERO. Blank means "use the quiz's rate"; a typed 0
            // means "a wrong answer here costs nothing", which wins over the
            // rate - see QuestionPoints::penalty().
            'negative_points' => isset($raw['negative_points']) && is_numeric(trim((string) $raw['negative_points']))
                ? abs((float) $raw['negative_points'])
                : null,
            'category_id'     => trim($category) === '' ? null : QuestionCategoryWriter::getOrCreate($category),
            'passage_id'      => self::passageId($raw),
            'difficulty'      => isset($raw['difficulty']) ? sanitize_key((string) $raw['difficulty']) : '',
            'topic'           => isset($raw['topic']) ? sanitize_text_field((string) $raw['topic']) : '',
            'subtopic'        => isset($raw['subtopic']) ? sanitize_text_field((string) $raw['subtopic']) : '',
            'hint'            => wp_kses_post((string) ($raw['hint'] ?? '')),
            'explanation'     => wp_kses_post((string) ($raw['explanation'] ?? '')),
            'partial_marking' => ! empty($raw['partial_marking']),
            'text_alt'        => wp_kses_post((string) ($raw['text_alt'] ?? '')),
            'explanation_alt' => wp_kses_post((string) ($raw['explanation_alt'] ?? '')),
        ];
    }

    /**
     * The passage this question sits under, made on first use like a
     * category. A passage that cannot be saved (a new title with no text)
     * leaves the question without one rather than losing the question.
     *
     * @param array<string, mixed> $raw
     */
    private static function passageId(array $raw): ?int
    {
        $title = isset($raw['passage']) ? sanitize_text_field((string) $raw['passage']) : '';

        try {
            return QuestionPassage::resolve($title, wp_kses_post((string) ($raw['passage_text'] ?? '')));
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * The options of a choice question.
     *
     * @param array<string, mixed> $raw
     * @return list<array{text:string, is_correct:bool}>
     */
    private static function choiceAnswers(array $raw): array
    {
        $answers = [];

        foreach (self::rawAnswers($raw) as $answer) {
            $text  = wp_kses_post((string) ($answer['text'] ?? ''));
            $match = wp_kses_post((string) ($answer['match_text'] ?? ''));

            // A BLANK ROW IS NOT AN ANSWER. The form renders four boxes so
            // there is somewhere to type; a question with two answers filled
            // in must not become one with two answers and two empty options
            // that a student can pick and can never be right. An answer that
            // is only an image (the row's "Add image") is not blank, though:
            // it has nothing left once tags are stripped, and was dropped.
            // A matching pair with only its right-hand side filled is still
            // a row somebody started - the writer says what it lacks.
            if (! QuestionWriter::hasContent($text) && ! QuestionWriter::hasContent($match)) {
                continue;
            }

            $answers[] = [
                'text'       => $text,
                'text_alt'   => wp_kses_post((string) ($answer['text_alt'] ?? '')),
                'is_correct' => ! empty($answer['correct']),
                'match_text' => $match,
                // A rating scale's score for this point, or an imported
                // answer's own marks carried through the Studio's
                // editor. Absent, the
                // question's marks apply.
                'points'     => isset($answer['points']) && is_numeric(trim((string) $answer['points']))
                    ? (float) $answer['points']
                    : null,
            ];
        }

        return $answers;
    }

    /**
     * The two options of a true/false question. Which one is right comes from
     * the form's `tf_correct` choice; anything but "false" means true.
     *
     * @param array<string, mixed> $raw
     * @return list<array{text:string, is_correct:bool}>
     */
    private static function trueFalseAnswers(array $raw): array
    {
        $trueIsRight = (string) ($raw['tf_correct'] ?? 'true') !== 'false';

        return [
            ['text' => __('True', 'turgor-exam-engine'), 'is_correct' => $trueIsRight],
            ['text' => __('False', 'turgor-exam-engine'), 'is_correct' => ! $trueIsRight],
        ];
    }

    /**
     * The one row a fill-in-the-blank question is made of.
     *
     * WpProQuiz stores the whole sentence, gaps and all, as a single answer
     * row - so ClozeTemplate reads the template out of
     * turgee_question_answers.text and the grader marks against it. Writing one
     * here has to produce that same shape or nothing will find the gaps.
     *
     * Emitted even when blank, so the writer can complain about the missing
     * braces rather than about the row count - "mark the answers with braces"
     * tells somebody what to do; "this is one sentence with gaps in it" tells
     * them what they already thought they had typed.
     *
     * @param array<string, mixed> $raw
     * @return list<array{text:string, is_correct:bool}>
     */
    private static function clozeAnswer(array $raw): array
    {
        return [[
            'text' => wp_kses_post((string) ($raw['template'] ?? '')),
            // The row IS the answer key. is_correct is not consulted for this
            // type - ClozeTemplate takes the first row by position - but a
            // zero here would read as "the answer key is wrong" to anybody
            // looking at the table.
            'is_correct' => true,
        ]];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private static function raw(array $post): array
    {
        return isset($post[self::FIELD]) && is_array($post[self::FIELD])
            ? $post[self::FIELD]
            : [];
    }

    /**
     * @param array<string, mixed> $raw
     * @return list<array<string, mixed>>
     */
    private static function rawAnswers(array $raw): array
    {
        if (! isset($raw['answers']) || ! is_array($raw['answers'])) {
            return [];
        }

        $answers = [];

        foreach ($raw['answers'] as $answer) {
            if (is_array($answer)) {
                $answers[] = $answer;
            }
        }

        return $answers;
    }
}
