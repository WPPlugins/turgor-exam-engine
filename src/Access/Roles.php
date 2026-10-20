<?php
declare(strict_types=1);

namespace Turgor\LMS\Access;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The capabilities that gate the Results screen, and the Instructor role that
 * holds them.
 *
 * WHY NOT manage_options: a tutor who marks essays should not also be able to
 * change site settings, install plugins or run the migration. Results was
 * administrators-only because student scores are personal data; two named
 * capabilities keep that protection while letting an owner hand it out.
 *
 * - `turgee_view_results` - see the Results screen and export it.
 * - `turgee_grade`        - mark essays, reset retakes, re-mark attempts.
 *
 * The course, lesson, sub-lesson and quiz post types use WordPress's standard
 * post capabilities, so the Instructor role needs only the usual author-level
 * ones to write content. It deliberately lacks edit_others_posts.
 *
 * Capabilities live in the database, so they are written on activation and
 * after an update, never on every request: maybeSync() is guarded by a stored
 * version so a site owner's own edits to the role are not undone each load.
 */
final class Roles
{
    public const VIEW_RESULTS = 'turgee_view_results';
    public const GRADE        = 'turgee_grade';
    public const INSTRUCTOR   = 'turgee_instructor';

    public const VERSION_OPTION = 'turgee_lms_roles_version';
    public const VERSION        = '1';

    /**
     * @return array<string, bool>
     */
    public static function instructorCaps(): array
    {
        $caps = [
            'read'                 => true,
            'upload_files'         => true,
            'edit_posts'           => true,
            'edit_published_posts' => true,
            'publish_posts'        => true,
            'delete_posts'         => true,
            self::VIEW_RESULTS     => true,
            self::GRADE            => true,
        ];

        $filtered = apply_filters('turgee_lms_instructor_caps', $caps);

        return is_array($filtered) ? $filtered : $caps;
    }

    /** Create or refresh the role and grant administrators the capabilities. */
    public static function sync(): void
    {
        $admin = get_role('administrator');
        if ($admin !== null) {
            $admin->add_cap(self::VIEW_RESULTS);
            $admin->add_cap(self::GRADE);
        }

        // Rebuilt rather than patched, so a capability dropped by the filter
        // is actually dropped.
        remove_role(self::INSTRUCTOR);
        add_role(self::INSTRUCTOR, __('Instructor', 'turgor-exam-engine'), self::instructorCaps());
    }

    /** Run sync() once per VERSION; the plugin calls this on every load. */
    public static function maybeSync(): void
    {
        if (get_option(self::VERSION_OPTION) === self::VERSION) {
            return;
        }

        self::sync();
        update_option(self::VERSION_OPTION, self::VERSION, true);
    }

    /** Remove the role and both capabilities from every role. */
    public static function remove(): void
    {
        remove_role(self::INSTRUCTOR);

        foreach (wp_roles()->role_objects as $role) {
            $role->remove_cap(self::VIEW_RESULTS);
            $role->remove_cap(self::GRADE);
        }

        delete_option(self::VERSION_OPTION);
    }
}
