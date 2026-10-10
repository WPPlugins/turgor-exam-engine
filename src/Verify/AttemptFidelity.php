<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Does turgee_attempts say the same thing about a student's history as LearnDash?
 *
 * WHY THIS HAS TO RUN BEFORE THE DASHBOARD IS REBUILT
 *
 * The dashboard is the last thing LearnDash still does for this site, and every
 * figure on it - average, best, streaks, distribution, percentile, leaderboard -
 * is derived from ONE number per attempt: percentage. Reimplementing the
 * analytics over turgee_attempts without first checking that number would be
 * building a second storey on an unsurveyed foundation.
 *
 * The attempt import was verified BY COUNT, exactly as the question bank was.
 * The question bank then turned out to need a content check, and this is the
 * same check for attempts - with the same deadline. LearnDash's `_sfwd-quizzes`
 * usermeta is the witness, and it disappears with LearnDash.
 *
 * IT ALSO ANSWERED AN OPEN QUESTION
 *
 * The inventory had found 27 attempts in `learndash_pro_quiz_statistic_ref`
 * against 86 in usermeta and nobody had explained the gap. The real figures
 * were 113 against 132, and the 19 were real: history LearnDash kept only in
 * usermeta, including a quiz where one student had twelve attempts recorded
 * there and one in the statistics table. MetaAttemptImporter now brings them
 * across, and `missing` reads 0.
 *
 * HOW ATTEMPTS ARE PAIRED
 *
 * turgee_attempts deliberately has no `ld_statistic_ref_id` column - native
 * attempts will outnumber imported ones and the design refused a permanent
 * origin field for a temporary migration. So there is no id to join on.
 *
 * Both sides are grouped by (student, quiz) and paired on `submitted_at`, which
 * both importers set to the completion instant and usermeta records as
 * `completed`. Anything left unpaired falls back to date order.
 *
 * Pairing was originally date order ALONE, and that produced a false report
 * rather than a missed one - see pair() for what it cost. The two counts
 * `paired_exactly` and `paired_by_order` are published for that reason: a
 * comparison that had to guess should say how much of it was guessing.
 *
 * WHAT IS COMPARED, AND WHAT IS NOT
 *
 *   percentage  the number the entire dashboard is built from.
 *   counts      correct / wrong / unanswered - the per-attempt breakdown.
 *   course      which course the attempt is filed under, which decides the
 *               series it appears in and the leaderboard it joins.
 *   timestamp   drift between the two sources' idea of when it started.
 *
 * Time spent is NOT bucketed. LearnDash stores one whole-quiz figure in
 * usermeta while turgee_attempt_answers stores per-question seconds, so the two are
 * measuring different things and a per-attempt mismatch would be noise. The
 * totals are reported side by side instead, which is what `total_time` on the
 * dashboard actually needs in order to be judged.
 *
 * READ-ONLY. It writes nothing.
 */
final class AttemptFidelity
{
    /**
     * Percentage points of disagreement tolerated before an attempt is counted
     * as differing. LearnDash rounds its stored percentage and we recompute
     * ours from decimal columns, so exact equality would report rounding as a
     * defect. Half a point is far below anything a student would notice and
     * far above float noise.
     */
    private const PERCENT_TOLERANCE = 0.5;

