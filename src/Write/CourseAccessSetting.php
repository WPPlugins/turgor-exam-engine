<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * An admin's own, explicit decision about how a course is entered - open,
 * free-but-enrol, paid once, or subscription.
 *
 * WHY THIS EXISTS SEPARATELY FROM CourseAccessImporter
 *
 * turgee_course_access has carried access_mode/price_type since sub-project #7,
 * but the only writer was ever the LearnDash import projection - there was no
 * way to set or change either once LearnDash is gone, which is exactly the
 * state this plugin is designed to reach. This is that missing writer.
 *
 * `source = 'native'` (the column's own DEFAULT, unused until now) is what
 * lets CourseAccessImporter tell an admin's own decision apart from an
 * imported one and refuse to overwrite it - see that class's own docblock.
 *
 * PRICE_TYPE IS AN ACCESS RULE, NOT A CHECKOUT
 *
 * Setting a course to 'paid' or 'subscription' here does not create anything
 * to buy - it only says access requires a live turgee_enrollment or
 * turgee_entitlements row, which is exactly what CourseAccess::forUser() already
 * checks. The actual sale happens through a Product (see ProductBuilder),
 * WooCommerce, or Google Play; this class is deliberately ignorant of all of
 * them, the same way turgee_course_access itself always has been.
 */
final class CourseAccessSetting
{
    public const ACCESS_MODES = ['open', 'restricted'];

    /** '' is valid only alongside access_mode 'open', where price has no meaning. */
    public const PRICE_TYPES = ['free', 'paid', 'subscription'];

    /**
     * @return array{access_mode:string, price_type:string, source:string}
     */
    public static function get(int $courseId): array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT access_mode, price_type, source FROM %i WHERE course_id = %d',
            Tables::courseAccess(),
            $courseId
        ));

        if ($row === null) {
            // No row at all reads exactly like a fresh turgee_course_access
            // insert would - 'restricted', not 'open'. See that table's own
            // schema docblock: a course nothing has decided about must not
            // read as free.
            return ['access_mode' => 'restricted', 'price_type' => 'paid', 'source' => 'native'];
        }

        return [
            'access_mode' => (string) $row->access_mode,
            'price_type'  => (string) $row->price_type,
            'source'      => (string) $row->source,
        ];
    }

    /**
     * Validates and writes an admin's own choice, with source = 'native' so
     * CourseAccessImporter will not silently replace it on the next import.
     *
     * Invalid input is corrected to the safe side rather than rejected
     * outright - a malformed request must not leave the course MORE open
     * than it already was, and this is a settings form, not an API a caller
     * needs told exactly what it did wrong.
     */
    public static function set(int $courseId, string $accessMode, string $priceType): void
    {
        if (! in_array($accessMode, self::ACCESS_MODES, true)) {
            $accessMode = 'restricted';
        }

        if ($accessMode === 'open') {
            // Open bypasses price entirely - see CourseAccess::openCourseIds().
            // Storing a stale price type here would be dead data with no
            // reader, and a future reader is exactly how dead data becomes a
            // bug.
            $priceType = '';
        } elseif (! in_array($priceType, self::PRICE_TYPES, true)) {
            // Defaults to the MOST restrictive real price type, not 'free' -
            // the same fail-safe direction as the column's own DEFAULT
            // 'restricted'. A malformed price_type must never accidentally
            // wave a paid course through as free.
            $priceType = 'paid';
        }

        global $wpdb;

        $wpdb->query($wpdb->prepare(
            'INSERT INTO %i
                (course_id, access_mode, price_type, open_reason, source, updated_at)
             VALUES (%d, %s, %s, %s, %s, %s)
             ON DUPLICATE KEY UPDATE
                access_mode = VALUES(access_mode),
                price_type  = VALUES(price_type),
                open_reason = VALUES(open_reason),
                source      = VALUES(source),
                updated_at  = VALUES(updated_at)',
            Tables::courseAccess(),
            $courseId,
            $accessMode,
            $priceType,
            'admin_setting',
            'native',
            gmdate('Y-m-d H:i:s')
        ));
    }
}
