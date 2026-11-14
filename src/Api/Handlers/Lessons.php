<?php
declare(strict_types=1);

namespace Turgor\LMS\Api\Handlers;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Content\LessonVideoDisplay;
use Turgor\LMS\Read\LessonVideoReader;
use Turgor\LMS\Read\ProgressReader;
use Turgor\LMS\Read\StructureReader;
use WP_REST_Request;
use WP_REST_Response;

/**
 * GET turgee/v1/lessons?course={id} - a course's syllabus.
 *
 * The first route served from the new tables, chosen because it is the only
 * one with no legacy ingredient: every field comes from tg_*, so nothing here
 * has to reach back into LearnDash. /courses needs the bundle pseudo-entries
 * and /lessons/{id} needs the Elementor content pipeline; this one is clean.
 *
 * FOUR QUERIES, WHATEVER THE COURSE SIZE
 *
 * Structure, topics, progress, and which lessons have a video. The legacy costs two unserializes plus a
 * get_post() and a learndash_is_lesson_complete() per lesson, plus a
 * get_the_title() and a learndash_is_topic_complete() per topic. A test
 * asserts the count stays constant, because the natural way to add a field
 * later is a per-row lookup, and it would not show up as a failure any other
 * way.
 *
 * SHAPE IS FIXED BY LessonDto
 *
 * id, title, course_id, section_name, topics[], is_completed. topics[] carries
 * LearnDashTopicDto: id, title, is_completed. Nothing may be renamed or
 * dropped - installed 4.2 APKs take flexible updates, so a user who declines
 * runs this shape forever. Adding keys is free; Gson ignores what it does not
 * know.
 */
final class Lessons
{
    public static function handle(WP_REST_Request $request): WP_REST_Response
    {
        $courseId = (int) $request->get_param('course');
        $userId   = get_current_user_id();

        $lessons  = StructureReader::lessons($courseId);
        $topics   = StructureReader::topics(array_column($lessons, 'id'));
        $complete = ProgressReader::completedSteps($userId, $courseId);

        // Whether each lesson HAS a video - never the video itself. This
        // route is only login-gated (it renders the locked-course preview),
        // so a URL here would hand paid videos to anyone with an account.
        // None when videos are switched off inside app lessons.
        $videos = LessonVideoDisplay::inApp() ? LessonVideoReader::stepsWithVideo(array_column($lessons, 'id')) : [];

        $payload = [];

        foreach ($lessons as $lesson) {
            $lessonId = $lesson['id'];

            $payload[] = [
                'id'           => $lessonId,
                'title'        => $lesson['title'],
                'course_id'    => $courseId,
                'section_name' => $lesson['section_name'],
                'topics'       => self::topics($topics[$lessonId] ?? [], $complete),
                'is_completed' => isset($complete[$lessonId]),
                'has_video'    => isset($videos[$lessonId]),
            ];
        }

        // An empty syllabus is [] and not {}. PHP's empty array encodes as an
        // object once a key is skipped anywhere upstream, and Gson parsing {}
        // into List<LessonDto> throws rather than yielding an empty list.
        return new WP_REST_Response($payload, 200);
    }

    /**
     * @param array<int, array{id:int, title:string}> $topics
     * @param array<int, true>                        $complete
     * @return array<int, array{id:int, title:string, is_completed:bool}>
     */
    private static function topics(array $topics, array $complete): array
    {
        $out = [];

        foreach ($topics as $topic) {
            $out[] = [
                'id'           => $topic['id'],
                'title'        => $topic['title'],
                'is_completed' => isset($complete[$topic['id']]),
            ];
        }

        return $out;
    }
}
