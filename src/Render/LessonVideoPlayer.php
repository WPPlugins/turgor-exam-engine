<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Assets;

/**
 * A lesson video on the website: the browser's own <video> player, with
 * the chapter list underneath and a speed menu - no player plugin.
 *
 * Drawn wherever the lesson text has the video's [turgee_video n="2"] tag
 * (Render\LessonVideoTag), or above the lesson for a video with no tag.
 *
 * The same behaviour as the Android app where it costs a few lines of
 * script (assets/lesson-video.js): the speed is remembered across videos,
 * the position is remembered per video and restarts from the beginning once
 * the video was all but finished, the chapter the video is in is
 * highlighted, and starting one video pauses any other on the page. Those live in the browser's localStorage, so they are per
 * device, like the app's.
 *
 * preload="metadata": the page fetches the first few kilobytes for the
 * length and the first frame, not the video. controlslist="nodownload" takes
 * the browser's own Download item out of the controls; it is a deterrent,
 * not protection - the signed URL's expiry is what limits sharing.
 */
final class LessonVideoPlayer
{
    public const HANDLE = 'turgee-lesson-video';

    /**
     * @param array{n:int, title:?string, url:string, poster:?string, duration:?int, chapters:array<int, array{title:string, start:int}>} $video
     */
    public static function html(int $stepId, array $video): string
    {
        wp_enqueue_style(self::HANDLE, Assets::url() . 'lesson-video.css', [], Assets::version('lesson-video.css'));
        wp_enqueue_script(self::HANDLE, Assets::url() . 'lesson-video.js', [], Assets::version('lesson-video.js'), true);

        $poster = $video['poster'] !== null ? ' poster="' . esc_url($video['poster']) . '"' : '';

        $html  = '<figure class="tg-video" data-tg-video data-tg-step="' . (int) $stepId . '" data-tg-video-n="' . (int) $video['n'] . '">';
        if ($video['title'] !== null) {
            $html .= '<figcaption class="tg-video__caption">' . esc_html($video['title']) . '</figcaption>';
        }
        $html .= '<div class="tg-video__frame">';
        $html .= '<video controls preload="metadata" playsinline controlslist="nodownload"' . $poster . '>';
        $html .= '<source src="' . esc_url($video['url']) . '" type="video/mp4">';
        $html .= esc_html__('Your browser cannot play this video.', 'turgor-exam-engine');
        $html .= '</video></div>';

        $html .= '<div class="tg-video__bar">';
        $html .= '<label class="tg-video__speed">' . esc_html__('Speed', 'turgor-exam-engine') . ' <select data-tg-video-speed>';
        foreach (['0.75', '1', '1.25', '1.5', '2'] as $speed) {
            $html .= '<option value="' . esc_attr($speed) . '"' . selected($speed, '1', false) . '>' . esc_html($speed . 'x') . '</option>';
        }
        $html .= '</select></label>';
        $html .= '</div>';

        if ($video['chapters'] !== []) {
            $html .= '<ol class="tg-video__chapters" aria-label="' . esc_attr__('Chapters', 'turgor-exam-engine') . '">';
            foreach ($video['chapters'] as $chapter) {
                $start  = (int) $chapter['start'];
                $html  .= '<li><button type="button" data-tg-video-start="' . $start . '">'
                    . '<span class="tg-video__time">' . esc_html(self::time($start)) . '</span> '
                    . '<span class="tg-video__title">' . esc_html((string) $chapter['title']) . '</span>'
                    . '</button></li>';
            }
            $html .= '</ol>';
        }

        return $html . '</figure>';
    }

    private static function time(int $seconds): string
    {
        return $seconds >= 3600
            ? sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60)
            : sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }
}
