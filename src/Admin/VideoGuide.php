<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

use Turgor\LMS\Assets;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The "how to use the plugin" video on the overview page.
 *
 * CLICK TO PLAY. Nothing is requested from YouTube until the admin presses
 * the button - no iframe, no thumbnail, no script - so opening the page still
 * makes no outside request. The click swaps the card for a
 * youtube-nocookie.com player.
 */
final class VideoGuide
{
    public const HANDLE = 'turgee-video-guide';

    public const VIDEO_ID = 'yb5U5vdabQY';

    public static function enqueue(): void
    {
        wp_enqueue_script(
            self::HANDLE,
            Assets::url() . 'video-guide.js',
            [],
            Assets::version('video-guide.js'),
            true
        );
    }

    public static function render(): void
    {
        printf(
            '<div class="tg-videoguide" data-video-id="%1$s"><div class="tg-videoguide__text"><h2>%2$s</h2><p>%3$s</p></div><button type="button" class="button button-primary tg-videoguide__play">%4$s</button><p class="tg-videoguide__note">%5$s</p></div>',
            esc_attr(self::VIDEO_ID),
            esc_html__('Video guide: how to use Turgor Exam Engine', 'turgor-exam-engine'),
            esc_html__('A full walk-through: courses, question bank, quizzes, results and student pages.', 'turgor-exam-engine'),
            esc_html__('Play video', 'turgor-exam-engine'),
            esc_html__('The video loads from YouTube only when you press play.', 'turgor-exam-engine')
        );
    }
}
