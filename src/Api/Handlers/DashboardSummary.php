<?php
declare(strict_types=1);

namespace Turgor\LMS\Api\Handlers;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Read\DashboardReader;
use WP_REST_Request;
use WP_REST_Response;

/**
 * GET turgee-dashboard/v1/summary - now served entirely from tg_*.
 *
 * WHAT CHANGED, AND WHY IT COULD NOT CHANGE BEFORE
 *
 * This handler used to fetch the legacy payload and rewrite three numbers
 * inside `my_courses`, leaving every analytics field - streaks, distribution,
 * activity map, percentiles, leaderboards, topic breakdowns - copied byte for
 * byte from LB_Dashboard_Data. That was the right call at the time, and the old
 * docblock said why: those figures come from LearnDash's WpProQuiz tables, and
 * producing them here would have meant shipping analytics nobody had checked
 * to a live app.
 *
 * They have been checked now. AttemptFidelity compares turgee_attempts against all
 * 132 attempts LearnDash holds, paired exactly on the completion instant with
 * no guesses, and reports zero differences that are ours - the sixteen that
 * remain are LearnDash dividing by a denominator smaller than its own paper.
 * So the whole payload comes from our tables, and the last LearnDash-dependent
 * route is gone.
 *
 * THE ONE VISIBLE CHANGE, STATED RATHER THAN SLIPPED IN
 *
 * `my_courses` is now the set CourseAccess returns, not the set
 * learndash_user_get_enrolled_courses() returns. The previous version
 * deliberately kept LearnDash's - "change the NUMBERS now, change the SET
 * later, on purpose" - because course 33730 has five students with progress and
 * no enrolment rows at all, so the two lists genuinely differ.
 *
 * Later is now: the function that produced the old set is going away with the
 * plugin. This is the change that was scheduled rather than one that crept in,
 * and it is the reason to open the dashboard on a real account before switching
 * LearnDash off.
 *
 * THE SHAPE IS UNTOUCHED
 *
 * Every key the app's Gson DTOs read keeps its name and its meaning, including
 * the misnamed ones. DashboardReader carries the field-by-field notes.
 */
final class DashboardSummary
{
    public static function handle(WP_REST_Request $request): WP_REST_Response
    {
        return new WP_REST_Response(DashboardReader::summary(get_current_user_id()), 200);
    }
}
