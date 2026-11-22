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
        $skeleton      = self::skeletonFor($attempt);
        $points        = $skeleton['points'];
        $given         = self::givenAnswers($attemptId);
        $questions     = [];
        $maxScore      = 0.0;
        $maxPenalty    = 0.0;
        $deducts       = (int) $attempt->negative_marking === 1;

        foreach (self::questionRows($skeleton, $attemptId, (int) $attempt->randomize_questions === 1) as $row) {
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
                    'passage_id' => isset($row->passage_id) ? (int) $row->passage_id : null,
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
                    // Slots, not positions, for the two types whose positions
                    // are the key - the same slots the body below hands out.
                    'selected'   => self::asSlots(
                        (string) $row->type,
                        $given[$questionId]['selected'] ?? [],
                        $attemptId,
                        $questionId,
                        count($skeleton['answers'][$questionId] ?? [])
                    ),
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

            // The paper's section titles, in order, for the headings the
            // player draws over each run of questions (`section_id` on each
            // question says which). Empty for an unsectioned quiz.
            'sections'           => self::sectionsOf($quizId),
            'passages'           => self::passagesOf($questions),
            'questions'          => $questions,
        ];
    }

    /**
     * The passages the questions on this paper sit under, keyed by id, sent
     * once rather than copied into every question that shares one.
     *
     * @param list<array<string, mixed>> $questions
     * @return array<string, array{id:int, title:string, text:string}>
     */
    private static function passagesOf(array $questions): array
    {
        $found = Passages::forIds(array_map(
            static fn (array $question): int => (int) ($question['passage_id'] ?? 0),
            $questions
        ));

        // String keys, so the client always receives an object, never a list.
        $byId = [];

        foreach ($found as $id => $passage) {
            $byId[(string) $id] = $passage;
        }

        return $byId;
    }

    /**
     * @return list<array{id:int, title:string}>
     */
    private static function sectionsOf(int $quizId): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT id, title FROM %i WHERE quiz_id = %d ORDER BY position ASC, id ASC',
            Tables::quizSections(),
            $quizId
        ));

        return array_map(
            static fn (object $row): array => ['id' => (int) $row->id, 'title' => (string) $row->title],
            $rows
        );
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
        $skeleton      = self::skeletonFor($attempt);
        $points        = $skeleton['points'];
        $given         = self::givenAnswers($attemptId);

        $questions = [];

        $questionRows = self::questionRows($skeleton, $attemptId, (int) $attempt->randomize_questions === 1);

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
                'passage_id'  => isset($row->passage_id) ? (int) $row->passage_id : null,
                'explanation' => $row->explanation === null ? null : (string) $row->explanation,
                'points'      => $resolved['award'],
                'penalty'     => $resolved['penalty'],

                // Empty for a free-answer question, the same way body() keeps
                // paper()'s 'answers' empty for one - turgee_question_answers IS
                // where the accepted spellings live for this type, and the
                // normalized 'free_answer' key below already exposes them.
                // Filling this too would hand an API consumer two differently
                // shaped copies of the same accepted text.
                'answers'     => in_array($type, ['free_answer', 'essay', 'sort_answer', 'matrix_sort_answer'], true)
                    ? []
                    : self::optionsWithKey(
                        $skeleton['answers'][$questionId] ?? [],
                        $questionId,
                        $attemptId,
                        // A rating scale is read in its own order.
                        $randomAnswers && $type !== 'assessment_answer'
                    ),

                // The two ordering types: the right answer next to the
                // student's own, item by item.
                'sorting'     => $type === 'sort_answer'
                    ? self::sortReview($skeleton['answers'][$questionId] ?? [], $answer['selected'] ?? [])
                    : null,
                'matching'    => $type === 'matrix_sort_answer'
                    ? self::matchReview($skeleton['answers'][$questionId] ?? [], $answer['selected'] ?? [])
                    : null,

                // What the student wrote, and whether a teacher has marked
                // it yet.
                'essay'       => $type === 'essay'
                    ? [
                        'given'  => ($answer['filled'] ?? [])[0] ?? '',
                        'marked' => (bool) ($answer['evaluated'] ?? false),
                    ]
                    : null,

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
            'passages'           => self::passagesOf($questions),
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
        // Every body carries every key, so a client can switch on what is set
        // rather than on which keys exist.
        $body = [
            'answers'   => [],
            'cloze'     => null,
            'gaps'      => 0,
            'free_text' => false,
            'essay'     => false,
            'scale'     => false,
            'sortable'  => null,
            'matrix'    => null,
        ];

        $rows = $skeleton['answers'][$questionId] ?? [];

        switch ($type) {
            case 'cloze_answer':
                $template = $skeleton['clozeTemplates'][$questionId] ?? null;

                return array_merge($body, [
                    'cloze' => $template === null ? null : $template->prompt(),
                    'gaps'  => $template === null ? 0 : $template->gapCount(),
                ]);

            case 'free_answer':
                // Nothing to send: the accepted text IS the answer key, and
                // there are no options to draw either. A client knows to render
                // one plain text box from free_text alone.
                return array_merge($body, ['free_text' => true]);

            case 'essay':
                // free_text too, so a client that knows nothing of essays
                // still gives the student somewhere to write.
                return array_merge($body, ['free_text' => true, 'essay' => true]);

            case 'sort_answer':
                // The rows are stored IN THE CORRECT ORDER, so their positions
                // are the answer key. The student gets slots instead - a
                // per-attempt shuffle - and saveAnswer() turns slots back
                // into positions. See permutation().
                return array_merge($body, ['sortable' => self::slotted($rows, $attemptId, $questionId, 'sort', 'text')]);

            case 'matrix_sort_answer':
                // The items can go in their own order - their order is not
                // the key. Their partners are slotted, for the same reason a
                // sorting question's items are.
                return array_merge($body, ['matrix' => [
                    'items'   => array_map(
                        static fn ($row): array => ['position' => (int) $row->position, 'text' => (string) $row->text],
                        $rows
                    ),
                    'matches' => self::slotted($rows, $attemptId, $questionId, 'match', 'match_text'),
                ]]);

            case 'assessment_answer':
                // A scale is read in order; shuffling it would make it
                // meaningless. No key to hide - every point is "right".
                return array_merge($body, [
                    'answers' => self::options($rows, $questionId, $attemptId, false),
                    'scale'   => true,
                ]);
        }

        return array_merge($body, [
            'answers' => self::options($rows, $questionId, $attemptId, $randomizeAnswers),
        ]);
    }

    /**
     * Rows as the student sees them: shuffled, each numbered by its slot.
     *
     * @param object[] $rows
     * @return list<array{position:int, text:string}> position is the SLOT.
     */
    private static function slotted(array $rows, int $attemptId, int $questionId, string $salt, string $field): array
    {
        $byPosition = [];

        foreach ($rows as $row) {
            $byPosition[(int) $row->position] = (string) ($row->$field ?? '');
        }

        $slotted = [];

        foreach (self::permutation($attemptId, $questionId, count($rows), $salt) as $slot => $position) {
            $slotted[] = ['position' => $slot, 'text' => $byPosition[$position] ?? ''];
        }

        return $slotted;
    }

    /**
     * A recorded answer, back in the slots the student chose it by.
     *
     * @param int[] $selected Real positions (-1 for an unmatched item).
     * @return int[]
     */
    private static function asSlots(string $type, array $selected, int $attemptId, int $questionId, int $count): array
    {
        if ($type !== 'sort_answer' && $type !== 'matrix_sort_answer') {
            return $selected;
        }

        $slotOf = array_flip(self::permutation($attemptId, $questionId, $count, $type === 'sort_answer' ? 'sort' : 'match'));

        return array_map(static fn (int $position): int => $slotOf[$position] ?? -1, $selected);
    }

    /**
     * slot => real position, for a sorting question's items ('sort') or a
     * matching question's partners ('match') on one attempt.
     *
     * Deterministic, like every shuffle here, so the paper, the save and the
     * review all agree without storing anything. Never the identity for two
     * or more items - an unshuffled sorting question would arrive already
     * answered.
     *
     * KEYED WITH A SERVER SECRET, unlike the other shuffles here. This order
     * IS the answer key, and the student holds the attempt id, the question id
     * and the item count - so a hash of only those could be worked out at
     * home and reversed into the right answer. See shuffled().
     *
     * @return list<int>
     */
    public static function permutation(int $attemptId, int $questionId, int $count, string $salt): array
    {
        $positions = range(0, max(0, $count - 1));

        if ($count < 2) {
            return $count === 1 ? [0] : [];
        }

        $order = self::shuffled($positions, $attemptId, $salt . ':' . $questionId, static fn (int $p): int => $p, true);

        if ($order === $positions) {
            // Rotate by one: still deterministic, never already solved.
            $order[] = array_shift($order);
        }

        return $order;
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
     * @param object[] $rows
     * @param int[]    $selected The student's order, as real positions.
     * @return array{correct:list<string>, given:list<string>, is_correct:bool}
     */
    private static function sortReview(array $rows, array $selected): array
    {
        $text = [];

        foreach ($rows as $row) {
            $text[(int) $row->position] = (string) $row->text;
        }

        return [
            'correct'    => array_values($text),
            'given'      => array_values(array_map(static fn (int $p): string => $text[$p] ?? '', $selected)),
            'is_correct' => $selected !== [] && $selected === array_keys($text),
        ];
    }

    /**
     * @param object[] $rows
     * @param int[]    $selected Item i => the real position of the partner chosen, -1 for none.
     * @return list<array{item:string, match:string, given:string, correct:bool}>
     */
    private static function matchReview(array $rows, array $selected): array
    {
        $partners = [];

        foreach ($rows as $row) {
            $partners[(int) $row->position] = (string) ($row->match_text ?? '');
        }

        $review = [];

        foreach ($rows as $index => $row) {
            $position = (int) $row->position;
            $chosen   = $selected[$index] ?? -1;

            $review[] = [
                'item'    => (string) $row->text,
                'match'   => $partners[$position] ?? '',
                'given'   => $chosen >= 0 ? ($partners[$chosen] ?? '') : '',
                'correct' => $chosen === $position,
            ];
        }

        return $review;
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
    private static function questionRows(array $skeleton, int $attemptId, bool $randomize): array
    {
        $rows = $skeleton['questions'];

        if (! $randomize) {
            return $rows;
        }

        // Shuffled WITHIN each section, sections kept in order - a sectioned
        // paper shuffled as one list would scatter its headings. A quiz with
        // one section (most of them) shuffles exactly as it always has.
        $groups = [];

        foreach ($rows as $row) {
            $groups[(int) $row->section_id][] = $row;
        }

        $shuffled = [];

        foreach ($groups as $group) {
            $shuffled = array_merge(
                $shuffled,
                self::shuffled($group, $attemptId, 'questions', static fn (object $row): int => (int) $row->id)
            );
        }

        return $shuffled;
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
            'SELECT q.id, q.type, q.title, q.text, q.hint, q.explanation, q.passage_id,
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
     * The skeleton for one attempt: the quiz's shared one, or - when the attempt
     * has its own stored paper (see AttemptPaper) - one built from exactly those
     * questions.
     *
     * The stored-paper skeleton is cached per attempt and per stored value, so a
     * resumed attempt costs one read and a changed paper can never be served
     * from an old entry.
     *
     * @return array{questions:object[], points:array<int,array{award:float,penalty:float,source:string}>,
     *               worstPenalties:array<int,float>, answers:array<int,object[]>,
     *               clozeTemplates:array<int,ClozeTemplate>}
     */
    private static function skeletonFor(object $attempt): array
    {
        $stored = AttemptPaper::rows($attempt);
        $quizId = (int) $attempt->quiz_id;

        if ($stored === null) {
            return self::quizSkeleton($quizId);
        }

        $cacheKey = 'paper_attempt_' . (int) $attempt->id . '_' . md5((string) $attempt->question_snapshot);
        $cached   = wp_cache_get($cacheKey, self::CACHE_GROUP);

        if (is_array($cached)) {
            return $cached;
        }

        $questions   = self::storedQuestionRows($stored);
        $questionIds = array_map(static fn ($row): int => (int) $row->id, $questions);

        $skeleton = [
            'questions'      => $questions,
            'points'         => QuestionPoints::forQuizQuestions($quizId, $questionIds),
            'worstPenalties' => QuestionPoints::worstPenalties($questionIds),
            'answers'        => self::answersForQuestions($questionIds),
            'clozeTemplates' => ClozeTemplate::forQuestions($questionIds),
        ];

        wp_cache_set($cacheKey, $skeleton, self::CACHE_GROUP, self::SKELETON_TTL);

        return $skeleton;
    }

    /**
     * The question rows for a stored paper, in the paper's order, carrying the
     * section and position the paper gave them. A question deleted since the
     * paper was stored is simply absent.
     *
     * @param list<array{id:int, section:int, pos:int}> $stored
     * @return object[]
     */
    private static function storedQuestionRows(array $stored): array
    {
        global $wpdb;

        $ids          = array_values(array_unique(array_map(static fn (array $row): int => $row['id'], $stored)));
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d placeholders, one per value passed to prepare()
        $found = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT id, type, title, text, hint, explanation, passage_id FROM %i WHERE id IN ({$placeholders})",
            Tables::questions(),
            ...$ids
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $byId = [];

        foreach ($found as $row) {
            $byId[(int) $row->id] = $row;
        }

        $rows = [];

        foreach ($stored as $placed) {
            if (! isset($byId[$placed['id']])) {
                continue;
            }

            $row             = clone $byId[$placed['id']];
            $row->section_id = $placed['section'];
            $row->position   = $placed['pos'];
            $rows[]          = $row;
        }

        return $rows;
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
            'SELECT question_id, position, text, is_correct, points, match_text FROM %i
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
     * EXCEPT WHERE THE ORDER IS THE ANSWER KEY. permutation() passes $secret,
     * and the hash is then an HMAC under this site's own salt: still the same
     * order on every read of one attempt, and not computable by anyone who
     * only has the paper. The salt is the site's; if it is ever rotated, an
     * attempt still open gets a new order and keeps its recorded answers,
     * which are stored as real positions, never as slots.
     *
     * @template T
     * @param list<T> $items
     * @param callable(T):int $keyOf the id (question or answer position)
     *   that makes one item's hash reproducible
     * @return list<T>
     */
    private static function shuffled(array $items, int $attemptId, string $salt, callable $keyOf, bool $secret = false): array
    {
        $keyed = [];
        $key   = $secret ? wp_salt('auth') : '';

        foreach ($items as $item) {
            $input = $attemptId . ':' . $salt . ':' . $keyOf($item);

            $keyed[] = [$item, $secret ? hash_hmac('sha256', $input, $key) : crc32($input)];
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
            'SELECT question_id, selected, filled, status, is_correct, points_awarded, evaluated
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
                'evaluated'      => (int) $row->evaluated === 1,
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
