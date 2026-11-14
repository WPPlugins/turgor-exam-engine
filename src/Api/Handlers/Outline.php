<?php
declare(strict_types=1);

namespace Turgor\LMS\Api\Handlers;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Content\LessonVideoDisplay;
use Turgor\LMS\Read\LessonVideoReader;
use Turgor\LMS\Read\ProgressReader;
use Turgor\LMS\Read\QuizReader;
use Turgor\LMS\Read\StructureReader;
use Turgor\LMS\Read\SyllabusTree;
use Turgor\LMS\Write\CompletionRules;
use WP_REST_Request;
use WP_REST_Response;

/**
 * GET turgee/v1/courses/{course_id}/outline - the whole course as a tree.
 *
 * WHY, WHEN /lessons ALREADY EXISTS
 *
 * /lessons is a flat list of lessons, its shape fixed by the app's LessonDto.
 * It has no place for a topic (a heading inside a section) or for a quiz that
 * is not inside a lesson - a final exam in the course, or a test in a section
 * or topic - so the app never showed those. This sends the same tree the
 * course page draws (Read\SyllabusTree):
 *
 *   {"course_id": 12, "items": [
 *     {"type": "section", "title": "Part 1", "items": [
 *       {"type": "topic", "title": "Cell biology", "items": [
 *         {"type": "lesson", "id": 5, "title": "...", "is_completed": false, "has_video": true,
 *          "sub_lessons": [{"id": 9, "title": "...", "is_completed": false,
 *                           "quizzes": [...]}],
 *          "quizzes": [{"id": 7, "title": "...", "url": "...", "is_completed": false}]},
 *         {"type": "quiz", "id": 8, "title": "...", "url": "...", "is_completed": false}
 *       ]}
 *     ]},
 *     {"type": "quiz", ...}
 *   ]}
 *
 * A course with no sections comes back as one section titled
 * "Course Content", as on the course page. Titles and completion only - no
 * lesson content - so it needs a signed-in user, like /lessons, and not
 * access to the course: the app shows a locked syllabus before purchase.
 */
final class Outline
{
    public static function handle(WP_REST_Request $request): WP_REST_Response
    {
        $courseId = (int) $request->get_param('course_id');
        $userId   = get_current_user_id();

        $items = StructureReader::courseItems($courseId);

        $lessonIds = [];

        foreach ($items as $item) {
            if ($item['type'] === 'lesson') {
                $lessonIds[] = $item['id'];
            }
        }

        $context = [
            'subLessons' => StructureReader::topics($lessonIds),
            'complete'   => ProgressReader::completedSteps($userId, $courseId),

            // Whether a lesson HAS a video - never the video: like /lessons,
            // this route only needs a login. One query for the whole course.
            // None when videos are switched off inside app lessons.
            'videos'     => LessonVideoDisplay::inApp() ? LessonVideoReader::stepsWithVideo($lessonIds) : [],
        ];

        return new WP_REST_Response([
            'course_id' => $courseId,
            'items'     => $items === [] ? [] : self::nodes(SyllabusTree::nest($items), $context),
        ], 200);
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @param array<string, mixed>       $context
     * @return list<array<string, mixed>>
     */
    private static function nodes(array $nodes, array $context): array
    {
        $out = [];

        foreach ($nodes as $node) {
            if ($node['kind'] !== 'item') {
                $out[] = [
                    'type'  => (string) $node['kind'],
                    'title' => (string) $node['title'],
                    'items' => self::nodes($node['items'], $context),
                ];
                continue;
            }

            $id = (int) $node['id'];

            if ($node['type'] === 'quiz') {
                $out[] = ['type' => 'quiz'] + self::quiz($id, (string) $node['title'], $context['complete']);
                continue;
            }

            $subLessons = [];

            foreach ($context['subLessons'][$id] ?? [] as $sub) {
                $subId = (int) $sub['id'];

                $subLessons[] = [
                    'id'           => $subId,
                    'title'        => (string) $sub['title'],
                    'is_completed' => isset($context['complete'][$subId]),
                    'quizzes'      => self::quizzesOf($subId, $context['complete']),
                ];
            }

            $out[] = [
                'type'         => 'lesson',
                'id'           => $id,
                'title'        => (string) $node['title'],
                'is_completed' => isset($context['complete'][$id]),
                'sub_lessons'  => $subLessons,
                'quizzes'      => self::quizzesOf($id, $context['complete']),
                'has_video'    => isset($context['videos'][$id]),
            ];
        }

        return $out;
    }

    /**
     * @param array<int, true> $complete
     * @return list<array{id:int, title:string, url:string, is_completed:bool}>
     */
    private static function quizzesOf(int $stepId, array $complete): array
    {
        $out = [];

        foreach (QuizReader::forStep($stepId) as $quiz) {
            $out[] = self::quiz((int) $quiz['id'], (string) $quiz['title'], $complete);
        }

        return $out;
    }

    /**
     * @param array<int, true> $complete
     * @return array{id:int, title:string, url:string, is_completed:bool}
     */
    private static function quiz(int $id, string $title, array $complete): array
    {
        return [
            'id'           => $id,
            'title'        => $title,
            'url'          => (string) get_permalink($id),
            // A quiz is done when it has a passing attempt; quizzes do not
            // write turgee_progress.
            'is_completed' => isset($complete[$id]) || CompletionRules::hasPassedQuizPost(get_current_user_id(), $id),
        ];
    }
}
