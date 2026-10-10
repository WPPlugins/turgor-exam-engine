<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Score\ClozeTemplate;
use Turgor\LMS\Score\FreeAnswer;
use Turgor\LMS\Score\QuestionPoints;
use Turgor\LMS\Score\QuestionTypes;
use Turgor\LMS\Write\QuizSettings;

/**
 * The paper a student sits, and the paper they get back afterwards.
 *
 * THE ONE THING THIS CLASS IS FOR
 *
 * Serving questions without serving the answer key. That is the whole job, and
 * it is the reason server-side grading is worth anything at all: if the client
 * grades, the correct answers must reach the phone, and any student who can
 * read the response can read the key. Moving the grading to the server buys
 * nothing unless the paper stops carrying the answers with it.
 *
 * So this class is written as a whitelist. Nothing reaches the student except
 * columns named here on purpose, because the failure mode of a blacklist is a
 * column added later that nobody remembers to exclude.
 *
 * FOUR WAYS THE KEY LEAKS, THREE OF WHICH ARE NOT `is_correct`
 *
 *   1. turgee_question_answers.is_correct. The obvious one.
 *
 *   2. turgee_question_answers.points. NOT obvious, and it is a complete key on
 *      its own. WpProQuiz's `answer_points_activated` moves the marks onto the
 *      individual answers, so the right one carries 4.00 and the rest carry
 *      0.00. The audit found 3,193 questions on this site built that way -
 *      about one in eight of the bank. Shipping per-answer points would have
 *      handed the key over in a column nobody would have thought to look at.
 *
 *   3. turgee_questions.explanation. Usually a sentence that names the answer. It
 *      belongs in the review, after the paper is graded, not before.
 *
 *   4. The SHAPE of the answer set. "How many options are correct" is a real
 *      narrowing - a four-option question known to have exactly one right
 *      answer is a different question from one that might have three. The app
 *      still has to know whether to draw radio buttons or checkboxes, so that
 *      comes from turgee_questions.type, which is WpProQuiz's declared answer_type
 *      and says nothing about which options are right. It is never counted
 *      from the key.
 *
 * `hint` IS sent. It is written to be read by a student mid-question; that is
 * what a hint is.
 *
 * WHAT IS DELIBERATELY SENT
 *
 * Per-question `points` and `penalty`. Under negative marking a student cannot
 * decide whether to attempt a question without knowing what a wrong answer
 * costs, and a scheme that hides the cost is not a scheme, it is a trap.
 *
 * READ-ONLY. Recording an answer is QuizAttempt's job.
 */
final class PaperReader
{
    /** The object cache group everything in this class shares. */
    private const CACHE_GROUP = 'turgee_lms_quiz';

    /**
     * How long a quiz's own skeleton (see quizSkeleton()) may be served
     * from cache before being re-read. Short enough that an admin fixing
     * a typo mid-exam still reaches most students before they start;
     * long enough that a burst of simultaneous students reading the same
     * quiz costs one real read instead of one each. See quizSkeleton()'s
     * own docblock for why this is a TTL rather than invalidation on
     * every possible write path.
     */
    private const SKELETON_TTL = 5 * MINUTE_IN_SECONDS;

