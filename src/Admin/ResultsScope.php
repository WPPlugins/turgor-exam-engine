<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Whose quizzes' results the current user may see and act on.
 *
 * An Instructor has turgee_view_results, but a tutor should see the students
 * of the quizzes they wrote, not every student on the site. The rule is the
 * one WordPress already uses for posts: whoever may edit OTHER people's posts
 * (administrators and editors) sees everything; everyone else sees only the
 * quizzes they are the author of.
 *
 * WHY edit_others_posts AND NOT A NEW CAPABILITY: a quiz is a post, and "who
 * may touch someone else's quiz" is already decided by that capability. A new
 * one would be a second place to get wrong. A site can still change the
 * answer with the turgee_results_see_all filter.
 *
 * Every door is covered, not only the list: the quiz filter, the marking
 * view, each action, and the CSV export. A screen that hides a row but still
 * lets its address or its POST through protects nothing.
 *
 * A quiz with no post (an imported paper) has no author, so only people who
 * see everything reach its results.
 */
final class ResultsScope
{
    public static function seesAll(?int $userId = null): bool
    {
        $userId = $userId ?? get_current_user_id();

        return (bool) apply_filters(
            'turgee_results_see_all',
            user_can($userId, 'edit_others_posts'),
            $userId
        );
    }

    /**
     * An extra condition for a query that aliases the attempts table as `a` and
     * the quizzes table as `z`. Empty for someone who sees everything.
     *
     * @return array{0:string, 1:list<int>} SQL beginning with AND, and its placeholders' values
     */
    public static function clause(): array
    {
        global $wpdb;

        if (self::seesAll()) {
            return ['', []];
        }

        return [
            " AND z.quiz_post_id IN (SELECT ID FROM {$wpdb->posts} WHERE post_author = %d)",
            [get_current_user_id()],
        ];
    }

    /** Whether the current user may see and act on this quiz's results. */
    public static function canQuiz(int $quizId): bool
    {
        if (self::seesAll()) {
            return true;
        }

        global $wpdb;

        $postId = (int) $wpdb->get_var($wpdb->prepare('SELECT quiz_post_id FROM %i WHERE id = %d', Tables::quizzes(), $quizId));

        return $postId > 0 && (int) get_post_field('post_author', $postId) === get_current_user_id();
    }

    /** Whether the current user may see and act on this attempt. */
    public static function canAttempt(int $attemptId): bool
    {
        if (self::seesAll()) {
            return true;
        }

        global $wpdb;

        $quizId = (int) $wpdb->get_var($wpdb->prepare('SELECT quiz_id FROM %i WHERE id = %d', Tables::attempts(), $attemptId));

        return $quizId > 0 && self::canQuiz($quizId);
    }
}
