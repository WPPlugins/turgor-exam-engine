<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Recognises a lesson video address that is a YouTube or Vimeo page rather
 * than a video file, and gives the addresses to embed or open it.
 *
 * WHY. The lesson player is the browser's own <video>, which plays a file
 * (an MP4). A YouTube or Vimeo link is a web page: put in a <video> it
 * gives a black box that never plays, and nothing told the editor why. A
 * website-only site is the likeliest to paste one, so these now play in
 * the provider's own player instead - see Render\LessonVideoPlayer.
 *
 * Recognised:
 *
 *   youtube.com/watch?v=ID, youtu.be/ID, youtube.com/embed|shorts|live|v/ID,
 *   youtube-nocookie.com/embed/ID, m. and music. YouTube hosts
 *   vimeo.com/123, vimeo.com/123/abcdef (unlisted), vimeo.com/channels/x/123,
 *   vimeo.com/groups/x/videos/123, player.vimeo.com/video/123?h=abcdef
 *
 * Anything else is not an embed (null): a file, a CDN path, or a page this
 * does not know.
 */
final class LessonVideoEmbed
{
    public const YOUTUBE = 'youtube';
    public const VIMEO   = 'vimeo';

    /**
     * @return array{provider:string, id:string, hash:?string}|null
     */
    public static function parse(string $url): ?array
    {
        $parts = wp_parse_url(trim($url));

        if (! is_array($parts) || empty($parts['host'])) {
            return null;
        }

        $host = strtolower((string) preg_replace('/^(www|m|music)\./', '', strtolower($parts['host'])));
        $path = (string) ($parts['path'] ?? '');
        $query = [];
        parse_str((string) ($parts['query'] ?? ''), $query);

        if (in_array($host, ['youtube.com', 'youtube-nocookie.com', 'youtu.be'], true)) {
            $id = null;

            if ($host === 'youtu.be') {
                $id = explode('/', ltrim($path, '/'))[0];
            } elseif (preg_match('#^/(?:embed|shorts|live|v)/([^/?]+)#', $path, $m) === 1) {
                $id = $m[1];
            } elseif ($path === '/watch' && isset($query['v']) && is_string($query['v'])) {
                $id = $query['v'];
            }

            return is_string($id) && preg_match('/^[A-Za-z0-9_-]{11}$/', $id) === 1
                ? ['provider' => self::YOUTUBE, 'id' => $id, 'hash' => null]
                : null;
        }

        if ($host === 'vimeo.com' || $host === 'player.vimeo.com') {
            $pattern = $host === 'player.vimeo.com'
                ? '#^/video/(\d+)(?:/([0-9a-f]+))?/?$#i'
                : '#^/(?:channels/[^/]+/|groups/[^/]+/videos/)?(\d+)(?:/([0-9a-f]+))?/?$#i';

            if (preg_match($pattern, $path, $m) !== 1) {
                return null;
            }

            $hash = $m[2] ?? '';

            if ($hash === '' && isset($query['h']) && is_string($query['h']) && preg_match('/^[0-9a-f]+$/i', $query['h']) === 1) {
                $hash = $query['h'];
            }

            return ['provider' => self::VIMEO, 'id' => $m[1], 'hash' => $hash !== '' ? strtolower($hash) : null];
        }

        return null;
    }

    /**
     * The player address: youtube-nocookie.com for YouTube, and Vimeo with
     * do-not-track, so nothing is stored on the student's device until they
     * press play.
     *
     * @param array{provider:string, id:string, hash:?string} $embed
     */
    public static function embedUrl(array $embed): string
    {
        if ($embed['provider'] === self::YOUTUBE) {
            return 'https://www.youtube-nocookie.com/embed/' . rawurlencode($embed['id']) . '?rel=0';
        }

        return 'https://player.vimeo.com/video/' . rawurlencode($embed['id'])
            . '?dnt=1' . ($embed['hash'] !== null ? '&h=' . rawurlencode($embed['hash']) : '');
    }

    /**
     * The video's own page, for the link shown before the player loads and
     * when scripts are off.
     *
     * @param array{provider:string, id:string, hash:?string} $embed
     */
    public static function watchUrl(array $embed): string
    {
        if ($embed['provider'] === self::YOUTUBE) {
            return 'https://www.youtube.com/watch?v=' . rawurlencode($embed['id']);
        }

        return 'https://vimeo.com/' . rawurlencode($embed['id']) . ($embed['hash'] !== null ? '/' . rawurlencode($embed['hash']) : '');
    }

    public static function providerName(string $provider): string
    {
        return $provider === self::YOUTUBE ? 'YouTube' : 'Vimeo';
    }

    /**
     * Whether a full URL that is not an embed looks like a video file, by
     * its extension. A signed CDN address may have none, so this only
     * drives an editor's warning, never what a student gets.
     */
    public static function looksLikeFile(string $url): bool
    {
        $path = (string) wp_parse_url($url, PHP_URL_PATH);

        return preg_match('/\.(mp4|m4v|webm|mov|ogv|ogg)$/i', $path) === 1;
    }
}
