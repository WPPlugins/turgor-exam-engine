<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Import\LearnDashTables;
use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Score\QuestionTypes;

/**
 * What LearnDash holds on this site, and how much of it the importer covers.
 *
 * The importer is the one hard bridge in the whole programme: after it runs,
 * the new LMS is sovereign and LearnDash is history. So the question that
 * matters is not "does the import agree with LearnDash" - ImportVerifier
 * answers that - but "is there anything in LearnDash the import does not touch
 * at all". A silent gap here becomes data that simply does not survive the
 * migration.
 *
 * STRICTLY READ-ONLY, and counts only. It reports how many rows exist, never
 * what is in them: this runs on a production site with real student records,
 * and an inventory has no business reading them.
 */
final class LearnDashInventory
{
    /**
     * @return array<string, array<int, array{label:string, count:int, status:string, note:string}>>
     */
    public static function report(): array
    {
        return [
            'Content'    => self::content(),
            'Coverage'   => self::coverage(),
            'Quiz import' => self::quizImport(),
            'Attempt storage' => self::attemptStorage(),
            'Activity'   => self::activity(),
            'Quiz data'  => self::quizData(),
            'Commerce'   => self::commerce(),
        ];
    }

    /**
     * @return array<int, array{label:string, count:int, status:string, note:string}>
     */
    private static function content(): array
    {
        return [
            self::row('Courses', self::countPosts('sfwd-courses'), 'imported', 'structure, sections, access mode'),
            self::row('Lessons', self::countPosts('sfwd-lessons'), 'imported', 'placement and order'),
            self::row('Topics', self::countPosts('sfwd-topic'), 'imported', 'placement under lessons'),
            // WAS 'partial - placement only, questions are not imported', and
            // that stopped being true when QuestionImporter was written. A
            // stale line in the one report that answers "did anything fail to
            // migrate" is the same defect this codebase keeps finding: a
            // report nobody can act on because it describes an older plugin.
            self::row('Quizzes', self::countPosts('sfwd-quiz'), 'imported', 'settings, sections, papers and questions'),
            self::row('Groups', self::countPosts('groups'), 'partial', 'membership becomes enrollment; the group itself is not modelled yet'),
            self::row('Certificates', self::countPosts('sfwd-certificates'), 'not imported', 'awarded certificates would not survive'),
            self::row('Assignments', self::countPosts('sfwd-assignment'), 'not imported', 'uploaded student work'),
            self::row('Essays', self::countPosts('sfwd-essays'), 'not imported', 'graded free-text answers'),
        ];
    }

    /**
     * @return array<int, array{label:string, count:int, status:string, note:string}>
     */
    private static function activity(): array
    {
        global $wpdb;

        $table = $wpdb->prefix . 'learndash_user_activity';

        if (! self::tableExists($table)) {
            return [self::row('learndash_user_activity', -1, 'missing', 'table not present')];
        }

        $rows = (array) $wpdb->get_results(
            $wpdb->prepare("SELECT activity_type, COUNT(*) AS n FROM %i GROUP BY activity_type", $table)
        );

        // What the importer does with each activity type. Anything absent from
        // this map is, by definition, something nobody has decided about.
        $handled = [
            'access'         => ['imported', 'becomes turgee_enrollment'],
            'course'         => ['derived', 'course completion is recomputed from steps'],
            'lesson'         => ['imported', 'becomes turgee_progress'],
            'topic'          => ['imported', 'becomes turgee_progress'],
            'quiz'           => ['imported', 'becomes turgee_progress (pass/fail only, not the attempt)'],
            'group_progress' => ['not imported', 'group-level progress rollup'],
            'exam'           => ['not imported', 'belongs to the exam plugin, sub-project #4'],
        ];

        $report = [];

        foreach ($rows as $row) {
            $type = (string) $row->activity_type;
            [$status, $note] = $handled[$type] ?? ['UNKNOWN', 'not seen before - decide what happens to it'];
            $report[] = self::row('activity: ' . $type, (int) $row->n, $status, $note);
        }

        return $report;
    }

