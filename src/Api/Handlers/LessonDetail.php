<?php
declare(strict_types=1);

namespace Turgor\LMS\Api\Handlers;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Access\FreeCourseAccess;
use Turgor\LMS\Read\LessonReader;
use Turgor\LMS\Read\ProgressReader;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * GET turgee/v1/lessons/{id} - one lesson's rendered body, now entirely ours.
 *
 * THE LAST DEPENDENCY THAT BLOCKED A ROUTE
 *
 * This used to call lb_get_lesson_detail() for `content`, `has_h5p` and
 * `view_url`, which meant the route could only be claimed while a file that is
 * in no repository and is edited over cPanel happened to be present. The
 * dependency ledger listed it as the one remaining "blocks", and it was never
 * LearnDash - every LearnDash call inside that function is guarded by
 * function_exists and only records activity.
 *
 * The pipeline has moved into LessonHtml and LessonReader. Elementor is still
 * called for the content of the lessons built with it, exactly as before,
 * because Elementor is not being removed and pretending otherwise would mean
 * reimplementing a renderer for no reason.
 *
 * WHAT CLAIMING THIS ROUTE WAS FOR
 *
 * The live permission_callback is `is_user_logged_in()` and nothing else, so
 * any account can read any paid lesson's body by ID. The app never asks for a
 * locked one, which is why nothing looks wrong from a phone - but the endpoint
 * does not require the app. The route's callback is
 * CourseAccess::userCanReadStep(), which is also cheaper than the check that is
 * missing: two indexed reads of our own tables rather than sfwd_lms_has_access()
 * walking LearnDash settings, group tables and usermeta per request.
 *
 * `is_completed` IS NEW
 *
 * LessonDetailDto declares it and the legacy response never contained it, so
 * every lesson the app opened showed "not completed" until the student tapped
 * the button in that session.
 */
final class LessonDetail
{
    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function handle(WP_REST_Request $request)
    {
        $lessonId = (int) $request['lesson_id'];
        // `lang` is passed through untouched for an add-on to answer (see
        // LessonReader::detail); this plugin serves the lesson as written.
        $detail   = LessonReader::detail($lessonId, sanitize_key((string) $request->get_param('lang')));

        if ($detail === null) {
            return new WP_Error('tg_lesson_not_found', __('Content not found', 'turgor-exam-engine'), ['status' => 404]);
        }

        $courseId = CourseAccess::courseIdForUserStep(get_current_user_id(), $lessonId);

        // A step in no course cannot have course-scoped progress, and asking
        // for it with course_id 0 would quietly match nothing rather than
        // saying so. Staff reach these; students do not - the permission
        // callback already refused everyone else.
        $detail['is_completed'] = $courseId !== null
            && isset(ProgressReader::completedSteps(get_current_user_id(), $courseId)[$lessonId]);

        // Opening a lesson is the only "last touched" signal this site
        // produces. The legacy recorded it into LearnDash, where it dies with
        // the plugin - and that is the gap behind the dashboard's "continue
        // learning" tile, which reads any activity while our cache is derived
        // from completions only.
        // A Free course the student reached without clicking Enroll (see
        // FreeCourseAccess) gets its enrolment row on this first real open.
        FreeCourseAccess::recordOpen(get_current_user_id(), $lessonId);

        if ($courseId !== null) {
            LessonReader::recordAccess(get_current_user_id(), $courseId);
        }

        return new WP_REST_Response($detail, 200);
    }
}
