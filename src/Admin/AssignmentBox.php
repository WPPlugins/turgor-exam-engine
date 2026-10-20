<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Content\Types;
use Turgor\LMS\Write\Assignments;
use WP_Post;

/**
 * The "Assignment" box on a lesson or sub-lesson: ask students for a written
 * answer, marked out of a number. Saves only when the box was drawn on the form
 * that posted, so Quick Edit cannot switch an assignment off.
 */
final class AssignmentBox
{
    public const NONCE = 'turgee_assignment_box';

    public static function boot(): void
    {
        $names = Types::names();

        foreach ([$names['lesson'], $names['topic']] as $type) {
            add_action('add_meta_boxes_' . $type, [self::class, 'addMetaBox']);
            add_action('save_post_' . $type, [self::class, 'save'], 10, 2);
        }
    }

    public static function addMetaBox(WP_Post $post): void
    {
        add_meta_box(
            'turgee-assignment',
            __('Assignment', 'turgor-exam-engine'),
            [self::class, 'render'],
            $post->post_type,
            'side',
            'default'
        );
    }

    public static function render(WP_Post $post): void
    {
        $settings = Assignments::settings($post->ID);

        wp_nonce_field(self::NONCE, self::NONCE);
        echo '<input type="hidden" name="turgee_assignment_present" value="1">';

        printf(
            '<p><label><input type="checkbox" name="turgee_assignment_on" value="1"%s> %s</label></p>',
            $settings['enabled'] ? ' checked="checked"' : '',
            esc_html__('Students write an answer for this lesson', 'turgor-exam-engine')
        );

        printf(
            '<p><label>%s<br><input type="number" min="1" step="any" class="small-text" name="turgee_assignment_max" value="%s"></label></p>',
            esc_html__('Marked out of', 'turgor-exam-engine'),
            esc_attr((string) $settings['max'])
        );

        echo '<p class="description">' . esc_html__(
            'Write the task in the lesson text. Answers are marked under Turgor Exam Engine > Assignments.',
            'turgor-exam-engine'
        ) . '</p>';
    }

    public static function save(int $postId, WP_Post $post): void
    {
        if (BuilderRequest::isAutosave() || wp_is_post_revision($postId) || ! current_user_can('edit_post', $postId)) {
            return;
        }

        $nonce = isset($_POST[self::NONCE]) ? sanitize_key(wp_unslash($_POST[self::NONCE])) : '';

        if ($nonce === '' || wp_verify_nonce($nonce, self::NONCE) === false || ! isset($_POST['turgee_assignment_present'])) {
            return;
        }

        $max = isset($_POST['turgee_assignment_max']) && is_numeric($_POST['turgee_assignment_max'])
            ? (float) sanitize_text_field(wp_unslash($_POST['turgee_assignment_max']))
            : Assignments::DEFAULT_MAX;

        Assignments::saveSettings($postId, isset($_POST['turgee_assignment_on']), $max);
    }
}
