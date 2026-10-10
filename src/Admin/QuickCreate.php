<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Content\Types;

/**
 * Creates a lesson, topic or quiz from the course builder, by title alone,
 * so a course can be put together on one screen.
 *
 * THE ONE PLACE src/ CREATES A POST
 *
 * Everything else in this plugin only arranges posts WordPress's own editor
 * made (see NoPostMutationFunctionsTest): the Android app caches step IDs,
 * and changing a post it has downloaded invalidates the copy. A NEW post
 * changes nothing anybody has cached, so creating one is safe; this class is
 * the single exception that test allows, and it only ever inserts - it never
 * updates or deletes.
 *
 * The new post is published when the user may publish that type (an empty
 * lesson is still only reachable through a course the student can open),
 * otherwise saved as a draft. Writing its content happens in the normal
 * editor, which the builder's Edit link opens in a new tab.
 */
final class QuickCreate
{
    public const ACTION = 'turgee_builder_create';

    /** The kinds the builder can create: Content\Types kinds. */
    private const KINDS = ['lesson', 'topic', 'quiz'];

    public static function boot(): void
    {
        add_action('wp_ajax_' . self::ACTION, [self::class, 'handle']);
    }

    public static function handle(): void
    {
        if (check_ajax_referer(self::ACTION, 'nonce', false) === false) {
            wp_send_json_error(['message' => __('This page has expired. Reload it and try again.', 'turgor-exam-engine')], 403);
        }

        $kind  = isset($_POST['type']) ? sanitize_key(wp_unslash($_POST['type'])) : '';
        $title = isset($_POST['title']) ? sanitize_text_field(wp_unslash($_POST['title'])) : '';

        $result = self::create($kind, $title, get_current_user_id());

        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()], (int) ($result->get_error_data()['status'] ?? 400));
        }

        wp_send_json_success($result);
    }

    /**
     * @return array{id:int, title:string, type:string, status:string, edit_url:string}|\WP_Error
     */
    public static function create(string $kind, string $title, int $userId)
    {
        if (! in_array($kind, self::KINDS, true)) {
            return new \WP_Error('turgee_bad_type', __('Unknown kind of content.', 'turgor-exam-engine'), ['status' => 400]);
        }

        $postType = Types::names()[$kind];
        $object   = get_post_type_object($postType);

        if ($object === null || ! user_can($userId, $object->cap->create_posts)) {
            return new \WP_Error('turgee_not_allowed', __('You are not allowed to create this.', 'turgor-exam-engine'), ['status' => 403]);
        }

        if (trim($title) === '') {
            return new \WP_Error('turgee_no_title', __('Type a title first.', 'turgor-exam-engine'), ['status' => 400]);
        }

        $status = user_can($userId, $object->cap->publish_posts) ? 'publish' : 'draft';

        $id = wp_insert_post([
            'post_type'   => $postType,
            'post_title'  => $title,
            'post_status' => $status,
            'post_author' => $userId,
        ], true);

        if (is_wp_error($id)) {
            return new \WP_Error('turgee_create_failed', $id->get_error_message(), ['status' => 500]);
        }

        return [
            'id'       => (int) $id,
            'title'    => (string) get_the_title($id),
            'type'     => $kind,
            'status'   => $status,
            'edit_url' => admin_url('post.php?post=' . (int) $id . '&action=edit'),
        ];
    }
}
