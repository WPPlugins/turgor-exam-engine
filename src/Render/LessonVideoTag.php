<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Content\LessonVideoDisplay;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Read\LessonVideoReader;

/**
 * [turgee_video n="2"] - where in the lesson text video 2 goes.
 *
 * A lesson with several subtopics has a video for each, and each belongs
 * next to its own heading, not stacked above the lesson. The editor puts the
 * tag where the video should be; the lesson editor's "Lesson videos" box
 * shows each video's tag to copy. A video with no tag in the text still
 * shows - above the lesson, which is what LessonPage does with whatever was
 * not placed here.
 *
 * ON THE WEBSITE the tag becomes the player itself. It checks the reader may
 * open the lesson on its own, rather than trusting it is only ever reached
 * from a lesson page past the lock: a shortcode runs wherever the text is
 * rendered - an excerpt, a feed, a page builder preview - and its output is
 * a playable, possibly signed, URL.
 *
 * IN THE APP the tag becomes an empty placeholder,
 * <div class="lb-video-slot" data-lb-video="2"></div>, which the app's
 * lesson screen finds and draws its own native player over. The video
 * itself reaches the app through `videos` in lessons/{id}, behind that
 * route's permission callback. LessonReader switches this into that mode
 * while it renders the lesson for the app.
 */
final class LessonVideoTag
{
    public const SHORTCODE = 'turgee_video';

    // Any attributes, not only a straight-quoted n: a tag pasted from a word
    // processor arrives as n=”2″ or n=&#8221;2&#8243;, and a tag this missed
    // was later rendered outside app mode - to nothing, in a REST request -
    // so its video moved to the top of the lesson.
    private const TAG_PATTERN = '/\[turgee_video\b([^\]]*)\]/i';

    /** @var array<int, array<int, true>> Step id => the numbers drawn by a tag on this request. */
    private static array $placed = [];

    private static bool $forApp = false;

    public static function boot(): void
    {
        add_shortcode(self::SHORTCODE, [self::class, 'shortcode']);
    }

    /**
     * @param array<string, string>|string $atts
     */
    public static function shortcode($atts): string
    {
        $n = self::number(is_array($atts) ? (string) ($atts['n'] ?? $atts[0] ?? '') : '');

        // Videos switched off in Settings for where this is drawn: the tag
        // leaves nothing - not even the app's placeholder, which would hold
        // an empty 16:9 gap open.
        if (! (self::$forApp ? LessonVideoDisplay::inApp() : LessonVideoDisplay::onWebsite())) {
            return '';
        }

        if (self::$forApp) {
            return Kses::html(self::slot($n));
        }

        $stepId = (int) get_the_ID();

        if ($stepId <= 0 || ! in_array(get_post_type($stepId), Types::steps(), true)) {
            return '';
        }

        if (! CourseAccess::userCanReadStep(get_current_user_id(), $stepId)) {
            return '';
        }

        foreach (LessonVideoReader::forStudent($stepId) as $video) {
            if ($video['n'] === $n) {
                self::$placed[$stepId][$n] = true;

                return Kses::html(LessonVideoPlayer::html($stepId, $video));
            }
        }

        return '';
    }

    /**
     * The numbers a tag has already drawn on this lesson in this request.
     *
     * @return array<int, true>
     */
    public static function placed(int $stepId): array
    {
        return self::$placed[$stepId] ?? [];
    }

    /**
     * Renders $render with tags drawn as the app's placeholders, then turns
     * any tag still in the result - lesson text that never went through
     * do_shortcode - into a placeholder too.
     *
     * @param callable(): string $render
     */
    public static function forApp(callable $render): string
    {
        $previous     = self::$forApp;
        self::$forApp = true;

        try {
            $html = $render();
        } finally {
            self::$forApp = $previous;
        }

        $shown = LessonVideoDisplay::inApp();

        return (string) preg_replace_callback(
            self::TAG_PATTERN,
            static fn (array $m): string => $shown ? self::slot(self::number(self::attribute($m[1]))) : '',
            $html
        );
    }

    /** The n="..." value in a tag's attribute text, whatever its quotes. */
    private static function attribute(string $atts): string
    {
        $atts = html_entity_decode($atts, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if (preg_match('/\bn\s*=\s*\D{0,3}?(\d+)/iu', $atts, $m) === 1) {
            return $m[1];
        }

        // [turgee_video 2], as the shortcode itself reads it.
        return preg_match('/^\s*(\d+)\s*\/?\s*$/', $atts, $m) === 1 ? $m[1] : '';
    }

    /**
     * The video numbers tagged in this text, in order, each once - for the
     * lesson editor's check of tags against videos.
     *
     * @return int[]
     */
    public static function numbersIn(string $text): array
    {
        if (preg_match_all(self::TAG_PATTERN, $text, $matches) === 0) {
            return [];
        }

        return array_values(array_unique(array_map(
            static fn (string $atts): int => self::number(self::attribute($atts)),
            $matches[1]
        )));
    }

    /**
     * $html with every app placeholder for a video not in $numbers removed.
     *
     * A tag whose video was deleted, or whose address cannot play (a CDN
     * path without video hosting), would otherwise leave an empty slot -
     * and the app holds a slot open as a blank 16:9 box.
     *
     * @param int[] $numbers The videos the lesson actually has.
     */
    public static function withoutEmptySlots(string $html, array $numbers): string
    {
        return (string) preg_replace_callback(
            '#<div class="lb-video-slot" data-lb-video="(\d+)"></div>#',
            static fn (array $m): string => in_array((int) $m[1], $numbers, true) ? $m[0] : '',
            $html
        );
    }

    public static function slot(int $n): string
    {
        return '<div class="lb-video-slot" data-lb-video="' . esc_attr((string) $n) . '"></div>';
    }

    /** For tests: forget what earlier renders placed. */
    public static function reset(): void
    {
        self::$placed = [];
        self::$forApp = false;
    }

    /**
     * No number, or not a number, means video 1. Curly quotes or their
     * entities around the number (”2″, &#8221;2&#8243;) are not part of it.
     */
    private static function number(string $value): int
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $n     = preg_match('/\d+/', $value, $m) === 1 ? absint($m[0]) : 0;

        return $n > 0 ? $n : 1;
    }
}
