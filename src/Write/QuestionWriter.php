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
    /** Types this class will create: all eight QuestionTypes::AUTO_GRADED names. */
    public const CREATABLE = [
        'single',
        'multiple',
        'cloze_answer',
        'free_answer',
        'sort_answer',
        'matrix_sort_answer',
        'assessment_answer',
        'essay',
    ];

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
        $question = self::normalized($question);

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
                'created_by'       => get_current_user_id() > 0 ? get_current_user_id() : null,
            ] + self::columns($question) + ['updated_at' => self::now()]);

            if ($inserted === false) {
                throw new RuntimeException('Could not save the question.');
            }

            $questionId = (int) $wpdb->insert_id;

            self::writeAnswers($questionId, $question['answers']);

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
     * Rewrites an existing question and its answers, keeping its id.
     *
     * THE ID IS WHAT MATTERS. Quizzes place a question by id, attempts
     * record answers against it, and a LearnDash-imported question keeps
     * its ld_question_id and question_post_id - so this updates the row in
     * place rather than writing a new one, and only the answer rows are
     * replaced.
     *
     * ANSWERS ARE REPLACED BY POSITION. A recorded choice is the position a
     * student picked, so a past attempt now reads against the edited
     * options. That is the point of editing a wrong key: QuizAttempt's
     * regrade() then marks old papers against it.
     *
     * Same rules as create() - problems() is the one place they live.
     *
     * @param array<string, mixed> $question Same shape as create()'s.
     * @throws RuntimeException if it is not valid, does not exist, or the write fails.
     */
    /**
     * May this user change or delete this question?
     *
     * The bank is shared by every quiz on the site, so an edit here changes
     * other people's live papers. Someone who may edit other people's posts
     * (an administrator or editor) may change any question; everyone else only
     * the ones they wrote. A question with no recorded author - an imported
     * one - therefore belongs to the first group only.
     */
    public static function canEdit(int $questionId, ?int $userId = null): bool
    {
        global $wpdb;

        $userId = $userId ?? get_current_user_id();

        if ($userId <= 0) {
            return false;
        }

        // Instructors share the bank too when the site has switched that on.
        $mayEditAll = user_can($userId, 'edit_others_posts') || \Turgor\LMS\Access\SharedContent::appliesTo($userId);

        if (! $mayEditAll && $questionId > 0) {
            $author = $wpdb->get_var($wpdb->prepare(
                'SELECT created_by FROM %i WHERE id = %d',
                Tables::questions(),
                $questionId
            ));

            $mayEditAll = $author !== null && (int) $author === $userId;
        }

        /**
         * Filters whether a user may change or delete a question.
         *
         * @param bool $allowed    The default answer.
         * @param int  $questionId The question.
         * @param int  $userId     The user.
         */
        return (bool) apply_filters('turgee_can_edit_question', $mayEditAll, $questionId, $userId);
    }

    public static function update(int $questionId, array $question): void
    {
        global $wpdb;

        if (! self::exists($questionId)) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new RuntimeException(__('That question no longer exists.', 'turgor-exam-engine'));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $problems = self::problems($question);
        $question = self::normalized($question);

        if ($problems !== []) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there
            throw new RuntimeException($problems[0]);
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $wpdb->query('START TRANSACTION');

        try {
            $updated = $wpdb->update(Tables::questions(), self::columns($question) + ['updated_at' => self::now()], ['id' => $questionId]);

            if ($updated === false) {
                throw new RuntimeException('Could not save the question.');
            }

            $deleted = $wpdb->delete(Tables::questionAnswers(), ['question_id' => $questionId], ['%d']);

            if ($deleted === false) {
                throw new RuntimeException('Could not replace the answers.');
            }

            self::writeAnswers($questionId, $question['answers']);

            $wpdb->query('COMMIT');
        } catch (Throwable $e) {
            $wpdb->query('ROLLBACK');

            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there
            throw new RuntimeException($e->getMessage(), 0, $e);
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
    }

    /**
     * Deletes a question no student has answered, taking it off every quiz
     * it was on.
     *
     * REFUSED ONCE ANYBODY HAS ANSWERED IT. Their attempts point at it, and
     * a review screen or a regrade with the question gone would show those
     * students a hole where a question was. Taking it off its quizzes keeps
     * it out of every future paper without that.
     *
     * @return int[] The quizzes it was taken off, so the caller can refresh them.
     * @throws RuntimeException when it cannot be deleted, with the reason.
     */
    public static function delete(int $questionId): array
    {
        global $wpdb;

        if (! self::exists($questionId)) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new RuntimeException(__('That question no longer exists.', 'turgor-exam-engine'));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $answered = self::answeredCount($questionId);

        if ($answered > 0) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new RuntimeException(sprintf(
                /* translators: %d: how many recorded answers */
                _n(
                    'Students have answered this question (%d answer recorded), so it is kept for their results. Remove it from its quizzes instead.',
                    'Students have answered this question (%d answers recorded), so it is kept for their results. Remove it from its quizzes instead.',
                    $answered,
                    'turgor-exam-engine'
                ),
                $answered
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $quizzes = self::quizzesUsing($questionId);

        $wpdb->query('START TRANSACTION');

        try {
            foreach ([Tables::quizQuestions(), Tables::questionAnswers()] as $table) {
                if ($wpdb->delete($table, ['question_id' => $questionId], ['%d']) === false) {
                    throw new RuntimeException('Could not delete the question.');
                }
            }

            if ($wpdb->delete(Tables::questions(), ['id' => $questionId], ['%d']) === false) {
                throw new RuntimeException('Could not delete the question.');
            }

            $wpdb->query('COMMIT');
        } catch (Throwable $e) {
            $wpdb->query('ROLLBACK');

            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there
            throw new RuntimeException($e->getMessage(), 0, $e);
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return $quizzes;
    }

    /**
     * The quizzes (turgee_quizzes.id) a question is on.
     *
     * @return int[]
     */
    public static function quizzesUsing(int $questionId): array
    {
        global $wpdb;

        return array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT quiz_id FROM %i WHERE question_id = %d',
            Tables::quizQuestions(),
            $questionId
        )));
    }

    /**
     * When the question was last saved here, in UTC, or null for a row
     * nothing here has saved (imported) or that does not exist.
     */
    public static function updatedAt(int $questionId): ?string
    {
        global $wpdb;

        $value = $wpdb->get_var($wpdb->prepare(
            'SELECT updated_at FROM %i WHERE id = %d',
            Tables::questions(),
            $questionId
        ));

        return $value === null ? null : (string) $value;
    }

    /** How many answers students have recorded against this question. */
    public static function answeredCount(int $questionId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE question_id = %d',
            Tables::attemptAnswers(),
            $questionId
        ));
    }

    private static function now(): string
    {
        return current_time('mysql', true);
    }

    private static function exists(int $questionId): bool
    {
        global $wpdb;

        return $questionId > 0 && (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE id = %d',
            Tables::questions(),
            $questionId
        )) === 1;
    }

    /**
     * The question row's own columns, shared by create() and update().
     *
     * @param array<string, mixed> $question
     * @return array<string, mixed>
     */
    private static function columns(array $question): array
    {
        return [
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
            'passage_id'       => ! empty($question['passage_id']) ? (int) $question['passage_id'] : null,
            'difficulty'       => self::orNull($question['difficulty'] ?? ''),
            'topic'            => self::orNull($question['topic'] ?? ''),
            'subtopic'         => self::orNull($question['subtopic'] ?? ''),
            'hint'             => self::orNull($question['hint'] ?? ''),
            'explanation'      => self::orNull($question['explanation'] ?? ''),
            'explanation_alt'  => self::orNull($question['explanation_alt'] ?? ''),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $answers
     */
    private static function writeAnswers(int $questionId, array $answers): void
    {
        global $wpdb;

        foreach (array_values($answers) as $position => $answer) {
            $written = $wpdb->insert(Tables::questionAnswers(), [
                'question_id' => $questionId,
                'position'    => $position,
                'text'        => (string) $answer['text'],
                'text_alt'    => self::orNull($answer['text_alt'] ?? ''),
                'is_correct'  => empty($answer['is_correct']) ? 0 : 1,
                // A matching question's partner for this item; NULL for
                // every other type.
                'match_text'  => self::orNull($answer['match_text'] ?? ''),
                // NULL unless the caller gives one. QuestionPoints reads
                // MAX(a.points) and lets an answer's own mark override
                // the question's; a literal zero here would say "this
                // answer is worth nothing" rather than "this question is
                // scored as a whole".
                'points'      => isset($answer['points']) && is_numeric($answer['points']) ? (float) $answer['points'] : null,
            ]);

            if ($written === false) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
                throw new RuntimeException('Could not save answer ' . ($position + 1) . '.');
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }
        }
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
        return array_column(self::problemsByField($question), 'message');
    }

    /**
     * The same problems as problems(), each against the field that fixes it,
     * so Question Studio can show a message under its own box. `answers.2`
     * means the third entry of the `answers` array that was checked.
     *
     * @param array<string, mixed> $question
     * @return list<array{field:string, message:string}>
     */
    public static function problemsByField(array $question): array
    {
        $problems = [];

        $type = isset($question['type']) ? (string) $question['type'] : '';

        if (! in_array($type, self::CREATABLE, true)) {
            $problems[] = self::problem('type', sprintf(
                /* translators: %s: a question type name */
                __('%s is not a question type this can create.', 'turgor-exam-engine'),
                $type === '' ? __('(none)', 'turgor-exam-engine') : $type
            ));
        }

        // Belt and braces against the list above drifting from the grader's.
        // Creating a type the engine cannot mark puts a question on a paper
        // that is scored zero for everybody, which is the failure the player's
        // unsupported-type gate exists to prevent.
        if ($type !== '' && ! QuestionTypes::isAutoGraded($type)) {
            $problems[] = self::problem('type', __('This engine cannot mark that type of question.', 'turgor-exam-engine'));
        }

        $difficulty = trim((string) ($question['difficulty'] ?? ''));

        // Blank is "unclassified", a valid and the default state - only a
        // NON-blank value outside the known three is wrong, the same
        // "unknown, not missing" distinction QuestionTypes draws for `type`.
        if ($difficulty !== '' && ! in_array($difficulty, self::DIFFICULTIES, true)) {
            $problems[] = self::problem('difficulty', sprintf(
                /* translators: %s: the difficulty value that was not recognised */
                __('%s is not a difficulty this can set.', 'turgor-exam-engine'),
                $difficulty
            ));
        }

        if (! self::hasContent((string) ($question['text'] ?? ''))) {
            // Not pedantry: QuestionTypes drops questions with no content from
            // the paper, so this one would be created and then never seen.
            $problems[] = self::problem('text', __('The question needs something to ask.', 'turgor-exam-engine'));
        }

        $question = self::normalized($question);
        $points   = isset($question['points']) ? (float) $question['points'] : 0.0;

        if ($points <= 0.0) {
            $problems[] = self::problem('points', __('A question must be worth more than zero marks.', 'turgor-exam-engine'));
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

        switch ($type) {
            case 'essay':
                return $problems;

            case 'sort_answer':
                return array_merge($problems, self::itemProblems(
                    $answers,
                    __('A sorting question needs at least two items to put in order.', 'turgor-exam-engine')
                ));

            case 'matrix_sort_answer':
                $problems = array_merge($problems, self::itemProblems(
                    $answers,
                    __('A matching question needs at least two pairs.', 'turgor-exam-engine')
                ));

                foreach ($answers as $index => $answer) {
                    if (! self::hasContent((string) ($answer['match_text'] ?? ''))) {
                        $problems[] = self::problem('answers.' . $index . '.match_text', sprintf(
                            /* translators: %d: which pair, counting from one */
                            __('Pair %d has nothing to match it with.', 'turgor-exam-engine'),
                            $index + 1
                        ));
                    }
                }

                return $problems;

            case 'assessment_answer':
                $problems = array_merge($problems, self::itemProblems(
                    $answers,
                    __('A rating scale needs at least two points.', 'turgor-exam-engine')
                ));

                foreach ($answers as $index => $answer) {
                    if (! isset($answer['points']) || ! is_numeric($answer['points']) || (float) $answer['points'] < 0) {
                        $problems[] = self::problem('answers.' . $index . '.points', sprintf(
                            /* translators: %d: which point on the scale, counting from one */
                            __('Scale point %d needs a score of 0 or more.', 'turgor-exam-engine'),
                            $index + 1
                        ));
                    }
                }

                return $problems;
        }

        $correct = 0;

        foreach ($answers as $answer) {
            if (! empty($answer['is_correct'])) {
                $correct++;
            }
        }

        if (count($answers) < 2) {
            $problems[] = self::problem('answers', __('A choice question needs at least two answers.', 'turgor-exam-engine'));
        }

        if ($correct === 0) {
            $problems[] = self::problem('answers', __('Tick the answer that is correct.', 'turgor-exam-engine'));
        }

        // A "single" question with two right answers is not a preference, it
        // is a contradiction: the player shows radio buttons, so a student
        // cannot pick both, and the grader compares the whole set of correct
        // positions - meaning nobody could ever be right. Changing the type
        // for them silently would change how it is marked.
        if ($type === 'single' && $correct > 1) {
            $problems[] = self::problem('answers', __(
                'A single-choice question can only have one correct answer. Use multiple choice instead.',
                'turgor-exam-engine'
            ));
        }

        foreach ($answers as $index => $answer) {
            if (mb_strlen((string) ($answer['text'] ?? '')) > self::MAX_ANSWER) {
                $problems[] = self::problem('answers.' . $index, sprintf(
                    /* translators: %d: which answer, counting from one */
                    __('Answer %d is too long.', 'turgor-exam-engine'),
                    $index + 1
                ));
            }
        }

        return $problems;
    }

    /** @return array{field:string, message:string} */
    private static function problem(string $field, string $message): array
    {
        return ['field' => $field, 'message' => $message];
    }

    /**
     * Items for a sorting, matching or rating question: at least two, none
     * blank.
     *
     * @param list<array<string, mixed>> $answers
     * @return list<array{field:string, message:string}>
     */
    private static function itemProblems(array $answers, string $tooFew): array
    {
        $problems = count($answers) < 2 ? [self::problem('answers', $tooFew)] : [];

        foreach ($answers as $index => $answer) {
            if (! self::hasContent((string) ($answer['text'] ?? ''))) {
                $problems[] = self::problem('answers.' . $index, sprintf(
                    /* translators: %d: which item, counting from one */
                    __('Item %d is blank.', 'turgor-exam-engine'),
                    $index + 1
                ));
            }
        }

        return $problems;
    }

    /**
     * The question as it will be stored, where the type decides part of it.
     *
     * An essay has no answer rows - a teacher reads it. A rating scale is
     * worth its top score, whatever was typed into Marks, because that is the
     * most a student can earn from it. Every item of a sorting question is
     * "correct": its position is the answer.
     *
     * @param array<string, mixed> $question
     * @return array<string, mixed>
     */
    public static function normalized(array $question): array
    {
        $type    = (string) ($question['type'] ?? '');
        $answers = isset($question['answers']) && is_array($question['answers'])
            ? array_values($question['answers'])
            : [];

        if ($type === 'essay') {
            $question['answers'] = [];
        }

        if ($type === 'sort_answer' || $type === 'matrix_sort_answer') {
            foreach ($answers as $index => $answer) {
                $answers[$index]['is_correct'] = true;
            }

            $question['answers'] = $answers;
        }

        if ($type === 'assessment_answer' && $answers !== []) {
            $scores = array_map(
                static fn (array $answer): float => isset($answer['points']) && is_numeric($answer['points'])
                    ? (float) $answer['points']
                    : 0.0,
                $answers
            );

            $question['points'] = max($scores);
        }

        return $question;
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
     * @return list<array{field:string, message:string}>
     */
    private static function clozeProblems(array $answers): array
    {
        if (count($answers) !== 1) {
            return [self::problem('template', __('A fill-in-the-blank question is one sentence with gaps in it.', 'turgor-exam-engine'))];
        }

        $template = (string) ($answers[0]['text'] ?? '');

        if (ClozeTemplate::parse($template)->gapCount() === 0) {
            return [
                self::problem('template', __(
                    'Mark the answers with braces, like: The powerhouse of the cell is the {mitochondrion}.',
                    'turgor-exam-engine'
                )),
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
     * @return list<array{field:string, message:string}>
     */
    private static function freeAnswerProblems(array $answers): array
    {
        if (count($answers) < 1) {
            return [self::problem('answers', __('A free-answer question needs at least one accepted answer.', 'turgor-exam-engine'))];
        }

        $problems = [];
        $correct  = 0;

        foreach ($answers as $index => $answer) {
            if (trim((string) ($answer['text'] ?? '')) === '') {
                $problems[] = self::problem('answers.' . $index, sprintf(
                    /* translators: %d: which accepted answer, counting from one */
                    __('Answer %d is blank.', 'turgor-exam-engine'),
                    $index + 1
                ));
            }

            if (! empty($answer['is_correct'])) {
                $correct++;
            }
        }

        if ($correct === 0) {
            $problems[] = self::problem('answers', __('At least one accepted answer must be marked correct.', 'turgor-exam-engine'));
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
