<?php
declare(strict_types=1);

namespace Turgor\LMS\Content;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Assets;
use Turgor\LMS\Write\TimeLog;

/**
 * The heartbeat that feeds turgee_time_log - see TimeLog's own docblock for why
 * it is a heartbeat rather than a stopwatch.
 *
 * ONLY ON LESSON/TOPIC PAGES, ONLY SIGNED IN. A logged-out visitor's time
 * is not tied to any student record to accumulate against, and every other
 * post type on the site has nothing this plugin owns to attribute time to.
 *
 * capability IS "logged in", NOTHING NARROWER. Recording that a student
 * spent time on a lesson is not a privileged action the way completing one
 * is - it has no effect on access, grading or completion, so the gate here
 * is only ever "is this a real, identifiable student", not CourseAccess's
 * own "may this student read this specific step". A visitor who can see
 * the lesson at all (LessonPage's own gate already ran before this script
 * is even enqueued) is allowed to have their reading time counted.
 */
final class TimeTracking
{
    public const PING_ACTION = 'turgee_time_ping';

    public static function boot(): void
    {
        add_action('wp_enqueue_scripts', [self::class, 'enqueue']);
        add_action('wp_ajax_' . self::PING_ACTION, [self::class, 'handlePing']);
    }

    public static function enqueue(): void
    {
        if (! is_user_logged_in() || ! is_singular(Types::steps())) {
            return;
        }

        $postId = get_queried_object_id();

        if ($postId <= 0) {
            return;
        }

        wp_enqueue_script(
            'turgee-time-tracking',
            Assets::url() . 'time-tracking.js',
            [],
            Assets::version('time-tracking.js'),
            true
        );

        wp_localize_script('turgee-time-tracking', 'turgeeTimeTracking', [
            'ajaxUrl'      => admin_url('admin-ajax.php'),
            'action'       => self::PING_ACTION,
            'nonce'        => wp_create_nonce(self::PING_ACTION),
            'stepId'       => $postId,
            'intervalSecs' => 20,
        ]);
    }

    public static function handlePing(): void
    {
        if (! is_user_logged_in()) {
            wp_send_json_error(null, 403);
        }

        if (check_ajax_referer(self::PING_ACTION, 'nonce', false) === false) {
            wp_send_json_error(null, 400);
        }

        $stepId   = isset($_POST['step_id']) ? absint($_POST['step_id']) : 0;
        $seconds  = isset($_POST['seconds']) ? absint($_POST['seconds']) : 0;
        $postType = get_post_type($stepId);

        if (! in_array($postType, Types::steps(), true)) {
            wp_send_json_error(null, 400);
        }

        $userId   = get_current_user_id();
        $courseId = ElementorWidgets::courseIdFor($stepId, $userId);
        $stepType = $postType === Types::lesson() ? 'lesson' : 'topic';

        TimeLog::record($userId, $courseId, $stepId, $stepType, $seconds);

        wp_send_json_success();
    }
}
