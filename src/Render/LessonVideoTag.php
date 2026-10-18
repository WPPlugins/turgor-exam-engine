<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;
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

    private const TAG_PATTERN = '/\[turgee_video(?:\s+n\s*=\s*["\']?(\d+)["\']?)?\s*\/?\]/i';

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
        $n = self::number(is_array($atts) ? ($atts['n'] ?? '') : '');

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

        return (string) preg_replace_callback(
            self::TAG_PATTERN,
            static fn (array $m): string => self::slot(self::number($m[1] ?? '')),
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

    /** No number, or not a number, means video 1. */
    private static function number(string $value): int
    {
        $n = absint($value);

        return $n > 0 ? $n : 1;
    }
}
