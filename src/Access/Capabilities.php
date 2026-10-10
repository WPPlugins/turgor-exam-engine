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
        return (bool) apply_filters('turgee_lms_pro_capability', false, $feature);
    }
}
