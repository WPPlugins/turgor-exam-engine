<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Content\Types;
use Turgor\LMS\Read\ProgressReader;
use Turgor\LMS\Read\QuizReader;
use Turgor\LMS\Read\StructureReader;

/**
 * What is inside this lesson: its topics, and its quizzes.
 *
 * THE LINK THAT DID NOT EXIST
 *
 * A quiz hangs off a lesson in turgee_lesson_structure, and QuizReader::forStep()
 * has read that relationship since the import - the course syllabus renders
 * quizzes under their lessons using exactly this data. But nothing on the
 * lesson page ever asked, so a student reading a lesson had no way to reach
 * its quiz except by going back to the course page and finding it there.
 *
 * StepChrome answers "where am I and what is next". This answers "what is in
 * front of me", and they are different questions: Next moves you along the
 * course, while a lesson's quiz is a child of the lesson rather than the step
 * after it. Conflating them is how a student ends up skipping the quiz by
 * pressing Next.
 *
 * TOPICS CARRY THEIR OWN QUIZZES
 *
 * A quiz can hang off a topic as well as off a lesson - `parent_id` in
 * turgee_lesson_structure is the step the row hangs DIRECTLY from, which is why it
 * exists. So a lesson lists its topics with each topic's quizzes under them,
 * and then its own quizzes. A topic page lists just its quizzes.
 *
 * NO ACCESS CHECK HERE
 *
 * By the time this renders, LessonPage has already decided the student may
 * read the step. Re-deciding it per row would be a second implementation of
 * the same question, which is the drift CourseAccess exists to prevent.
 */
final class StepContents
{
    /**
     * @param int $courseId The course the READER is in - see
     *                      CourseAccess::courseIdForUserStep. Progress is
     *                      course-scoped, so the wrong course means no ticks.
     */
    public static function html(int $stepId, int $courseId, int $userId): string
    {
        if ($stepId <= 0) {
            return '';
        }

        $isTopic = get_post_type($stepId) === Types::topic();

        $topics = $isTopic ? [] : (StructureReader::topics([$stepId])[$stepId] ?? []);
        $quizzes = QuizReader::forStep($stepId);

        if ($topics === [] && $quizzes === []) {
            return '';
        }

        $completed = $courseId > 0 ? ProgressReader::completedSteps($userId, $courseId) : [];

        $html = '<section class="tg-step-contents" data-layout="' . esc_attr(CourseContent::layout()) . '"><h2 class="tg-step-contents__title">'
            . esc_html(
                $isTopic
                    ? __('In this sub-lesson', 'turgor-exam-engine')
                    : __('In this lesson', 'turgor-exam-engine')
            )
            . '</h2>';

        if ($topics !== []) {
            $html .= '<ul class="tg-course-content__lessons">';

            foreach ($topics as $topic) {
                $topicId = (int) $topic['id'];

                $unit = self::step($topicId, (string) $topic['title'], 'topic', $completed);

                // The topic's own quizzes, nested, so a student can see the
                // whole shape of the lesson from one place rather than
                // discovering a quiz only after opening the topic.
                $nested = QuizReader::forStep($topicId);

                if ($nested !== []) {
                    $unit .= '<li class="tg-course-content__children"><ul>';

                    foreach ($nested as $quiz) {
                        $unit .= self::step((int) $quiz['id'], (string) $quiz['title'], 'quiz', $completed);
                    }

                    $unit .= '</ul></li>';
                }

                $html .= CourseContent::tile($unit);
            }

            $html .= '</ul>';
        }

        if ($quizzes !== []) {
            $html .= '<ul class="tg-course-content__lessons">';

            foreach ($quizzes as $quiz) {
                $html .= CourseContent::tile(self::step((int) $quiz['id'], (string) $quiz['title'], 'quiz', $completed));
            }

            $html .= '</ul>';
        }

        return $html . '</section>';
    }

    /**
     * The same list for the app, for a lesson with no text of its own - one
     * that only groups its topics and quizzes. Without it the app opened such
     * a lesson as a blank page, which students read as "it does not open".
     *
     * Names, no links: the lesson's WebView would load a tapped link as the
     * website, signed out. The app lists the topics under the lesson itself.
     */
    public static function outline(int $stepId): string
    {
        if ($stepId <= 0) {
            return '';
        }

        $isTopic = get_post_type($stepId) === Types::topic();
        $topics  = $isTopic ? [] : (StructureReader::topics([$stepId])[$stepId] ?? []);
        $items   = [];

        foreach ($topics as $topic) {
            $nested = '';

            foreach (QuizReader::forStep((int) $topic['id']) as $quiz) {
                $nested .= '<li>' . esc_html(sprintf(
                    /* translators: %s: quiz title */
                    __('Quiz: %s', 'turgor-exam-engine'),
                    (string) $quiz['title']
                )) . '</li>';
            }

            $items[] = '<li>' . esc_html((string) $topic['title']) . ($nested !== '' ? '<ul>' . $nested . '</ul>' : '') . '</li>';
        }

        foreach (QuizReader::forStep($stepId) as $quiz) {
            $items[] = '<li>' . esc_html(sprintf(
                /* translators: %s: quiz title */
                __('Quiz: %s', 'turgor-exam-engine'),
                (string) $quiz['title']
            )) . '</li>';
        }

        if ($items === []) {
            return '';
        }

        return '<section class="tg-step-contents"><h2>'
            . esc_html($isTopic ? __('In this sub-lesson', 'turgor-exam-engine') : __('In this lesson', 'turgor-exam-engine'))
            . '</h2><p>'
            . esc_html__('Open each part from the lesson list.', 'turgor-exam-engine')
            . '</p><ul>' . implode('', $items) . '</ul></section>';
    }

    /**
     * One row, in the syllabus's own markup.
     *
     * Reusing `tg-course-content__step` rather than inventing a parallel set
     * of class names: it is the same thing - a step with a type and a
     * completion mark - and one stylesheet describing it once means the course
     * page and the lesson page cannot drift into looking like two products.
     *
     * @param array<int, mixed> $completed
     */
    private static function step(int $stepId, string $title, string $type, array $completed): string
    {
        $isComplete = isset($completed[$stepId]);

        return sprintf(
            '<li class="tg-course-content__step tg-course-content__step--%s%s">'
            . '<a href="%s">%s</a>%s</li>',
            esc_attr($type),
            $isComplete ? ' is-complete' : '',
            esc_url((string) get_permalink($stepId)),
            esc_html($title),

            // Text, not a coloured dot - the same reasoning as CourseContent.
            $isComplete
                ? '<span class="tg-course-content__done">' . esc_html__('Completed', 'turgor-exam-engine') . '</span>'
                : ''
        );
    }
}
