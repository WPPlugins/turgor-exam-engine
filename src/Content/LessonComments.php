<?php
declare(strict_types=1);

namespace Turgor\LMS\Content;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;

/**
 * A discussion under each lesson and sub-lesson, for students who can read it.
 *
 * WORDPRESS' OWN COMMENTS, GATED
 *
 * Nothing new is stored. A lesson's comments are ordinary WordPress comments,
 * so the site's moderation, spam filtering, notification emails and theme
 * comment form all apply. What this adds is the access rule: a lesson's
 * discussion is part of the lesson, so only someone who may read the lesson may
 * read or post in it. Without that, comments on a paid lesson would be public.
 *
 * Off by default (option turgee_lesson_comments). Quizzes never get comments.
 */
final class LessonComments
{
    public const OPTION = 'turgee_lesson_comments';

    public static function boot(): void
    {
        add_action('init', [self::class, 'addSupport'], 20);
        add_filter('comments_open', [self::class, 'commentsOpen'], 20, 2);
        add_filter('the_comments', [self::class, 'hideUnreadable'], 20);
        add_filter('preprocess_comment', [self::class, 'guardNewComment'], 1);
    }

    public static function enabled(): bool
    {
        return get_option(self::OPTION, 'no') === 'yes';
    }

    public static function setEnabled(bool $enabled): void
    {
        update_option(self::OPTION, $enabled ? 'yes' : 'no', false);
    }

    /**
     * @return string[] Post types that carry the discussion.
     */
    public static function types(): array
    {
        $names = Types::names();

        return [$names['lesson'], $names['topic']];
    }

    public static function addSupport(): void
    {
        if (! self::enabled()) {
            return;
        }

        foreach (self::types() as $type) {
            if (post_type_exists($type)) {
                add_post_type_support($type, 'comments');
            }
        }
    }

    /**
     * Open for a signed-in student who may read the lesson. Closed for
     * everyone else, and for every lesson when the feature is off.
     *
     * @param bool       $open
     * @param int|string $postId
     */
    public static function commentsOpen($open, $postId): bool
    {
        if (! in_array(get_post_type((int) $postId), self::types(), true)) {
            return (bool) $open;
        }

        return self::enabled() && self::mayTake(get_current_user_id(), (int) $postId);
    }

    /**
     * Takes out comments on a lesson the reader may not open, wherever they
     * were asked for (theme, widgets, REST).
     *
     * @param mixed $comments
     * @return mixed
     */
    public static function hideUnreadable($comments)
    {
        if (! is_array($comments)) {
            return $comments;
        }

        $userId = get_current_user_id();
        $seen   = [];

        return array_values(array_filter($comments, static function ($comment) use ($userId, &$seen): bool {
            if (! is_object($comment) || ! isset($comment->comment_post_ID)) {
                return true;
            }

            $postId = (int) $comment->comment_post_ID;

            if (! isset($seen[$postId])) {
                $seen[$postId] = ! in_array(get_post_type($postId), self::types(), true)
                    || self::mayTake($userId, $postId);
            }

            return $seen[$postId];
        }));
    }

    /**
     * The form is only drawn for someone allowed; this stops a request made
     * without it.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function guardNewComment(array $data): array
    {
        $postId = (int) ($data['comment_post_ID'] ?? 0);

        if (in_array(get_post_type($postId), self::types(), true) && ! self::commentsOpen(true, $postId)) {
            wp_die(
                esc_html__('You cannot comment on this lesson.', 'turgor-exam-engine'),
                '',
                ['response' => 403]
            );
        }

        return $data;
    }

    private static function mayTake(int $userId, int $postId): bool
    {
        return $userId > 0 && CourseAccess::userCanReadStep($userId, $postId);
    }
}
