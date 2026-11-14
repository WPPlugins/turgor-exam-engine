<?php
declare(strict_types=1);

namespace Turgor\LMS\Content;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;

/**
 * The site's brand colour, as the one CSS variable every student-facing screen
 * already reads.
 *
 * WHY A VARIABLE AND NOT A STYLESHEET
 *
 * Every front-end stylesheet takes its accent from `--tg-brand` (falling back
 * to the theme's primary colour, then to a neutral blue - see the "Accent
 * layer" at the foot of each one). Saving a colour therefore needs no new CSS
 * and no regeneration: one rule on :root, printed in the head, recolours the
 * buttons, progress bars, chips, selected answers and result edges at once.
 *
 * THE TEXT ON TOP OF IT IS CHOSEN, NOT ASSUMED
 *
 * A filled button carries text. White on a pale yellow brand colour is
 * unreadable, so the colour of that text is worked out from the brand colour
 * itself (whichever of white and near-black has the higher contrast ratio)
 * and printed beside it as --tg-brand-contrast.
 *
 * ROOM FOR AN ADD-ON
 *
 * `turgee_lms_brand_color` lets another plugin supply the colour and
 * `turgee_lms_brand_css_vars` lets it add variables of its own, without this
 * class knowing about them. BOTH RECEIVE A CONTEXT - `['course_id' => int]`,
 * the course the page being served belongs to (0 outside a course) - so an
 * add-on can brand each course differently. The variables filter runs even
 * when no brand colour is set, so an add-on that only changes the font or the
 * corner radius needs nothing from the site's own setting.
 *
 * Free ships the colour and an optional font (`turgee_lms_brand_font` filters
 * the latter the same way); anything richer is an add-on's to build on those
 * hooks. THE VARIABLES THE FRONT END READS (all optional; each has a
 * default in the stylesheets):
 *
 *   --tg-brand / --tg-brand-contrast   the accent and the text on it
 *   --tg-accent                        the accent itself (defaults to --tg-brand)
 *   --tg-on-accent                     text on the accent
 *   --tg-ok, --tg-danger               success and error colours
 *   --tg-radius                        corner radius of cards and controls
 *   --tg-font                          font family for the plugin's own screens
 *   --tg-content-width                 lesson column width (56rem; none to lift it)
 *   --tg-content-gutter                side gutter when the lesson meets the window edge
 */
final class Brand
{
    public const OPTION = 'turgee_brand_color';

    /** Option holding the font family list, '' to follow the theme. */
    public const FONT_OPTION = 'turgee_brand_font';

    /** Near-black used for text on a light brand colour. */
    private const DARK = '#111111';

    public static function boot(): void
    {
        // Late, so the variables are printed after the plugin's own stylesheets
        // that are enqueued on the ordinary hooks.
        add_action('wp_enqueue_scripts', [self::class, 'enqueueStyle'], 999);
    }

    /** Handle of the stylesheet the brand variables are attached to. */
    public const HANDLE = 'turgee-brand';

    /**
     * What the page being served is about, for an add-on that varies the look
     * by course.
     *
     * @return array{course_id: int}
     */
    public static function context(): array
    {
        $courseId = 0;

        if (function_exists('is_singular') && is_singular(Types::all())) {
            $id = (int) get_queried_object_id();

            $courseId = get_post_type($id) === Types::course()
                ? $id
                : (int) CourseAccess::courseIdForUserStep(get_current_user_id(), $id);
        }

        return ['course_id' => $courseId];
    }

    /**
     * The colour in force, or null for "follow the theme".
     *
     * @param array{course_id: int}|null $context Defaults to the current page's.
     */
    public static function color(?array $context = null): ?string
    {
        $stored = (string) get_option(self::OPTION, '');

        /**
         * Filters the brand colour.
         *
         * @param string               $color   A #rgb or #rrggbb value, or '' to follow the theme.
         * @param array{course_id:int} $context The page being served.
         */
        $color = (string) apply_filters('turgee_lms_brand_color', $stored, $context ?? self::context());

        return self::normalise($color);
    }

    /**
     * Stores a colour. An empty or invalid value clears it, which puts the
     * site back on its theme's colour.
     *
     * @return bool Whether a colour is now set.
     */
    public static function save(string $color): bool
    {
        $clean = self::normalise($color);

        if ($clean === null) {
            delete_option(self::OPTION);

            return false;
        }

        update_option(self::OPTION, $clean, false);

        return true;
    }

    /**
     * #rgb and #rrggbb only, lower-cased and always six digits, or null.
     */
    public static function normalise(string $color): ?string
    {
        $hex = sanitize_hex_color(trim($color));

        if ($hex === null || $hex === '') {
            return null;
        }

        if (strlen($hex) === 4) {
            $hex = '#' . $hex[1] . $hex[1] . $hex[2] . $hex[2] . $hex[3] . $hex[3];
        }

        return strtolower($hex);
    }

