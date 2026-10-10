<?php
declare(strict_types=1);

namespace Turgor\LMS\Api\Handlers;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Write\FreeEnrollment;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * POST turgee/v1/courses/{id}/enroll - the app's side of the same course-level
 * self-enroll checkout flow CoursePurchase/CoursePage build for the web
 * (the site owner: "build a checkout flow for free products so students can
 * self-enroll"). Delegates entirely to FreeEnrollment::course(), which is
 * where every check actually lives - this only translates its refusal into
 * an HTTP error the app can show. The matching product() method moved to
 * Turgor Exam Engine Pro's own Api\Handlers\ProductEnroll.
 *
 * UNCLAIMED BY DEFAULT, LIKE EVERY OTHER ROUTE WITH NO LEGACY HANDLER
 *
 * This has never existed - see Routes::WITHOUT_LEGACY - so it 404s until
 * named in turgee_api_claimed_routes, the same fail-safe-by-default this whole
 * file follows.
 */
final class FreeEnroll
{
    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function course(WP_REST_Request $request)
    {
        try {
            FreeEnrollment::course(get_current_user_id(), (int) $request['course_id']);
        } catch (RuntimeException $e) {
            return new WP_Error('tg_free_enroll_refused', $e->getMessage(), ['status' => 400]);
        }

        return new WP_REST_Response(['status' => 'success']);
    }

    /**
     * product() moved to Turgor Exam Engine Pro's own Api\Handlers\ProductEnroll,
     * registered on Pro's own rest_api_init for the same
     * /products/{id}/enroll route - see Api\Routes.php.
     */
}
