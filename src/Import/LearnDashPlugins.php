<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Every active plugin that is LearnDash itself, or exists only to extend it.
 *
 * WHY THIS EXISTS SEPARATELY FROM learnDashPluginFile()'s FIRST VERSION
 *
 * The deactivate button on the Import page originally found and switched off
 * one plugin: whichever active plugin's Name contained "learndash". That
 * misses every add-on installed alongside it - learndash-woocommerce,
 * ld-dashboard, powerpack-for-learndash and anything else built only to
 * extend LearnDash - which is exactly the set CodeDependencies::run() already
 * has to identify for a different reason (deciding which unguarded calls are
 * blockers and which die with their own plugin). Deactivating LearnDash core
 * and leaving its add-ons active leaves them calling functions that no
 * longer exist.
 *
 * SAME THREE SIGNALS, READ INDEPENDENTLY
 *
 * A declared `Requires Plugins` header naming LearnDash, a Name or
 * Description mentioning it, or an `ld-` slug - the same heuristic
 * CodeDependencies::isLearnDashAddon() uses, because both are answering "is
 * this a LearnDash add-on" and WordPress's own plugin metadata is the one
 * place that can be answered without hardcoding a list of add-on slugs this
 * project has already been wrong about before (see LearnDashTables's own
 * docblock). Not the same method call, because that one is private to a
 * class answering a narrower question and coupling the two would make a
 * change to either one silently change the other.
 */
final class LearnDashPlugins
{
    /**
     * @return array<string, string> plugin file => declared Name (or the
     *         file itself, if a plugin somehow declares no Name)
     */
    public static function active(): array
    {
        if (! function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $found = [];

        foreach (get_plugins() as $file => $data) {
            if (! is_plugin_active($file)) {
                continue;
            }

            $name = (string) ($data['Name'] ?? '');

            if (self::isLearnDashOrAddon(
                $file,
                $name,
                (string) ($data['Description'] ?? ''),
                (string) ($data['RequiresPlugins'] ?? '')
            )) {
                $found[$file] = $name !== '' ? $name : $file;
            }
        }

        return $found;
    }

    private static function isLearnDashOrAddon(string $file, string $name, string $description, string $requires): bool
    {
        if (stripos($name, 'learndash') !== false) {
            return true;
        }

        if ($requires !== '' && stripos($requires, 'learndash') !== false) {
            return true;
        }

        if (stripos($description, 'learndash') !== false) {
            return true;
        }

        $slug = explode('/', $file)[0];

        return str_starts_with(strtolower($slug), 'ld-');
    }
}
