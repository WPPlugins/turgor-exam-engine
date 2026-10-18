<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Read\CourseReader;
use Turgor\LMS\Read\ProgressReader;
use Turgor\LMS\Read\StructureReader;
use Turgor\LMS\Schema\Tables;

/**
 * The bar at the top of a course, lesson, topic or quiz: where am I up to?
 *
 * THE SINGLE HIGHEST-VALUE WIDGET LEFT
 *
 * The content survey put `ld-course-infobar` on all four LearnDash templates -
 * course, lesson, quiz and topic. It is the only widget on three of them, so
 * replacing this one alone takes the at-risk count from 581 pages to 7. The
 * remaining 7 are the courses, held by `ld-course-certificate`.
 *
 * WHAT IT SHOWS, AND WHAT IT DELIBERATELY DOES NOT
 *
 * Progress, status, and the way back in. Those are the three things a student
 * uses a bar like this for, and all three come out of tg_* without asking
 * LearnDash anything.
 *
 * It does NOT show an expiry date, and that is a decision rather than an
 * omission. turgee_enrollment.expires_at exists and is populated, but a bar that
 * announces "expires in 4 days" on every lesson page turns a course into a
 * countdown - and the import found expiry set on a small minority of rows, so
 * for most students it would be a permanently empty slot in the layout.
 *
 * THE PERCENTAGE COMES FROM THE CACHE, AND THE FIRST VERSION SAID SO WHILE
 * DOING THE OPPOSITE
 *
 * turgee_course_progress_cache holds the figure the dashboard already shows, so
 * reading it means the bar and the dashboard cannot disagree. That was written
 * here from the start - and the code beside it recomputed the percentage from
 * the two counts instead of reading the column.
 *
 * Run against real data it disagreed on the first try. 11 of 27 steps is
 * 40.74; the rebuilder stores floor() and everything else reports 40; a
 * round() here put 41 on the course page while the profile and the app said
 * 40. One student, one course, two numbers, and no way for anybody to tell
 * which was right.
 *
 * A student with no cache row is at 0%, which is true: they have completed
 * nothing. But `total_steps` of 0 would render "0 of 0", so the step count
 * falls back to the course structure - a fact about the course rather than
 * about the student - and that path repeats floor() deliberately, because
 * repeating it DIFFERENTLY is exactly what went wrong.
 */
final class CourseInfobar
{
    /** @var array<int, bool> Courses whose bar has been built this request. */
    private static array $renderedFor = [];

    /**
     * Whether this course's progress bar is already on the page.
     *
     * Same reasoning as CourseContent::renderedFor(): an Elementor template
     * may carry the `ld-course-infobar` widget, and two progress bars on one
     * course page - each with its own "Start course" button - is worse than
     * one in the wrong place.
     */
    public static function renderedFor(int $courseId): bool
    {
        return isset(self::$renderedFor[$courseId]);
    }

    public static function forgetRendered(): void
    {
        self::$renderedFor = [];
    }

    public static function html(int $courseId, int $userId): string
    {
        if ($courseId <= 0) {
            return '';
        }

        $steps = self::steps($courseId, $userId);

        if ($steps['total'] === 0) {
            return '';
        }

        self::$renderedFor[$courseId] = true;

        $percent = $steps['percent'];

        $html = '<div class="tg-course-infobar" data-percent="' . esc_attr((string) $percent) . '">';

        // Status from the COUNTS, not from the percentage.
        //
        // The percentage is read from the cache and the counts are printed
        // beside it, so a row where the two disagree renders "2 of 2 complete"
        // under the heading "In progress". The counts are what the student can
        // see, so the label has to agree with those; on a healthy row the two
        // rules give the same answer anyway, because floor(2/2*100) is 100.
        $finished = $steps['completed'] >= $steps['total'];

        // "In progress" once the student has done ANYTHING here, not only once
        // a lesson is ticked: a course whose first step is a quiz said "Not
        // started" to somebody who had already sat it.
        $started = $steps['completed'] > 0 || self::hasAttempt($userId, $courseId) ? 1 : 0;

        $html .= sprintf(
            '<div class="tg-course-infobar__status tg-course-infobar__status--%s">%s</div>',
            esc_attr(self::statusSlug($finished, $started)),
            esc_html(self::statusLabel($finished, $started))
        );

        // role="progressbar" with the values on it, not a styled div. The bar
        // is the only place a student is told how far through they are, and a
        // width in CSS says nothing to a screen reader.
        $html .= sprintf(
            '<div class="tg-course-infobar__bar" role="progressbar"'
            . ' aria-valuenow="%d" aria-valuemin="0" aria-valuemax="100" aria-label="%s">'
            . '<span class="tg-course-infobar__fill" style="width:%d%%"></span></div>',
            $percent,
            esc_attr__('Course progress', 'turgor-exam-engine'),
            $percent
        );

        $html .= sprintf(
            '<div class="tg-course-infobar__steps">%s</div>',
            esc_html(sprintf(
                /* translators: 1: completed steps, 2: total steps, 3: percentage */
                __('%1$d of %2$d complete (%3$d%%)', 'turgor-exam-engine'),
                $steps['completed'],
                $steps['total'],
                $percent
            ))
        );

        // Only for someone who can open the lessons. Without access the
        // first lesson is locked, and the course page's own Enrol / Sign in
        // button is the next step instead.
        $resume = CourseAccess::userHasAccess($userId, $courseId) ? self::resume($courseId, $userId) : null;

        if ($resume !== null) {
            $html .= sprintf(
                '<a class="tg-course-infobar__resume" href="%s">%s</a>',
                esc_url($resume['url']),
                esc_html($resume['label'])
            );
        }

        return $html . '</div>';
    }

