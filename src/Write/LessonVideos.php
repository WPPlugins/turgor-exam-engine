<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Sets or removes a lesson's (or topic's) videos - turgee_lesson_videos.
 *
 * Everything that reaches the table goes through here, so everything that
 * reads it can trust its shape: a number that never changes once given, a
 * non-empty source, a poster that is a URL or nothing, a positive length or
 * nothing, and chapters as an ordered JSON list of {title, start} with start
 * in whole seconds.
 */
final class LessonVideos
{
    /** Chapters beyond this are ignored - a video is minutes long, not a film. */
    public const MAX_CHAPTERS = 60;

    /** Videos beyond this on one lesson are ignored. */
    public const MAX_VIDEOS = 30;

    /**
     * Replaces the step's videos with these.
     *
     * A video keeps its number (`position`) when it has one; one without
     * gets the next number after the highest one in the list, so removing
     * video 2 leaves video 3's tag pointing at video 3. A video with an
     * empty source is dropped.
     *
     * @param array<int, array{position?:?int, title?:?string, source:string, attachment_id?:?int, poster?:?string, duration?:?int, chapters?:array<int, array{title:string, start:int}>}> $videos
     */
    public static function save(int $stepId, array $videos): void
    {
        global $wpdb;

        if ($stepId <= 0) {
            return;
        }

        $taken = [];

        foreach ($videos as $video) {
            $position = (int) ($video['position'] ?? 0);

            if ($position > 0) {
                $taken[$position] = true;
            }
        }

        $next = $taken === [] ? 1 : max(array_keys($taken)) + 1;
        $rows = [];

        foreach ($videos as $video) {
            $source = trim((string) ($video['source'] ?? ''));

            if ($source === '' || count($rows) >= self::MAX_VIDEOS) {
                continue;
            }

            $position = (int) ($video['position'] ?? 0);

            if ($position <= 0 || isset($rows[$position])) {
                $position = $next++;
            }

            $title        = trim(wp_strip_all_tags((string) ($video['title'] ?? '')));
            $poster       = trim((string) ($video['poster'] ?? ''));
            $duration     = isset($video['duration']) ? (int) $video['duration'] : 0;
            $chapters     = self::normalise($video['chapters'] ?? []);
            $attachmentId = self::attachmentFor((int) ($video['attachment_id'] ?? 0), $source);

            // Chosen from the media library with no length typed: the
            // length WordPress read from the file when it was uploaded.
            if ($duration <= 0 && $attachmentId !== null) {
                $meta     = wp_get_attachment_metadata($attachmentId);
                $duration = is_array($meta) && isset($meta['length']) ? (int) $meta['length'] : 0;
            }

            $rows[$position] = [
                'step_id'          => $stepId,
                'position'         => $position,
                'title'            => $title === '' ? null : mb_substr($title, 0, 200),
                'source'           => $source,
                'attachment_id'    => $attachmentId,
                'poster'           => $poster === '' ? null : $poster,
                'duration_seconds' => $duration > 0 ? $duration : null,
                'chapters'         => $chapters === [] ? null : (string) wp_json_encode($chapters),
                'updated_at'       => current_time('mysql', true),
            ];
        }

        self::clear($stepId);

        foreach ($rows as $row) {
            $wpdb->insert(Tables::lessonVideos(), $row, ['%d', '%d', '%s', '%s', '%d', '%s', '%d', '%s', '%s']);
        }
    }

    /**
     * The media library file this source is, or null. Kept only for a
     * video attachment whose address IS the source: an editor who chose a
     * file and then pasted another address over it gets the address they
     * pasted, not the file they first chose.
     */
    private static function attachmentFor(int $attachmentId, string $source): ?int
    {
        if ($attachmentId <= 0 || get_post_type($attachmentId) !== 'attachment') {
            return null;
        }

        if (strpos((string) get_post_mime_type($attachmentId), 'video/') !== 0) {
            return null;
        }

        return wp_get_attachment_url($attachmentId) === $source ? $attachmentId : null;
    }

    public static function clear(int $stepId): void
    {
        global $wpdb;

        if ($stepId <= 0) {
            return;
        }

        $wpdb->delete(Tables::lessonVideos(), ['step_id' => $stepId], ['%d']);
    }

    /**
     * Chapters as an editor types them, one per line:
     *
     *     0:00 Introduction
     *     1:54 Exam summary
     *     1:02:05 Something in a long video
     *
     * or the JSON the concept-video pipeline writes next to each video
     * (<name>.chapters.json: [{"title": "...", "start": 6.44, "end": ...}]),
     * pasted as it is. Lines that do not start with a time are skipped
     * rather than rejected, so a stray blank line or a heading costs nothing.
     *
     * @return array<int, array{title:string, start:int}> Sorted by start.
     */
    public static function parseChapters(string $input): array
    {
        $input = trim($input);

        if ($input === '') {
            return [];
        }

        if ($input[0] === '[') {
            $decoded = json_decode($input, true);

            if (! is_array($decoded)) {
                return [];
            }

            $chapters = [];

            foreach ($decoded as $row) {
                if (! is_array($row) || ! isset($row['title'], $row['start']) || ! is_numeric($row['start'])) {
                    continue;
                }

                $chapters[] = ['title' => (string) $row['title'], 'start' => (int) floor((float) $row['start'])];
            }

            return self::normalise($chapters);
        }

        $chapters = [];

        foreach (preg_split('/\R/', $input) ?: [] as $line) {
            if (preg_match('/^\s*(?:(\d+):)?(\d{1,2}):(\d{2})\s*[-–—:]?\s*(.+?)\s*$/u', $line, $m) !== 1) {
                continue;
            }

            $seconds = ((int) $m[1]) * 3600 + ((int) $m[2]) * 60 + (int) $m[3];

            $chapters[] = ['title' => $m[4], 'start' => $seconds];
        }

        return self::normalise($chapters);
    }

    /** The chapters as one editor-friendly line each - parseChapters() in reverse. */
    public static function formatChapters(array $chapters): string
    {
        $lines = [];

        foreach ($chapters as $chapter) {
            $start = (int) $chapter['start'];
            $time  = $start >= 3600
                ? sprintf('%d:%02d:%02d', intdiv($start, 3600), intdiv($start % 3600, 60), $start % 60)
                : sprintf('%d:%02d', intdiv($start, 60), $start % 60);

            $lines[] = $time . ' ' . $chapter['title'];
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<int, array{title:string, start:int}> $chapters
     * @return array<int, array{title:string, start:int}>
     */
    private static function normalise(array $chapters): array
    {
        $clean = [];

        foreach ($chapters as $chapter) {
            $title = trim(wp_strip_all_tags((string) $chapter['title']));
            $start = (int) $chapter['start'];

            if ($title === '' || $start < 0) {
                continue;
            }

            // Two chapters at the same second: the later line wins, so a
            // corrected title pasted below the old one replaces it.
            $clean[$start] = ['title' => mb_substr($title, 0, 120), 'start' => $start];
        }

        ksort($clean);

        return array_slice(array_values($clean), 0, self::MAX_CHAPTERS);
    }
}
