<?php
declare(strict_types=1);

namespace Turgor\LMS\Schema;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Moves a site's data onto the current `turgee_` prefix from either earlier
 * name of this plugin:
 *
 *   LessonBasket LMS   prefix `lb_`
 *   Turgor LMS         prefix `tg_`
 *   Turgor Exam Engine prefix `turgee_` (current)
 *
 * WHY THIS EXISTS AT ALL
 *
 * Tables::name() and every option name moved to the new prefix with the
 * rename. Code alone does not move data: without this, a site with courses,
 * students and settings under `wp_tg_quizzes`, `tg_lms_cutover_at` and so on
 * would see this plugin as freshly installed - dbDelta() would create empty
 * `wp_turgee_*` tables beside the real ones and every stored setting would
 * silently reset to its default.
 *
 * ONLY NAMES THIS PLUGIN KNOWS
 *
 * Tables are matched against the list of suffixes Tables:: uses and
 * options against the explicit lists below - never a LIKE 'tg_%' - because
 * `tg_` and `lb_` are short enough that another plugin could plausibly use
 * them, and renaming its data would break it.
 *
 * NEVER OVERWRITES SOMETHING ALREADY AT THE NEW NAME
 *
 * A table or option already present under its new name - a fresh install,
 * or this migration having run before - is left alone, so running it twice
 * is a no-op.
 *
 * RUNS BEFORE dbDelta(), NOT AFTER
 *
 * Installer::install() calls this first: a renamed table has to exist under
 * its new name before dbDelta() compares against it, or dbDelta() creates a
 * new, empty table while the real data sits one rename away.
 */
final class BrandMigration
{
    private const NEW_PREFIX = 'turgee_';

    /** Earlier table prefixes, newest first. */
    private const OLD_TABLE_PREFIXES = ['tg_', 'lb_'];

    /** Every table Tables:: names, without any prefix. */
    private const TABLES = [
        'sections', 'course_structure', 'lesson_structure', 'progress', 'enrollment',
        'course_progress_cache', 'course_access', 'lesson_samples', 'quizzes', 'quiz_sections',
        'questions', 'question_answers', 'question_categories', 'quiz_questions', 'attempts',
        'attempt_sections', 'attempt_answers', 'products', 'product_items', 'entitlements',
        'time_log', 'ratings', 'content_reports',
    ];

    /** LessonBasket LMS option names, mapped to their current names. */
    private const LB_OPTIONS = [
        'lb_lms_schema_version'          => 'turgee_lms_schema_version',
        'lb_lms_activation_redirect'     => 'turgee_lms_activation_redirect',
        'lb_api_claimed_routes'          => 'turgee_api_claimed_routes',
        'lb_lms_cutover_at'              => 'turgee_lms_cutover_at',
        'lb_lms_cutover_history'         => 'turgee_lms_cutover_history',
        'lb_quiz_default_settings'       => 'turgee_quiz_default_settings',
        'lb_notifications'               => 'turgee_notifications',
        'lb_content_protection'          => 'turgee_content_protection',
        'lb_completion_require_quiz'     => 'turgee_completion_require_quiz',
        'lb_completion_mirror_failures'  => 'turgee_completion_mirror_failures',
        'lb_play_package_name'           => 'turgee_play_package_name',
        'lb_play_console_key_file'       => 'turgee_play_console_key_file',
        'lb_taxonomy_snapshot'           => 'turgee_taxonomy_snapshot',
        'lb_post_type_snapshot'          => 'turgee_post_type_snapshot',
        'lb_post_type_url_samples'       => 'turgee_post_type_url_samples',
        'lb_post_type_rewrites_flushed'  => 'turgee_post_type_rewrites_flushed',
        'lb_question_fidelity_offset'    => 'turgee_question_fidelity_offset',
        'lb_meta_progress_offset'        => 'turgee_meta_progress_offset',
        'lb_app_attempt_import_offset'   => 'turgee_app_attempt_import_offset',
    ];

    /**
     * Turgor LMS option names, without their `tg_` prefix; each moves to
     * the same name under `turgee_`. Turgor Exam Engine Pro migrates its own
     * options the same way.
     */
    private const TG_OPTIONS = [
        'api_claimed_routes', 'app_attempt_import_offset', 'completion_mirror_failures',
        'completion_require_quiz', 'free_courses_auto_enroll', 'lms_activation_redirect',
        'lms_cutover_at', 'lms_cutover_history', 'lms_schema_version', 'lms_update_info',
        'meta_progress_offset', 'notifications', 'post_type_rewrites_flushed', 'post_type_snapshot',
        'post_type_url_samples', 'question_fidelity_offset', 'quiz_default_settings', 'sign_in_class',
        'sign_in_url', 'taxonomy_snapshot',
    ];

    /**
     * Set when this site had data under an earlier name. Shortcodes reads it
     * to keep answering the old shortcode names that existing pages use.
     */
    public const LEGACY_SITE_OPTION = 'turgee_legacy_site';

    public static function run(): void
    {
        $tables  = self::renameTables();
        $options = self::renameOptions();

        if ($tables || $options) {
            update_option(self::LEGACY_SITE_OPTION, 'yes', false);
        }
    }

    /**
     * @return bool Whether any table was renamed.
     */
    private static function renameTables(): bool
    {
        global $wpdb;

        $renamed = false;

        foreach (self::TABLES as $suffix) {
            $newTable = $wpdb->prefix . self::NEW_PREFIX . $suffix;

            if (self::tableExists($newTable)) {
                continue;
            }

            // Newest earlier name first: a site that went lb_ -> tg_ has its
            // live data under tg_.
            foreach (self::OLD_TABLE_PREFIXES as $oldPrefix) {
                $oldTable = $wpdb->prefix . $oldPrefix . $suffix;

                if (! self::tableExists($oldTable)) {
                    continue;
                }

                $wpdb->query($wpdb->prepare('RENAME TABLE %i TO %i', $oldTable, $newTable));
                $renamed = true;

                break;
            }
        }

        return $renamed;
    }

    private static function tableExists(string $table): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== null;
    }

    /**
     * @return bool Whether any option was moved.
     */
    private static function renameOptions(): bool
    {
        // tg_ names first: a site that went lb_ -> tg_ has its current
        // values there, and an lb_ value only fills a name tg_ left empty.
        $map = [];

        foreach (self::TG_OPTIONS as $suffix) {
            $map['tg_' . $suffix] = self::NEW_PREFIX . $suffix;
        }

        $map += self::LB_OPTIONS;

        $moved = false;

        foreach ($map as $oldName => $newName) {
            if (get_option($newName) !== false) {
                continue;
            }

            $value = get_option($oldName, false);

            if ($value === false) {
                continue;
            }

            add_option($newName, $value, '', false);
            delete_option($oldName);
            $moved = true;
        }

        return $moved;
    }
}
