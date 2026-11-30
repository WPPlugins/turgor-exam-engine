<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The tag allowlist for echoing markup this plugin built itself.
 *
 * Every piece of HTML this plugin assembles (admin page headers, icons,
 * callouts, builder rows, front-end widgets) escapes its own values as it
 * builds them. Echoing the finished string still goes through wp_kses()
 * with this list, so nothing reaches the page that is not on it: the
 * normal post-content tags, the form controls the admin screens and
 * course pages post with, and the SVG elements the bundled icons use.
 *
 *     echo wp_kses($html, Kses::allowed());
 *
 * The same goes for markup returned rather than echoed - a shortcode's
 * output or what a the_content filter appends - through Kses::html().
 */
final class Kses
{
    /** $html with everything not on the allowlist removed. */
    public static function html(string $html): string
    {
        // WordPress 7.2 rebuilds wp_kses() on the HTML API, and the new
        // parser stops at a <noscript>: everything from it to the end of the
        // string is dropped, closing tags included. The quiz player ends in
        // a <noscript> notice, so on 7.2 it lost the notice and its own
        // closing </div>, leaving the rest of the page inside it. Each
        // <noscript> is therefore taken out, its contents filtered on their
        // own, and put back; the markup around it is filtered as separate
        // pieces, which both parsers accept because neither closes a tag it
        // did not see open. 6.7 gives the same result as before.
        // https://make.wordpress.org/core/2026/10/07/progress-report-wp_kses/
        $parts = preg_split('#(<noscript\b[^>]*>.*?</noscript>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($parts === false || count($parts) === 1) {
            return wp_kses($html, self::allowed());
        }

        $out = '';

        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $out .= wp_kses($part, self::allowed());
                continue;
            }

            $inner = (string) preg_replace('#^<noscript\b[^>]*>|</noscript>$#i', '', $part);
            $out  .= '<noscript>' . wp_kses($inner, self::allowed()) . '</noscript>';
        }

        return $out;
    }

    /** @var array<string, array<string, bool>>|null */
    private static ?array $allowed = null;

    /**
     * @return array<string, array<string, bool>>
     */
    public static function allowed(): array
    {
        if (self::$allowed !== null) {
            return self::$allowed;
        }

        $allowed = wp_kses_allowed_html('post');

        $extra = [
            'form'     => ['action', 'method', 'enctype', 'novalidate', 'target', 'name', 'autocomplete'],
            'input'    => [
                'type', 'name', 'value', 'checked', 'disabled', 'readonly', 'placeholder', 'size',
                'min', 'max', 'step', 'required', 'minlength', 'maxlength', 'autocomplete', 'form',
                'pattern', 'inputmode', 'accept', 'list', 'spellcheck', 'autofocus',
            ],
            'button'   => ['type', 'name', 'value', 'disabled', 'form'],
            'select'   => ['name', 'multiple', 'disabled', 'required', 'size', 'form'],
            'option'   => ['value', 'selected', 'disabled', 'label'],
            'optgroup' => ['label', 'disabled'],
            'textarea' => [
                'name', 'rows', 'cols', 'placeholder', 'disabled', 'readonly', 'required', 'form', 'maxlength',
                'minlength', 'spellcheck', 'autocomplete',
            ],
            'label'    => ['for', 'form'],
            'fieldset' => ['disabled', 'name'],
            'legend'   => [],
            'output'   => ['for', 'name'],
            'progress' => ['value', 'max'],
            'details'  => ['open'],
            'datalist' => [],
            'summary'  => [],
            'noscript' => [],
            'time'     => ['datetime'],
            'canvas'   => ['width', 'height'],
            // The lesson video (Render\LessonVideoPlayer). The post list
            // already has <video> and <source>; these are what it lacks.
            'video'    => ['controls', 'preload', 'playsinline', 'poster', 'controlslist'],
            'source'   => ['src', 'type'],
            'track'    => ['kind', 'src', 'srclang', 'label', 'default'],
            'iframe'   => ['src', 'width', 'height', 'frameborder', 'allow', 'allowfullscreen', 'loading', 'referrerpolicy', 'sandbox'],
        ];

        $svgPresentation = [
            'fill', 'fill-opacity', 'fill-rule', 'clip-rule', 'stroke', 'stroke-width', 'stroke-linecap',
            'stroke-linejoin', 'stroke-opacity', 'stroke-dasharray', 'stroke-dashoffset',
            'stroke-miterlimit', 'opacity', 'transform', 'focusable',
        ];

        $svg = [
            'svg'            => ['xmlns', 'viewbox', 'width', 'height', 'preserveaspectratio'],
            'g'              => [],
            'path'           => ['d'],
            'circle'         => ['cx', 'cy', 'r'],
            'ellipse'        => ['cx', 'cy', 'rx', 'ry'],
            'rect'           => ['x', 'y', 'width', 'height', 'rx', 'ry'],
            'line'           => ['x1', 'y1', 'x2', 'y2'],
            'polyline'       => ['points'],
            'polygon'        => ['points'],
            'defs'           => [],
            'lineargradient' => ['x1', 'y1', 'x2', 'y2', 'gradientunits', 'gradienttransform'],
            'radialgradient' => ['cx', 'cy', 'r', 'fx', 'fy', 'gradientunits', 'gradienttransform'],
            'stop'           => ['offset', 'stop-color', 'stop-opacity'],
            'title'          => [],
        ];

        foreach ($svg as $tag => $attributes) {
            $extra[$tag] = array_merge($attributes, $svgPresentation);
        }

        $global = ['class', 'id', 'style', 'title', 'role', 'aria-hidden', 'aria-label', 'aria-labelledby',
            'aria-describedby', 'aria-expanded', 'aria-controls', 'aria-current', 'aria-live', 'aria-pressed',
            'aria-selected', 'aria-valuenow', 'aria-valuemin', 'aria-valuemax', 'aria-valuetext', 'aria-modal',
            'aria-haspopup', 'aria-invalid', 'aria-required', 'aria-disabled', 'aria-busy', 'aria-atomic',
            'tabindex', 'hidden', 'lang', 'dir', 'data-*'];

        foreach ($extra as $tag => $attributes) {
            $allowed[$tag] = array_merge($allowed[$tag] ?? [], array_fill_keys($attributes, true));
        }

        // On every tag, the post ones included: a progress bar is a <div>
        // with role="progressbar" and aria-valuenow, not a <progress>.
        foreach ($allowed as $tag => $attributes) {
            $allowed[$tag] = array_merge($attributes, array_fill_keys($global, true));
        }

        self::$allowed = $allowed;

        return $allowed;
    }
}
