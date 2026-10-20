<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\Drip;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Write\QuizWindow;
use WP_Post;

/**
 * The "Release" box on a lesson, topic or quiz: when it opens for students.
 *
 * Saves only when the box was drawn on the form that posted (the marker
 * field), so Quick Edit or a bulk change cannot clear a schedule.
 */
final class DripBox
{
    public const NONCE = 'turgee_drip';

    public static function boot(): void
    {
        foreach (Types::steps() as $type) {
            add_action('add_meta_boxes_' . $type, [self::class, 'addMetaBox']);
            add_action('save_post_' . $type, [self::class, 'save'], 10, 2);
        }
    }

    public static function addMetaBox(WP_Post $post): void
    {
        add_meta_box(
            'turgee-drip',
            __('Release', 'turgor-exam-engine'),
            [self::class, 'render'],
            $post->post_type,
            'side',
            'default'
        );
    }

    public static function render(WP_Post $post): void
    {
        $rules = Drip::rules($post->ID);

        wp_nonce_field(self::NONCE, self::NONCE);
        echo '<input type="hidden" name="turgee_drip_present" value="1">';

        printf(
            '<p><label>%s<br><input type="number" min="0" step="1" class="small-text" name="turgee_drip_days" value="%s"> %s</label></p>',
            esc_html__('Opens after', 'turgor-exam-engine'),
            esc_attr($rules['days'] === null ? '' : (string) $rules['days']),
            esc_html__('days', 'turgor-exam-engine')
        );

        printf(
            '<p><label>%s<br><input type="datetime-local" name="turgee_drip_date" value="%s"></label></p>',
            esc_html__('Not before', 'turgor-exam-engine'),
            esc_attr(QuizWindow::utcToLocalInput($rules['date']))
        );

        echo '<p class="description">' . esc_html__(
            'Hold this back for students. "Opens after" counts days from when their access to the course began; "Not before" is a date in your site\'s timezone. With both, the later one applies. Leave both blank to open it straight away.',
            'turgor-exam-engine'
        ) . '</p>';
    }

    public static function save(int $postId, WP_Post $post): void
    {
        if (BuilderRequest::isAutosave() || wp_is_post_revision($postId)) {
            return;
        }

        if (! in_array($post->post_type, Types::steps(), true) || ! current_user_can('edit_post', $postId)) {
            return;
        }

        $nonce = isset($_POST[self::NONCE]) ? sanitize_key(wp_unslash($_POST[self::NONCE])) : '';

        if ($nonce === '' || wp_verify_nonce($nonce, self::NONCE) === false || ! isset($_POST['turgee_drip_present'])) {
            return;
        }

        $days = isset($_POST['turgee_drip_days']) ? absint(wp_unslash($_POST['turgee_drip_days'])) : 0;
        $date = isset($_POST['turgee_drip_date']) ? QuizWindow::localToUtc(sanitize_text_field(wp_unslash($_POST['turgee_drip_date']))) : null;

        Drip::save($postId, $days > 0 ? $days : null, $date);
    }
}
