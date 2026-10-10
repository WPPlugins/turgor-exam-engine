<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * A course flattened into the order a student walks it.
 *
 * WHY THIS IS ONE LIST AND NOT THREE QUERIES AT THE CALL SITE
 *
 * Three things need to agree about what comes after what: the syllabus a
 * student reads, the Next button at the foot of a lesson, and the "resume
 * where you left off" link. If any two of them order the course differently,
 * a student following the Next button visits steps in one order while the
 * list beside them implies another - and nothing errors, so nobody finds out
 * until somebody says the course "skips a lesson".
 *
 * Render\CourseContent already knew this order, expressed as nested HTML
 * generation. Navigation needed the same knowledge as data. Rather than
 * having the second caller re-derive it - which is how CourseInfobar came to
 * print 41% beside a dashboard saying 40% - the order lives here and both ask.
 *
 * THE ORDER ITSELF
 *
 * Lesson, then that lesson's topics, then each topic's quizzes, then the
 * lesson's own quizzes. Topics before quizzes because that is how a lesson
 * presents them: the quiz is what closes the lesson. A quiz placed directly
 * in the course sits between lessons where the builder put it, with
 * lesson_id 0.
 *
 * A quiz can hang off a topic rather than off a lesson, which is why the
 * topic loop asks too - querying only the lesson answers that with silence,
 * the same defect QuizReader was built to fix for the app.
 *
 * READ-ONLY.
 */
final class CourseOutline
{
    /**
     * Every step of a course, in order.
     *
     * @return array<int, array{id:int, title:string, type:string, lesson_id:int, section_name:string}>
     */
    public static function steps(int $courseId): array
    {
        if ($courseId <= 0) {
            return [];
        }

        $items = StructureReader::courseItems($courseId);

        if ($items === []) {
            return [];
        }

        $lessonIds = [];

        foreach ($items as $item) {
            if ($item['type'] === 'lesson') {
                $lessonIds[] = $item['id'];
            }
        }

        $topics = StructureReader::topics($lessonIds);
        $steps  = [];

        foreach ($items as $lesson) {
            $lessonId = (int) $lesson['id'];

            // A quiz placed directly in the course: a step of its own, in
            // its place among the lessons, with no lesson around it.
            if ($lesson['type'] === 'quiz') {
                $steps[] = [
                    'id'           => $lessonId,
                    'title'        => (string) $lesson['title'],
                    'type'         => 'quiz',
                    'lesson_id'    => 0,
                    'section_name' => (string) $lesson['section_name'],
                ];

                continue;
            }

            $steps[] = [
                'id'           => $lessonId,
                'title'        => (string) $lesson['title'],
                'type'         => 'lesson',
                'lesson_id'    => $lessonId,
                'section_name' => (string) $lesson['section_name'],
            ];

            foreach ($topics[$lessonId] ?? [] as $topic) {
                $steps[] = [
                    'id'           => (int) $topic['id'],
                    'title'        => (string) $topic['title'],
                    'type'         => 'topic',
                    'lesson_id'    => $lessonId,
                    'section_name' => (string) $lesson['section_name'],
                ];

                foreach (QuizReader::forStep((int) $topic['id']) as $quiz) {
                    $steps[] = [
                        'id'           => (int) $quiz['id'],
                        'title'        => (string) $quiz['title'],
                        'type'         => 'quiz',
                        'lesson_id'    => $lessonId,
                        'section_name' => (string) $lesson['section_name'],
                    ];
                }
            }

            foreach (QuizReader::forStep($lessonId) as $quiz) {
                $steps[] = [
                    'id'           => (int) $quiz['id'],
                    'title'        => (string) $quiz['title'],
                    'type'         => 'quiz',
                    'lesson_id'    => $lessonId,
                    'section_name' => (string) $lesson['section_name'],
                ];
            }
        }

        return $steps;
    }

    /**
     * The step before and the step after this one.
     *
     * Returns nulls at the ends rather than wrapping. A Next button on the
     * last lesson that returns to the first would tell a student they have
     * more to do, and one on a step that is not in this course at all is a
     * link to somewhere they were not.
     *
     * @return array{previous:array<string, mixed>|null, next:array<string, mixed>|null, position:int, total:int}
     */
    public static function around(int $courseId, int $stepId): array
    {
        $steps = self::steps($courseId);
        $index = null;

        foreach ($steps as $position => $step) {
            if ($step['id'] === $stepId) {
                $index = $position;
                break;
            }
        }

        if ($index === null) {
            return ['previous' => null, 'next' => null, 'position' => 0, 'total' => count($steps)];
        }

        return [
            'previous' => $steps[$index - 1] ?? null,
            'next'     => $steps[$index + 1] ?? null,

            // 1-based, for "step 4 of 27" - which is what a student reads.
            'position' => $index + 1,
            'total'    => count($steps),
        ];
    }
}