    /**
     * @return array{
     *   legacy_attempts:int, our_attempts:int, students:int,
     *   intact:int, percentage:int, counts:int, course:int, timestamp:int,
     *   missing:int, extra:int, paired_exactly:int, paired_by_order:int,
     *   no_denominator:int, no_denominator_paired:int, theirs_implausible:int, unreadable:int,
     *   legacy_time_total:int, our_time_total:int, available:bool,
     *   samples:array<int, array{student:int, quiz:string, field:string, ours:string, theirs:string}>
     * }
     */
    public static function compare(int $sampleLimit = 25): array
    {
        global $wpdb;

        $result = self::empty();

        if (! self::available()) {
            return $result;
        }

        $result['available'] = true;

        $rows = (array) $wpdb->get_results(
            $wpdb->prepare("SELECT user_id, meta_value FROM %i WHERE meta_key = '_sfwd-quizzes'", $wpdb->usermeta)
        );

        $quizByProId = self::quizIdsByProQuizId();
        $quizByPost  = self::quizIdsByPostId();

        $ours = self::ourAttempts();

        $seen = [];

        foreach ($rows as $row) {
            $userId   = (int) $row->user_id;
            $attempts = maybe_unserialize($row->meta_value);

            if (! is_array($attempts)) {
                $result['unreadable']++;
                continue;
            }

            $result['students']++;

            // Grouped by quiz, because pairing is per (student, quiz) - a
            // student's third attempt at quiz A has nothing to do with their
            // first at quiz B.
            $byQuiz = [];

            foreach ($attempts as $raw) {
                if (! self::isRealAttempt($raw)) {
                    continue;
                }

                $result['legacy_attempts']++;
                $result['legacy_time_total'] += (int) ($raw['timespent'] ?? 0);

                $quizId = self::resolveQuiz($raw, $quizByProId, $quizByPost);

                if ($quizId === null) {
                    // The quiz itself never made it across, so there is
                    // nothing to pair the attempt with. Counted as missing
                    // rather than silently dropped.
                    $result['missing']++;
                    self::sample($result, $sampleLimit, $userId, 'quiz ' . self::quizLabel($raw), 'quiz', '(not imported)', 'in LearnDash');
                    continue;
                }

                $byQuiz[$quizId][] = $raw;
            }

            foreach ($byQuiz as $quizId => $legacy) {
                $mine = $ours[$userId][$quizId] ?? [];

                usort($legacy, static fn (array $a, array $b): int => ((int) $a['started']) <=> ((int) $b['started']));

                $seen[$userId][$quizId] = count($mine);

                [$paired, $unpairedLegacy, $unpairedMine] = self::pair($legacy, $mine, $result);

                foreach ($paired as [$theirs, $oursRow]) {
                    self::comparePair($result, $sampleLimit, $userId, $theirs, $oursRow);
                }

                if ($unpairedLegacy !== []) {
                    $result['missing'] += count($unpairedLegacy);
                    self::sample(
                        $result,
                        $sampleLimit,
                        $userId,
                        self::quizLabel($legacy[0]),
                        'attempt count',
                        (string) count($mine),
                        (string) count($legacy)
                    );
                }

                $result['extra'] += count($unpairedMine);
            }
        }

        // Anything in turgee_attempts that no usermeta row accounts for. These are
        // not a defect: attempts the app recorded natively have never been
        // written back into LearnDash's usermeta, and after the cutover every
        // attempt will look like this.
        foreach ($ours as $userId => $byQuiz) {
            foreach ($byQuiz as $quizId => $attempts) {
                if (! isset($seen[$userId][$quizId])) {
                    $result['extra'] += count($attempts);
                }
            }
        }

        $result['our_attempts']  = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', Tables::attempts()));
        // Read off turgee_attempts, NOT summed from turgee_attempt_answers. Summing
        // per-question times gave 3,539,023,034 seconds on live data - 180 rows
        // carrying values up to 227 days, and the rest averaging one second a
        // question. The whole-attempt figure imported from usermeta is the
        // credible one.
        $result['our_time_total'] = (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COALESCE(SUM(time_spent_seconds), 0) FROM %i', Tables::attempts())
        );
        $result['no_denominator'] = (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE max_score IS NULL OR max_score = 0', Tables::attempts())
        );

        return $result;
    }

