<?php
declare(strict_types=1);

namespace Turgor\LMS\Schema;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\Roles;

/**
 * What happens to the plugin's data when the plugin is deleted.
 *
 * DEFAULT: NOTHING. Deleting a plugin by mistake, or to reinstall it, must
 * not erase years of student results. Only a site owner who ticked the
 * setting ("also delete all data when the plugin is deleted") loses data.
 *
 * WHAT IS REMOVED when the setting is on, on every site of a multisite:
 * every table named turgee_*, every option and transient named turgee_*,
 * user meta and post meta whose key starts turgee_ or _turgee_, and the
 * Instructor role with its two capabilities. Turgor Exam Engine Pro keeps
 * some of its data in the same turgee_ tables (products, entitlements), so
 * that goes too; the setting's wording says so.
 *
 * WHAT IS NEVER REMOVED: posts. Courses, lessons and quizzes are the owner's
 * writing. They stay in the database as posts of a type nothing registers.
 */
final class DataRemoval
{
    public const OPTION = 'turgee_delete_data_on_uninstall';

    public static function enabled(): bool
    {
        return get_option(self::OPTION) === '1';
    }

    public static function setEnabled(bool $enabled): void
    {
        update_option(self::OPTION, $enabled ? '1' : '0', false);
    }

    /** Called by uninstall.php. Removes the data on every site that opted in. */
    public static function uninstall(): void
    {
        if (! is_multisite()) {
            self::removeSite();

            return;
        }

        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $blogId) {
            switch_to_blog((int) $blogId);
            self::removeSite();
            restore_current_blog();
        }
    }

    private static function removeSite(): void
    {
        global $wpdb;

        if (! self::enabled()) {
            return;
        }

        // Tables first, found by name rather than listed, so a table added by a
        // later release (or by Pro) is not forgotten here.
        $tables = (array) $wpdb->get_col($wpdb->prepare(
            'SHOW TABLES LIKE %s',
            $wpdb->esc_like($wpdb->prefix . 'turgee_') . '%'
        ));

        foreach ($tables as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- removing the plugin's own tables on uninstall
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $table));
        }

        $like = static fn (string $prefix): string => $wpdb->esc_like($prefix) . '%';

        foreach (['turgee_', '_transient_turgee_', '_transient_timeout_turgee_'] as $prefix) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk delete of the plugin's own options on uninstall
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $like($prefix)));
        }

        foreach (['turgee_', '_turgee_'] as $prefix) {
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk delete of the plugin's own meta on uninstall
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE meta_key LIKE %s', $wpdb->usermeta, $like($prefix)));
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE meta_key LIKE %s', $wpdb->postmeta, $like($prefix)));
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        }

        wp_cache_flush();

        Roles::remove();
    }
}
