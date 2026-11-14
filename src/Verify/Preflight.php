<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Import\Cutover;
use Turgor\LMS\Import\LearnDashTables;
use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Score\QuestionTypes;

/**
 * What will happen if this site runs the import, asked before it does.
 *
 * WHO THIS IS FOR
 *
 * Somebody who has never seen this plugin, is thinking about moving off
 * LearnDash, and needs to know what they are about to get - not after the
 * import, when the answer is a diff against a site they can no longer compare
 * to, but before, while "do not do this yet" is still an option.
 *
 * WHY IT IS NOT LearnDashInventory
 *
 * That report answers "what does LearnDash hold that the importer never
 * touches", and it does it by counting OUR tables next to theirs - so it is
 * most useful after a run. This asks a different question of a different
 * source: reading LearnDash's own tables, what will migrate cleanly, what will
 * migrate with something lost, and what will not migrate at all.
 *
 * QuizPlayerReadiness has the same shape of question and the same problem: it
 * counts questions this engine cannot mark by reading turgee_questions, which on a
 * site that has not imported yet is empty. The check has to be made against
 * `answer_type` in LearnDash's question table instead, or a preflight would
 * cheerfully report that no quiz has a problem.
 *
 * A VERDICT, NOT A WALL OF NUMBERS
 *
 * Three outcomes: blocked, ready with things to know, or ready. Anything else
 * is a report somebody skims and then runs the import anyway.
 *
 * STRICTLY READ-ONLY. Counts and type names only - this is pointed at a
 * production site with real student records, and a preflight has no business
 * reading their contents or writing anything at all.
 */
final class Preflight
{
    public const READY = 'ready';
    public const CAVEATS = 'ready_with_caveats';
    public const BLOCKED = 'blocked';

    /** Courses walked when looking for shared lessons - see sharedLessons(). */
    public const COURSE_SCAN_LIMIT = 2000;

    /**
     * @return array{
     *   verdict:string, headline:string,
     *   source:array<string,mixed>,
     *   blockers:list<array{label:string,detail:string}>,
     *   caveats:list<array{label:string,count:int,detail:string}>,
     *   migrates:list<array{label:string,count:int}>,
     *   stays_behind:list<array{label:string,count:int,detail:string}>
     * }
     */
    public static function run(): array
    {
        $blockers = self::blockers();
        $caveats  = $blockers === [] ? self::caveats() : [];

        $verdict = $blockers !== []
            ? self::BLOCKED
            : ($caveats === [] ? self::READY : self::CAVEATS);

        return [
            'verdict'      => $verdict,
            'headline'     => self::headline($verdict, count($caveats)),
            'source'       => self::source(),
            'blockers'     => $blockers,
            'caveats'      => $caveats,
            'migrates'     => $blockers === [] ? self::migrates() : [],
            'stays_behind' => $blockers === [] ? self::staysBehind() : [],
        ];
    }

    private static function headline(string $verdict, int $caveats): string
    {
        if ($verdict === self::BLOCKED) {
            return __('Not ready to import yet - fix the item below first.', 'turgor-exam-engine');
        }

        if ($verdict === self::READY) {
            return __('Ready to import. Nothing needs your attention first.', 'turgor-exam-engine');
        }

        return sprintf(
            /* translators: %d: number of things to know before importing */
            _n(
                'Ready to import. %d thing to know first.',
                'Ready to import. %d things to know first.',
                $caveats,
                'turgor-exam-engine'
            ),
            $caveats
        );
    }

    /**
     * Where this site's LearnDash data lives, and whether it is reachable.
     *
     * @return array<string, mixed>
     */
    public static function source(): array
    {
        $scheme = LearnDashTables::scheme();

        return [
            'quiz_tables'   => $scheme === '' ? 'none found' : $scheme . '*',
            'activity'      => LearnDashTables::exists(self::activityTable()) ? 'present' : 'missing',
            'courses'       => self::countPosts('sfwd-courses'),
            'cut_over'      => Cutover::done() ? Cutover::at() : 'no',
        ];
    }

