<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The one place "Requires Turgor Exam Engine Pro." turns into something a Free-only
 * admin actually notices, rather than a line of text sitting where a real
 * diagnostic or settings form used to be. Every one of these call sites -
 * Tools page diagnostics, the Settings/Import Play Billing sections, the
 * overview hero's Products stat - answers a filter/action that returns
 * plain strings or nothing at all when Pro is not active; this is what
 * fills that gap.
 *
 * CLASSES, NOT INLINE STYLES - AND WHY THAT CHANGED
 *
 * This used to write its colours inline, on the stated grounds that its
 * call sites had no CSS in common: the Tools page enqueued no stylesheet
 * at all, and Settings and Import each scoped their own variables to their
 * own wrapper. That reasoning expired when Chrome::enqueue() gave all six
 * admin screens one shared stylesheet.
 *
 * Keeping the inline styles past that point cost real things. It meant a
 * second copy of the palette living in PHP, which had already drifted
 * twice. And it made the upsell the one component that could not adapt to
 * the surface it landed on - which broke visibly the moment the Settings
 * cards became coloured tiles, leaving a light-grey callout marooned on a
 * moss card. The classes below are defined once in admin.css, WITH their
 * on-a-tile variants, so the same call renders correctly on either ground
 * and this file no longer knows a single hex value.
 *
 * WHERE "GET PRO" GOES - ONE ANSWER, FILTERABLE, WITH A REAL DEFAULT
 *
 * https://turgorlabs.com/plugins/turgor-lms/ is the default destination for
 * every CTA below - the sales/info page for Turgor Exam Engine Pro, not the
 * license-VALIDATION endpoint (which is not somewhere you send a buyer).
 * Before this was set, upgradeUrl() returned '' and every CTA degraded to
 * plain text rather than a button that goes nowhere - that fallback still
 * exists (see cta()) for the day the filter below is used to point
 * somewhere unparseable, but it should not trigger in normal operation
 * anymore.
 *
 * Still a filter, not a constant, in a theme's functions.php or an
 * mu-plugin:
 *
 *     add_filter('turgee_lms_upgrade_url', fn () => 'https://example.com/pro');
 *
 * A filter rather than a constant because this plugin is a generic
 * product - a reseller, a bundle, or a translated site may each want to
 * point somewhere different, and none of them should have to edit a file
 * an update will overwrite.
 */
final class ProUpsell
{
    /**
     * Where every upgrade CTA in this plugin points, or '' for "nowhere
     * yet" - see the class docblock for the default and why it is a
     * filter.
     */
    /**
     * Whether Turgor Exam Engine Pro is installed and loaded, judged by the
     * constant its main file defines. Used to leave out settings only Pro
     * reads (partial marks, section time limits) rather than showing the
     * free plugin's users fields that change nothing for them.
     */
    public static function proActive(): bool
    {
        return (bool) apply_filters('turgee_lms_pro_active', defined('TURGEE_PRO_VERSION'));
    }

    public static function upgradeUrl(): string
    {
        $url = (string) apply_filters('turgee_lms_upgrade_url', 'https://turgorlabs.com/plugins/turgor-lms/');

        // esc_url_raw() rather than trusting the filter: this string ends
        // up in an href on an admin page, and a filter is somewhere a
        // theme or another plugin can write to. An unparseable or
        // javascript: value comes back '' and is treated as "not set",
        // which is the safe direction to fail in.
        return $url === '' ? '' : esc_url_raw($url);
    }

    /**
     * The upgrade call to action. Renders a real button when a
     * destination exists and a plain badge-and-label when one does not,
     * so a site with no configured URL shows an honest "this is a Pro
     * feature" rather than a button that 404s.
     *
     * @param string $label Button text. Defaults to the standard wording
     *                      so the CTA reads identically everywhere it
     *                      appears, which is the whole point of it living
     *                      in one method.
     */
    public static function cta(string $label = '', bool $primary = true): string
    {
        $label = $label !== '' ? $label : __('Get Turgor Exam Engine Pro', 'turgor-exam-engine');
        $url   = self::upgradeUrl();

        if ($url === '') {
            return sprintf('<span class="tg-cta-inert">%s</span>', esc_html($label));
        }

        return sprintf(
            '<a class="button %s" href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
            $primary ? 'button-primary' : '',
            esc_url($url),
            esc_html($label)
        );
    }
    /**
     * The small "Pro" pill alone - for sitting inline next to a heading or
     * a stat that already has its own surrounding layout, rather than
     * inside its own card. See callout() for the full block version.
     */
    public static function badge(): string
    {
        return sprintf(
            '<span class="tg-badge">%s</span>',
            esc_html__('Pro', 'turgor-exam-engine')
        );
    }

    /**
     * The "Free" counterpart to badge() - so "this line has no badge"
     * never has to be read as "this might be Pro". the site owner, reading the
     * Migration card on staging: "migration from learndash is not pro its
     * in free" - the copy already said so, but with only the Pro half
     * badged the unbadged line read as ambiguous at a glance.
     */
    public static function freeBadge(): string
    {
        return sprintf(
            '<span class="tg-badge tg-badge--free">%s</span>',
            esc_html__('Free', 'turgor-exam-engine')
        );
    }

    /**
     * A full replacement for a diagnostic panel, settings form, or import
     * action that only exists in Turgor Exam Engine Pro - a badge, what the
     * feature is, and one line on what it does. Never invents a benefit
     * beyond what $description says, the same "read from real state, not
     * marketing copy" rule Menu::renderHero()'s own docblock follows for
     * the stats above it.
     */
    public static function callout(string $title, string $description): string
    {
        return sprintf(
            '<div class="tg-upsell">'
                . '<div class="tg-upsell__head">%s <strong>%s</strong></div>'
                . '<p>%s</p>'
                . '</div>',
            self::badge(),
            esc_html($title),
            esc_html($description)
        );
    }

}
