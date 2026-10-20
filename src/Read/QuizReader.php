<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Content\Types;
use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Write\QuizPool;

/**
 * The quizzes attached to a lesson.
 *
 * TWO SOURCES THAT CAN DISAGREE
 *
 * lb_get_quizzes() finds them with get_posts() on postmeta `lesson_id`. This
 * reads turgee_lesson_structure, which the importer built from `ld_course_steps` -
 * the course builder. They are different questions:
 *
 *   postmeta        "which lesson does this quiz say it belongs to"
 *   course builder  "which quizzes does this lesson actually show"
 *
 * A quiz carrying the meta but never placed in the builder appears in one and
 * not the other, and so does a quiz placed in the builder whose meta was never
 * written. The builder is what a student sees, so the builder wins here - but
 * that is a claim about this site's data, not a theorem, and
 * QuizSourceComparison measures it against production before the route is
 * claimed.
 *
 * DELIBERATE DIVERGENCES FROM THE LEGACY
 *
 *   - ORDER. get_posts() defaults to post_date DESC, so the legacy returns
 *     quizzes newest-first. This returns them in builder order, which is the
 *     order the lesson presents them in. Most lessons have one quiz and the
 *     difference is invisible; where it is visible, builder order is the one
 *     someone chose on purpose.
 *
 *   - `lesson_id` IS EMITTED. The legacy omits it, and QuizDto.lesson_id is a
 *     non-nullable Kotlin Int with no default, so every quiz the app has ever
 *     received carried 0. Adding a key is free under the compatibility rules.
 *
 * `post_status = 'publish'` IS matched, because the legacy filters on it. Note
 * this differs from StructureReader, which does not - because lb_get_lessons()
 * does not either. Neither is a house style; each matches the endpoint it
 * replaces.
 */
final class QuizReader
{
    /**
     * The turgee_quizzes row ID behind an sfwd-quiz post ID.
     *
     * TWO DIFFERENT NUMBERS, AND THE APP ONLY KNOWS ONE
     *
     * Everything the app has ever received calls a quiz by its POST id -
     * QuizDto.id is `wp_posts.ID`. Everything in our own tables keys on
     * turgee_quizzes.id, whose identity is the WpProQuiz master row, because there
     * are 462 masters against 373 quiz posts and keying on the post would have
     * dropped 89 quizzes on import.
     *
     * So the two are not interchangeable and they are both small integers,
     * which is the worst possible combination: passing one where the other is
     * expected finds a real row belonging to a different quiz rather than
     * failing. Every route that accepts a quiz from the app converts here,
     * once, and works in turgee_quizzes.id from then on.
     *
     * Returns null for a post with no imported quiz behind it - the 89 that
     * exist the other way round have no post at all and are simply not
     * reachable from the app.
     */
    public static function internalIdForPost(int $quizPostId): ?int
    {
        global $wpdb;

        if ($quizPostId <= 0) {
            return null;
        }

        $id = $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE quiz_post_id = %d',
            Tables::quizzes(),
            $quizPostId
        ));

        return $id === null ? null : (int) $id;
    }

    /**
     * How many questions this quiz asks - for the intro screen, before a
     * student has committed to an attempt. Not the same guarantee as the
     * paper itself: QuestionTypes::unanswerableOn() can drop a handful of
     * these at serving time (a choice question with no options ever
     * imported), so this is "what the quiz was built with", stated as
     * that rather than promised as the exact count on the paper.
     */
    public static function questionCount(int $quizId): int
    {
        // Through QuizPool, which counts what a drawn section can give as well
        // as the placed questions, so the intro matches the paper.
        return QuizPool::questionCount($quizId);
    }

    /**
     * Quiz post IDs hanging directly off one step, in builder order.
     *
     * The step is a LESSON or a TOPIC. The app makes no distinction:
     * LessonViewModel flattens `listOf(lesson.id) + lesson.topics.map { it.id }`
     * into one navigable sequence and asks for quizzes by whichever step the
     * student is on. Querying lesson_id instead of parent_id answered that
     * question with silence for every topic.
     *
     * @return int[]
     */
    public static function quizIdsForStep(int $stepId): array
    {
        global $wpdb;

        if ($stepId <= 0) {
            return [];
        }

        $ids = (array) $wpdb->get_col($wpdb->prepare(
            'SELECT item_id FROM %i
              WHERE parent_id = %d AND item_type = %s
              ORDER BY position ASC, id ASC',
            Tables::lessonStructure(),
            $stepId,
            'quiz'
        ));

        return array_map('intval', $ids);
    }

    /**
     * @return array<int, array{id:int, title:string, lesson_id:int, url:string}>
     */
    public static function forStep(int $stepId): array
    {
        $ids = self::quizIdsForStep($stepId);

        if ($ids === []) {
            return [];
        }

        // get_posts() rather than a JOIN, deliberately. It primes the post
        // cache, so get_permalink() and get_the_title() below cost no further
        // queries - and get_permalink() is WordPress's own, which is the point:
        // the app loads this URL in a WebView, so a URL built by hand that is
        // subtly different is a blank screen rather than a wrong number.
        $posts = get_posts([
            'post_type'        => Types::quiz(),
            'post_status'      => 'publish',
            'post__in'         => $ids,
            'orderby'          => 'post__in',
            'posts_per_page'   => -1,
            'suppress_filters' => false,
        ]);

        $quizzes = [];

        foreach ($posts as $post) {
            $quizzes[] = [
                'id'        => (int) $post->ID,
                'title'     => (string) get_the_title($post->ID),
                'lesson_id' => $stepId,
                'url'       => (string) get_permalink($post->ID),
            ];
        }

        return $quizzes;
    }
}