    /**
     * Reasons not to run the import at all.
     *
     * @return list<array{label:string,detail:string}>
     */
    private static function blockers(): array
    {
        $blockers = [];

        if (! LearnDashTables::exists(Tables::courseStructure())) {
            $blockers[] = [
                'label'  => __('Turgor Exam Engine is not fully set up yet', 'turgor-exam-engine'),
                'detail' => __('Deactivate and reactivate Turgor Exam Engine from the Plugins page, then come back here.', 'turgor-exam-engine'),
            ];
        }

        if (Cutover::done()) {
            $blockers[] = [
                'label'  => __('Your edits are protected from re-imports', 'turgor-exam-engine'),
                'detail' => sprintf(
                    /* translators: %s: date the edits were protected */
                    __(
                        'Protected since %s. You edit courses, lessons and quizzes here now, and LearnDash does not have those changes - so importing again would replace your work rather than update it. If you really want to import again, allow it with the button below.',
                        'turgor-exam-engine'
                    ),
                    Cutover::at()
                ),
            ];
        }

        $hasCourses = self::countPosts('sfwd-courses') > 0;
        $hasQuizzes = LearnDashTables::scheme() !== '';

        if (! $hasCourses && ! $hasQuizzes) {
            $blockers[] = [
                'label'  => __('No LearnDash content found on this site', 'turgor-exam-engine'),
                'detail' => __('There are no LearnDash courses or quizzes to import. If LearnDash was deleted rather than deactivated, its data may already be gone.', 'turgor-exam-engine'),
            ];
        }

        return $blockers;
    }

    /**
     * Things that will migrate, but not whole.
     *
     * @return list<array{label:string,count:int,detail:string}>
     */
    private static function caveats(): array
    {
        $caveats = [];

        foreach (
            [
                self::unmarkableQuestions(),
                self::corruptQuestionTypes(),
                self::sharedLessons(),
                self::quizPostsWithNoQuiz(),
                self::learnDashShortcodes(),
            ] as $caveat
        ) {
            if ($caveat !== null) {
                $caveats[] = $caveat;
            }
        }

        foreach (self::staysBehind() as $row) {
            // Only worth raising as a caveat when the site actually has some.
            // "Certificates are not imported" on a site with no certificates
            // is noise, and a report made of noise is one nobody reads to the
            // end.
            if ($row['count'] > 0) {
                $caveats[] = $row;
            }
        }

        /**
         * Lets code outside this plugin add its own caveat rows - Turgor Exam Engine
         * Pro uses this to warn about commerce (WooCommerce/Play purchases
         * silently granting nothing without an active license, or a
         * WooCommerce product/LearnDash group never imported into
         * lb_products) without this class ever needing to know Pro exists.
         * Same shape as every other caveat: label/count/detail.
         *
         * @param list<array{label:string,count:int,detail:string}> $caveats
         * @return list<array{label:string,count:int,detail:string}>
         */
        return apply_filters('turgee_lms_preflight_extra_caveats', $caveats);
    }

