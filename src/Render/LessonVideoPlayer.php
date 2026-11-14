<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Assets;
use Turgor\LMS\Read\LessonVideoEmbed;

/**
 * A lesson video on the website: the browser's own <video> player, with
 * the chapter list underneath and a speed menu - no player plugin.
 *
 * Drawn wherever the lesson text has the video's [turgee_video n="2"] tag
 * (Render\LessonVideoTag), or above the lesson for a video with no tag.
 *
 * A YouTube or Vimeo link is a web page, not a file, so it gets that
 * site's player instead, loaded only when pressed - see embed().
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

        /**
         * Fires as a video's player is drawn, for an add-on that needs its
         * own script on a page with a video (Turgor Exam Engine Pro's
         * caption and resume features). Nothing of the video is passed that
         * the lesson page does not already show the reader.
         *
         * @param int   $stepId
         * @param array $video  As LessonVideoReader::forStudent() returns it.
         */
        do_action('turgee_lesson_video_rendered', $stepId, $video);

        $embed = LessonVideoEmbed::parse($video['url']);

        $html  = '<figure class="tg-video' . ($embed !== null ? ' tg-video--embed' : '') . '" data-tg-video data-tg-step="' . (int) $stepId . '" data-tg-video-n="' . (int) $video['n'] . '">';
        if ($video['title'] !== null) {
            $html .= '<figcaption class="tg-video__caption">' . esc_html($video['title']) . '</figcaption>';
        }

        if ($embed !== null) {
            return $html . self::embed($embed, $video) . self::chapters($video) . '</figure>';
        }

        $poster = $video['poster'] !== null ? ' poster="' . esc_url($video['poster']) . '"' : '';
        $type   = self::mimeType($video['url']);

        $html .= '<div class="tg-video__frame">';
        $html .= '<video controls preload="metadata" playsinline controlslist="nodownload"' . $poster . '>';
        $html .= '<source src="' . esc_url($video['url']) . '"' . ($type !== '' ? ' type="' . esc_attr($type) . '"' : '') . '>';
        foreach (self::tracks($stepId, $video) as $track) {
            $html .= '<track kind="captions" src="' . esc_url($track['src']) . '" label="' . esc_attr($track['label']) . '"'
                . ($track['srclang'] !== '' ? ' srclang="' . esc_attr($track['srclang']) . '"' : '')
                . ($track['default'] ? ' default' : '') . '>';
        }
        $html .= esc_html__('Your browser cannot play this video.', 'turgor-exam-engine');
        $html .= '</video></div>';

        $html .= '<div class="tg-video__bar">';
        $html .= '<label class="tg-video__speed">' . esc_html__('Speed', 'turgor-exam-engine') . ' <select data-tg-video-speed>';
        foreach (['0.75', '1', '1.25', '1.5', '2'] as $speed) {
            $html .= '<option value="' . esc_attr($speed) . '"' . selected($speed, '1', false) . '>' . esc_html($speed . 'x') . '</option>';
        }
        $html .= '</select></label>';
        $html .= '</div>';

        return $html . self::chapters($video) . '</figure>';
    }

    /**
     * A YouTube or Vimeo video: a link to it that the script turns into the
     * provider's player when pressed. NOTHING LOADS FROM THE PROVIDER BEFORE
     * THAT - no iframe, no thumbnail - so a lesson page sets no third-party
     * cookie on a student who never plays it. With scripts off the link
     * opens the video on the provider's site.
     *
     * @param array{provider:string, id:string, hash:?string} $embed
     * @param array $video
     */
    private static function embed(array $embed, array $video): string
    {
        $name = LessonVideoEmbed::providerName($embed['provider']);

        $html  = '<div class="tg-video__frame">';
        $html .= '<a class="tg-video__embed" href="' . esc_url(LessonVideoEmbed::watchUrl($embed)) . '" target="_blank" rel="noopener"'
            . ' data-tg-video-embed="' . esc_url(LessonVideoEmbed::embedUrl($embed)) . '"'
            . ' data-tg-video-provider="' . esc_attr($embed['provider']) . '"'
            . ' data-tg-video-label="' . esc_attr($video['title'] ?? $name) . '">';
        if ($video['poster'] !== null) {
            $html .= '<img class="tg-video__poster" src="' . esc_url($video['poster']) . '" alt="" loading="lazy">';
        }
        $html .= '<span class="tg-video__play" aria-hidden="true"></span>';
        $html .= '<span class="tg-video__embed-note">' . esc_html(sprintf(
            /* translators: %s: YouTube or Vimeo */
            __('Play video (loads from %s)', 'turgor-exam-engine'),
            $name
        )) . '</span>';
        $html .= '</a></div>';

        return $html;
    }

    /** @param array $video */
    private static function chapters(array $video): string
    {
        if ($video['chapters'] === []) {
            return '';
        }

        $html = '<ol class="tg-video__chapters" aria-label="' . esc_attr__('Chapters', 'turgor-exam-engine') . '">';
        foreach ($video['chapters'] as $chapter) {
            $start = (int) $chapter['start'];
            $html .= '<li><button type="button" data-tg-video-start="' . $start . '">'
                . '<span class="tg-video__time">' . esc_html(self::time($start)) . '</span> '
                . '<span class="tg-video__title">' . esc_html((string) $chapter['title']) . '</span>'
                . '</button></li>';
        }

        return $html . '</ol>';
    }

    /**
     * The <source> type from the file's extension. Unknown (a signed CDN
     * address with none) is left out, so the browser sniffs the file
     * rather than refusing a type it was wrongly told. A .mov is usually
     * H.264 and plays as MP4; declared as video/quicktime most browsers
     * would skip it.
     */
    private static function mimeType(string $url): string
    {
        $path = strtolower((string) wp_parse_url($url, PHP_URL_PATH));
        $ext  = pathinfo($path, PATHINFO_EXTENSION);

        return [
            'mp4'  => 'video/mp4',
            'm4v'  => 'video/mp4',
            'mov'  => 'video/mp4',
            'webm' => 'video/webm',
            'ogv'  => 'video/ogg',
            'ogg'  => 'video/ogg',
        ][$ext] ?? '';
    }

    /**
     * Caption files for this video, from `turgee_lesson_video_tracks`
     * (none on the free plugin alone): [{src, label, srclang?, default?}].
     * Only http(s) src is kept; the player draws each as a captions <track>.
     *
     * @param array $video
     * @return array<int, array{src:string, label:string, srclang:string, default:bool}>
     */
    private static function tracks(int $stepId, array $video): array
    {
        $given  = apply_filters('turgee_lesson_video_tracks', [], $stepId, $video);
        $tracks = [];

        foreach (is_array($given) ? $given : [] as $track) {
            $src = is_array($track) ? esc_url_raw((string) ($track['src'] ?? ''), ['http', 'https']) : '';

            if ($src === '') {
                continue;
            }

            $tracks[] = [
                'src'     => $src,
                'label'   => (string) ($track['label'] ?? '') !== '' ? (string) $track['label'] : __('Captions', 'turgor-exam-engine'),
                'srclang' => preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', (string) ($track['srclang'] ?? '')) === 1 ? (string) $track['srclang'] : '',
                'default' => ! empty($track['default']),
            ];
        }

        return $tracks;
    }

    private static function time(int $seconds): string
    {
        return $seconds >= 3600
            ? sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60)
            : sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }
}