    /**
     * The paper as it stands for one attempt, including anything already
     * answered so a resumed attempt comes back filled in.
     *
     * @return array<string, mixed>|null Null when the attempt does not exist.
     */
    public static function paper(int $attemptId): ?array
    {
        global $wpdb;

        $attempt = $wpdb->get_row($wpdb->prepare(
            'SELECT a.*, q.quiz_post_id, q.negative_marking, q.negative_rate,
                    q.randomize_questions, q.randomize_answers
               FROM %i a
               JOIN %i q ON q.id = a.quiz_id
              WHERE a.id = %d',
            Tables::attempts(),
            Tables::quizzes(),
            $attemptId
        ));

        if ($attempt === null) {
            return null;
        }

        $quizId        = (int) $attempt->quiz_id;
        $randomAnswers = (int) $attempt->randomize_answers === 1;
        $skeleton      = self::quizSkeleton($quizId);
        $points        = $skeleton['points'];
        $given         = self::givenAnswers($attemptId);
        $questions     = [];
        $maxScore      = 0.0;
        $maxPenalty    = 0.0;
        $deducts       = (int) $attempt->negative_marking === 1;

        foreach (self::questionRows($quizId, $attemptId, (int) $attempt->randomize_questions === 1) as $row) {
            $questionId = (int) $row->id;
            $resolved   = $points[$questionId] ?? ['award' => 0.0, 'penalty' => 0.0];
            $maxScore  += $resolved['award'];

            $worstPenalty = max($resolved['penalty'], $skeleton['worstPenalties'][$questionId] ?? 0.0);

            // Any question that can cost marks means this paper deducts,
            // whatever turgee_quizzes.negative_marking says. That column is empty
            // on every row because LearnDash had nothing to import into it,
            // and trusting it would leave a student sitting a +4/-1 paper
            // being told nothing about the -1.
            $deducts    = $deducts || $worstPenalty > 0.0;
            $maxPenalty = max($maxPenalty, $worstPenalty);

            $questions[] = array_merge(
                [
                    'id'         => $questionId,
                    'section_id' => (int) $row->section_id,
                    'position'   => (int) $row->position,

                    // WpProQuiz's declared answer_type - 'single', 'multiple',
                    // and the free-text kinds. Never derived from the key.
                    'type'       => (string) $row->type,
                    'multiple'   => (string) $row->type === 'multiple',
                    'title'      => (string) $row->title,
                    'text'       => (string) $row->text,
                    'hint'       => $row->hint === null ? null : (string) $row->hint,
                    'points'     => $resolved['award'],

                    // The WORST a wrong answer could cost here, when the paper
                    // prices its options individually. A student cannot decide
                    // whether to attempt a question without knowing what a
                    // wrong answer costs, and under a per-answer scheme that
                    // figure varies by option - so the largest is what is
                    // shown. Falls back to the quiz-level penalty when the
                    // answers carry no marks of their own.
                    'penalty'    => $worstPenalty,
                    'selected'   => $given[$questionId]['selected'] ?? [],
                    'filled'     => $given[$questionId]['filled'] ?? [],
                    'answered'   => ($given[$questionId]['status'] ?? '') === 'answered',
                ],
                self::body($questionId, (string) $row->type, $attemptId, $randomAnswers, $skeleton)
            );
        }

        return [
            'attempt_id'   => (int) $attempt->id,
            'quiz_id'      => $quizId,
            'quiz_post_id' => $attempt->quiz_post_id === null ? null : (int) $attempt->quiz_post_id,
            'title'        => $attempt->quiz_post_id === null
                ? ''
                : (string) get_the_title((int) $attempt->quiz_post_id),
            'status'       => (string) $attempt->status,
            'started_at'   => (string) $attempt->started_at,
            'ends_at'      => $attempt->ends_at === null ? null : (string) $attempt->ends_at,

            // Computed from the stamped deadline rather than from the time
            // limit, so a student who backgrounds the app for ten minutes
            // comes back to ten fewer minutes and not to a fresh clock.
            'seconds_remaining'  => self::secondsRemaining($attempt->ends_at),

            // Read through QuizSettings::effective() rather than the joined
            // row, so a quiz using the site default DISPLAYS the value that
            // was actually applied - QuizAttempt::start() already stamped
            // ends_at from this same effective time_limit, and showing the
            // quiz's own (possibly different) raw column here would tell a
            // student a number the countdown does not agree with.
            'time_limit'         => self::effectiveInt($quizId, 'time_limit'),
            // Never null: QuizSettings::defaults()['questions_per_page'] falls
            // back to '1', matching turgee_quizzes' own NOT NULL schema default.
            'questions_per_page' => (int) QuizSettings::effective($quizId, 'questions_per_page'),
            'passing_percent'    => self::effectiveFloat($quizId, 'passing_percent'),
            // True when this paper can actually cost marks, from either scheme -
            // the quiz's own flag, or a question whose answers are priced
            // individually. The client draws the warning from this, and a
            // student sitting a +4/-1 paper must be told about the -1.
            'negative_marking'   => $deducts,

            // FALLS BACK TO $maxPenalty ONLY WHEN THE QUIZ'S OWN RATE IS
            // ZERO - not max()'d with it. A genuinely configured rate (a
            // native quiz set to 0.25, say) is a RATIO and must reach the
            // client unchanged; $maxPenalty is an ABSOLUTE per-question
            // cost, and taking the larger of the two numbers would compare
            // values in different units and could replace a correct small
            // ratio with a larger absolute figure.
            //
            // The fallback exists for the same reason negative_marking's
            // fallback above does: turgee_quizzes.negative_rate is empty on
            // every imported quiz (this site's real scheme is priced
            // per-answer - see QuestionPoints's own docblock), so sending
            // it unmodified told a student "-0 for a wrong answer" in the
            // banner while the question right below it correctly said
            // "-1". $maxPenalty is the worst per-question cost on this
            // paper - the same "show the worst, never understate the
            // risk" rule QuestionPoints::worstPenalty() already applies
            // one question at a time, here applied once for the banner
            // that has to speak before any question is open.
            'negative_rate'      => ((float) $attempt->negative_rate) > 0.0
                ? (float) $attempt->negative_rate
                : $maxPenalty,
            'max_score'          => round($maxScore, 2),
            'question_count'     => count($questions),
            'questions'          => $questions,
        ];
    }