    /**
     * Questions whose type this engine cannot mark: since every WpProQuiz type
     * is marked, only a type column holding something that is not a type.
     *
     * READ FROM LEARNDASH, not from turgee_questions. Before an import ours is
     * empty, so the version of this check that reads our own tables reports a
     * clean bill of health on every un-migrated site - which is exactly the
     * site a preflight runs on.
     *
     * Counted as questions AND as the quizzes they sit in, because one such
     * question stops the whole paper: the quiz player refuses a quiz it cannot
     * mark rather than awarding a silent zero, so the number that matters to a
     * student is the quiz count.
     *
     * @return array{label:string,count:int,detail:string}|null
     */
    private static function unmarkableQuestions(): ?array
    {
        global $wpdb;

        $table = LearnDashTables::question();

        if (! LearnDashTables::exists($table)) {
            return null;
        }

        $placeholders = implode(', ', array_fill(0, count(QuestionTypes::AUTO_GRADED), '%s'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS questions, COUNT(DISTINCT quiz_id) AS quizzes
               FROM %i
              WHERE answer_type NOT IN ({$placeholders})",
            $table,
            ...QuestionTypes::AUTO_GRADED
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $questions = $row === null ? 0 : (int) $row->questions;

        if ($questions === 0) {
            return null;
        }

        return [
            'label'  => __('Questions that cannot be marked automatically', 'turgor-exam-engine'),
            'count'  => $questions,
            'detail' => sprintf(
                /* translators: %d: number of quizzes */
                _n(
                    'Their question type in LearnDash is not a question type at all - usually an answer option saved in the wrong place. They are copied across and kept, but the %d quiz that uses them will not open for students until you fix or remove them. Every real question type is marked, essays by a teacher.',
                    'Their question type in LearnDash is not a question type at all - usually an answer option saved in the wrong place. They are copied across and kept, but the %d quizzes that use them will not open for students until you fix or remove them. Every real question type is marked, essays by a teacher.',
                    $row === null ? 0 : (int) $row->quizzes,
                    'turgor-exam-engine'
                ),
                $row === null ? 0 : (int) $row->quizzes
            ),
        ];
    }

    /**
     * Questions whose answer_type is not a WpProQuiz type at all.
     *
     * A different problem from the one above and a different fix: "not
     * markable" is a feature gap, "not a type" is corrupt data - a value that
     * has ended up in the type column, usually an answer. Counting them
     * together turns a data repair into a feature request and buries it.
     *
     * @return array{label:string,count:int,detail:string}|null
     */
    private static function corruptQuestionTypes(): ?array
    {
        global $wpdb;

        $table = LearnDashTables::question();

        if (! LearnDashTables::exists($table)) {
            return null;
        }

        $placeholders = implode(', ', array_fill(0, count(QuestionTypes::WPPROQUIZ_TYPES), '%s'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE answer_type NOT IN ({$placeholders})",
            $table,
            ...QuestionTypes::WPPROQUIZ_TYPES
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        if ($count === 0) {
            return null;
        }

        return [
            'label'  => __('Damaged questions in LearnDash', 'turgor-exam-engine'),
            'count'  => $count,
            'detail' => __('These questions have no valid question type in LearnDash\'s own data, so neither LearnDash nor Turgor Exam Engine can show or mark them. The import did not cause this. Fix or delete them in LearnDash first.', 'turgor-exam-engine'),
        ];
    }

    /**
     * Lessons that appear in more than one course.
     *
     * @return array{label:string,count:int,detail:string}|null
     */
    private static function sharedLessons(): ?array
    {
        $courses = get_posts([
            'post_type'        => 'sfwd-courses',
            'post_status'      => 'any',
            'posts_per_page'   => self::COURSE_SCAN_LIMIT,
            'fields'           => 'ids',
            'suppress_filters' => false,
        ]);

        $seen   = [];
        $shared = [];

        foreach ($courses as $courseId) {
            $steps = get_post_meta((int) $courseId, 'ld_course_steps', true);

            if (! is_array($steps) || ! isset($steps['steps']['h']['sfwd-lessons'])) {
                continue;
            }

            foreach (array_keys((array) $steps['steps']['h']['sfwd-lessons']) as $lessonId) {
                $lessonId = (int) $lessonId;

                if (isset($seen[$lessonId])) {
                    $shared[$lessonId] = true;
                }

                $seen[$lessonId] = true;
            }
        }

        if ($shared === []) {
            return null;
        }

        return [
            'label'  => __('Lessons used by more than one course', 'turgor-exam-engine'),
            'count'  => count($shared),
            'detail' => __('They all come across and stay in every course. One difference: here a lesson has the same topics and quizzes in every course it is in, while LearnDash can keep a different set per course. Where those differ, the course imported last wins.', 'turgor-exam-engine'),
        ];
    }

    /**
     * Quiz posts with no ProQuiz quiz behind them.
     *
     * @return array{label:string,count:int,detail:string}|null
     */
    /**
     * LearnDash shortcodes in this site's pages. Once LearnDash is off,
     * WordPress prints an unknown shortcode as text, so each needs swapping
     * for this plugin's own - named here, before anything is switched off.
     */
    public static function learnDashShortcodes(): ?array
    {
        $used = ContentDependencies::usedLearnDashShortcodes();

        if ($used === []) {
            return null;
        }

        $replacements = [
            'ld_profile'                => '[turgee_profile]',
            'learndash_login'           => '[turgee_login]',
            'ld_course_list'            => '[turgee_courses]',
            'course_content'            => '[turgee_course_content]',
            'learndash_course_progress' => '[turgee_course_progress]',
            'ld_quiz'                   => '[turgee_quiz]',
            'student'                   => '[turgee_if_logged_in]',
            'visitor'                   => '[turgee_if_logged_out]',
        ];

        $lines = [];

        foreach ($used as $tag => $posts) {
            $lines[] = isset($replacements[$tag])
                ? sprintf(
                    /* translators: 1: a LearnDash shortcode, 2: number of pages, 3: the shortcode to use instead */
                    _n('[%1$s] on %2$d page - use %3$s', '[%1$s] on %2$d pages - use %3$s', $posts, 'turgor-exam-engine'),
                    $tag,
                    $posts,
                    $replacements[$tag]
                )
                : sprintf(
                    /* translators: 1: a LearnDash shortcode, 2: number of pages */
                    _n('[%1$s] on %2$d page - no replacement, remove it', '[%1$s] on %2$d pages - no replacement, remove it', $posts, 'turgor-exam-engine'),
                    $tag,
                    $posts
                );
        }

        return [
            'label'  => __('LearnDash shortcodes on your pages', 'turgor-exam-engine'),
            'count'  => array_sum($used),
            'detail' => __('Once LearnDash is turned off these show as plain text, so edit those pages to use the replacement:', 'turgor-exam-engine')
                . ' ' . implode('; ', $lines) . '.',
        ];
    }

    private static function quizPostsWithNoQuiz(): ?array
    {
        global $wpdb;

        $count = (int) $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM %i p
              WHERE p.post_type = 'sfwd-quiz'
                AND p.post_status NOT IN ('trash', 'auto-draft')
                AND NOT EXISTS (
                    SELECT 1 FROM %i pm
                     WHERE pm.post_id = p.ID
                       AND pm.meta_key = 'quiz_pro_id'
                       AND pm.meta_value > 0
                )", $wpdb->posts, $wpdb->postmeta)
        );

        if ($count === 0) {
            return null;
        }

        return [
            'label'  => __('Quizzes with no questions', 'turgor-exam-engine'),
            'count'  => $count,
            'detail' => __('These quizzes have no questions in LearnDash either. They come across empty, and you can add questions in the quiz editor afterwards.', 'turgor-exam-engine'),
        ];
    }

    /**
     * What the import brings across.
     *
     * @return list<array{label:string,count:int}>
     */
    private static function migrates(): array
    {
        $rows = [
            ['label' => __('Courses', 'turgor-exam-engine'), 'count' => self::countPosts('sfwd-courses')],
            ['label' => __('Lessons', 'turgor-exam-engine'), 'count' => self::countPosts('sfwd-lessons')],
            ['label' => __('Topics', 'turgor-exam-engine'), 'count' => self::countPosts('sfwd-topic')],
            ['label' => __('Quizzes', 'turgor-exam-engine'), 'count' => self::countPosts('sfwd-quiz')],
        ];

        $question = LearnDashTables::question();

        if (LearnDashTables::exists($question)) {
            $rows[] = ['label' => __('Questions and their answers', 'turgor-exam-engine'), 'count' => self::countRows($question)];
        }

        $activity = self::activityTable();

        if (LearnDashTables::exists($activity)) {
            foreach (['access' => __('Enrollments', 'turgor-exam-engine'), 'lesson' => __('Lesson completions', 'turgor-exam-engine'), 'topic' => __('Topic completions', 'turgor-exam-engine'), 'quiz' => __('Quiz completions', 'turgor-exam-engine')] as $type => $label) {
                $rows[] = ['label' => $label, 'count' => self::countActivity($type)];
            }
        }

        $statistic = LearnDashTables::statisticRef();

        if (LearnDashTables::exists($statistic)) {
            $rows[] = ['label' => __('Quiz attempts', 'turgor-exam-engine'), 'count' => self::countRows($statistic)];
        }

        return $rows;
    }

    /**
     * What the import does not bring across.
     *
     * Listed whether or not this site has any, because "we do not do
     * certificates" is a thing somebody choosing a plugin needs to read even
     * when the count is zero. caveats() raises only the non-zero ones.
     *
     * @return list<array{label:string,count:int,detail:string}>
     */
    private static function staysBehind(): array
    {
        return [
            [
                'label'  => __('Certificates', 'turgor-exam-engine'),
                'count'  => self::countPosts('sfwd-certificates'),
                'detail' => __('Certificate designs and anything already awarded stay in LearnDash.', 'turgor-exam-engine'),
            ],
            [
                'label'  => __('Assignments', 'turgor-exam-engine'),
                'count'  => self::countPosts('sfwd-assignment'),
                'detail' => __('Work students uploaded, and its grades.', 'turgor-exam-engine'),
            ],
            [
                'label'  => __('Essays', 'turgor-exam-engine'),
                'count'  => self::countPosts('sfwd-essays'),
                'detail' => __('Free-text answers and the marks given for them by hand.', 'turgor-exam-engine'),
            ],
            [
                'label'  => __('Group progress summaries', 'turgor-exam-engine'),
                'count'  => self::countActivity('group_progress'),
                'detail' => __('Group members keep their course access, and each student\'s own progress comes across. Only the group-level summary is not rebuilt.', 'turgor-exam-engine'),
            ],
        ];
    }

    private static function activityTable(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'learndash_user_activity';
    }

    private static function countActivity(string $type): int
    {
        global $wpdb;

        $table = self::activityTable();

        if (! LearnDashTables::exists($table)) {
            return 0;
        }

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE activity_type = %s",
            $table,
            $type
        ));
    }

    private static function countPosts(string $postType): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i
              WHERE post_type = %s AND post_status NOT IN ('trash', 'auto-draft')",
            $wpdb->posts,
            $postType
        ));
    }

    private static function countRows(string $table): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i", $table));
    }
}