    /**
     * The font family list in force, or null for "follow the theme".
     *
     * @param array{course_id: int}|null $context Defaults to the current page's.
     */
    public static function font(?array $context = null): ?string
    {
        $stored = (string) get_option(self::FONT_OPTION, '');

        /**
         * Filters the font family list for the plugin's student screens.
         *
         * @param string               $font    e.g. "Inter, sans-serif", or '' to follow the theme.
         * @param array{course_id:int} $context The page being served.
         */
        $font = (string) apply_filters('turgee_lms_brand_font', $stored, $context ?? self::context());

        return self::normaliseFont($font);
    }

    /**
     * Stores a font family list. An empty or invalid value clears it, which
     * puts the plugin's screens back on the theme's font.
     *
     * @return bool Whether a font is now set.
     */
    public static function saveFont(string $font): bool
    {
        $clean = self::normaliseFont($font);

        if ($clean === null) {
            delete_option(self::FONT_OPTION);

            return false;
        }

        update_option(self::FONT_OPTION, $clean, false);

        return true;
    }

    /**
     * A comma-separated list of unquoted family names ("Inter, Arial,
     * sans-serif"), tidied, or null.
     *
     * Quotes, semicolons and braces are refused outright rather than escaped:
     * the value is printed inside a CSS rule, and unquoted names of letters,
     * digits, spaces and hyphens cover every family a site can load. The font
     * itself is not loaded here - the theme or a font plugin does that.
     */
    public static function normaliseFont(string $font): ?string
    {
        $font = trim($font);

        if ($font === '' || strlen($font) > 200) {
            return null;
        }

        $families = [];

        foreach (explode(',', $font) as $family) {
            $family = trim((string) preg_replace('/\s+/', ' ', $family));

            if (preg_match('/^[A-Za-z][A-Za-z0-9 -]*$/', $family) !== 1) {
                return null;
            }

            $families[] = $family;
        }

        return implode(', ', $families);
    }

    /**
     * White or near-black, whichever reads better on this colour (WCAG
     * contrast ratio).
     */
    public static function contrastOn(string $hex): string
    {
        $luminance = self::luminance($hex);

        $withWhite = 1.05 / ($luminance + 0.05);
        $withDark  = ($luminance + 0.05) / (self::luminance(self::DARK) + 0.05);

        return $withWhite >= $withDark ? '#ffffff' : self::DARK;
    }

    /**
     * The variables to print, name => value. Empty when the site follows its
     * theme and no add-on adds any.
     *
     * @return array<string, string>
     */
    public static function variables(): array
    {
        $context = self::context();
        $color   = self::color($context);
        $vars    = [];

        if ($color !== null) {
            $vars = [
                '--tg-brand'          => $color,
                '--tg-brand-contrast' => self::contrastOn($color),
            ];
        }

        $font = self::font($context);

        if ($font !== null) {
            $vars['--tg-font'] = $font;
        }

        /**
         * Filters the variables printed with the brand colour.
         *
         * Only names starting `--` and values free of anything that could
         * close the rule are kept, so a careless listener cannot break the
         * page's CSS.
         *
         * @param array<string, string> $vars    Empty when the site follows its theme.
         * @param array{course_id:int}  $context The page being served.
         */
        $vars = (array) apply_filters('turgee_lms_brand_css_vars', $vars, $context);

        $safe = [];

        foreach ($vars as $name => $value) {
            if (
                is_string($name) && is_scalar($value)
                && preg_match('/^--[a-z0-9-]+$/i', $name) === 1
                && preg_match('/^[#a-z0-9 .,%()\/-]+$/i', (string) $value) === 1
            ) {
                $safe[$name] = (string) $value;
            }
        }

        return $safe;
    }

    /**
     * The declaration list as one string: `--tg-brand:#2563eb;...`.
     */
    public static function declarations(): string
    {
        $out = '';

        foreach (self::variables() as $name => $value) {
            $out .= $name . ':' . $value . ';';
        }

        return $out;
    }

    /**
     * Puts the variables in the page head through WordPress's own style
     * queue: a handle with no file of its own, carrying one inline rule.
     */
    public static function enqueueStyle(): void
    {
        $declarations = self::declarations();

        if ($declarations === '') {
            return;
        }

        wp_register_style(self::HANDLE, false, [], defined('TURGEE_VERSION') ? TURGEE_VERSION : false);
        wp_enqueue_style(self::HANDLE);

        // Every part was validated above against a strict character set, so
        // this is output that cannot carry markup or end the rule early.
        wp_add_inline_style(self::HANDLE, ':root{' . esc_html($declarations) . '}');
    }

    private static function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');

        $channels = [
            hexdec(substr($hex, 0, 2)) / 255,
            hexdec(substr($hex, 2, 2)) / 255,
            hexdec(substr($hex, 4, 2)) / 255,
        ];

        $linear = array_map(
            static fn (float $c): float => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4,
            $channels
        );

        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    }
}
