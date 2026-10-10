<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Score\ClozeTemplate;
use Turgor\LMS\Score\QuestionTypes;
use RuntimeException;
use Throwable;

/**
 * Creating a question that LearnDash never had.
 *
 * A QUESTION IS NOT A POST, WHICH IS WHY THIS IS ALLOWED TO EXIST
 *
 * src/ never calls wp_insert_post - a static test enforces it, because the
 * Android app caches step IDs and a mutated post invalidates every offline
 * download. That rule is about posts. A question lives in turgee_questions, keyed
 * by its own auto-increment, and `question_post_id` and `ld_question_id` are
 * both NULLABLE: a row with neither is a question this site owns outright.
 *
 * So nothing here writes a post, and a question created here has no
 * sfwd-question behind it. Nothing needs one - PaperReader builds a paper from
 * turgee_quiz_questions joined to turgee_questions, and the grader marks from
 * turgee_question_answers. The post type exists because LearnDash put the bank in
 * two places; we read the one that has all 26,937 rows in it.
 *
 * WHAT THE IMPORTER DOES TO IT
 *
 * QuizImporter::placeQuestions() rebuilds only the placements it can supply
 * from LearnDash and leaves everything else alone. A question created here
 * has no ld_question_id, which IS the test the DELETE join uses to tell a
 * native placement from an imported one - so re-running the quiz import
 * neither removes it nor duplicates it; it survives, re-homed after
 * whatever the import just placed. See QuizImporter::placeQuestions() and
 * rehomeNativePlacements() for the mechanism, and QuizImporterTest's
 * "a reimport keeps a question the editor wrote" for the case this
 * guarantees.
 *
 * This used to need a `source` column on turgee_quiz_questions, and for a while
 * this docblock said so. It does not: `ld_question_id IS NULL` already
 * means exactly "the importer did not put this here" for every question
 * this class creates, and a column would have been a second, forgettable
 * answer to a question the schema already answers on its own.
 *
 * ONLY TYPES THE ENGINE CAN MARK
 *
 * QuestionTypes::AUTO_GRADED is the list, and creation is refused for anything
 * else. The site already has 22 questions of types nobody here can mark, which
 * is a repair job; adding more by hand would be manufacturing the same problem
 * on purpose. Grading every question on the paper means an unmarkable one is a
 * silent zero the student cannot appeal.
 */
final class QuestionWriter
{
    /** Types this class will create. A subset of what it can mark. */
    public const CREATABLE = ['single', 'multiple', 'cloze_answer', 'free_answer'];

    /**
     * How hard a question is, as opposed to what it is worth - `points` and
     * `difficulty` answer two different questions about the same row, and
     * nothing here derives one from the other. Optional: a question with no
     * difficulty set is unclassified, not "easy" by default - see the
     * schema comment on turgee_questions.difficulty for why NULL means that
     * rather than a guess.
     */
    public const DIFFICULTIES = ['easy', 'medium', 'hard'];

    /**
     * Types answered by choosing from options, as opposed to typing.
     *
     * The distinction is not cosmetic. A choice question is stored as one
     * answer row per option with is_correct on the right ones; a cloze
     * question is stored as ONE row holding the whole sentence with the
     * answers written into it in braces. Almost every rule below branches on
     * which of those two shapes it is looking at.
     */
    public const CHOICE = ['single', 'multiple'];

    /** WpProQuiz stores answer text in a `text` column, which is TEXT. */
    public const MAX_ANSWER = 65535;

    public const MAX_TITLE = 255;

