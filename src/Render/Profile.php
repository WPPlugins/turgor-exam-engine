<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Auth\StudentPages;
use Turgor\LMS\Content\SignIn;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Assets;
use Turgor\LMS\Read\AttemptHistoryReader;
use Turgor\LMS\Read\DashboardReader;
use DateTimeImmutable;
use DateTimeZone;

/**
 * A student's own courses and quiz history.
 *
 * ONE RENDERER, TWO EMBEDDINGS
 *
 * `ld-profile` (an Elementor widget, on three documents) and `[ld_profile]`
 * (a shortcode, on page #9) show the same thing. Writing them separately would
 * be two answers to one question, and the pair would drift - which is the
 * specific failure this whole migration keeps finding in LearnDash's own data.
 *
 * THE NUMBERS ARE THE DASHBOARD'S
 *
 * DashboardReader::summary() is what the app already shows and what the
 * comparison tool was checked against course by course. Reading it here means
 * a student cannot see one score on their profile and a different one in the
 * app - and it means this page inherits every correction that went into the
 * attempt import rather than starting a second lineage of the same figures.
 *
 * LOGGED OUT IS NOT AN ERROR
 *
 * A profile page is a normal thing to arrive at logged out, from a bookmark or
 * a shared link. LearnDash's shortcode prints its login form there; this
 * prints a plain prompt and a link, because printing a login form from a
 * widget is how a page ends up with two of them.
 *
 * THE STREAK, HEATMAP, DISTRIBUTION AND LEADERBOARD WERE ALREADY HERE
 *
 * DashboardReader::summary() has computed all four since before this page
 * existed - they went straight to the app's API response and stopped there.
 * A student browsing the site itself saw four stat tiles and a course list
 * and nothing else, while the same numbers were sitting one property access
 * away. Nothing below is a new computation; it is the existing payload,
 * finally rendered.
 */
final class Profile
{
    public static function html(int $userId): string
    {
        if ($userId <= 0) {
            return sprintf(
                '<div class="tg-profile tg-profile--anonymous"><p>%s</p><p>%s</p></div>',
                esc_html__('Sign in to see your courses and results.', 'turgor-exam-engine'),
                SignIn::link(__('Sign in', 'turgor-exam-engine'), (string) get_permalink())
            );
        }

        // Enqueued here, at render time, the same as CourseCatalog::html() -
        // this shortcode/widget can sit on any page, and a style enqueued
        // this late still loads via WordPress's wp_print_footer_scripts
        // fallback.
        wp_enqueue_style('turgee-profile', Assets::url() . 'profile.css', [], Assets::version('profile.css'));

        $summary = DashboardReader::summary($userId);

        return '<div class="tg-profile">'
            . self::stats($summary)
            // The student's own courses come straight after the headline
            // numbers. They used to sit below the activity grid and the score
            // chart, so the thing most people open this page to find - where
            // to carry on - was the last thing on it.
            . self::courses($summary['my_courses'] ?? [], $userId)
            . self::performance($summary['series'] ?? [])
            . self::history($userId)
            . self::heatmap($summary['activity_map'] ?? [])
            . self::distribution($summary['score_distribution'] ?? [])
            . '</div>';
    }

    /**
     * @param array<string, mixed> $summary
     */
    private static function stats(array $summary): string
    {
        $total = (int) ($summary['total_tests'] ?? 0);

        if ($total === 0) {
            // Deliberately NOT four zeroes. A student who has sat nothing is
            // told they have sat nothing; a row of 0s reads as a page that
            // failed to load its own data.
            return '<p class="tg-profile__empty">'
                . esc_html__('You have not taken any quizzes yet.', 'turgor-exam-engine')
                . '</p>';
        }

        $stats = [
            __('Quizzes taken', 'turgor-exam-engine')  => (string) $total,
            __('Average score', 'turgor-exam-engine')  => sprintf('%s%%', (string) ($summary['average_score'] ?? 0)),
            __('Best score', 'turgor-exam-engine')     => sprintf('%s%%', (string) ($summary['best_score'] ?? 0)),
            __('Time spent', 'turgor-exam-engine')     => self::duration((int) ($summary['total_time'] ?? 0)),
        ];

        $html = '<dl class="tg-profile__stats">';

        foreach ($stats as $label => $value) {
            $html .= sprintf(
                '<div class="tg-profile__stat"><dt>%s</dt><dd>%s</dd></div>',
                esc_html((string) $label),
                esc_html($value)
            );
        }

        $html .= '</dl>';

        return $html . self::streaks($summary);
    }

