<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Projects "can this course be entered without an enrollment row" out of
 * LearnDash's course settings into turgee_course_access.
 *
 * WHY THIS IS A PROJECTION AND NOT A RUNTIME LOOKUP
 *
 * LearnDash does not store an "open" flag. sfwd_lms_has_access_fn() reaches
 * that answer through three separate course-scoped conditions plus three
 * request-scoped ones. Repeating the course-scoped half inside every endpoint
 * is how the app ended up with three sources that disagree about progress;
 * resolving it once, at import time, is what lets CourseAccess be the single
 * place the question is ever asked.
 *
 * The request-scoped conditions - sample steps, the auto-enrol capability, a
 * missing course post - are deliberately NOT projected. They depend on who is
 * asking and on capabilities that change without the course changing, so a
 * stored answer would go stale with nothing to invalidate it.
 *
 * SOURCE OF TRUTH
 *
 * postmeta `_sfwd-courses`, a serialized array whose keys carry the post type
 * as a prefix. LearnDash also maintains a flat `_ld_price_type` copy, but that
 * one exists only for courses saved since LD 3.4 or backfilled by an
 * admin-triggered data upgrade. It is a convenience index for admin list
 * filtering, not a source: reading it because it is cheaper to query returns
 * nothing for older courses, which then reads as "not open".
 *
 * A NATIVE DECISION IS NEVER OVERWRITTEN
 *
 * CourseAccessSetting::set() writes source = 'native' when an admin sets a
 * course's access directly - the whole point of that feature is a decision
 * that survives once LearnDash is gone, and re-running this importer while
 * LearnDash is still active must not silently undo it. So this checks the
 * existing row's source before writing anything, and returns THAT decision
 * unchanged rather than the one LearnDash's settings would otherwise produce.
 */
final class CourseAccessImporter
{
    private const META_KEY    = '_sfwd-courses';
    private const KEY_PREFIX  = 'sfwd-courses_';

    /**
     * @return array{access_mode:string, open_reason:string, price_type:string}
     */
    public static function importCourse(int $courseId): array
    {
        $native = self::nativeDecision($courseId);

        if ($native !== null) {
            return $native;
        }

        $decision = self::decide($courseId);

        global $wpdb;

        $sql = $wpdb->prepare(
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
            $decision['access_mode'],
            $decision['price_type'],
            $decision['open_reason'],
            'import',
            gmdate('Y-m-d H:i:s')
        );

        Writer::query($sql, sprintf('course access row (course %d)', $courseId));

        return $decision;
    }

    /**
     * The existing row, when an admin - not this importer - is the one who
     * put it there. Null means there is nothing to protect: either no row
     * exists yet, or the row on file is this importer's own earlier work,
     * which re-running it is entitled to replace.
     *
     * @return array{access_mode:string, open_reason:string, price_type:string}|null
     */
    private static function nativeDecision(int $courseId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT access_mode, open_reason, price_type, source FROM %i
              WHERE course_id = %d',
            Tables::courseAccess(),
            $courseId
        ));

        if ($row === null || (string) $row->source !== 'native') {
            return null;
        }

        return [
            'access_mode' => (string) $row->access_mode,
            'open_reason' => (string) $row->open_reason,
            'price_type'  => (string) $row->price_type,
        ];
    }

    /**
     * The whole of the access rule, in the order LearnDash evaluates it.
     *
     * @return array{access_mode:string, open_reason:string, price_type:string}
     */
    private static function decide(int $courseId): array
    {
        $settings = self::settings($courseId);

        // learndash_get_setting() returns '' for a missing key, and the
        // LEARNDASH_DEFAULT_COURSE_PRICE_TYPE ('free') fallback is applied only
        // on the WRITE path. So an absent key means nothing here - and above
        // all it does not mean 'open'.
        $priceType = isset($settings['course_price_type']) && is_string($settings['course_price_type'])
            ? $settings['course_price_type']
            : '';

        if ($priceType === 'open') {
            return self::result('open', 'price_type', $priceType);
        }

        // A "buy now" course whose price was never filled in. LearnDash tests
        // `! isset() || empty()`, so an absent price counts the same as a blank
        // one, and the admin screen gives no sign that the course is wide open.
        if ($priceType === 'paynow' && empty($settings['course_price'])) {
            return self::result('open', 'paynow_no_price', $priceType);
        }

        // DELIBERATE DIVERGENCE FROM LEARNDASH.
        //
        // sfwd_lms_has_access_fn() grants access to ANY course whose
        // `course_join` setting is present and empty, whatever its price type.
        // No current LearnDash settings screen writes that key - it survives in
        // old courses' meta from earlier versions - so honouring it would hand
        // a paid course to every visitor on the strength of a stale array key.
        //
        // The two mistakes are not symmetrical. Refusing a genuinely open
        // course shows a student a lock they can complain about; granting a
        // paid one gives away content that cannot be taken back. So the
        // condition is recorded and not acted on, and the parity harness
        // surfaces any course where the live site's `enrolled` disagrees - a
        // decision for a human with that course in front of them.
        if (isset($settings['course_join']) && empty($settings['course_join'])) {
            return self::result('restricted', 'course_join_empty_not_honoured', $priceType);
        }

        return self::result('restricted', '', $priceType);
    }

    /**
     * @return array{access_mode:string, open_reason:string, price_type:string}
     */
    private static function result(string $mode, string $reason, string $priceType): array
    {
        return [
            'access_mode' => $mode,
            'open_reason' => $reason,
            'price_type'  => $priceType,
        ];
    }

    /**
     * Reads `_sfwd-courses` and strips the post-type prefix, matching what
     * learndash_get_setting() hands to the access check.
     *
     * @return array<string, mixed>
     */
    private static function settings(int $courseId): array
    {
        $meta = get_post_meta($courseId, self::META_KEY, true);

        if (! is_array($meta)) {
            return [];
        }

        $settings = [];

        foreach ($meta as $key => $value) {
            if (! is_string($key)) {
                continue;
            }

            $settings[self::stripPrefix($key)] = $value;
        }

        return $settings;
    }

    private static function stripPrefix(string $key): string
    {
        return strpos($key, self::KEY_PREFIX) === 0
            ? substr($key, strlen(self::KEY_PREFIX))
            : $key;
    }
}