    /**
     * @return array<int, array{label:string, count:int, status:string, note:string}>
     */
    private static function quizData(): array
    {
        global $wpdb;

        // DISCOVERED, not assumed. The first version of this method checked a
        // hardcoded list of WpProQuiz table names and reported every one as
        // "n/a" on a site with 373 quiz posts - which says nothing about
        // whether the questions exist, only that they are not where LearnDash
        // stock would put them. This site runs its own exam plugin, so the
        // tables have to be found rather than guessed.
        $tables = (array) $wpdb->get_col('SHOW TABLES');
        $report = [];

        foreach ($tables as $table) {
            $name = (string) $table;

            $isQuizLike = stripos($name, 'quiz') !== false
                || stripos($name, 'lem_') !== false
                || stripos($name, 'exam') !== false;

            // Our own tables are named turgee_quizzes, turgee_quiz_sections and
            // turgee_quiz_questions, so a bare "contains quiz" match reports the
            // destination as though it were un-migrated source data. Skip
            // anything in our own namespace.
            $isOurs = strpos($name, $wpdb->prefix . 'turgee_') === 0;

            if (! $isQuizLike || $isOurs) {
                continue;
            }

            $short = str_replace($wpdb->prefix, '', $name);

            // Classify, because the raw scan finds residue from plugins this
            // site abandoned years ago - LearnPress, WatuPRO, Acadlix. Counting
            // those as "data that would not survive" inflates the number that
            // is supposed to drive a decision, and a metric nobody trusts is
            // worse than no metric.
            // BOTH of LearnDash's naming schemes, not just the modern one. A
            // site still on `wp_pro_quiz_*` would otherwise have its live
            // question bank filed under "residue - belongs to a quiz plugin
            // this site no longer runs", which is advice to drop the table.
            $isProQuiz = false;

            foreach (LearnDashTables::SCHEMES as $scheme) {
                if (strpos($short, $scheme) === 0) {
                    $isProQuiz = true;
                    break;
                }
            }

            if ($isProQuiz) {
                $status = 'not imported';
                $note   = 'LearnDash quiz engine - the live question bank, sub-project #4';
            } elseif (strpos($short, 'lem_') === 0) {
                $status = 'not imported';
                $note   = 'exam plugin attempts - sub-project #4';
            } else {
                $status = 'residue';
                $note   = 'belongs to a quiz plugin this site no longer runs - confirm, then drop';
            }

            $report[] = self::row($short, self::countRows($name), $status, $note);
        }

        if ($report === []) {
            $report[] = self::row(
                'no quiz tables found',
                0,
                'UNKNOWN',
                'quiz posts exist but no table holds their questions - find out where they live'
            );
        }

        return $report;
    }

    /**
     * What the quiz import produced, next to what it should have.
     *
     * Every importer in this plugin has at some point reported success while
     * being wrong - 1,517 questions out of 27,035 being the worst of them. A
     * count with nothing beside it cannot be read as right or wrong, so each
     * row here carries both numbers and says which is which.
     *
     * @return array<int, array{label:string, count:int, status:string, note:string}>
     */
    private static function quizImport(): array
    {
        global $wpdb;

        $questionTable = LearnDashTables::question();
        $masterTable   = LearnDashTables::master();

        if (! self::tableExists($questionTable) || ! self::tableExists($masterTable)) {
            return [self::row('LearnDash quiz tables', -1, 'missing', 'nothing to compare against')];
        }

        $report = [];

        foreach ([
            ['Questions', self::countRows(Tables::questions()), self::countRows($questionTable)],
            ['Quizzes', self::countRows(Tables::quizzes()), self::countRows($masterTable)],
        ] as [$label, $imported, $source]) {
            $report[] = self::row(
                $label . ' imported',
                $imported,
                $imported === $source ? 'complete' : 'SHORT',
                $imported . ' of ' . $source . ' in LearnDash'
            );
        }

        // A question belongs to a quiz through pro_quiz_question.quiz_id.
        // Rows naming a quiz that no longer exists cannot be placed, so they
        // are excluded from what placement is measured against - otherwise the
        // check reports a shortfall that no importer could ever close.
        $placeable = (int) $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM %i q
               JOIN %i m ON m.id = q.quiz_id", $questionTable, $masterTable)
        );

        $placements = self::countRows(Tables::quizQuestions());

        $report[] = self::row(
            'Question placements',
            $placements,
            $placements === $placeable ? 'complete' : 'SHORT',
            $placements . ' of ' . $placeable . ' question(s) that name a surviving quiz'
        );