    /**
     * Current and longest daily-activity streak. Activity, not quiz_streak -
     * a day spent reading a lesson counts the same as a day spent sitting a
     * quiz, and a broader streak is both more often true and more of a
     * reason to come back tomorrow.
     *
     * @param array<string, mixed> $summary
     */
    private static function streaks(array $summary): string
    {
        $activity = $summary['activity_streak'] ?? ['current' => 0, 'longest' => 0];
        $current  = (int) ($activity['current'] ?? 0);
        $longest  = (int) ($activity['longest'] ?? 0);

        if ($longest === 0) {
            return '';
        }

        return '<div class="tg-profile__streaks">'
            . sprintf(
                '<div class="tg-profile__streak%s"><span class="tg-profile__streak-value">%d</span>'
                . '<span class="tg-profile__streak-label">%s</span></div>',
                $current > 0 ? ' tg-profile__streak--active' : '',
                $current,
                esc_html__('day streak', 'turgor-exam-engine')
            )
            . sprintf(
                '<div class="tg-profile__streak"><span class="tg-profile__streak-value">%d</span>'
                . '<span class="tg-profile__streak-label">%s</span></div>',
                $longest,
                esc_html__('longest streak', 'turgor-exam-engine')
            )
            . '</div>';
    }

    /**
     * The last 13 weeks of activity, GitHub-contribution-graph shaped -
     * every count DashboardReader ever recorded, not just this window, so a
     * student who was last active two months ago sees an honestly empty
     * grid rather than nothing at all.
     *
     * Sunday-start weeks, ending on the most recent Saturday-or-today, so
     * the grid is always whole weeks and lines up the way every calendar a
     * student has ever looked at does.
     *
     * @param array<string, int> $activityMap 'Y-m-d' => count
     */
    private static function heatmap(array $activityMap): string
    {
        if ($activityMap === []) {
            return '';
        }

        $utc   = new DateTimeZone('UTC');
        $today = new DateTimeImmutable('today', $utc);

        // 6 - day-of-week (0 Sun..6 Sat) gets to the end of today's week.
        $gridEnd   = $today->modify('+' . (6 - (int) $today->format('w')) . ' days');
        $gridStart = $gridEnd->modify('-90 days'); // 13 weeks, 7*13 - 1

        $max = max($activityMap);

        $windowTotal = 0;
        $activeDays  = 0;

        $columns = '';
        $cursor  = $gridStart;

        while ($cursor <= $gridEnd) {
            $column = '<div class="tg-profile__heat-week">';

            for ($day = 0; $day < 7; $day++) {
                $key    = $cursor->format('Y-m-d');
                $count  = $activityMap[$key] ?? 0;
                $future = $cursor > $today;

                if (! $future && $count > 0) {
                    $windowTotal += $count;
                    $activeDays++;
                }

                $column .= sprintf(
                    '<span class="tg-profile__heat-day" data-level="%s" title="%s"></span>',
                    $future ? '' : (string) self::heatLevel($count, $max),
                    $future ? '' : esc_attr(sprintf(
                        /* translators: 1: how many quizzes/lessons, 2: the date */
                        _n('%1$d activity on %2$s', '%1$d activities on %2$s', $count, 'turgor-exam-engine'),
                        $count,
                        $cursor->format('M j')
                    ))
                );

                $cursor = $cursor->modify('+1 day');
            }

            $columns .= $column . '</div>';
        }

        return '<div class="tg-profile__heatmap">'
            . '<h3>' . esc_html__('Activity', 'turgor-exam-engine') . '</h3>'
            // The squares carry their counts only in a hover tooltip, which a
            // keyboard, a touch screen and a screen reader never see. One
            // sentence says the same thing for them, and the grid itself is
            // then a picture of it.
            . sprintf(
                '<div class="tg-profile__heat-grid" role="img" aria-label="%s">%s</div>',
                esc_attr(sprintf(
                    /* translators: 1: number of activities, 2: number of days with activity */
                    _n(
                        'Activity over the last 13 weeks: %1$d activity (active days: %2$d)',
                        'Activity over the last 13 weeks: %1$d activities (active days: %2$d)',
                        $windowTotal,
                        'turgor-exam-engine'
                    ),
                    $windowTotal,
                    $activeDays
                )),
                $columns
            )
            . '<div class="tg-profile__heat-legend">'
            . '<span>' . esc_html__('Less', 'turgor-exam-engine') . '</span>'
            . '<span class="tg-profile__heat-day" data-level="0"></span>'
            . '<span class="tg-profile__heat-day" data-level="1"></span>'
            . '<span class="tg-profile__heat-day" data-level="2"></span>'
            . '<span class="tg-profile__heat-day" data-level="3"></span>'
            . '<span>' . esc_html__('More', 'turgor-exam-engine') . '</span>'
            . '</div></div>';
    }