    /**
     * Pairs one student's attempts at one quiz, exactly where it can.
     *
     * WHY THIS IS NO LONGER PURELY POSITIONAL
     *
     * It used to line both lists up in date order and zip them together,
     * because there was no key to join on. That produced a real false report:
     * on a quiz where a student had two attempts in LearnDash and three rows
     * here - two imported and one recorded by the app - the app's row displaced
     * the others by one, and the tool then compared each attempt against a
     * DIFFERENT attempt. The output was a percentage difference of 140 against
     * 0, which is not a defect anyone could have caused. It was this.
     *
     * Now there is a key. MetaAttemptImporter fills submitted_at from usermeta's
     * `completed`, and both importers agree that submitted_at is the completion
     * instant, so an exact match on it identifies the same attempt on both
     * sides. Positional pairing survives only as the fallback for rows that
     * predate that fill, and how often it was needed is reported - a comparison
     * that had to guess should say how much it guessed.
     *
     * @param array<int, array<string, mixed>> $legacy
     * @param object[]                         $mine
     * @param array<string, mixed>             $result
     * @return array{0:array<int, array{0:array<string,mixed>, 1:object}>, 1:array<int, array<string,mixed>>, 2:object[]}
     */
    private static function pair(array $legacy, array $mine, array &$result): array
    {
        $bySubmitted = [];

        foreach ($mine as $index => $row) {
            $bySubmitted[(string) $row->submitted_at][] = $index;
        }

        $paired = [];
        $takenMine = [];
        $leftoverLegacy = [];

        foreach ($legacy as $theirs) {
            $completed = (int) ($theirs['completed'] ?? 0);
            $key       = $completed > 0 ? gmdate('Y-m-d H:i:s', $completed) : '';

            if ($key !== '' && ! empty($bySubmitted[$key])) {
                $index = array_shift($bySubmitted[$key]);

                $paired[]          = [$theirs, $mine[$index]];
                $takenMine[$index] = true;
                $result['paired_exactly']++;

                continue;
            }

            $leftoverLegacy[] = $theirs;
        }

        $leftoverMine = [];

        foreach ($mine as $index => $row) {
            if (! isset($takenMine[$index])) {
                $leftoverMine[] = $row;
            }
        }

        // Whatever is left over on both sides, in date order, as before.
        $fallback = min(count($leftoverLegacy), count($leftoverMine));

        for ($i = 0; $i < $fallback; $i++) {
            $paired[] = [$leftoverLegacy[$i], $leftoverMine[$i]];
            $result['paired_by_order']++;
        }

        return [
            $paired,
            array_slice($leftoverLegacy, $fallback),
            array_slice($leftoverMine, $fallback),
        ];
    }

    /**
     * @param array<string, mixed> $result
     * @param array<string, mixed> $legacy
     */
    private static function comparePair(
        array &$result,
        int $sampleLimit,
        int $userId,
        array $legacy,
        object $mine
    ): void {
        $label = self::quizLabel($legacy);
        $clean = true;

        $theirs = isset($legacy['percentage']) ? (float) $legacy['percentage'] : 0.0;
        $oursPc = self::percentage($mine);

        if ($oursPc === null) {
            // Reported through no_denominator rather than as a difference -
            // "we do not know" is a different failure from "we disagree", and
            // conflating them would hide which one needs fixing.
            //
            // Counted separately from the site-wide total because those are
            // different populations: a row with no denominator that LearnDash
            // never knew about is an app attempt and expected, while one on an
            // attempt LearnDash DOES hold is a gap the import should have
            // filled.
            $result['no_denominator_paired']++;
            $clean = false;
            self::sample(
                $result,
                $sampleLimit,
                $userId,
                $label,
                'no denominator',
                sprintf('score %s, max %s', self::scalar($mine->score), self::scalar($mine->max_score)),
                sprintf('%s%% (points %s of %s)', self::scalar($legacy['percentage'] ?? null), self::scalar($legacy['points'] ?? null), self::scalar($legacy['total_points'] ?? null))
            );
        } elseif (abs($oursPc - $theirs) > self::PERCENT_TOLERANCE) {
            // Which side is wrong is now a question worth asking.
            //
            // This check was built assuming LearnDash is the witness and a
            // difference means WE drifted. On the four that survived exact
            // pairing that assumption broke: LearnDash's total_points reads 0
            // for a 45-question paper the student scored 28 on, and 4 for
            // another. Its own dashboard divides by that zero and shows the
            // student 0%.
            //
            // A denominator below one mark per question is not a scale we
            // disagree with, it is not a mark scheme at all. Counting those as
            // our defects would fire a STOP at the exact moment we became more
            // correct than the thing being compared against.
            if (self::theirDenominatorIsImplausible($legacy)) {
                $result['theirs_implausible']++;
                $field = 'percentage (THEIR denominator is impossible)';
            } else {
                $result['percentage']++;
                $field = 'percentage';
            }

            $clean = false;

            // The raw figures, not just the two percentages.
            //
            // Reporting "1.1 against 4.4" says only that they disagree. It
            // cannot say WHICH side of the fraction moved, and the answer
            // decides the fix: a numerator difference means the score was
            // computed differently, a denominator difference means the two
            // sources disagree about what the quiz was out of. Sending someone
            // to a second tool to find four numbers this one already has in
            // hand is how a round trip gets wasted.
            self::sample(
                $result,
                $sampleLimit,
                $userId,
                $label,
                $field,
                sprintf(
                    '%s%%  = score %s / max %s   [%d asked]',
                    self::round($oursPc),
                    self::scalar($mine->score),
                    self::scalar($mine->max_score),
                    (int) $mine->correct_count + (int) $mine->wrong_count + (int) $mine->unanswered_count
                ),
                sprintf(
                    '%s%%  = points %s / of %s   [%s asked]',
                    self::round($theirs),
                    self::scalar($legacy['points'] ?? null),
                    self::scalar($legacy['total_points'] ?? null),
                    self::scalar($legacy['count'] ?? null)
                )
            );
        }

        $theirCount = isset($legacy['count']) ? (int) $legacy['count'] : null;
        $ourCount   = (int) $mine->correct_count + (int) $mine->wrong_count + (int) $mine->unanswered_count;

        if ($theirCount !== null && $theirCount !== $ourCount) {
            $result['counts']++;
            $clean = false;
            self::sample($result, $sampleLimit, $userId, $label, 'questions', (string) $ourCount, (string) $theirCount);
        }

        $theirCorrect = isset($legacy['score']) ? (int) $legacy['score'] : null;

        if ($theirCorrect !== null && $theirCorrect !== (int) $mine->correct_count) {
            $result['counts']++;
            $clean = false;
            self::sample($result, $sampleLimit, $userId, $label, 'correct', (string) (int) $mine->correct_count, (string) $theirCorrect);
        }

        $theirCourse = isset($legacy['course']) ? (int) $legacy['course'] : 0;
        $ourCourse   = (int) $mine->course_id;

        if ($theirCourse !== $ourCourse) {
            $result['course']++;
            $clean = false;
            self::sample($result, $sampleLimit, $userId, $label, 'course', (string) $ourCourse, (string) $theirCourse);
        }

        $theirStart = isset($legacy['started']) ? (int) $legacy['started'] : 0;
        $ourStart   = (int) strtotime((string) $mine->started_at . ' UTC');

        if ($theirStart > 0 && abs($ourStart - $theirStart) > 1) {
            $result['timestamp']++;
            $clean = false;
            self::sample(
                $result,
                $sampleLimit,
                $userId,
                $label,
                'started',
                gmdate('Y-m-d H:i:s', $ourStart),
                gmdate('Y-m-d H:i:s', $theirStart)
            );
        }

        if ($clean) {
            $result['intact']++;
        }
    }