        // In the bank, but in no quiz. Usually a question whose quiz was
        // deleted, or one never added to a quiz at all - content that exists
        // and nothing shows.
        $unplaced = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i q
              LEFT JOIN %i p ON p.question_id = q.id
              WHERE p.id IS NULL',
                Tables::questions(),
                Tables::quizQuestions()
            )
        );

        $report[] = self::row(
            'Questions in no quiz',
            $unplaced,
            $unplaced === 0 ? 'consistent' : 'CHECK',
            'imported and reachable by nobody - orphaned when their quiz was deleted'
        );

        // A question this engine marks itself is unanswerable without its
        // answer rows: a choice question with no choices, and equally a cloze
        // question with no template - the template IS the answer row. They are
        // imported so they can be repaired rather than lost.
        //
        // Placeholders COUNTED from the list, and the list taken from
        // Score\QuestionTypes rather than written out again. This query used to
        // name 'single' and 'multiple' itself, and went stale the day cloze
        // questions became markable - silently, because a stale query returns a
        // smaller number rather than an error.
        $placeholders = implode(', ', array_fill(0, count(QuestionTypes::AUTO_GRADED), '%s'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $unanswerable = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i q
              LEFT JOIN %i a ON a.question_id = q.id
              WHERE q.type IN ('
            . $placeholders
            . ') AND a.id IS NULL',
            Tables::questions(),
            Tables::questionAnswers(),
            ...QuestionTypes::AUTO_GRADED
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $report[] = self::row(
            'Unanswerable questions',
            $unanswerable,
            $unanswerable === 0 ? 'consistent' : 'CHECK',
            'markable types with no answer rows - broken in LearnDash too'
        );

        $report[] = self::row(
            'Answers',
            self::countRows(Tables::questionAnswers()),
            'imported',
            'normalised out of the serialized answer_data blobs'
        );

        $report[] = self::row(
            'Quiz sections',
            self::countRows(Tables::quizSections()),
            'imported',
            'one per question category used by each quiz'
        );

        return $report;
    }

    /**
     * Where the importer's reach stops short of what exists.
     *
     * Every row here is something the per-course import cannot report, because
     * it only ever sees the courses it was given.
     *
     * @return array<int, array{label:string, count:int, status:string, note:string}>
     */
    private static function coverage(): array
    {
        global $wpdb;

        $report = [];

        // The import resolves courses with post_status = publish. Anything
        // else is skipped in silence, and "silence" is the problem: a private
        // course with real students looks identical to a scratch draft.
        $statuses = (array) $wpdb->get_results(
            $wpdb->prepare("SELECT post_status, COUNT(*) AS n FROM %i
              WHERE post_type = 'sfwd-courses' AND post_status != 'auto-draft'
              GROUP BY post_status", $wpdb->posts)
        );

        foreach ($statuses as $row) {
            $status = (string) $row->post_status;

            $report[] = self::row(
                'Courses (' . $status . ')',
                (int) $row->n,
                $status === 'publish' ? 'imported' : 'SKIPPED',
                $status === 'publish'
                    ? 'the import processes these'
                    : 'not published, so the import never sees it - confirm this is intended'
            );
        }

        // The discrepancy that hid a 94% data loss. The question bank lives in
        // learndash_pro_quiz_question; sfwd-question POSTS are created only by
        // LearnDash's 3.x "convert questions to post type" data upgrade, which
        // an administrator has to run. Where it never completed, walking posts
        // silently imports a fraction of the bank and reports success.
        $questionTable = LearnDashTables::question();

        if (self::tableExists($questionTable)) {
            $questionRows  = self::countRows($questionTable);
            $questionPosts = self::countPosts('sfwd-question');

            $report[] = self::row(
                'Questions: rows vs posts',
                $questionRows - $questionPosts,
                $questionRows === $questionPosts ? 'consistent' : 'CHECK',
                $questionRows . ' row(s), ' . $questionPosts . ' post(s) - the rows are the bank; posts are optional'
            );
        }

        // Lessons that exist but sit in no imported course. Either they belong
        // to a skipped course, or they are orphans nothing will carry forward.
        $orphanLessons = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i p
              WHERE p.post_type = 'sfwd-lessons'
                AND p.post_status != 'auto-draft'
                AND p.ID NOT IN (
                    SELECT item_id FROM %i
                     WHERE item_type = 'lesson'
                )",
            $wpdb->posts,
            \Turgor\LMS\Schema\Tables::courseStructure()
        ));

        $report[] = self::row(
            'Lessons in no imported course',
            $orphanLessons,
            $orphanLessons > 0 ? 'SKIPPED' : 'imported',
            'belong to an unpublished course, or to nothing at all'
        );

        // Both purchase rails grant group 26399, so a Play receipt without a
        // matching membership is a purchase that did not land.
        $receipts = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'lb\\_gplay\\_receipt\\_%'"
        );
        $members = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT user_id) FROM {$wpdb->usermeta} WHERE meta_key LIKE 'learndash\\_group\\_users\\_%'"
        );

        $report[] = self::row(
            'Play receipts vs group members',
            $receipts - $members,
            ($receipts - $members) > 0 ? 'CHECK' : 'consistent',
            $receipts . ' receipt(s), ' . $members . ' member(s) - a gap means purchases that did not grant access'
        );

        return $report;
    }

    /**
     * @return array<int, array{label:string, count:int, status:string, note:string}>
     */
    private static function commerce(): array
    {
        global $wpdb;

        $report = [];

        // Group membership is the real paywall on this site: both the Play and
        // WooCommerce rails grant a group, and membership lives only here.
        $groupMembers = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key LIKE 'learndash\\_group\\_users\\_%'"
        );

        $report[] = self::row(
            'Group memberships',
            $groupMembers,
            'imported',
            'becomes turgee_enrollment with source import:group'
        );

        $directAccess = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key LIKE 'course\\_%\\_access\\_from'"
        );

        $report[] = self::row(
            'Direct course access records',
            $directAccess,
            'imported',
            'becomes turgee_enrollment with source import'
        );

        $expiry = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key LIKE 'learndash\\_course\\_expired\\_%'"
        );

        $report[] = self::row(
            'Expired-access records',
            $expiry,
            'honoured',
            'excluded from import; course time limits become turgee_enrollment.expires_at'
        );

        $report[] = self::row(
            'Play receipts',
            (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'lb\\_gplay\\_receipt\\_%'"
            ),
            'not imported',
            'purchase-to-account bindings; needed by sub-project #7'
        );

        return $report;
    }

    private static function countPosts(string $postType): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_status != 'auto-draft'",
            $wpdb->posts,
            $postType
        ));
    }

    /**
     * Where quiz attempts actually live - which is TWO places, not one.
     *
     * The attempt importer reads wp_learndash_pro_quiz_statistic_ref, and
     * reported 113 of 113. That denominator was wrong, and this row is why.
     *
     * tg-quiz-api.php grades quizzes taken in the Android app ITSELF, in PHP,
     * and writes the result straight into the `_sfwd-quizzes` usermeta array
     * with `statistic_ref_id => 0`. It never touches LearnDash's statistics
     * tables - LearnDash's own quiz engine was never involved. So every
     * attempt a student made in the app is invisible to a reader of
     * statistic_ref, and "113 of 113" was measuring against a source that
     * does not contain them.
     *
     * Native website attempts appear in BOTH places: the statistics tables
     * and a usermeta entry carrying a real statistic_ref_id. Those are
     * already imported, and are counted separately here so the gap is the
     * app-only figure rather than a double count.
     *
     * This is the same failure mode as every importer bug on this site: a
     * count with no denominator beside it, read as completeness.
     *
     * @return array<int, array{label:string, count:int, status:string, note:string}>
     */
    private static function attemptStorage(): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_col(
            $wpdb->prepare("SELECT meta_value FROM %i WHERE meta_key = '_sfwd-quizzes'", $wpdb->usermeta)
        );

        $completed = 0;
        $native    = 0;
        $appOnly   = 0;
        $reviews   = 0;

        foreach ($rows as $raw) {
            $attempts = maybe_unserialize($raw);

            if (! is_array($attempts)) {
                continue;
            }

            foreach ($attempts as $attempt) {
                // LearnDash writes a placeholder entry when a quiz merely
                // becomes accessible - score 0, no 'completed' key. Only an
                // entry with a completed timestamp is a real attempt, which
                // is the same test LB_Dashboard_Data::is_real_attempt() uses.
                if (! is_array($attempt) || (int) ($attempt['completed'] ?? 0) <= 0) {
                    continue;
                }

                $completed++;

                if ((int) ($attempt['statistic_ref_id'] ?? 0) > 0) {
                    $native++;
                    continue;
                }

                $appOnly++;

                if (! empty($attempt['review']) && is_array($attempt['review'])) {
                    $reviews++;
                }
            }
        }

        $imported = self::countRows(Tables::attempts());

        return [
            self::row(
                'Attempts in usermeta (completed)',
                $completed,
                'source',
                'the full picture - both rails, from _sfwd-quizzes'
            ),
            self::row(
                '  of those, native website attempts',
                $native,
                'imported',
                'carry a statistic_ref_id; already in turgee_attempts'
            ),
            self::row(
                '  of those, app-submitted attempts',
                $appOnly,
                $appOnly === 0 ? 'none' : 'NOT IMPORTED',
                'graded by tg-quiz-api.php, statistic_ref_id = 0, in NO LearnDash table'
            ),
            self::row(
                '  app attempts with a saved review',
                $reviews,
                $reviews === 0 ? 'none' : 'NOT IMPORTED',
                'full per-question review, recoverable from nowhere else'
            ),
            self::row(
                'Attempts in turgee_attempts',
                $imported,
                $imported >= $completed ? 'complete' : 'SHORT',
                $imported . ' of ' . $completed . ' real attempts this site holds'
            ),
        ];
    }

    private static function countRows(string $table): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i", $table));
    }

    private static function tableExists(string $table): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== null;
    }

    /**
     * @return array{label:string, count:int, status:string, note:string}
     */
    private static function row(string $label, int $count, string $status, string $note): array
    {
        return ['label' => $label, 'count' => $count, 'status' => $status, 'note' => $note];
    }
}
