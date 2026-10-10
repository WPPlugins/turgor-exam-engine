<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Assets;
use Turgor\LMS\Render\Icon;

/**
 * The two things every Turgor Exam Engine admin screen needs before it renders
 * anything of its own: the shared stylesheet, and the page header.
 *
 * WHY A CLASS RATHER THAN A LINE IN EACH PAGE
 *
 * There were six admin screens with four different header treatments -
 * Settings put its glyph in a soft tile, Quiz Settings had a bare <h1>,
 * Tools had a tile whose colour was hardcoded inline (and was still
 * wp-admin blue three palette changes later), and the overview had the
 * plugin's colour mark. Moving between them read as moving between
 * plugins. Two of the six enqueued no stylesheet at all, so a change to
 * the shared palette simply did not reach them.
 *
 * A page cannot get the header right and the stylesheet wrong from here:
 * header() is useless without the CSS, so enqueue() being a separate call
 * a page could forget is the failure this consolidates away. Both live
 * behind this one class, and adding a seventh screen means calling two
 * methods rather than re-deriving a house style from whichever page
 * happened to be open.
 *
 * THE HOOK SUFFIX CHECK IS THE CALLER'S JOB, NOT THIS CLASS'S
 *
 * enqueue() is unconditional on purpose. Every caller already runs inside
 * its own admin_enqueue_scripts callback that has established this is its
 * page - re-deriving that here would mean this class knowing all six page
 * slugs, which is precisely the coupling it exists to remove.
 */
final class Chrome
{
    public const HANDLE = 'turgee-admin';

    /**
     * The shared stylesheet. Call from a page's own
     * admin_enqueue_scripts callback, BEFORE enqueuing that page's own
     * sheet, and pass self::HANDLE as that sheet's dependency so the
     * cascade order is a declared fact rather than a coincidence of
     * enqueue order.
     */
    public static function enqueue(): void
    {
        // NOTHING OUTSIDE .tg-admin IS TOUCHED, DELIBERATELY. A previous
        // version added a tg-admin-dark body class and repainted
        // #wpcontent / #wpbody-content / #wpfooter so the whole canvas
        // went moss-dark. the site owner, on the result: "WHOLE PAGE IN DARK IS
        // NOT LOOKING GOOD, ONLY TILES IN COLOR WILL LOOK BETTER". The
        // colour now lives in .tg-tile - see admin.css - and this plugin
        // is back to styling only the markup it renders itself.
        wp_enqueue_style(
            self::HANDLE,
            Assets::url() . 'admin.css',
            [],
            Assets::version('admin.css')
        );
    }

    /**
     * The page header: an icon tile, the title, and one line saying what
     * the screen is for.
     *
     * @param string $icon     An icon in assets/icons/, e.g. 'gear'.
     *                         'brand-mark-color' is special-cased - it
     *                         brings its own colour, so it renders
     *                         without a tile behind it.
     * @param string $subtitle One sentence. Optional, but a page without
     *                         one usually means the explanation ended up
     *                         as a loose <p> that reads as the first
     *                         card's body copy instead.
     * @param string $actions  Ready-made markup for the right-hand side
     *                         (buttons, a link). Trusted - callers build
     *                         it from their own escaped strings.
     */
    public static function header(
        string $title,
        string $icon = 'gear',
        string $subtitle = '',
        string $actions = ''
    ): string {
        $isLogo = $icon === 'brand-mark-color';

        $out = '<div class="tg-admin__header">';

        $out .= Icon::html($icon, [
            'class'       => 'tg-admin__header-icon' . ($isLogo ? ' tg-admin__header-icon--logo' : ''),
            'aria-hidden' => 'true',
        ]);

        $out .= '<div class="tg-admin__header-text">';
        $out .= sprintf('<h1>%s</h1>', esc_html($title));

        if ($subtitle !== '') {
            $out .= sprintf('<p class="tg-admin__header-sub">%s</p>', esc_html($subtitle));
        }

        $out .= '</div>';

        if ($actions !== '') {
            $out .= sprintf('<div class="tg-admin__header-actions">%s</div>', $actions);
        }

        $out .= '</div>';

        // WHERE ADMIN NOTICES LAND, AND WHY THIS EMPTY ELEMENT IS LOAD-
        // BEARING. wp-admin's common.js relocates every .notice on the
        // page to sit directly after the first <h1> it finds - unless it
        // finds a .wp-header-end marker first, in which case notices go
        // there. Without it, an error notice was being injected INTO this
        // header, between the title and its own subtitle, which is
        // exactly how it looked on the live site.
        return $out . '<hr class="wp-header-end">';
    }
}
