<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Inline SVG, everywhere an icon is needed - never an icon font.
 *
 * WHY NOT FONTAWESOME OR DASHICONS ON THE FRONT END
 *
 * An icon font is one HTTP request and a render-blocking @font-face for
 * every visitor, to draw a handful of glyphs most pages use three or four
 * of. On a mobile connection sitting a timed exam that is the wrong trade:
 * an inline <svg> costs nothing extra to fetch (it is already IN the HTML
 * the page needed anyway) and nothing to render (no font file to wait on).
 * Dashicons ships with wp-admin regardless of this plugin and costs nothing
 * extra there - menuIconDataUri() below leans on exactly that fact for the
 * one admin-only exception - but it is never enqueued for a student-facing
 * page.
 *
 * WHY A FILE PER ICON RATHER THAN ONE SPRITE
 *
 * A sprite sheet is the right answer once a page uses a dozen or more
 * distinct icons and wants exactly one request for all of them. This
 * plugin's frontend uses a handful per page (a lock on a course card, a
 * play button, a checkmark) - one small file per icon, cached by the
 * browser individually, is simpler to add to and audit than a combined
 * sheet nothing currently needs.
 *
 * WHY THE SVG MARKUP IS NOT SANITISED THROUGH wp_kses
 *
 * These files ship inside the plugin's own assets/icons/ directory - the
 * same trust boundary as any other asset the plugin loads (its own CSS,
 * its own JS). wp_kses's SVG allowlist is for markup arriving from
 * somewhere less trusted, like a user-editable field; running it here
 * would only strip attributes these icons need (viewBox, stroke-linecap)
 * for no real safety gain. The sanitising that DOES matter is on $name -
 * see load() - because that argument can originate from a template file
 * this plugin does not control.
 */
final class Icon
{
    private const DIR = __DIR__ . '/../../assets/icons/';

    /** @var array<string, string> */
    private static array $cache = [];

    /**
     * Inline markup, ready to echo - for the front end and any admin
     * screen this plugin renders its own HTML for.
     *
     * @param array<string, string> $attributes Merged onto the <svg> tag -
     *                                           class="..." to size or
     *                                           colour it via CSS, aria-
     *                                           hidden="true" when a
     *                                           visible label sits next to
     *                                           it, etc.
     */
    public static function html(string $name, array $attributes = []): string
    {
        $svg = self::load($name);

        if ($svg === '' || $attributes === []) {
            return $svg;
        }

        $pairs = '';

        foreach ($attributes as $attribute => $value) {
            $pairs .= sprintf(' %s="%s"', esc_attr((string) $attribute), esc_attr((string) $value));
        }

        // The FIRST "<svg" only - one substitution, not a global replace
        // that would also rewrite a coincidental "<svg" appearing inside a
        // later attribute value.
        return (string) preg_replace('/<svg/', '<svg' . $pairs, $svg, 1);
    }

    /**
     * A base64 data: URI, for add_menu_page()'s $icon_url argument - the
     * one place WordPress itself asks for an icon as a URL rather than
     * inline markup. WordPress recolours a single-colour SVG supplied this
     * way to match the admin colour scheme and the current/hover state
     * itself; that recolouring is CSS WordPress applies to the <img> it
     * builds from this URL, which is why it needs a URL and not the same
     * inline markup html() returns.
     *
     * Falls back to 'none' (no icon, not a broken image) rather than a
     * dashicons-* class - the whole point of this class is proving an
     * admin menu can look modern without dashicons, and silently reaching
     * for one the moment a file goes missing would hide exactly the
     * regression a site owner needs to notice.
     */
    public static function menuIconDataUri(string $name): string
    {
        $svg = self::load($name);

        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- encodes this plugin's own bundled SVG as a data: URI for the admin menu icon.
        return $svg === '' ? 'none' : 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /**
     * @return string '' when $name is empty, unsafe, or matches no file -
     *                every caller above already handles that as "draw
     *                nothing" rather than a fatal, the same fail-quiet
     *                rule a missing translation string follows.
     */
    private static function load(string $name): string
    {
        if (isset(self::$cache[$name])) {
            return self::$cache[$name];
        }

        // $name can reach here from a shortcode attribute or a template
        // file this plugin does not author - never trusted as a path
        // segment outright. sanitize_file_name() alone still permits '..',
        // which is exactly the traversal this guards against.
        $safe = sanitize_file_name($name);

        if ($safe === '' || strpos($safe, '..') !== false) {
            return self::$cache[$name] = '';
        }

        $path = self::DIR . $safe . '.svg';

        // realpath() confirms the resolved file is actually still inside
        // assets/icons/ - is_file() alone would not catch a symlink or an
        // unusual filesystem placed there by something else on the site.
        $real = realpath($path);
        $base = realpath(self::DIR);

        if ($real === false || $base === false || strpos($real, $base) !== 0) {
            return self::$cache[$name] = '';
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local SVG bundled with this plugin.
        $contents = file_get_contents($real);

        return self::$cache[$name] = $contents === false ? '' : $contents;
    }
}
