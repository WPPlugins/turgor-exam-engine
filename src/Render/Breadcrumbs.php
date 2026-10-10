<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Content\ElementorWidgets;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Schema\Tables;

/**
 * Course > Lesson > Topic > Quiz, as links, for whichever of the four post
 * types the current page is.
 *
 * Answers to Uncanny's free "LearnDash Breadcrumbs" module - the closest
 * real gap this content had against it. No theme on this site draws its own
 * breadcrumb for these four post types (they are custom types LearnDash
 * registered, not something a generic theme template already knows how to
 * place in a trail), so a lesson or quiz page had no way back up the
 * hierarchy except the syllabus link inside CourseContent, if that widget
 * happened to be on the page at all.
 *
 * READS turgee_lesson_structure DIRECTLY RATHER THAN CALLING StructureReader OR
 * QuizReader. Both of those return the FULL course's tree or a step's
 * quizzes - shaped for "list everything", not "who is my one parent". A
 * breadcrumb needs the second question, once, for a single post; building
 * it out of the first would mean fetching data for every lesson in the
 * course to answer a question about one.
 */
final class Breadcrumbs
{
    public static function html(int $postId): string
    {
        if ($postId <= 0 || ! in_array(get_post_type($postId), Types::all(), true)) {
            return '';
        }

        $crumbs = self::chain($postId);

        if (count($crumbs) < 2) {
            // A lone crumb is just the page's own title repeated back to it -
            // not a trail, and not worth the markup.
            return '';
        }

        return self::render($crumbs);
    }

    /**
     * @return array<int, array{title:string, url:?string}>
     */
    private static function chain(int $postId): array
    {
        $postType = get_post_type($postId);
        $courseId = ElementorWidgets::courseIdFor($postId, get_current_user_id());

        $crumbs = [];

        if ($courseId > 0 && $courseId !== $postId) {
            $crumbs[] = self::link($courseId);
        }

        if ($postType === Types::topic()) {
            $lessonId = self::lessonIdOf('topic', $postId);

            if ($lessonId !== null) {
                $crumbs[] = self::link($lessonId);
            }
        }

        if ($postType === Types::quiz()) {
            $parent = self::quizParent($postId);

            if ($parent !== null) {
                [$lessonId, $topicId] = $parent;

                if ($lessonId > 0) {
                    $crumbs[] = self::link($lessonId);
                }

                if ($topicId > 0) {
                    $crumbs[] = self::link($topicId);
                }
            }
        }

        // The current page itself, last and unlinked - a breadcrumb does not
        // link to where the visitor already is.
        $crumbs[] = ['title' => (string) get_the_title($postId), 'url' => null];

        return $crumbs;
    }

    /**
     * @return array{title:string, url:string}
     */
    private static function link(int $postId): array
    {
        return ['title' => (string) get_the_title($postId), 'url' => (string) get_permalink($postId)];
    }

    private static function lessonIdOf(string $itemType, int $itemId): ?int
    {
        global $wpdb;

        $lessonId = $wpdb->get_var($wpdb->prepare(
            'SELECT lesson_id FROM %i WHERE item_type = %s AND item_id = %d',
            Tables::lessonStructure(),
            $itemType,
            $itemId
        ));

        return $lessonId === null ? null : (int) $lessonId;
    }

    /**
     * A quiz's lesson and, if it hangs off a topic rather than directly off
     * the lesson, that topic too. `parent_id` is 0 for a quiz placed
     * directly under the lesson and the topic's item_id otherwise - see
     * CourseTree's own docblock for why turgee_lesson_structure carries both
     * columns.
     *
     * Null for a quiz with no row here at all: one placed directly under a
     * COURSE lives in turgee_course_structure instead, and has no lesson or
     * topic parent to show.
     *
     * @return array{0:int, 1:int}|null
     */
    private static function quizParent(int $quizId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT lesson_id, parent_id FROM %i WHERE item_type = %s AND item_id = %d',
            Tables::lessonStructure(),
            'quiz',
            $quizId
        ));

        return $row === null ? null : [(int) $row->lesson_id, (int) $row->parent_id];
    }

    /**
     * @param array<int, array{title:string, url:?string}> $crumbs
     */
    private static function render(array $crumbs): string
    {
        $items = '';
        $last  = count($crumbs) - 1;

        foreach ($crumbs as $index => $crumb) {
            $isCurrent = $index === $last;

            $items .= '<li class="tg-breadcrumbs__item">';
            $items .= $isCurrent || $crumb['url'] === null
                ? '<span aria-current="page">' . esc_html($crumb['title']) . '</span>'
                : '<a href="' . esc_url($crumb['url']) . '">' . esc_html($crumb['title']) . '</a>';
            $items .= '</li>';
        }

        return '<nav class="tg-breadcrumbs" aria-label="' . esc_attr__('Breadcrumb', 'turgor-exam-engine') . '">'
            . '<ol>' . $items . '</ol>'
            . '</nav>';
    }
}
