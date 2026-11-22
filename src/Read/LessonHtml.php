<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The lesson content pipeline, moved out of lb-app-api.php.
 *
 * WHAT IS ACTUALLY BEING REPLACED HERE, AND WHAT IS NOT
 *
 * `lb_get_lesson_detail()` is the last dependency that BLOCKS a route, and it
 * is worth being precise about what it depends on. It is not LearnDash: the
 * LearnDash calls in it are all guarded by function_exists and only record
 * activity, so the content comes back either way. What it depends on is
 * Elementor - and Elementor is not going anywhere.
 *
 * So this does NOT reimplement Elementor's renderer. It calls
 * get_builder_content_for_display() exactly as the legacy does. The dependency
 * being removed is on lb-app-api.php, a file that is not in any repository and
 * is edited over cPanel, which is the whole reason the route can only be
 * claimed conditionally today.
 *
 * WHY THE HELPERS ARE PORTED RATHER THAN REWRITTEN
 *
 * Every one of them is scar tissue. The docblocks in the original record
 * specific confirmed failures - a chapter's h2 rendering blue instead of
 * purple, an orange hero background vanishing while its subtitle colour
 * survived, headings coming out white-on-invisible, SVG diagrams emptied by
 * wpautop, a rule that was a no-op for months because it targeted a class name
 * that never existed in the markup. Three of those were fixed, reverted, and
 * fixed differently.
 *
 * Rewriting that from first principles would re-earn every one of those bugs.
 * The logic is carried across as-is, with the reasoning kept, and the tests
 * below pin the behaviours those fixes bought.
 *
 * THE ONE DELIBERATE CHANGE
 *
 * The original calls remove_shortcode('h5p') and never puts it back, so every
 * later render in the same request loses H5P. Harmless in a REST request that
 * does nothing else; not harmless as a permanent global mutation in a plugin
 * that will grow. The handler is restored afterwards - see renderShortcodes().
 */
final class LessonHtml
{
    /**
     * Strips leftover full-HTML-document wrapper tags from lesson content.
     *
     * Lesson content is authored as multiple "chapters" pasted back-to-back
     * into one Elementor HTML block, and each chapter was written as if it were
     * its own complete document: <!DOCTYPE html><html><head>...<style>...
     * </style></head><body>...</body></html>. Left in place, these corrupt
     * wpautop()'s paragraph boundaries between chapters - it merges the closing
     * tags of one and the opening tags of the next into a single broken <p> -
     * and can cause page-wide horizontal overflow.
     *
     * Only the <style> block and the chapter markup inside <body> are needed,
     * so everything else goes and those two are left untouched.
     */
    public static function stripDocumentWrappers(string $content): string
    {
        foreach ([
            '/<!DOCTYPE[^>]*>/i',
            '/<html\b[^>]*>/i',
            '/<\/html\s*>/i',
            '/<head\b[^>]*>/i',
            '/<\/head\s*>/i',
            '/<meta\b[^>]*>/i',
            '/<title\b[^>]*>.*?<\/title>/is',
            '/<body\b[^>]*>/i',
            '/<\/body\s*>/i',
        ] as $pattern) {
            $content = (string) preg_replace($pattern, '', $content);
        }

        return $content;
    }

