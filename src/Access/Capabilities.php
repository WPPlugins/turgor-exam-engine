<?php
declare(strict_types=1);

namespace Turgor\LMS\Access;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Whether a Pro-only feature is unlocked, without Free knowing Pro exists.
 *
 * Same inversion of control as `turgee_user_has_course_access`
 * (Entitlements::boot()): Free defines the filter and defaults every
 * feature to false, and Turgor Exam Engine Pro - if and only if it is installed and
 * licensed - adds a filter that answers true for the features it sells.
 * Free never checks for Pro's presence; Pro announces itself.
 */
final class Capabilities
{
    public static function has(string $feature): bool
    {
        // A Pro older than the one this release works with is not asked: its
        // answers were written for internals that have since changed. See
        // proIsTooOld().
        if (defined('TURGEE_PRO_VERSION') && defined('TURGEE_MIN_PRO_VERSION') && self::proIsTooOld((string) TURGEE_PRO_VERSION, (string) TURGEE_MIN_PRO_VERSION)) {
            return false;
        }

        return (bool) apply_filters('turgee_lms_pro_capability', false, $feature);
    }

    /**
     * Whether a Pro of version $pro is older than the oldest this release of
     * Turgor Exam Engine works with (TURGEE_MIN_PRO_VERSION, turgor-exam-engine.php).
     *
     * Each Pro states the core it needs, and this is the other half: core
     * states the Pro it works with, and raises that floor on a release that
     * changes what Pro calls into. An out-of-date Pro then gets the Free-only
     * behaviour (no paid features) and its own admin notice says to update,
     * instead of calling methods that no longer match. The floor is raised
     * deliberately and rarely, and never above a Pro already released: a
     * customer whose update window has closed keeps the Pro they have, and
     * their features with it.
     */
    public static function proIsTooOld(string $pro, string $minimum): bool
    {
        return $minimum !== '' && version_compare($pro, $minimum, '<');
    }
}