    /**
     * @return array{total:int, completed:int, percent:int}
     */
    private static function steps(int $courseId, int $userId): array
    {
        global $wpdb;

        $cached = $userId > 0
            ? $wpdb->get_row($wpdb->prepare(
                'SELECT total_steps, completed_steps, percent FROM %i
                  WHERE user_id = %d AND course_id = %d',
                Tables::progressCache(),
                $userId,
                $courseId
            ))
            : null;

        if ($cached !== null && (int) $cached->total_steps > 0) {
            return [
                'total'     => (int) $cached->total_steps,
                'completed' => (int) $cached->completed_steps,

                // READ, not recomputed from the two counts beside it.
                //
                // This class already claimed the bar and the dashboard could
                // not disagree, and then recomputed the figure anyway. Against
                // real data they disagreed immediately: 11 of 27 steps is
                // 40.74, the cache stores floor() and reports 40, and a round()
                // here made the course page say 41 while the profile and the
                // app said 40. One student, one course, two numbers.
                //
                // floor() is also the right direction on its own merits - a
                // student has not reached 41% until they have reached it - but
                // the reason to read the column rather than reimplement the
                // rule is that a second implementation drifts the moment
                // either one is touched.
                'percent'   => (int) $cached->percent,
            ];
        }

        // No cache row, or one written before the course had any steps. The
        // TOTAL is a fact about the course and is knowable either way; only
        // the completed count depends on the student.
        $completed = $cached === null ? 0 : (int) $cached->completed_steps;
        $total     = count(StructureReader::lessons($courseId));

        return [
            'total'     => $total,
            'completed' => $completed,

            // floor(), matching ProgressCacheRebuilder exactly. This is the
            // path with no stored figure to read, so the rule has to be
            // repeated - and repeating it differently is what went wrong.
            'percent'   => $total > 0 ? min(100, (int) floor($completed / $total * 100)) : 0,
        ];
    }

    /**
     * Whether this student has sat (or begun) any quiz in this course.
     */
    private static function hasAttempt(int $userId, int $courseId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        global $wpdb;

        return $wpdb->get_var($wpdb->prepare(
            'SELECT 1 FROM %i WHERE user_id = %d AND course_id = %d LIMIT 1',
            Tables::attempts(),
            $userId,
            $courseId
        )) !== null;
    }

    private static function statusSlug(bool $finished, int $completed): string
    {
        if ($finished) {
            return 'complete';
        }

        return $completed > 0 ? 'in-progress' : 'not-started';
    }

    private static function statusLabel(bool $finished, int $completed): string
    {
        if ($finished) {
            return __('Completed', 'turgor-exam-engine');
        }

        return $completed > 0
            ? __('In progress', 'turgor-exam-engine')
            : __('Not started', 'turgor-exam-engine');
    }

    /**
     * The first lesson the student has not finished, or the first lesson at
     * all for somebody starting out.
     *
     * FIRST UNFINISHED, NOT LAST ACCESSED. turgee_course_progress_cache carries
     * last_step_id, and sending a student back to the last thing they opened
     * would skip whatever they left unfinished before it - a student who
     * jumped ahead to look at lesson 9 and came back would be resumed at 9
     * with lessons 3 to 8 quietly behind them.
     *
     * @return array{url:string, label:string}|null
     */
    private static function resume(int $courseId, int $userId): ?array
    {
        $lessons = StructureReader::lessons($courseId);

        if ($lessons === []) {
            return null;
        }

        $completed = ProgressReader::completedSteps($userId, $courseId);

        foreach ($lessons as $lesson) {
            if (isset($completed[$lesson['id']])) {
                continue;
            }

            return [
                'url'   => (string) get_permalink($lesson['id']),
                'label' => $completed === []
                    ? __('Start course', 'turgor-exam-engine')
                    : __('Continue', 'turgor-exam-engine'),
            ];
        }

        // Everything done. Offering "Continue" here would be a link to
        // nothing, so the bar simply says Completed and stops.
        return null;
    }

    /**
     * Kept so the progress figure has one owner. CourseReader::progress() is
     * what the app and the dashboard read; if this class ever needs the
     * lesson-level numbers rather than the step-level ones, it asks there
     * rather than growing a second query for the same question.
     *
     * @return array{percent:int, total_lessons:int, completed_lessons:int}|null
     */
    public static function dashboardFigures(int $courseId, int $userId): ?array
    {
        return CourseReader::progress($userId, [$courseId])[$courseId] ?? null;
    }
}