    /**
     * The paper with the answers filled in - only ever for a graded attempt.
     *
     * Refuses an attempt still in progress. A "review" of an unfinished paper
     * is the answer key with extra steps, and it would be reachable by simply
     * asking for the wrong URL at the wrong moment.
     *
     * @return array<string, mixed>|null Null when the attempt is missing or
     *                                   not yet graded.
     */
    public static function review(int $attemptId): ?array
    {
        global $wpdb;

        $attempt = $wpdb->get_row($wpdb->prepare(
            'SELECT a.*, q.randomize_questions, q.randomize_answers
               FROM %i a
               JOIN %i q ON q.id = a.quiz_id
              WHERE a.id = %d',
            Tables::attempts(),
            Tables::quizzes(),
            $attemptId
        ));

        if ($attempt === null || (string) $attempt->status === 'in_progress') {
            return null;
        }

        $quizId        = (int) $attempt->quiz_id;
        $randomAnswers = (int) $attempt->randomize_answers === 1;
        $skeleton      = self::quizSkeleton($quizId);
        $points        = $skeleton['points'];
        $given         = self::givenAnswers($attemptId);

        $questions = [];

        $questionRows = self::questionRows($quizId, $attemptId, (int) $attempt->randomize_questions === 1);

        // Batched in ONE query, exactly like ClozeTemplate::forQuestions() and
        // the skeleton's own clozeTemplates entry - but NOT stored in the
        // shared, cross-student quizSkeleton() cache. Unlike the cloze
        // template (a prompt with blanks - not itself the answer) and the
        // options in 'answers' (already withheld from paper() by type), the
        // accepted free-answer text has no legitimate reason to be read by
        // any caller except review(), which is the only place it is needed.
        // See PaperReader's class docblock and quizSkeleton()'s own docblock.
        $freeAnswers = FreeAnswer::forQuestions(
            array_map(static fn ($row): int => (int) $row->id, $questionRows)
        );

        foreach ($questionRows as $row) {
            $questionId = (int) $row->id;
            $resolved   = $points[$questionId] ?? ['award' => 0.0, 'penalty' => 0.0];
            $answer     = $given[$questionId] ?? null;
            $type       = (string) $row->type;

            $questions[] = [
                'id'          => $questionId,
                'position'    => (int) $row->position,
                'type'        => $type,
                'title'       => (string) $row->title,
                'text'        => (string) $row->text,
                'explanation' => $row->explanation === null ? null : (string) $row->explanation,
                'points'      => $resolved['award'],
                'penalty'     => $resolved['penalty'],

                // Empty for a free-answer question, the same way body() keeps
                // paper()'s 'answers' empty for one - turgee_question_answers IS
                // where the accepted spellings live for this type, and the
                // normalized 'free_answer' key below already exposes them.
                // Filling this too would hand an API consumer two differently
                // shaped copies of the same accepted text.
                'answers'     => $type === 'free_answer' ? [] : self::optionsWithKey(
                    $skeleton['answers'][$questionId] ?? [],
                    $questionId,
                    $attemptId,
                    $randomAnswers
                ),

                // The gaps, marked one by one - even though the question as a
                // whole is right or wrong. A student told only "wrong" on a
                // four-gap sentence learns nothing; the point of a review is
                // finding out WHICH word was wrong.
                'cloze'       => self::clozeReview(
                    $skeleton['clozeTemplates'][$questionId] ?? null,
                    $type,
                    $answer['filled'] ?? []
                ),
                'free_answer' => self::freeAnswerReview(
                    $freeAnswers[$questionId] ?? null,
                    $type,
                    $answer['filled'] ?? []
                ),
                'selected'    => $answer['selected'] ?? [],
                'filled'      => $answer['filled'] ?? [],
                'answered'    => ($answer['status'] ?? '') === 'answered',
                'is_correct'  => $answer === null ? false : $answer['is_correct'],

                // What this question actually contributed - negative when the
                // student was penalised. Read from the row rather than
                // recomputed, so the review cannot disagree with the mark.
                'points_awarded' => $answer['points_awarded'] ?? 0.0,
            ];
        }

        $max = $attempt->max_score === null ? 0.0 : (float) $attempt->max_score;

        return [
            'attempt_id'         => (int) $attempt->id,
            'quiz_id'            => $quizId,
            'score'              => (float) $attempt->score,
            'max_score'          => $max,
            'percent'            => $max > 0.0 ? round(((float) $attempt->score / $max) * 100, 2) : null,
            'correct'            => (int) $attempt->correct_count,
            'wrong'              => (int) $attempt->wrong_count,
            'unanswered'         => (int) $attempt->unanswered_count,
            'submitted_at'       => $attempt->submitted_at === null ? null : (string) $attempt->submitted_at,
            'time_spent_seconds' => $attempt->time_spent_seconds === null
                ? null
                : (int) $attempt->time_spent_seconds,
            'questions'          => $questions,
        ];
    }

