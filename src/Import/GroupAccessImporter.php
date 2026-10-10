<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Projects LearnDash group-granted course access into turgee_enrollment.
 *
 * WHY THIS EXISTS
 *
 * EnrollmentImporter reads `access` activity rows and `course_<id>_access_from`
 * usermeta. Group membership writes neither, so every course sold through a
 * group under-reported its students: one live course had 3 enrollment rows and
 * 16 people with progress in it.
 *
 * The failure direction matters. A course given away costs money; a course
 * withheld locks out someone who has already paid, and they find out by being
 * shown a lock on content they own. That is why this importer exists at all,
 * and why the awkward cases below resolve toward keeping access rather than
 * dropping it.
 *
 * STORAGE, read from LearnDash 5.1.8 source rather than assumed
 *
 *   course -> group   postmeta on the COURSE, `learndash_group_enrolled_<id>`,
 *                     value = unix timestamp the course joined the group
 *   user  -> group    usermeta, `learndash_group_users_<id>`
 *   group -> access   Product::user_has_access(): membership, plus the group's
 *                     own start/end window unless the group is price type open
 *
 * HIERARCHY. learndash_get_users_group_ids() expands a user's groups DOWNWARD:
 * belonging to a parent confers its children. Seen from the course, that means
 * the groups which grant it are the owning group plus all of its ancestors.
 */
final class GroupAccessImporter
{
    private const SOURCE      = 'import:group';
    private const GROUP_TYPE  = 'groups';
    private const META_PREFIX = 'learndash_group_enrolled_';

    /**
     * @return array{written:int, pruned:int, groups:int}
     */
    public static function importCourse(int $courseId): array
    {
        global $wpdb;

        $groupIds = self::owningGroupIds($courseId);

        /** @var array<int, array{group:int, started:int, expires:?int}> $grants */
        $grants = [];

        foreach ($groupIds as $groupId => $joinedAt) {
            $window = self::accessWindow($groupId);

            // Not started yet, or already ended: the group grants nothing at
            // all right now, so it contributes no users rather than
            // contributing expired ones.
            if ($window === null) {
                continue;
            }

            foreach (self::grantingGroupIds($groupId) as $memberGroupId) {
                foreach (self::usersInGroup($memberGroupId) as $userId) {
                    // First group to grant wins. Re-granting would only churn
                    // source_ref between runs without changing access.
                    if (isset($grants[$userId])) {
                        continue;
                    }

                    $grants[$userId] = [
                        'group'   => $groupId,
                        'started' => $joinedAt,
                        'expires' => $window['expires'],
                    ];
                }
            }
        }

        $wpdb->query('START TRANSACTION');

        try {
            $result = self::write($courseId, $grants);
            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }

        return $result + ['groups' => count($groupIds)];
    }

