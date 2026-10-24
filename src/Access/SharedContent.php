<?php
declare(strict_types=1);

namespace Turgor\LMS\Access;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Content\Types;
use WP_User;

/**
 * Optional: instructors edit each other's course content.
 *
 * By default an Instructor edits only what they wrote, the way WordPress
 * treats any author. A team that builds courses together can switch this on
 * (Settings > Instructors share content) so every Instructor can open and
 * edit the courses, lessons, sub-lessons and quizzes of the others - and the
 * questions in the question bank (QuestionWriter::canEdit()).
 *
 * It is deliberately narrow. It touches the four content types only, never
 * blog posts or pages; it grants editing but not deleting; and it does not
 * change what Results shows, which stays limited to an instructor's own
 * quizzes (Admin\ResultsScope), so sharing content does not share students.
 *
 * Two hooks do it. `map_meta_cap` answers "may this user edit that post" for
 * another instructor's post; `user_has_cap` answers `edit_others_posts` on the
 * content lists in wp-admin, because WordPress hides other people's posts from
 * a list unless the user holds that capability.
 */
final class SharedContent
{
    public const OPTION = 'turgee_instructors_share_content';

    public static function boot(): void
    {
        add_filter('map_meta_cap', [self::class, 'mapEditPost'], 10, 4);
        add_filter('user_has_cap', [self::class, 'showOthersInLists'], 10, 4);
    }

    public static function enabled(): bool
    {
        return get_option(self::OPTION) === '1';
    }

    public static function setEnabled(bool $on): void
    {
        update_option(self::OPTION, $on ? '1' : '0', false);
    }

    /**
     * Whether sharing is on and this user is an Instructor.
     */
    public static function appliesTo(int $userId): bool
    {
        if (! self::enabled() || $userId <= 0) {
            return false;
        }

        $user = get_userdata($userId);

        return $user instanceof WP_User && in_array(Roles::INSTRUCTOR, (array) $user->roles, true);
    }

    /**
     * @param array<int, string> $caps
     * @param array<int, mixed>  $args
     * @return array<int, string>
     */
    public static function mapEditPost(array $caps, string $cap, int $userId, array $args): array
    {
        if ($cap !== 'edit_post' || ! isset($args[0])) {
            return $caps;
        }

        $post = get_post((int) $args[0]);

        if ($post === null || ! in_array($post->post_type, Types::all(), true) || (int) $post->post_author === $userId) {
            return $caps;
        }

        if (! self::appliesTo($userId)) {
            return $caps;
        }

        // The same capabilities WordPress asks for on a post of one's own.
        // Private and trashed posts are left to the normal rules.
        if ($post->post_status === 'publish') {
            return ['edit_published_posts'];
        }

        if (in_array($post->post_status, ['draft', 'pending', 'future', 'auto-draft'], true)) {
            return ['edit_posts'];
        }

        return $caps;
    }

    /**
     * @param array<string, bool> $allcaps
     * @param array<int, string>  $caps
     * @param array<int, mixed>   $args
     * @return array<string, bool>
     */
    public static function showOthersInLists(array $allcaps, array $caps, array $args, $user): array
    {
        if (($args[0] ?? '') !== 'edit_others_posts' || ! is_admin() || ! $user instanceof WP_User) {
            return $allcaps;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- reading which list is open, not acting on it
        $onList = ($GLOBALS['pagenow'] ?? '') === 'edit.php'
            && isset($_GET['post_type'])
            && in_array(sanitize_key(wp_unslash((string) $_GET['post_type'])), Types::all(), true);
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($onList && self::appliesTo((int) $user->ID)) {
            $allcaps['edit_others_posts'] = true;
        }

        return $allcaps;
    }
}
