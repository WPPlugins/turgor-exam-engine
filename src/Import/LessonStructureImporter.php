<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Rebuilds turgee_lesson_structure — the topics and quizzes belonging to a lesson.
 *
 * Lesson structure is a property of the lesson, keyed by lesson_id alone
 * (not course_id), even though each lesson now belongs to exactly one
 * course. CourseStructureImporter is responsible for refusing an import that
 * would assign the same lesson to two different courses; if that guard is
 * ever bypassed, this importer would silently overwrite the topics of
 * whichever course's lesson was imported last, because it rebuilds by
 * lesson_id alone with no course_id to disambiguate.
 *
 * parent_id records the step each row hangs DIRECTLY from - the lesson for a
 * topic, the TOPIC for a quiz nested under one. lesson_id stays the lesson at
 * the top of the branch, because that is what progress counting needs; the two
 * differ only for topic-level quizzes, and that difference is the whole point.
 * Flattening it away meant this table could not answer "which quizzes belong to
 * topic T", which is exactly what the app asks: LessonViewModel navigates
 * lessons and topics as one flat sequence.
 *
 * Topics are ordered before lesson-level quizzes, each group preserving
 * LearnDash's stored order. A quiz attached to a
 * TOPIC (h['sfwd-lessons'][L]['sfwd-topic'][T]['sfwd-quiz'][Q]) is written here
 * too, immediately after the topic it hangs from.
 *
 * This paragraph used to give a different reason: that omitting the row would
 * let ProgressCacheRebuilder::countSteps() undercount total_steps while still
 * counting the completion, so a student could pass 100% before finishing. That
 * reason expired on 2026-08-22, when quizzes stopped being counted as course
 * steps at all - countCompleted() now measures against the same set, so the two
 * cannot drift apart.
 *
 * The row is still required, for two reasons the change did not touch:
 * QuizReader answers "which quizzes hang off this step" from `parent_id` here,
 * and `turgee_progress_step_types` can put quizzes back into the count, at which
 * point they have to be present to be counted.
 *
 * Recorded rather than quietly rewritten, because a comment that still sounds
 * authoritative after its reason has gone is worse than no comment: the next
 * reader trusts it.
 */
final class LessonStructureImporter
{
    public static function importFromCourse(int $courseId): int
    {
        // Rebuilds every lesson's topics and quizzes from `ld_course_steps`.
        Cutover::guard('the lesson structure of course ' . $courseId);

        global $wpdb;

        $steps = get_post_meta($courseId, 'ld_course_steps', true);
        $lessons = is_array($steps) && isset($steps['steps']['h']['sfwd-lessons'])
            && is_array($steps['steps']['h']['sfwd-lessons'])
                ? $steps['steps']['h']['sfwd-lessons']
                : [];

        $written = 0;

        foreach ($lessons as $lessonId => $children) {
            $lessonId = (int) $lessonId;

            $wpdb->query('START TRANSACTION');

            try {
                $wpdb->delete(Tables::lessonStructure(), ['lesson_id' => $lessonId], ['%d']);

                $position = 0;

                if (is_array($children) && isset($children['sfwd-topic']) && is_array($children['sfwd-topic'])) {
                    foreach ($children['sfwd-topic'] as $topicId => $topicChildren) {
                        $topicId = (int) $topicId;

                        Writer::insert(
                            Tables::lessonStructure(),
                            [
                                'lesson_id' => $lessonId,
                                'parent_id' => $lessonId,
                                'item_type' => 'topic',
                                'item_id'   => $topicId,
                                'position'  => $position++,
                            ],
                            ['%d', '%d', '%s', '%d', '%d'],
                            sprintf('lesson structure row (lesson %d, topic %d)', $lessonId, $topicId)
                        );
                        $written++;

                        if (
                            is_array($topicChildren)
                            && isset($topicChildren['sfwd-quiz'])
                            && is_array($topicChildren['sfwd-quiz'])
                        ) {
                            foreach (array_keys($topicChildren['sfwd-quiz']) as $quizId) {
                                Writer::insert(
                                    Tables::lessonStructure(),
                                    [
                                        'lesson_id' => $lessonId,
                                        'parent_id' => $topicId,
                                        'item_type' => 'quiz',
                                        'item_id'   => (int) $quizId,
                                        'position'  => $position++,
                                    ],
                                    ['%d', '%d', '%s', '%d', '%d'],
                                    sprintf(
                                        'lesson structure row (lesson %d, topic %d quiz %d)',
                                        $lessonId,
                                        $topicId,
                                        (int) $quizId
                                    )
                                );
                                $written++;
                            }
                        }
                    }
                }

                if (is_array($children) && isset($children['sfwd-quiz']) && is_array($children['sfwd-quiz'])) {
                    foreach (array_keys($children['sfwd-quiz']) as $quizId) {
                        Writer::insert(
                            Tables::lessonStructure(),
                            [
                                'lesson_id' => $lessonId,
                                'parent_id' => $lessonId,
                                'item_type' => 'quiz',
                                'item_id'   => (int) $quizId,
                                'position'  => $position++,
                            ],
                            ['%d', '%d', '%s', '%d', '%d'],
                            sprintf('lesson structure row (lesson %d, quiz %d)', $lessonId, (int) $quizId)
                        );
                        $written++;
                    }
                }
            } catch (\Throwable $e) {
                $wpdb->query('ROLLBACK');
                throw $e;
            }

            $wpdb->query('COMMIT');
        }

        return $written;
    }
}