    /**
     * The answerable part of a question, chosen by TYPE in one place.
     *
     * WHY THIS IS A SWITCH AND NOT TWO KEYS SET SIDE BY SIDE
     *
     * A cloze question's "option text" is the whole sentence with the correct
     * words written inline in braces - it is an answer key, stored in exactly
     * the field this class sends to students. Building the payload by setting
     * `answers` and then also setting `cloze` would leave the raw template in
     * `answers` unless somebody remembered to blank it, and remembering is not
     * a mechanism.
     *
     * So each type gets a complete body and there is no path that returns
     * both. A choice question has no cloze; a cloze question has NO OPTIONS AT
     * ALL, because its only option row is the thing being withheld.
     *
     * This is the fifth way the key can leak and it arrives by a different
     * road from the other four in the class docblock: not a column that should
     * have been excluded, but a column whose meaning changes with the row.
     *
     * @param array{answers:array<int, object[]>, clozeTemplates:array<int, ClozeTemplate>} $skeleton
     * @return array{answers:array<int, array{position:int, text:string}>, cloze:string|null, gaps:int, free_text:bool}
     */
    private static function body(int $questionId, string $type, int $attemptId, bool $randomizeAnswers, array $skeleton): array
    {
        if ($type === 'cloze_answer') {
            $template = $skeleton['clozeTemplates'][$questionId] ?? null;

            return [
                'answers'   => [],
                'cloze'     => $template === null ? null : $template->prompt(),
                'gaps'      => $template === null ? 0 : $template->gapCount(),
                'free_text' => false,
            ];
        }

        if ($type === 'free_answer') {
            // Nothing to send: the accepted text IS the answer key, and
            // there are no options to draw either. A client knows to render
            // one plain text box from free_text alone.
            return ['answers' => [], 'cloze' => null, 'gaps' => 0, 'free_text' => true];
        }

        return [
            'answers'   => self::options($skeleton['answers'][$questionId] ?? [], $questionId, $attemptId, $randomizeAnswers),
            'cloze'     => null,
            'gaps'      => 0,
            'free_text' => false,
        ];
    }

