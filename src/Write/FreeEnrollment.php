<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use RuntimeException;
use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Schema\Tables;

/**
 * A student granting THEMSELVES access, with no payment involved - the
 * checkout flow for a course or Product marked Free.
 *
 * NOT THE SAME THING AS Open
 *
 * Open (CourseAccessSetting::ACCESS_MODES) needs no row and no click at all -
 * CourseAccess::openCourseIds() lets anyone straight in. Free is a deliberate
 * middle ground: the content is not being sold, but a course an admin marked
 * Free still wants to know WHO is taking it - a real turgee_enrollment or
 * turgee_entitlements row, the same kind a purchase would leave, just recorded
 * without money changing hands. the site owner: "build a checkout flow for free
 * products so students can self-enroll" - this is that flow, not a second
 * meaning for Open.
 *
 * EVERY CHECK IS REPEATED HERE, not trusted from whatever drew the button.
 * The button on a course/product page is only shown when it actually applies -
 * that is a fact about the page, not the request - and this is the one place
 * that decides whether a course or product is genuinely enrollable for free,
 * so a stale page, a resubmitted form, or a hand-crafted request all get the
 * same answer a fresh page would.
 *
 * IDEMPOTENT ON PURPOSE. A double-click, a resubmitted form after the
 * network dropped, or clicking Enroll on a course already owned some other
 * way must all be harmless no-ops - never a duplicate row, never an error a
 * student has no way to act on.
 */
final class FreeEnrollment
{
    /**
     * Self-enrolling in ONE course marked Free at the course level
     * (CourseAccessSetting - access_mode 'restricted', price_type 'free').
     *
     * Writes turgee_enrollment directly rather than going through a Product,
     * because a single free course needs none of what a Product exists for -
     * see ProductBuilder's own docblock on why a group is a product and a
     * standalone course does not need to become one just to be free.
     */
    public static function course(int $userId, int $courseId): void
    {
        if ($userId <= 0) {
            throw new RuntimeException('Sign in before enrolling.');
        }

        if (get_post_type($courseId) !== Types::course()) {
            throw new RuntimeException('No such course.');
        }

        $access = CourseAccessSetting::get($courseId);

        if ($access['access_mode'] !== 'restricted' || $access['price_type'] !== 'free') {
            // Never granted quietly. A course that is Open needs no
            // enrollment row at all, and one that is Paid/Subscription must
            // go through real payment - both reaching this method are either
            // a stale page or a request that was never a legitimate click.
            throw new RuntimeException('This course is not free to enrol in.');
        }

        if (CourseAccess::userHasAccess($userId, $courseId)) {
            return;
        }

        global $wpdb;

        $wpdb->query($wpdb->prepare(
            'INSERT INTO %i
                (user_id, course_id, source, source_ref, started_at, expires_at)
             VALUES (%d, %d, %s, NULL, %s, NULL)
             ON DUPLICATE KEY UPDATE user_id = user_id',
            Tables::enrollment(),
            $userId,
            $courseId,
            'free_enroll',
            gmdate('Y-m-d H:i:s')
        ));
    }

    /**
     * product() - self-enrolling in a Product marked Free - moved to
     * Turgor Exam Engine Pro's own Content\ProductPurchase, along with Products
     * and EntitlementGrant.
     */
}