    /**
     * Scopes each chapter's <style> block to that chapter's own content.
     *
     * Chapters are concatenated, so every chapter's CSS applies to the whole
     * page. A chapter writing an unscoped `.tg-card h2 { background: #1976d2 }`
     * has the same specificity as an earlier chapter's `.tg-card-purple h2`,
     * appears later, and silently wins for every h2 on the page. That was
     * confirmed as the cause of one chapter's heading rendering blue instead of
     * purple. Wrapping each chapter in a uniquely-ID'd div and prefixing its
     * own selectors with that ID makes a chapter's CSS affect only itself.
     *
     * FOUR THINGS THAT LOOK LIKE THEY COULD BE SIMPLIFIED AND CANNOT
     *
     * `:root` is REMAPPED, not prefixed. `:root` only matches <html>, so
     * `#tg-chN :root` can never match anything. Chapters declare their palette
     * as custom properties in `:root` and consume them via var(); if those
     * declarations never apply, every var() reference resolves to nothing and
     * only the declarations that use it are dropped - which is why one chapter
     * lost its hero background while its subtitle colour still rendered.
     *
     * var() is RESOLVED IN PHP, before scoping. Even with the remap above, the
     * title-card gradient was confirmed still not rendering in the app's
     * WebView. Rather than depend on custom-property inheritance surviving
     * wpautop and the wrapper div, the literal value is substituted here and
     * the WebView never resolves a property at all. The remap stays as a
     * fallback for anything the substitution misses.
     *
     * Heading rules are DROPPED. This was dropped, then restored, then dropped
     * again, and the second drop is the one that stuck: scoping does prevent
     * the original collision, but letting heading rules through surfaced a
     * worse failure - a chapter setting `color` and not `background-color`
     * out-specifies the app's global override for the one property it sets and
     * leaves the heading half-styled. Confirmed as white text on an almost
     * invisible background. `.tg-main-title-card` is the exception, and its
     * own accent colour is restored by the companion rule instead.
     *
     * The companion rule is APPENDED RAW, after scoping, so it is not scoped
     * twice. It exists because the author's own `.tg-card-chN h2` selector may
     * not survive wpautop and the heading auto-sorter intact, and this one
     * always emits a single complete declaration that cannot half-apply.
     */
    public static function scopeChapterStyles(string $content): string
    {
        $parts = preg_split(
            '/(<style\b[^>]*>.*?<\/style>)/is',
            $content,
            -1,
            PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY
        );

        if ($parts === false) {
            return $content;
        }

        $output  = '';
        $chapter = 0;
        $count   = count($parts);

        for ($i = 0; $i < $count; $i++) {
            $part = $parts[$i];

            if (preg_match('/^<style\b/i', $part) !== 1) {
                $output .= $part;
                continue;
            }

            $body = '';

            if ($i + 1 < $count && preg_match('/^<style\b/i', $parts[$i + 1]) !== 1) {
                $body = $parts[$i + 1];
                $i++;
            }

            $scopeId = 'tg-ch' . $chapter;
            $chapter++;

            $scoped = (string) preg_replace_callback(
                '/(<style\b[^>]*>)(.*?)(<\/style>)/is',
                static fn (array $m): string => $m[1] . self::scopeCss($m[2], $scopeId) . $m[3],
                $part
            );

            $output .= $scoped . '<div id="' . $scopeId . '">' . $body . '</div>';
        }

        return $output;
    }

    private static function scopeCss(string $css, string $scopeId): string
    {
        $accent = null;

        if (preg_match('/:root\s*\{([^}]*)\}/is', $css, $rootMatch) === 1) {
            $vars = [];

            if (preg_match_all('/(--[\w-]+)\s*:\s*([^;]+);/i', $rootMatch[1], $found, PREG_SET_ORDER) > 0) {
                foreach ($found as $var) {
                    $vars[$var[1]] = trim($var[2]);
                }
            }

            foreach ($vars as $name => $value) {
                // Deliberately only the bare `--chN`, not `--ch1-soft` or
                // `--ch1-dark`: those are other accents within the chapter,
                // not its heading colour.
                if (preg_match('/^--ch\d+$/i', $name) === 1) {
                    $accent = $value;
                    break;
                }
            }

            if ($vars !== []) {
                // Twice, so a variable whose value references another variable
                // resolves too.
                for ($pass = 0; $pass < 2; $pass++) {
                    $css = (string) preg_replace_callback(
                        '/var\(\s*(--[\w-]+)\s*\)/i',
                        static fn (array $m): string => $vars[$m[1]] ?? $m[0],
                        $css
                    );
                }
            }
        }

        // Whole rulesets, not just selectors, so a heading rule can be dropped
        // entirely rather than merely left unscoped.
        $css = (string) preg_replace_callback(
            '/([^{}]+)\{([^{}]*)\}/s',
            static function (array $rule) use ($scopeId): string {
                $kept = [];

                foreach (explode(',', $rule[1]) as $selector) {
                    $selector = trim($selector);

                    if ($selector === '') {
                        continue;
                    }

                    $isTitleCard = preg_match('/(?:^|[\s>+~])\.tg-main-title-card\b/i', $selector) === 1;

                    if (! $isTitleCard && preg_match('/(?:^|\s)h[1-6](?:[:.][\w-]+)*\s*$/i', $selector) === 1) {
                        continue;
                    }

                    if (preg_match('/^:root$/i', $selector) === 1) {
                        $kept[] = '#' . $scopeId;
                        continue;
                    }

                    $kept[] = '#' . $scopeId . ' ' . $selector;
                }

                return $kept === [] ? '' : implode(', ', $kept) . '{' . $rule[2] . '}';
            },
            $css
        );

        if ($accent !== null) {
            $css .= '#' . $scopeId . ' h2{background-color:' . $accent . ' !important;}';
        }

        return $css;
    }