    /**
     * 0 stays 0 (no activity, no color); 1-3 scale relative to this
     * student's own busiest day rather than a fixed count, so a student who
     * never does more than two things a day still sees their graph light up
     * instead of sitting at "1" forever.
     */
    private static function heatLevel(int $count, int $max): int
    {
        if ($count <= 0) {
            return 0;
        }

        $ratio = $count / max(1, $max);

        if ($ratio >= 0.75) {
            return 3;
        }

        return $ratio >= 0.4 ? 2 : 1;
    }

    /**
     * How a student's scores group up. The same five bands the admin-side
     * fidelity/audit tools use, on purpose - one vocabulary for "what does a
     * score of 82% mean" everywhere it is shown.
     *
     * @param array<string, int> $distribution band label => count
     */
    private static function distribution(array $distribution): string
    {
        if ($distribution === []) {
            return '';
        }

        $max  = max($distribution);
        $rows = '';

        foreach ($distribution as $band => $count) {
            $rows .= sprintf(
                '<div class="tg-profile__dist-row">'
                . '<span class="tg-profile__dist-label">%s</span>'
                . '<div class="tg-profile__dist-track"><div class="tg-profile__dist-fill" style="width:%d%%"></div></div>'
                . '<span class="tg-profile__dist-count">%d</span>'
                . '</div>',
                esc_html((string) $band),
                $max > 0 ? (int) round(($count / $max) * 100) : 0,
                $count
            );
        }

        return '<div class="tg-profile__distribution">'
            . '<h3>' . esc_html__('Score distribution', 'turgor-exam-engine') . '</h3>'
            . $rows
            . '</div>';
    }

    /**
     * Quiz performance per course - tests taken, average, and (where two or
     * more students have actually sat a quiz in that course) a leaderboard.
     *
     * A SEPARATE LIST FROM my_courses(), ON PURPOSE. my_courses() is lesson
     * progress - what fraction of the course a student has worked through.
     * `series` is quiz performance - how they scored on what they sat.
     * Merging them would answer a question nobody asked ("progress AND
     * score in one number") instead of the two real ones.
     *
     * @param array<int, array<string, mixed>> $series
     */
    private static function performance(array $series): string
    {
        if ($series === []) {
            return '';
        }

        $blocks = '';

        foreach ($series as $course) {
            $leaderboard = $course['leaderboard'] ?? null;

            $blocks .= '<div class="tg-profile__course-performance">';
            $blocks .= sprintf(
                '<h4>%s</h4><p class="tg-profile__perf-line">%s</p>',
                esc_html((string) ($course['series_name'] ?? '')),
                esc_html(sprintf(
                    /* translators: 1: quizzes taken, 2: average score */
                    _n(
                        '%1$d quiz taken · %2$s%% average',
                        '%1$d quizzes taken · %2$s%% average',
                        (int) ($course['tests_taken'] ?? 0),
                        'turgor-exam-engine'
                    ),
                    (int) ($course['tests_taken'] ?? 0),
                    (string) ($course['average_score'] ?? 0)
                ))
            );

            $blocks .= self::leaderboard($leaderboard);
            $blocks .= '</div>';
        }

        return '<div class="tg-profile__performance">'
            . '<h3>' . esc_html__('Quiz performance', 'turgor-exam-engine') . '</h3>'
            . $blocks
            . '</div>';
    }

    /**
     * @param array<string, mixed>|null $leaderboard
     */
    private static function leaderboard(?array $leaderboard): string
    {
        $top = $leaderboard['top'] ?? [];

        // A leaderboard of one is just a mirror. Nothing to rank against.
        if (count($top) < 2) {
            return '';
        }

        /**
         * Whether a student sees a ranking of their classmates at all.
         *
         * On by default. A site whose students are minors, or who did not
         * agree to be ranked, can return false and the profile simply has no
         * leaderboard.
         *
         * @param bool $show
         */
        if (! (bool) apply_filters('turgee_lms_show_leaderboard', true)) {
            return '';
        }

        $rows = '';

        foreach ($top as $index => $entry) {
            $rows .= sprintf(
                '<li class="tg-profile__rank-row%s"><span class="tg-profile__rank">%d</span>'
                . '<span class="tg-profile__rank-name">%s</span>'
                . '<span class="tg-profile__rank-score">%s%%</span></li>',
                ! empty($entry['is_you']) ? ' tg-profile__rank-row--you' : '',
                $index + 1,
                esc_html(self::rankName($entry)),
                esc_html((string) ($entry['average'] ?? 0))
            );
        }

        $html = '<ol class="tg-profile__rank-list">' . $rows . '</ol>';

        $yourRank = $leaderboard['your_rank'] ?? null;

        // Only worth a footnote if it is NEWS - a rank already visible in
        // the list above would just repeat it.
        if ($yourRank !== null && (int) $yourRank > count($top)) {
            $html .= sprintf(
                '<p class="tg-profile__your-rank">%s</p>',
                esc_html(sprintf(
                    /* translators: 1: the student's rank, 2: how many students */
                    __('Your rank: #%1$d of %2$d', 'turgor-exam-engine'),
                    (int) $yourRank,
                    (int) ($leaderboard['total_students'] ?? 0)
                ))
            );
        }

        return $html;
    }