    /**
     * Is LearnDash's own denominator capable of being right?
     *
     * Not "does it differ from ours" - that is the thing being measured. This
     * asks whether the number can stand on its own: a paper of 45 questions
     * cannot be out of 4, and cannot be out of 0. Both appear in this site's
     * history, and the second one makes LearnDash's own displayed percentage 0%
     * for an attempt worth 28 points.
     *
     * One mark per question is the floor. It is not a guess at the mark scheme
     * - it is the point below which no mark scheme exists.
     *
     * @param array<string, mixed> $legacy
     */
    private static function theirDenominatorIsImplausible(array $legacy): bool
    {
        $total = isset($legacy['total_points']) ? (float) $legacy['total_points'] : 0.0;
        $asked = isset($legacy['count']) ? (int) $legacy['count'] : 0;

        if ($total <= 0.0) {
            return true;
        }

        return $asked > 0 && $total < $asked;
    }

    /**
     * The number every dashboard figure is built from.
     *
     * Deliberately NOT clamped to 0-100. With negative marking a student can
     * finish below zero, and the legacy says the same in its own comment:
     * "nothing here or in the frontend clamps it". Clamping here would make
     * this comparison agree with a value the legacy never produced.
     */
    public static function percentage(object $attempt): ?float
    {
        $max = $attempt->max_score === null ? 0.0 : (float) $attempt->max_score;

        if ($max <= 0.0) {
            return null;
        }

        return ((float) $attempt->score / $max) * 100;
    }

    /**
     * LearnDash writes a placeholder into `_sfwd-quizzes` when a quiz merely
     * becomes ACCESSIBLE - score 0, count 0, no `completed`. Counting those as
     * attempts would inflate every total on the dashboard, so a real attempt is
     * one with a completion timestamp. This is the legacy's own rule, kept
     * verbatim so the two sides are counting the same population.
     *
     * @param mixed $raw
     */
    public static function isRealAttempt($raw): bool
    {
        return is_array($raw) && ! empty($raw['completed']) && (int) $raw['completed'] > 0;
    }

