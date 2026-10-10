<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Turns a lesson video's stored source into a URL a student can play.
 *
 * WHAT A SOURCE CAN BE
 *
 *   https://site/wp-content/uploads/a.mp4   a full URL - used as it is
 *   /videos/lac_operon.mp4                  a path on a video CDN - only
 *                                           playable once something signs
 *                                           it (below)
 *
 * SIGNING IS NOT HERE. A paid video on a CDN that hands files out only with
 * a signed, expiring link (Bunny CDN's token authentication) needs that
 * CDN's account, key and signing scheme - a hosting service, which is a Turgor
 * Exam Engine Pro feature ("Video hosting"). This plugin asks for the URL
 * through `turgee_lesson_video_url` and Pro answers it. With nothing
 * answering, a full URL plays as it is, and a bare path has nowhere to be
 * played from and comes back null - the lesson then has no video rather than
 * a broken one, and the lesson editor says why.
 */
final class LessonVideoUrls
{
    public static function playable(string $source, int $stepId = 0, int $position = 1): ?string
    {
        $source = trim($source);

        if ($source === '') {
            return null;
        }

        /**
         * Filters the URL a student is given for a lesson video.
         *
         * Turgor Exam Engine Pro's video hosting answers this with a signed,
         * expiring CDN link. Only reached once the reader has been allowed
         * to open the lesson - see LessonVideoReader.
         *
         * @param string|null $url      Null to leave the source as it is.
         * @param string      $source   What the lesson editor entered.
         * @param int         $stepId   The lesson or topic.
         * @param int         $position The video's number in that lesson.
         */
        $url = apply_filters('turgee_lesson_video_url', null, $source, $stepId, $position);

        return self::httpUrl(is_string($url) ? $url : $source);
    }

    private static function httpUrl(string $url): ?string
    {
        $parts = wp_parse_url($url);

        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])) {
            return null;
        }

        return $url;
    }
}
