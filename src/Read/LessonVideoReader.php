<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Lesson and topic videos, from turgee_lesson_videos.
 *
 * NOT AN ACCESS CHECK. [forStudent] hands out playable (possibly signed)
 * URLs, so it must only ever be reached from code that has already decided
 * the reader may open the step - lb/v1/lessons/{id}, whose permission
 * callback is CourseAccess::userCanReadStep(), LessonPage::filterContent(),
 * which returns the lock instead of the lesson before it gets here, and
 * Render\LessonVideoTag, which checks for itself.
 */
final class LessonVideoReader
{
    /**
     * The videos as the editor set them, by number. For the lesson editor.
     *
     * A video chosen from the media library carries its attachment_id, and
     * its source is that file's address now rather than as saved - the
     * stored URL is only the fallback for a file since deleted.
     *
     * @return array<int, array{position:int, title:?string, source:string, attachment_id:?int, poster:?string, duration:?int, chapters:array<int, array{title:string, start:int}>}>
     */
    public static function stored(int $stepId): array
    {
        global $wpdb;

        if ($stepId <= 0) {
            return [];
        }

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT position, title, source, attachment_id, poster, duration_seconds, chapters FROM %i WHERE step_id = %d AND source <> '' ORDER BY position",
            Tables::lessonVideos(),
            $stepId
        ), ARRAY_A);

        $videos = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $chapters     = json_decode((string) ($row['chapters'] ?? ''), true);
            $attachmentId = $row['attachment_id'] !== null ? (int) $row['attachment_id'] : null;
            $current      = $attachmentId !== null ? wp_get_attachment_url($attachmentId) : false;

            $videos[] = [
                'position'      => (int) $row['position'],
                'title'         => $row['title'] !== null && $row['title'] !== '' ? (string) $row['title'] : null,
                'source'        => is_string($current) && $current !== '' ? $current : (string) $row['source'],
                'attachment_id' => $attachmentId,
                'poster'        => $row['poster'] !== null && $row['poster'] !== '' ? (string) $row['poster'] : null,
                'duration'      => $row['duration_seconds'] !== null ? (int) $row['duration_seconds'] : null,
                'chapters'      => is_array($chapters) ? array_values($chapters) : [],
            ];
        }

        return $videos;
    }

    /**
     * The videos as a student gets them - the shape of `videos` in
     * lb/v1/lessons/{id}, which the Android app's LessonVideoDto reads:
     *
     *     [{"n": 2, "title": "..."|null, "url": "...", "poster": "..."|null,
     *       "duration": 128|null, "chapters": [{"title": "...", "start": 0}]}]
     *
     * n is the number in the lesson text's [turgee_video n="2"]. A video
     * whose source cannot be turned into a playable URL (see
     * LessonVideoUrls) is left out.
     *
     * @return array<int, array{n:int, title:?string, url:string, poster:?string, duration:?int, chapters:array<int, array{title:string, start:int}>, type:string, embed_url:?string}>
     */
    public static function forStudent(int $stepId): array
    {
        $videos = [];

        foreach (self::stored($stepId) as $stored) {
            $url = LessonVideoUrls::playable($stored['source'], $stepId, $stored['position']);

            if ($url === null) {
                continue;
            }

            $embed = LessonVideoEmbed::parse($url);

            $video = [
                'n'         => $stored['position'],
                'title'     => $stored['title'],
                'url'       => $url,
                'poster'    => $stored['poster'],
                'duration'  => $stored['duration'],
                'chapters'  => $stored['chapters'],

                // "file" plays in a video player; "youtube" / "vimeo" is a
                // page on that site, played in its own player from
                // embed_url (see LessonVideoEmbed).
                'type'      => $embed !== null ? $embed['provider'] : 'file',
                'embed_url' => $embed !== null ? LessonVideoEmbed::embedUrl($embed) : null,
            ];

            // An add-on may add keys (Pro adds `captions`); the ones above
            // are the app's contract and stay as they are.
            $filtered = apply_filters('turgee_lesson_video_student', $video, $stepId);
            $videos[] = is_array($filtered) ? $video + $filtered : $video;
        }

        return $videos;
    }

    /**
     * Which of these steps have a video - one query, however many steps, so
     * the syllabus route keeps its constant query count.
     *
     * @param int[] $stepIds
     * @return array<int, true>
     */
    public static function stepsWithVideo(array $stepIds): array
    {
        global $wpdb;

        $stepIds = array_values(array_filter(array_map('intval', $stepIds), static fn (int $id): bool => $id > 0));

        if ($stepIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($stepIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT step_id FROM %i WHERE step_id IN ({$placeholders}) AND source <> ''",
            Tables::lessonVideos(),
            ...$stepIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $out = [];

        foreach ($ids as $id) {
            $out[(int) $id] = true;
        }

        return $out;
    }
}
