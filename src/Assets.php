<?php
declare(strict_types=1);

namespace Turgor\LMS;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Where the plugin's CSS and JS live, and which version of them.
 *
 * WHY THIS EXISTS
 *
 * Every enqueue in this plugin used TURGEE_VERSION, which has been '0.1.0'
 * since the first commit and is not going to change on the schedule the
 * stylesheets do. A browser that has fetched course-builder.css?ver=0.1.0 once
 * will not fetch it again, so shipping a new stylesheet under the same version
 * ships nothing at all.
 *
 * That is not a theoretical failure. The course builder was rebuilt as a tree
 * with new class names, deployed, and rendered as a bare numbered <ol> -
 * because the browser was still holding the previous stylesheet, which styled
 * classes the new markup no longer used. The HTML was new; the CSS was three
 * versions old; and nothing in wp-admin says so.
 *
 * filemtime IS THE VERSION
 *
 * A file's modification time changes exactly when the file changes, which is
 * the condition we actually want the cache keyed on. A plugin version number
 * is a promise somebody has to remember to keep, and this is the failure that
 * happens when they do not.
 *
 * Falling back to TURGEE_VERSION when the file cannot be stat'd - an
 * unreadable path is already broken and a missing version is not the
 * interesting part of that.
 */
final class Assets
{
    /**
     * The URL of the assets directory, with a trailing slash.
     */
    public static function url(): string
    {
        return plugins_url('assets/', self::pluginFile());
    }

    /**
     * A cache-busting version for one asset.
     *
     * @param string $file Filename inside assets/, e.g. 'course-builder.css'.
     */
    public static function version(string $file): string
    {
        $path = dirname(self::pluginFile()) . '/assets/' . ltrim($file, '/');

        // is_file first: filemtime emits a warning on a missing path, and a
        // warning in an admin_enqueue_scripts callback prints into the page
        // before the headers people expect.
        if (is_file($path)) {
            $time = filemtime($path);

            if ($time !== false) {
                return (string) $time;
            }
        }

        return defined('TURGEE_VERSION') ? (string) TURGEE_VERSION : '0.1.0';
    }

    private static function pluginFile(): string
    {
        return defined('TURGEE_FILE')
            ? (string) TURGEE_FILE
            : dirname(__DIR__) . '/turgor-exam-engine.php';
    }
}