    /**
     * What a leaderboard row calls somebody.
     *
     * THE VIEWER IS "You"; EVERYONE ELSE IS FIRST NAME AND INITIAL ("Sam S.").
     * The ranking used to print every classmate's full display name, which on
     * a site where that is a real name tells a student who else is enrolled
     * and exactly how well they are doing. A rank and a first name are enough
     * to make the list motivating; the surname is not owed to anybody who
     * happens to share a course.
     *
     * One-word names (often a username) are cut to their first letter and a
     * mask, because a username identifies somebody as surely as a surname
     * does.
     *
     * @param array<string, mixed> $entry
     */
    private static function rankName(array $entry): string
    {
        if (! empty($entry['is_you'])) {
            $shown = __('You', 'turgor-exam-engine');
        } else {
            $parts = preg_split('/\s+/u', trim((string) ($entry['name'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
            $parts = is_array($parts) ? $parts : [];

            if ($parts === []) {
                $shown = __('Student', 'turgor-exam-engine');
            } elseif (count($parts) === 1) {
                $shown = mb_substr($parts[0], 0, 1) . '•••';
            } else {
                $shown = $parts[0] . ' ' . mb_strtoupper(mb_substr($parts[count($parts) - 1], 0, 1)) . '.';
            }
        }

        /**
         * Filters the name shown for one row of the leaderboard.
         *
         * @param string               $shown The abbreviated name.
         * @param array<string, mixed> $entry The row, including the full `name`.
         */
        return (string) apply_filters('turgee_lms_leaderboard_name', $shown, $entry);
    }

    /**
     * The student's own most recent finished quizzes.
     */
    private static function history(int $userId): string
    {
        $attempts = AttemptHistoryReader::recent($userId);

        if ($attempts === []) {
            return '';
        }

        $rows = '';

        foreach ($attempts as $attempt) {
            $verdict = '';

            if ($attempt['passed'] !== null) {
                $verdict = sprintf(
                    '<span class="tg-profile__attempt-verdict tg-profile__attempt-verdict--%s">%s</span>',
                    $attempt['passed'] ? 'pass' : 'fail',
                    esc_html($attempt['passed'] ? __('Passed', 'turgor-exam-engine') : __('Not passed', 'turgor-exam-engine'))
                );
            }

            $rows .= sprintf(
                '<li class="tg-profile__attempt">'
                . '<a class="tg-profile__attempt-title" href="%s">%s</a>'
                . '<span class="tg-profile__attempt-score">%s</span>%s'
                . '<span class="tg-profile__attempt-date">%s</span></li>',
                esc_url($attempt['url']),
                esc_html($attempt['title']),
                esc_html(sprintf(
                    /* translators: 1: score, 2: maximum score, 3: percentage */
                    __('%1$s / %2$s (%3$s%%)', 'turgor-exam-engine'),
                    rtrim(rtrim(number_format_i18n($attempt['score'], 2), '0'), '.,'),
                    rtrim(rtrim(number_format_i18n($attempt['max'], 2), '0'), '.,'),
                    rtrim(rtrim(number_format_i18n($attempt['percent'], 1), '0'), '.,')
                )),
                $verdict,
                esc_html($attempt['date'])
            );
        }

        return '<div class="tg-profile__history"><h3>' . esc_html__('Recent quizzes', 'turgor-exam-engine') . '</h3>'
            . '<ul class="tg-profile__attempts">' . $rows . '</ul></div>';
    }

    /**
     * @param array<int, array<string, mixed>> $courses
     */
    private static function courses(array $courses, int $userId = 0): string
    {
        if ($courses === []) {
            return self::noCourses($userId);
        }

        $html = '<div class="tg-profile__my-courses"><h3>' . esc_html__('My courses', 'turgor-exam-engine') . '</h3>'
            . '<ul class="tg-profile__courses">';

        foreach ($courses as $course) {
            $percent = (int) ($course['percentage'] ?? 0);

            $html .= '<li class="tg-profile__course">';
            $html .= sprintf(
                '<a class="tg-profile__course-title" href="%s">%s</a>',
                esc_url((string) ($course['permalink'] ?? '')),
                esc_html((string) ($course['title'] ?? ''))
            );

            $html .= sprintf(
                '<div class="tg-profile__bar" role="progressbar" aria-valuenow="%d"'
                . ' aria-valuemin="0" aria-valuemax="100" aria-label="%s">'
                . '<span style="width:%d%%"></span></div>',
                $percent,
                esc_attr(sprintf(
                    /* translators: %s: course title */
                    __('Progress in %s', 'turgor-exam-engine'),
                    (string) ($course['title'] ?? '')
                )),
                $percent
            );

            $html .= sprintf(
                '<span class="tg-profile__course-progress">%s</span>',
                esc_html(sprintf(
                    /* translators: 1: completed lessons, 2: total lessons, 3: percentage */
                    __('%1$d of %2$d lessons (%3$d%%)', 'turgor-exam-engine'),
                    (int) ($course['completed'] ?? 0),
                    (int) ($course['total'] ?? 0),
                    $percent
                ))
            );

            $html .= self::continueLink($course, $percent);

            $html .= '</li>';
        }

        return $html . '</ul></div>';
    }

    /**
     * Straight to the next lesson, not just the course page - "where do I
     * carry on" is what most students open this page for.
     * DashboardReader::myCourses() already works out that lesson.
     *
     * @param array<string, mixed> $course
     */
    private static function continueLink(array $course, int $percent): string
    {
        $lessonId = (int) ($course['last_lesson_id'] ?? 0);

        if ($percent >= 100 || $lessonId <= 0 || get_post_status($lessonId) !== 'publish') {
            return '';
        }

        $label = $percent > 0
            /* translators: %s: lesson title */
            ? __('Continue: %s', 'turgor-exam-engine')
            /* translators: %s: lesson title */
            : __('Start: %s', 'turgor-exam-engine');

        return sprintf(
            '<a class="tg-profile__course-continue" href="%s">%s</a>',
            esc_url((string) get_permalink($lessonId)),
            esc_html(sprintf($label, (string) ($course['last_lesson'] ?? get_the_title($lessonId))))
        );
    }

    /**
     * No courses is not the end of the page: where to find one, and - for a
     * student who has bought one and cannot see it - which account they are
     * signed in with, because buying with another email is the usual cause.
     */
    private static function noCourses(int $userId): string
    {
        $html = '<div class="tg-profile__empty tg-profile__no-courses"><p>'
            . esc_html__('You are not enrolled on any courses yet.', 'turgor-exam-engine')
            . '</p>';

        $catalog = StudentPages::coursesUrl() ?? (string) get_post_type_archive_link(Types::course());

        if ($catalog !== '') {
            $html .= '<p><a class="tg-profile__browse" href="' . esc_url($catalog) . '">'
                . esc_html__('Browse courses', 'turgor-exam-engine') . '</a></p>';
        }

        $user = $userId > 0 ? get_userdata($userId) : false;

        if ($user instanceof \WP_User) {
            $html .= '<p class="tg-profile__account-hint">' . esc_html(sprintf(
                /* translators: %s: the signed-in account's email address */
                __('Bought a course but do not see it here? You are signed in as %s - if you bought it with another email address, sign out and sign in with that one.', 'turgor-exam-engine'),
                (string) $user->user_email
            )) . '</p>';
        }

        return $html . '</div>';
    }

    /**
     * Seconds as something a person reads.
     *
     * The dashboard's total_time is a sum of whole-attempt timings, which the
     * attempt import established are the credible ones - LearnDash's
     * per-question figures total 3,539,023,034 seconds site-wide and are not
     * used anywhere.
     */
    private static function duration(int $seconds): string
    {
        if ($seconds < 60) {
            /* translators: %d: seconds */
            return sprintf(__('%ds', 'turgor-exam-engine'), $seconds);
        }

        $hours   = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        if ($hours === 0) {
            /* translators: %d: minutes */
            return sprintf(__('%dm', 'turgor-exam-engine'), $minutes);
        }

        /* translators: 1: hours, 2: minutes */
        return sprintf(__('%1$dh %2$dm', 'turgor-exam-engine'), $hours, $minutes);
    }
}
