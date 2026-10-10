<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Projects LearnDash enrollment into turgee_enrollment.
 *
 * The activity table is authoritative where it has a row; usermeta
 * course_<id>_access_from covers older enrollments it never recorded.
 *
 * This is a true rebuild: enrollments LearnDash no longer has are removed,
 * not merely left behind. Without that, revoking a student's access in
 * LearnDash and re-importing left them enrolled here forever.
 *
 * Only source = 'import' rows are pruned. A grant made by any other rail --
 * a manual admin grant, a Play or WooCommerce purchase -- is never touched
 * by the importer, because LearnDash was never its source of truth and its
 * absence there means nothing.
 */
final class EnrollmentImporter
{
    /**
     * @return array{written:int, pruned:int}
     */
    public static function importCourse(int $courseId): array
    {
        global $wpdb;

        $activityTable = $wpdb->prefix . 'learndash_user_activity';

        /** @var array<int, array{started:int, ref:string}> $enrollments */
        $enrollments = [];

        // ORDER BY activity_id makes the "last row wins for this user" read
        // deterministic. A user can have multiple 'access' rows for the same
        // course after re-enrollment; without an explicit order, MySQL/MariaDB
        // may return them in a different sequence on every run, so a
        // different row's timestamp could win each time.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT user_id, activity_started FROM %i
             WHERE course_id = %d AND activity_type = 'access'
             ORDER BY activity_id",
            $activityTable,
            $courseId
        ));

        foreach ($rows as $row) {
            $enrollments[(int) $row->user_id] = [
                'started' => (int) $row->activity_started,
                'ref'     => 'ld:access',
            ];
        }

        $metaKey  = 'course_' . $courseId . '_access_from';
        $metaRows = $wpdb->get_results($wpdb->prepare(
            "SELECT user_id, meta_value FROM %i WHERE meta_key = %s",
            $wpdb->usermeta,
            $metaKey
        ));

        foreach ($metaRows as $row) {
            $userId = (int) $row->user_id;
            if (isset($enrollments[$userId])) {
                continue; // Activity table wins.
            }
            $enrollments[$userId] = [
                'started' => (int) $row->meta_value,
                'ref'     => 'ld:usermeta',
            ];
        }

        // A missing/zero activity_started or a missing/non-numeric usermeta
        // value used to fall back to time() - the moment the import ran.
        // ON DUPLICATE KEY UPDATE then overwrote started_at with a new value
        // on every re-run. Fall back to the course's own post_date_gmt
        // instead: it is fixed data, not a clock reading, so every run
        // (and every course whose enrollment predates precise tracking)
        // converges on the same value.
        $fallbackStartedAt = self::fallbackStartedAt($courseId);

        // Access LearnDash has already withdrawn must not be handed back by
        // the migration. When a course expires, LearnDash writes
        // learndash_course_expired_<id> usermeta and removes the access
        // record - but it does NOT delete the `access` ACTIVITY row, which is
        // what this importer reads. Every expired student was therefore
        // importing as fully enrolled.
        foreach (self::expiredUserIds($courseId) as $expiredUserId) {
            unset($enrollments[$expiredUserId]);
        }

        $expiry = self::expiryRule($courseId);

        $wpdb->query('START TRANSACTION');

        try {
            $result = self::write($courseId, $enrollments, $fallbackStartedAt, $expiry);
            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }

        return $result;
    }

    /**
     * Upserts every current enrollment, then removes the importer's own rows
     * for users LearnDash no longer lists. Caller owns the transaction.
     *
     * @param array<int, array{started:int, ref:string}> $enrollments
     * @param array{enabled:bool, days:int}              $expiry
     * @return array{written:int, pruned:int}
     */
    private static function write(int $courseId, array $enrollments, string $fallbackStartedAt, array $expiry): array
    {
        global $wpdb;

        $written = 0;
        foreach ($enrollments as $userId => $data) {
            $startedAt = $data['started'] > 0 ? gmdate('Y-m-d H:i:s', $data['started']) : $fallbackStartedAt;
            $expiresAt = self::expiresAt($courseId, $userId, $data['started'], $expiry);

            // expires_at was hardcoded NULL, so a course with a time limit
            // imported as unlimited. Projecting the date lets CourseAccess
            // refuse the student on the right day without the importer
            // needing to run again in between.
            $expiresSql = $expiresAt !== null ? '%s' : 'NULL';
            $args       = [$userId, $courseId, 'import', $data['ref'], $startedAt];

            if ($expiresAt !== null) {
                $args[] = gmdate('Y-m-d H:i:s', $expiresAt);
            }

            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $expiresSql is a fixed SQL fragment chosen above (a placeholder, NULL or nothing)
            $sql = $wpdb->prepare(
                'INSERT INTO %i
                    (user_id, course_id, source, source_ref, started_at, expires_at)
                 VALUES (%d, %d, %s, %s, %s, '
                . $expiresSql
                . ')
                 ON DUPLICATE KEY UPDATE
                    source = VALUES(source),
                    source_ref = VALUES(source_ref),
                    started_at = VALUES(started_at),
                    expires_at = VALUES(expires_at)',
                Tables::enrollment(),
                ...$args
            );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

            Writer::query($sql, sprintf('enrollment row (user %d, course %d)', $userId, $courseId));
            $written++;
        }

        $keptUserIds = array_map('intval', array_keys($enrollments));

        // NOT IN () is a syntax error, so the no-enrollments case needs its own
        // statement rather than an empty placeholder list. It is also the case
        // that matters most: a course LearnDash has fully unenrolled everyone
        // from must end up with zero imported rows, not be skipped.
        if ($keptUserIds === []) {
            $sql = $wpdb->prepare(
                'DELETE FROM %i WHERE course_id = %d AND source = %s',
                Tables::enrollment(),
                $courseId,
                'import'
            );
        } else {
            $placeholders = implode(',', array_fill(0, count($keptUserIds), '%d'));
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
            $sql          = $wpdb->prepare(
                "DELETE FROM %i
                 WHERE course_id = %d AND source = %s AND user_id NOT IN ({$placeholders})",
                Tables::enrollment(),
                $courseId,
                'import',
                ...$keptUserIds
            );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        }

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $sql is built with $wpdb->prepare() above
        $pruned = $wpdb->query($sql);
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        if ($pruned === false) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new \RuntimeException(sprintf(
                'Failed to prune stale enrollment for course %d: %s',
                $courseId,
                (string) $wpdb->last_error
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return ['written' => $written, 'pruned' => (int) $pruned];
    }

    /**
     * Users LearnDash has already expired out of this course.
     *
     * Presence of the meta is the signal; its value is the GMT timestamp of
     * expiry (LearnDash before 2.3.0.3 stored `1`, which is why the value is
     * never read).
     *
     * @return int[]
     */
    private static function expiredUserIds(int $courseId): array
    {
        global $wpdb;

        return array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT user_id FROM %i WHERE meta_key = %s",
            $wpdb->usermeta,
            'learndash_course_expired_' . $courseId
        )));
    }

    /**
     * The course's time-limit rule.
     *
     * LearnDash stores `expire_access` as the STRING 'on', not a boolean, and
     * an empty value means off. A days figure on its own must never start
     * expiring people, so both have to be present.
     *
     * @return array{enabled:bool, days:int}
     */
    private static function expiryRule(int $courseId): array
    {
        $meta = get_post_meta($courseId, '_sfwd-courses', true);

        if (! is_array($meta)) {
            return ['enabled' => false, 'days' => 0];
        }

        $enabled = ! empty($meta['sfwd-courses_expire_access']);
        $days    = isset($meta['sfwd-courses_expire_access_days'])
            ? abs((int) $meta['sfwd-courses_expire_access_days'])
            : 0;

        return ['enabled' => $enabled && $days > 0, 'days' => $days];
    }

    /**
     * When this user's access lapses, or null if it does not.
     *
     * Mirrors LearnDash: access_from + days, unless a per-user extension
     * pushes it FURTHER out - an extension earlier than the course default is
     * ignored rather than shortening access.
     *
     * A user with no usable start timestamp gets no expiry. Guessing a start
     * date here would mean guessing an end date, and the failure would be
     * silent revocation of paid access.
     *
     * @param array{enabled:bool, days:int} $expiry
     */
    private static function expiresAt(int $courseId, int $userId, int $startedAt, array $expiry): ?int
    {
        if (! $expiry['enabled'] || $startedAt <= 0) {
            return null;
        }

        $expiresAt = $startedAt + ($expiry['days'] * DAY_IN_SECONDS);

        $extended = (int) get_user_meta(
            $userId,
            'learndash_course_' . $courseId . '_access_extended_until',
            true
        );

        return $extended > $expiresAt ? $extended : $expiresAt;
    }

    /**
     * A deterministic stand-in for "we don't know when this user started",
     * used whenever neither the activity table nor usermeta has a usable
     * timestamp. get_post_field() is a read of stored post data, not the
     * clock, so it is stable across repeated imports.
     */
    private static function fallbackStartedAt(int $courseId): string
    {
        $postDateGmt = get_post_field('post_date_gmt', $courseId);

        if (is_string($postDateGmt) && $postDateGmt !== '' && $postDateGmt !== '0000-00-00 00:00:00') {
            return $postDateGmt;
        }

        return '1970-01-01 00:00:00';
    }
}