    /**
     * Writes a question and its answers.
     *
     * @param array{
     *   type:string, title:string, text:string, points:float,
     *   negative_points?:float|null, hint?:string, explanation?:string,
     *   category_id?:int|null, difficulty?:string|null,
     *   partial_marking?:bool, text_alt?:string, explanation_alt?:string,
     *   answers:list<array{text:string, is_correct:bool, points?:float|null, text_alt?:string}>
     * } $question
     * @return int turgee_questions.id
     * @throws RuntimeException if it is not valid, or the write fails.
     */
    public static function create(array $question): int
    {
        global $wpdb;

        $problems = self::problems($question);

        if ($problems !== []) {
            // The first one, because the caller shows it to a person and a
            // list of five complaints about one form is not more useful than
            // the first thing that is wrong with it.
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new RuntimeException($problems[0]);
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $wpdb->query('START TRANSACTION');

        try {
            $inserted = $wpdb->insert(Tables::questions(), [
                // NULL both, and this is the whole point of the class: no
                // LearnDash original, no post. The UNIQUE keys on those two
                // columns permit any number of NULLs in MySQL, so questions
                // created here do not collide with each other.
                'ld_question_id'   => null,
                'question_post_id' => null,
                'type'             => $question['type'],
                'title'            => self::titleFor(
                    (string) ($question['title'] ?? ''),
                    (string) $question['text']
                ),
                'text'             => (string) $question['text'],
                'text_alt'         => self::orNull($question['text_alt'] ?? ''),
                'points'           => (float) $question['points'],
                'partial_marking'  => empty($question['partial_marking']) ? 0 : 1,
                // NULL = not set: the quiz's rate applies. See
                // QuestionPoints::penalty() for why 0 is a real value.
                'negative_points'  => isset($question['negative_points']) && $question['negative_points'] !== ''
                    ? abs((float) $question['negative_points'])
                    : null,
                'category_id'      => ! empty($question['category_id']) ? (int) $question['category_id'] : null,
                'difficulty'       => self::orNull($question['difficulty'] ?? ''),
                'topic'            => self::orNull($question['topic'] ?? ''),
                'subtopic'         => self::orNull($question['subtopic'] ?? ''),
                'hint'             => self::orNull($question['hint'] ?? ''),
                'explanation'      => self::orNull($question['explanation'] ?? ''),
                'explanation_alt'  => self::orNull($question['explanation_alt'] ?? ''),
            ]);

            if ($inserted === false) {
                throw new RuntimeException('Could not save the question.');
            }

            $questionId = (int) $wpdb->insert_id;

            foreach (array_values($question['answers']) as $position => $answer) {
                $written = $wpdb->insert(Tables::questionAnswers(), [
                    'question_id' => $questionId,
                    'position'    => $position,
                    'text'        => (string) $answer['text'],
                    'text_alt'    => self::orNull($answer['text_alt'] ?? ''),
                    'is_correct'  => empty($answer['is_correct']) ? 0 : 1,
                    // NULL unless the caller gives one. QuestionPoints reads
                    // MAX(a.points) and lets an answer's own mark override
                    // the question's; a literal zero here would say "this
                    // answer is worth nothing" rather than "this question is
                    // scored as a whole".
                    'points'      => isset($answer['points']) && is_numeric($answer['points']) ? (float) $answer['points'] : null,
                ]);

                if ($written === false) {
                    throw new RuntimeException('Could not save answer ' . ($position + 1) . '.');
                }
            }

            $wpdb->query('COMMIT');
        } catch (Throwable $e) {
            // A question with no answers is one the paper reader drops and the
            // grader would mark wrong for everybody. Half-written is worse
            // than not written.
            $wpdb->query('ROLLBACK');

            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new RuntimeException($e->getMessage(), 0, $e);
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return $questionId;
    }

    /**
     * Everything wrong with this question, in the order worth fixing.
     *
     * SEPARATE FROM create() AND PURE, so the rules can be tested as rules
     * rather than by writing rows and reading them back, and so the form can
     * ask the same questions the writer will.
     *
     * @param array<string, mixed> $question
     * @return list<string>
     */
    public static function problems(array $question): array
    {
        $problems = [];

        $type = isset($question['type']) ? (string) $question['type'] : '';

        if (! in_array($type, self::CREATABLE, true)) {
            $problems[] = sprintf(
                /* translators: %s: a question type name */
                __('%s is not a question type this can create.', 'turgor-exam-engine'),
                $type === '' ? __('(none)', 'turgor-exam-engine') : $type
            );
        }

        // Belt and braces against the list above drifting from the grader's.
        // Creating a type the engine cannot mark puts a question on a paper
        // that is scored zero for everybody, which is the failure the player's
        // unsupported-type gate exists to prevent.
        if ($type !== '' && ! QuestionTypes::isAutoGraded($type)) {
            $problems[] = __('This engine cannot mark that type of question.', 'turgor-exam-engine');
        }

        $difficulty = trim((string) ($question['difficulty'] ?? ''));

        // Blank is "unclassified", a valid and the default state - only a
        // NON-blank value outside the known three is wrong, the same
        // "unknown, not missing" distinction QuestionTypes draws for `type`.
        if ($difficulty !== '' && ! in_array($difficulty, self::DIFFICULTIES, true)) {
            $problems[] = sprintf(
                /* translators: %s: the difficulty value that was not recognised */
                __('%s is not a difficulty this can set.', 'turgor-exam-engine'),
                $difficulty
            );
        }

        if (! self::hasContent((string) ($question['text'] ?? ''))) {
            // Not pedantry: QuestionTypes drops questions with no content from
            // the paper, so this one would be created and then never seen.
            $problems[] = __('The question needs something to ask.', 'turgor-exam-engine');
        }

        $points = isset($question['points']) ? (float) $question['points'] : 0.0;

        if ($points <= 0.0) {
            $problems[] = __('A question must be worth more than zero marks.', 'turgor-exam-engine');
        }

        $answers = isset($question['answers']) && is_array($question['answers'])
            ? array_values($question['answers'])
            : [];

        if ($type === 'cloze_answer') {
            return array_merge($problems, self::clozeProblems($answers));
        }

        if ($type === 'free_answer') {
            return array_merge($problems, self::freeAnswerProblems($answers));
        }

        $correct = 0;

        foreach ($answers as $answer) {
            if (! empty($answer['is_correct'])) {
                $correct++;
            }
        }

        if (count($answers) < 2) {
            $problems[] = __('A choice question needs at least two answers.', 'turgor-exam-engine');
        }

        if ($correct === 0) {
            $problems[] = __('Tick the answer that is correct.', 'turgor-exam-engine');
        }

        // A "single" question with two right answers is not a preference, it
        // is a contradiction: the player shows radio buttons, so a student
        // cannot pick both, and the grader compares the whole set of correct
        // positions - meaning nobody could ever be right. Changing the type
        // for them silently would change how it is marked.
        if ($type === 'single' && $correct > 1) {
            $problems[] = __(
                'A single-choice question can only have one correct answer. Use multiple choice instead.',
                'turgor-exam-engine'
            );
        }

        foreach ($answers as $index => $answer) {
            if (mb_strlen((string) ($answer['text'] ?? '')) > self::MAX_ANSWER) {
                $problems[] = sprintf(
                    /* translators: %d: which answer, counting from one */
                    __('Answer %d is too long.', 'turgor-exam-engine'),
                    $index + 1
                );
            }
        }

        return $problems;
    }

    /**
     * What is wrong with a fill-in-the-blank question.
     *
     * ONE ANSWER ROW, HOLDING THE WHOLE SENTENCE. That is WpProQuiz's shape
     * and the importer copied it faithfully, so ClozeTemplate reads the
     * template out of turgee_question_answers.text. Writing one here has to
     * produce the same shape or the grader will not find the gaps.
     *
     * A TEMPLATE WITH NO GAPS IS THE FAILURE THIS SITE ALREADY HAS. Twelve of
     * its fifteen cloze questions have no braces in them at all -
     * unanswerable, and dropped from the paper by QuestionTypes rather than
     * shown to a student with nothing to type into. Creating another one by
     * hand would be adding to a known pile of broken data.
     *
     * @param list<array{text?:string}> $answers
     * @return list<string>
     */
    private static function clozeProblems(array $answers): array
    {
        if (count($answers) !== 1) {
            return [__('A fill-in-the-blank question is one sentence with gaps in it.', 'turgor-exam-engine')];
        }

        $template = (string) ($answers[0]['text'] ?? '');

        if (ClozeTemplate::parse($template)->gapCount() === 0) {
            return [
                __(
                    'Mark the answers with braces, like: The powerhouse of the cell is the {mitochondrion}.',
                    'turgor-exam-engine'
                ),
            ];
        }

        return [];
    }

    /**
     * What is wrong with a free-answer question.
     *
     * AT LEAST ONE ACCEPTED ANSWER, AND AT LEAST ONE MARKED CORRECT - the
     * same "tick the answer that is correct" rule a choice question already
     * enforces. A free-answer row not marked correct is legacy data or a
     * mistake, never something worth creating on purpose: FreeAnswer::
     * forQuestion() only ever reads is_correct = 1 rows, so a question with
     * none would silently mark every typed answer wrong forever.
     *
     * @param list<array{text?:string, is_correct?:bool}> $answers
     * @return list<string>
     */
    private static function freeAnswerProblems(array $answers): array
    {
        if (count($answers) < 1) {
            return [__('A free-answer question needs at least one accepted answer.', 'turgor-exam-engine')];
        }

        $problems = [];
        $correct  = 0;

        foreach ($answers as $index => $answer) {
            if (trim((string) ($answer['text'] ?? '')) === '') {
                $problems[] = sprintf(
                    /* translators: %d: which accepted answer, counting from one */
                    __('Answer %d is blank.', 'turgor-exam-engine'),
                    $index + 1
                );
            }

            if (! empty($answer['is_correct'])) {
                $correct++;
            }
        }

        if ($correct === 0) {
            $problems[] = __('At least one accepted answer must be marked correct.', 'turgor-exam-engine');
        }

        return $problems;
    }

    /**
     * The name this question is listed under.
     *
     * A blank title is filled from the question itself. `title` is NOT NULL
     * and the search picker lists by it, so an untitled question would show up
     * in a bank of 26,937 as "(untitled question #26938)" - findable by nobody
     * who did not just create it.
     *
     * Titles on this site are already mostly the question truncated, because
     * that is what WpProQuiz does, so this matches what is around it.
     */
    /**
     * Whether a question body gives a student something to look at.
     *
     * TEXT OR MEDIA. A stem that is only a picture - a diagram, a scanned
     * question, an equation exported as an image - has no text once the
     * tags are stripped, and is still a perfectly good question; refusing
     * it is what made a Quiz Toolkit re-import reject every image-only
     * question in a paper.
     */
    public static function hasContent(string $html): bool
    {
        if (trim(wp_strip_all_tags($html)) !== '') {
            return true;
        }

        return (bool) preg_match('/<(img|svg|math|video|audio|iframe|object|picture|canvas)\b/i', $html);
    }

    public static function titleFor(string $title, string $text): string
    {
        $title = trim(wp_strip_all_tags($title));

        if ($title !== '') {
            return self::clip($title, self::MAX_TITLE);
        }

        // Decoded ONCE. The text may hold entities from a paste out of Word,
        // and decoding repeatedly turns &amp;lt;script&amp;gt; back into live
        // markup - the same single-pass rule QuestionSearch::snippet follows.
        $text = html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        // An image-only question still needs a label an editor can find.
        if ($text === '') {
            $text = __('Image question', 'turgor-exam-engine');
        }

        return self::clip($text, 80);
    }

    /**
     * An empty optional field is NULL, not an empty string.
     *
     * hint and explanation are nullable, and the readers test them with
     * isset-style checks. An empty string would render an empty hint box on
     * every question created here.
     */
    private static function orNull(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private static function clip(string $value, int $length): string
    {
        $value = trim($value);

        return mb_strlen($value) > $length ? mb_substr($value, 0, $length) : $value;
    }
}