    public static function available(): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM %i WHERE meta_key = '_sfwd-quizzes' LIMIT 1", $wpdb->usermeta)
        ) > 0;
    }

    /**
     * Which turgee_quizzes row an attempt belongs to.
     *
     * `pro_quizid` is tried first because that is the identity the import
     * keyed on - turgee_quizzes has 462 rows against 373 quiz posts, so resolving
     * through the post would fail for 89 quizzes that exist only as masters.
     *
     * @param array<string, mixed> $raw
     * @param array<int, int>      $byProId
     * @param array<int, int>      $byPost
     */
    private static function resolveQuiz(array $raw, array $byProId, array $byPost): ?int
    {
        $proId = isset($raw['pro_quizid']) ? (int) $raw['pro_quizid'] : 0;

        if ($proId > 0 && isset($byProId[$proId])) {
            return $byProId[$proId];
        }

        $postId = isset($raw['quiz']) ? (int) $raw['quiz'] : 0;

        return $postId > 0 ? ($byPost[$postId] ?? null) : null;
    }

    /**
     * Every imported attempt, grouped by student and quiz and ordered oldest
     * first, ready to be paired against the legacy's own ordering.
     *
     * @return array<int, array<int, object[]>>
     */
    private static function ourAttempts(): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, user_id, quiz_id, course_id, started_at, submitted_at, score, max_score,
                    correct_count, wrong_count, unanswered_count
               FROM %i
              ORDER BY user_id ASC, quiz_id ASC, started_at ASC, id ASC',
                Tables::attempts()
            )
        );

        $grouped = [];

        foreach ($rows as $row) {
            $grouped[(int) $row->user_id][(int) $row->quiz_id][] = $row;
        }

        return $grouped;
    }

    /** @return array<int, int> */
    private static function quizIdsByProQuizId(): array
    {
        return self::keyedPairs('ld_pro_quiz_id');
    }

    /** @return array<int, int> */
    private static function quizIdsByPostId(): array
    {
        return self::keyedPairs('quiz_post_id');
    }

    /** @return array<int, int> */
    /**
     * $keyColumn => turgee_quizzes.id for every quiz with that column set.
     */
    private static function keyedPairs(string $keyColumn): array
    {
        global $wpdb;

        $map = [];

        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT %i, id FROM %i WHERE %i IS NOT NULL', $keyColumn, Tables::quizzes(), $keyColumn),
            ARRAY_N
        );

        foreach ((array) $rows as $pair) {
            $map[(int) $pair[0]] = (int) $pair[1];
        }

        return $map;
    }

    /** @param array<string, mixed> $raw */
    private static function quizLabel(array $raw): string
    {
        $postId = isset($raw['quiz']) ? (int) $raw['quiz'] : 0;
        $title  = $postId > 0 ? (string) get_the_title($postId) : '';

        return $title !== '' ? $title : '#' . $postId;
    }

    private static function round(float $value): string
    {
        return number_format($value, 1, '.', '');
    }

    /** @param mixed $value */
    private static function scalar($value): string
    {
        if ($value === null) {
            return 'null';
        }

        return is_scalar($value) ? (string) $value : gettype($value);
    }

    /** @param array<string, mixed> $result */
    private static function sample(
        array &$result,
        int $limit,
        int $userId,
        string $quiz,
        string $field,
        string $ours,
        string $theirs
    ): void {
        if (count($result['samples']) >= $limit) {
            return;
        }

        $result['samples'][] = [
            'student' => $userId,
            'quiz'    => $quiz,
            'field'   => $field,
            'ours'    => $ours,
            'theirs'  => $theirs,
        ];
    }

    /** @return array<string, mixed> */
    private static function empty(): array
    {
        return [
            'legacy_attempts'   => 0,
            'our_attempts'      => 0,
            'students'          => 0,
            'intact'            => 0,
            'percentage'        => 0,
            'counts'            => 0,
            'course'            => 0,
            'timestamp'         => 0,
            'missing'           => 0,
            'extra'             => 0,
            'paired_exactly'    => 0,
            'paired_by_order'   => 0,
            'no_denominator'    => 0,
            'no_denominator_paired' => 0,
            'theirs_implausible' => 0,
            'unreadable'        => 0,
            'legacy_time_total' => 0,
            'our_time_total'    => 0,
            'available'         => false,
            'samples'           => [],
        ];
    }
}