    /**
     * Options as the student sees them: a position to send back, and the text.
     *
     * No points and no is_correct. See the class docblock - the points column
     * is a full answer key on one question in eight of this bank. $rows may
     * carry an is_correct column too (optionsWithKey() and this share the
     * same pre-fetched rows from quizSkeleton()) - it is simply never read
     * here, which is what keeps it out of what paper() sends a student.
     *
     * ARRAY ORDER, NOT `position` ITSELF, IS WHAT SHUFFLES
     *
     * A shuffled option keeps the same `position` value it always had - the
     * grader and the client both key a chosen answer by that value, never by
     * where it sits in this list, so reordering the list is the entire
     * feature and nothing downstream has to know it happened.
     *
     * @param object[] $rows
     * @return array<int, array{position:int, text:string}>
     */
    private static function options(array $rows, int $questionId, int $attemptId, bool $randomize): array
    {
        $mapped = array_map(
            static fn ($row): array => [
                'position' => (int) $row->position,
                'text'     => (string) $row->text,
            ],
            $rows
        );

        return $randomize
            ? self::shuffled($mapped, $attemptId, 'answers:' . $questionId, static fn (array $o): int => $o['position'])
            : $mapped;
    }

    /**
     * The cloze half of a review: the sentence, and each gap marked.
     *
     * Only ever called from review(), which has already refused an attempt
     * that is still in progress - so the accepted words being here is the
     * point rather than a leak. paper() calls body() instead, which is the
     * path that withholds them.
     *
     * @param string[] $filled
     * @return array{prompt:string, gaps:array<int, array{given:string, correct:bool, accepted:string[]}>}|null
     */
    private static function clozeReview(?ClozeTemplate $template, string $type, array $filled): ?array
    {
        if ($type !== 'cloze_answer' || $template === null) {
            return null;
        }

        $marks = $template->markGaps($filled);
        $gaps  = [];

        foreach ($marks as $index => $correct) {
            $gaps[] = [
                'given'    => $filled[$index] ?? '',
                'correct'  => $correct,
                'accepted' => $template->acceptedFor($index),
            ];
        }

        return ['prompt' => $template->prompt(), 'gaps' => $gaps];
    }

    /**
     * The free-answer half of a review: what was typed, whether it matched,
     * and what was accepted.
     *
     * Only ever called from review(), which has already refused an attempt
     * that is still in progress - so the accepted set being here is the
     * point rather than a leak. paper() calls body() instead, which is the
     * path that withholds it.
     *
     * @param string[] $filled
     * @return array{given:string, correct:bool, accepted:string[]}|null
     */
    private static function freeAnswerReview(?FreeAnswer $freeAnswer, string $type, array $filled): ?array
    {
        if ($type !== 'free_answer' || $freeAnswer === null) {
            return null;
        }

        $given = $filled[0] ?? '';

        return [
            'given'    => $given,
            'correct'  => $freeAnswer->isCorrect($given),
            'accepted' => $freeAnswer->acceptedAnswers(),
        ];
    }

    /**
     * Same shuffle as options() - review() calls this instead so the order a
     * student reviews in matches the order they sat in, using the SAME salt
     * ('answers:' . $questionId) so both methods agree on one question's
     * order without either knowing the other exists.
     *
     * @param object[] $rows
     * @return array<int, array{position:int, text:string, is_correct:bool}>
     */
    private static function optionsWithKey(array $rows, int $questionId, int $attemptId, bool $randomize): array
    {
        $mapped = array_map(
            static fn ($row): array => [
                'position'   => (int) $row->position,
                'text'       => (string) $row->text,
                'is_correct' => (int) $row->is_correct === 1,
            ],
            $rows
        );

        return $randomize
            ? self::shuffled($mapped, $attemptId, 'answers:' . $questionId, static fn (array $o): int => $o['position'])
            : $mapped;
    }

    /**
     * The question list for one attempt - the SHUFFLE is attempt-specific
     * and can never be cached, but the rows themselves come from
     * quizSkeleton(), which is.
     *
     * SHUFFLED HERE, NOT STORED. A deterministic order keyed on
     * (attemptId, questionId) needs no new column and cannot drift from
     * itself: paper() and review() each compute it fresh and always agree,
     * because the inputs never change once an attempt exists. The
     * alternative - persisting a chosen order at start() - is a second
     * place this could disagree with itself if either ever forgot to read
     * it.
     *
     * @return object[]
     */
    private static function questionRows(int $quizId, int $attemptId, bool $randomize): array
    {
        $rows = self::quizSkeleton($quizId)['questions'];

        return $randomize
            ? self::shuffled($rows, $attemptId, 'questions', static fn (object $row): int => (int) $row->id)
            : $rows;
    }