    /**
     * wpautop() and do_shortcode(), with SVG protected from both.
     *
     * wpautop only shields <script> and <style> from its "every bare line break
     * becomes a <br />" pass. SVG's one-element-per-line markup is not shielded,
     * so <br /> tags were being injected into the middle of each diagram, which
     * breaks HTML5's foreign-content parsing rules and empties or corrupts it.
     * The SVGs are swapped out for plain-text placeholders first and the
     * untouched originals swapped back afterwards.
     */
    public static function autop(string $content): string
    {
        $svgs = [];

        $content = (string) preg_replace_callback(
            '/<svg\b.*?<\/svg>/is',
            static function (array $m) use (&$svgs): string {
                $key = 'LBSVGPLACEHOLDER' . count($svgs) . 'LBSVGPLACEHOLDER';
                $svgs[$key] = $m[0];

                return $key;
            },
            $content
        );

        // A block lesson (the block editor's, or Course Studio's) is already
        // finished HTML, as WordPress itself treats it: the_content skips
        // wpautop for content with blocks. Run over it, wpautop wrapped each
        // block comment in a <p> of its own and left a </p> inside lists
        // and columns where no <p> was open. The comments are dropped, as
        // the website drops them, and nothing else changes.
        if (has_blocks($content)) {
            return strtr(self::renderShortcodes(self::withoutBlockComments($content)), $svgs);
        }

        return strtr(self::renderShortcodes(wpautop($content)), $svgs);
    }

    /**
     * The HTML of a block lesson without its block delimiters
     * (`<!-- wp:name {"attrs"} -->`, `<!-- /wp:name -->`, `<!-- wp:name /-->`).
     * WordPress escapes < and > inside the attributes' JSON, so a delimiter
     * ends at its first `-->`. Other HTML comments are left alone.
     */
    public static function withoutBlockComments(string $content): string
    {
        return (string) preg_replace('/<!--\s+\/?wp:.*?-->\n?/s', '', $content);
    }

    /**
     * do_shortcode(), without leaving the shortcode registry mutated.
     *
     * The original removes the `h5p` handler before this point and never
     * restores it, so anything rendering H5P later in the same request gets
     * nothing. That is invisible in a REST request that does nothing else and
     * is a trap in a plugin that will grow, so the handler is put back.
     *
     * The removal itself is kept because it is load-bearing: an `[h5p]` written
     * in a form the iframe rewrite does not match would otherwise be rendered
     * by H5P's own handler into markup the app cannot find slides in.
     */
    private static function renderShortcodes(string $content): string
    {
        global $shortcode_tags;

        $h5p = $shortcode_tags['h5p'] ?? null;

        if ($h5p !== null) {
            unset($shortcode_tags['h5p']);
        }

        try {
            return do_shortcode($content);
        } finally {
            if ($h5p !== null) {
                $shortcode_tags['h5p'] = $h5p;
            }
        }
    }

    /**
     * Rewrites heading levels from the author's own numbering.
     *
     * "1.1.1 Something" becomes an h4, "1.1 Something" an h3, "1. Something" or
     * "Chapter 4: Something" an h2. Anything unnumbered is left exactly as it
     * is, which matters - the app's global heading CSS is what styles these,
     * and forcing a level on an unnumbered heading would restyle prose.
     */
    public static function sortHeadings(string $html): string
    {
        return (string) preg_replace_callback(
            '/<h[1-6][^>]*>(.*?)<\/h[1-6]>/is',
            static function (array $m): string {
                $inner = $m[1];
                $text  = wp_strip_all_tags($inner);

                if (preg_match('/^\d+\.\d+\.\d+\.?\s/', $text) === 1) {
                    return '<h4>' . $inner . '</h4>';
                }

                if (preg_match('/^\d+\.\d+\.?\s/', $text) === 1) {
                    return '<h3>' . $inner . '</h3>';
                }

                if (preg_match('/^\d+\.\s/', $text) === 1
                    || preg_match('/^Chapter\s\d+:/i', $text) === 1) {
                    return '<h2>' . $inner . '</h2>';
                }

                return $m[0];
            },
            $html
        );
    }
}