    /**
     * Groups that carry this course, as [group_id => joined unix timestamp].
     *
     * Dangling ids are dropped. `learndash_group_enrolled_<id>` meta outlives
     * a deleted group post, and treating a stale id as a real group would hand
     * the course to whoever still carries the matching usermeta.
     *
     * @return array<int, int>
     */
    private static function owningGroupIds(int $courseId): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT meta_key, meta_value FROM %i
             WHERE post_id = %d AND meta_key LIKE %s",
            $wpdb->postmeta,
            $courseId,
            $wpdb->esc_like(self::META_PREFIX) . '%'
        ));

        $groups = [];

        foreach ($rows as $row) {
            $groupId = (int) substr((string) $row->meta_key, strlen(self::META_PREFIX));

            if ($groupId <= 0 || get_post_type($groupId) !== self::GROUP_TYPE) {
                continue;
            }

            $groups[$groupId] = self::toTimestamp($row->meta_value);
        }

        return $groups;
    }

    /**
     * The owning group plus, when hierarchy is on, its ancestors.
     *
     * The LearnDash setting is read through its own function when available so
     * this does not guess at an option key; the filter is what makes the
     * behaviour testable without LearnDash loaded.
     *
     * @return int[]
     */
    private static function grantingGroupIds(int $groupId): array
    {
        $hierarchical = function_exists('learndash_is_groups_hierarchical_enabled')
            ? (bool) learndash_is_groups_hierarchical_enabled()
            : false;

        /** @var bool $hierarchical */
        $hierarchical = (bool) apply_filters('turgee_groups_hierarchical', $hierarchical);

        $ids = [$groupId];

        if (! $hierarchical) {
            return $ids;
        }

        $seen    = [$groupId => true];
        $current = $groupId;

        // Walk upward. `$seen` guards against a parent cycle, which is
        // impossible through the admin UI and trivially fatal if hand-edited
        // data ever produces one.
        while (true) {
            $parent = (int) wp_get_post_parent_id($current);

            if ($parent <= 0 || isset($seen[$parent]) || get_post_type($parent) !== self::GROUP_TYPE) {
                break;
            }

            $seen[$parent] = true;
            $ids[]         = $parent;
            $current       = $parent;
        }

        return $ids;
    }

    /**
     * @return int[]
     */
    private static function usersInGroup(int $groupId): array
    {
        global $wpdb;

        return array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT user_id FROM %i WHERE meta_key = %s",
            $wpdb->usermeta,
            'learndash_group_users_' . $groupId
        )));
    }

    /**
     * Whether the group currently grants access, and when that lapses.
     *
     * Mirrors Product::has_started() / has_ended(): an `open` group is not
     * affected by either date.
     *
     * @return array{expires:?int}|null Null when the group grants nothing now.
     */
    private static function accessWindow(int $groupId): ?array
    {
        $settings  = self::groupSettings($groupId);
        $priceType = isset($settings['group_price_type']) && is_string($settings['group_price_type'])
            ? $settings['group_price_type']
            : '';

        if ($priceType === 'open') {
            return ['expires' => null];
        }

        $now     = time();
        $startAt = self::toTimestamp($settings['group_start_date'] ?? null);
        $endAt   = self::toTimestamp($settings['group_end_date'] ?? null);

        if ($startAt > 0 && $startAt > $now) {
            return null;
        }

        if ($endAt > 0 && $endAt <= $now) {
            return null;
        }

        return ['expires' => $endAt > 0 ? $endAt : null];
    }

    /**
     * `_groups` with the post-type prefix stripped, matching what
     * learndash_get_setting() hands to LearnDash's own checks.
     *
     * @return array<string, mixed>
     */
    private static function groupSettings(int $groupId): array
    {
        $meta = get_post_meta($groupId, '_' . self::GROUP_TYPE, true);

        if (! is_array($meta)) {
            return [];
        }

        $settings = [];
        $prefix   = self::GROUP_TYPE . '_';

        foreach ($meta as $key => $value) {
            if (! is_string($key)) {
                continue;
            }

            $settings[strpos($key, $prefix) === 0 ? substr($key, strlen($prefix)) : $key] = $value;
        }

        return $settings;
    }

    /**
     * LearnDash writes these as unix ints, but hand-edited and older data can
     * carry a datetime string. Accept both rather than silently reading a
     * date as 0.
     */
    private static function toTimestamp(mixed $value): int
    {
        if (is_numeric($value)) {
            return (int) $value;
        }

        if (is_string($value) && $value !== '') {
            $parsed = strtotime($value);

            return $parsed === false ? 0 : $parsed;
        }

        return 0;
    }

    /**
     * Upserts every current grant, then removes this importer's own rows for
     * users the groups no longer cover. Caller owns the transaction.
     *
     * @param array<int, array{group:int, started:int, expires:?int}> $grants
     * @return array{written:int, pruned:int}
     */
    private static function write(int $courseId, array $grants): array
    {
        global $wpdb;

        $written = 0;

        foreach ($grants as $userId => $grant) {
            $startedAt = $grant['started'] > 0
                ? gmdate('Y-m-d H:i:s', $grant['started'])
                : self::fallbackStartedAt($courseId);

            $expiresSql = $grant['expires'] !== null ? '%s' : 'NULL';

            $args = [
                $userId,
                $courseId,
                self::SOURCE,
                'ld:group:' . $grant['group'],
                $startedAt,
            ];

            if ($grant['expires'] !== null) {
                $args[] = gmdate('Y-m-d H:i:s', $grant['expires']);
            }

            // Every updated column is guarded on the row already being ours.
            //
            // A student can hold both a direct enrollment and group
            // membership, and turgee_enrollment allows one row per (user, course).
            // The direct grant is the stronger claim: overwriting `source`
            // would put a purchased enrollment inside the reach of this
            // importer's prune, so merely leaving a group would revoke a
            // purchase. `source` is therefore never changed on a duplicate -
            // which is a no-op when the row is already ours, and protection
            // when it is not.
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $expiresSql is a fixed SQL fragment chosen above (a placeholder, NULL or nothing)
            $sql = $wpdb->prepare(
                'INSERT INTO %i
                    (user_id, course_id, source, source_ref, started_at, expires_at)
                 VALUES (%d, %d, %s, %s, %s, '
                . $expiresSql
                . ')
                 ON DUPLICATE KEY UPDATE
                    source_ref = IF(source = VALUES(source), VALUES(source_ref), source_ref),
                    started_at = IF(source = VALUES(source), VALUES(started_at), started_at),
                    expires_at = IF(source = VALUES(source), VALUES(expires_at), expires_at)',
                Tables::enrollment(),
                ...$args
            );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

            Writer::query($sql, sprintf('group enrollment row (user %d, course %d)', $userId, $courseId));
            $written++;
        }

        $keptUserIds = array_map('intval', array_keys($grants));

        // NOT IN () is a syntax error, so the empty case needs its own
        // statement - and it is the one that matters most: a course whose
        // groups have all been emptied must end with zero group rows, not be
        // skipped.
        if ($keptUserIds === []) {
            $sql = $wpdb->prepare(
                'DELETE FROM %i WHERE course_id = %d AND source = %s',
                Tables::enrollment(),
                $courseId,
                self::SOURCE
            );
        } else {
            $placeholders = implode(',', array_fill(0, count($keptUserIds), '%d'));
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
            $sql          = $wpdb->prepare(
                "DELETE FROM %i
                 WHERE course_id = %d AND source = %s AND user_id NOT IN ({$placeholders})",
                Tables::enrollment(),
                $courseId,
                self::SOURCE,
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
                'Failed to prune stale group enrollment for course %d: %s',
                $courseId,
                (string) $wpdb->last_error
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return ['written' => $written, 'pruned' => (int) $pruned];
    }

    /**
     * Stored data, not a clock reading, so repeated imports converge.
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