    /**
     * Every question row for a quiz, unfiltered by any one attempt's own
     * shuffle - the part of questionRows() that is safe to cache. Called
     * only from quizSkeleton(), never directly, which is what guarantees
     * every reader of it goes through the cache.
     *
     * @return object[]
     */
    private static function questionRowsUncached(int $quizId): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT q.id, q.type, q.title, q.text, q.hint, q.explanation,
                    qq.section_id, qq.position
               FROM %i qq
               JOIN %i q ON q.id = qq.question_id
              WHERE qq.quiz_id = %d
              ORDER BY qq.position ASC, qq.id ASC',
            Tables::quizQuestions(),
            Tables::questions(),
            $quizId
        ));

        // Questions nobody can answer come OFF the paper. Not hidden - absent,
        // and absent from the grader too, so the maximum score is the sum of
        // what was actually asked. See QuestionTypes::unanswerableOn(): the
        // live site has twelve cloze questions with no template, and leaving
        // them on would show a student a blank question and then mark it
        // wrong. QuizAttempt::paperQuestions() applies the same exclusion.
        $unanswerable = QuestionTypes::unanswerableOn($quizId);

        return $unanswerable === []
            ? $rows
            : array_values(array_filter(
                $rows,
                static fn ($row): bool => ! in_array((int) $row->id, $unanswerable, true)
            ));
    }

    /**
     * Everything about a quiz's paper that is IDENTICAL for every student
     * sitting it: the question list, what each is worth, the worst a wrong
     * answer could cost, every answer option, and every cloze template.
     * Nothing here depends on WHICH student is asking - only on the
     * quiz's own content - which is what makes it safe to share across
     * many simultaneous readers rather than recomputed by each one.
     *
     * A TTL, NOT INVALIDATION ON EVERY POSSIBLE WRITE. Quiz content can
     * change from more than one place (QuizBuilder - which does bust this
     * on save, see its own call to forgetQuiz() - the LearnDash importer,
     * WP-CLI). Correctly invalidating on every one of those is a bigger,
     * riskier change than this fix earns: a cache that outlives an edit
     * by up to SKELETON_TTL is a bounded, honestly-documented cost, and a
     * missed invalidation path would silently serve wrong content
     * indefinitely, which is worse.
     *
     * WP_CACHE, NOT A TRANSIENT. A transient would survive this class's
     * own test suite truncating every tg_* table between tests (auto-
     * increment resets to 1, so a later test's quiz can reuse an earlier
     * test's now-stale cache key) - the object cache does not, because
     * WP_UnitTestCase flushes it before every test. It is also the
     * semantically correct choice regardless of tests: this data is safe
     * to lose and recompute, which is exactly what the object cache is
     * for and a transient (meant to persist reliably) is not.
     *
     * REQUIRES A PERSISTENT OBJECT CACHE (Redis, Memcached) TO HELP
     * ACROSS REQUESTS. Without one, WordPress's own object cache is only
     * a per-request array, and this still reduces a single request's
     * queries but does nothing for the next student's request. That is a
     * hosting decision, not something this class can make for a site.
     *
     * @return array{questions:object[], points:array<int,array{award:float,penalty:float,source:string}>,
     *               worstPenalties:array<int,float>, answers:array<int,object[]>,
     *               clozeTemplates:array<int,ClozeTemplate>}
     */
    private static function quizSkeleton(int $quizId): array
    {
        $cacheKey = 'paper_' . $quizId;
        $cached   = wp_cache_get($cacheKey, self::CACHE_GROUP);

        if (is_array($cached)) {
            return $cached;
        }

        $questions   = self::questionRowsUncached($quizId);
        $questionIds = array_map(static fn ($row): int => (int) $row->id, $questions);

        $skeleton = [
            'questions'      => $questions,
            'points'         => QuestionPoints::forQuiz($quizId),
            'worstPenalties' => QuestionPoints::worstPenalties($questionIds),
            'answers'        => self::answersForQuestions($questionIds),
            'clozeTemplates' => ClozeTemplate::forQuestions($questionIds),
        ];

        wp_cache_set($cacheKey, $skeleton, self::CACHE_GROUP, self::SKELETON_TTL);

        return $skeleton;
    }

    /**
     * Every answer row for every question on a paper, in ONE query -
     * grouped by question so options()/optionsWithKey() never touch the
     * database themselves. Carries is_correct regardless of which of
     * those two ends up reading a given row; options() simply never maps
     * it into what it returns, which is what keeps it out of paper().
     *
     * @param int[] $questionIds
     * @return array<int, object[]> question ID => its answer rows, in
     *                               position order
     */
    private static function answersForQuestions(array $questionIds): array
    {
        global $wpdb;

        $questionIds = array_values(array_unique(array_map('intval', $questionIds)));

        if ($questionIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($questionIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT question_id, position, text, is_correct FROM %i
              WHERE question_id IN ('
            . $placeholders
            . ')
              ORDER BY question_id ASC, position ASC',
            Tables::questionAnswers(),
            ...$questionIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $grouped = [];

        foreach ($rows as $row) {
            $grouped[(int) $row->question_id][] = $row;
        }

        return $grouped;
    }

    /**
     * Forces the next read of this quiz's paper to hit the database again
     * - called by QuizBuilder::save() after it writes a quiz's questions
     * or settings, so the most common edit path does not wait out
     * SKELETON_TTL. See quizSkeleton()'s own docblock for what this does
     * NOT cover.
     */
    public static function forgetQuiz(int $quizId): void
    {
        wp_cache_delete('paper_' . $quizId, self::CACHE_GROUP);
    }

    /**
     * A stable, attempt-specific shuffle - the same (attemptId, salt, key)
     * triple always sorts to the same position, so a student who reloads
     * mid-attempt sees the same order every time, and review() afterwards
     * agrees with it, without persisting a single new column anywhere.
     *
     * NOT CRYPTOGRAPHIC, AND DOES NOT NEED TO BE. This decides which
     * question a student sees first, not a password - crc32's job here is
     * "look shuffled and stay put," and it is far cheaper than anything
     * that would also try to be unpredictable to the person holding the
     * attempt id, which is not a threat model this feature has.
     *
     * @template T
     * @param list<T> $items
     * @param callable(T):int $keyOf the id (question or answer position)
     *   that makes one item's hash reproducible
     * @return list<T>
     */
    private static function shuffled(array $items, int $attemptId, string $salt, callable $keyOf): array
    {
        $keyed = [];

        foreach ($items as $item) {
            $keyed[] = [$item, crc32($attemptId . ':' . $salt . ':' . $keyOf($item))];
        }

        usort($keyed, static fn (array $a, array $b): int => $a[1] <=> $b[1]);

        return array_map(static fn (array $pair) => $pair[0], $keyed);
    }

    /**
     * @return array<int, array{selected:int[], status:string, is_correct:bool, points_awarded:float}>
     */
    private static function givenAnswers(int $attemptId): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT question_id, selected, filled, status, is_correct, points_awarded
               FROM %i
              WHERE attempt_id = %d',
            Tables::attemptAnswers(),
            $attemptId
        ));

        $given = [];

        foreach ($rows as $row) {
            $decoded = $row->selected === null ? [] : json_decode((string) $row->selected, true);
            $typed   = $row->filled === null ? [] : json_decode((string) $row->filled, true);

            $given[(int) $row->question_id] = [
                'selected' => is_array($decoded) ? array_map('intval', $decoded) : [],

                // Read out of its OWN column, and never through intval. That
                // is the whole reason it has one: a student who typed "water"
                // would come back as 0 from `selected`, and 0 is a perfectly
                // good answer position, so nothing would report an error.
                'filled'         => is_array($typed) ? array_map('strval', $typed) : [],
                'status'         => (string) $row->status,
                'is_correct'     => (int) $row->is_correct === 1,
                'points_awarded' => $row->points_awarded === null ? 0.0 : (float) $row->points_awarded,
            ];
        }

        return $given;
    }

    private static function secondsRemaining(?string $endsAt): ?int
    {
        if ($endsAt === null) {
            return null;
        }

        $deadline = strtotime($endsAt . ' UTC');

        return $deadline === false ? null : max(0, $deadline - time());
    }

    private static function effectiveInt(int $quizId, string $setting): ?int
    {
        $value = QuizSettings::effective($quizId, $setting);

        return $value === null ? null : (int) $value;
    }

    private static function effectiveFloat(int $quizId, string $setting): ?float
    {
        $value = QuizSettings::effective($quizId, $setting);

        return $value === null ? null : (float) $value;
    }
}
