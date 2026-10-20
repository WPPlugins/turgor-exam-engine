<?php
declare(strict_types=1);

namespace Turgor\LMS\Privacy;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Registers the plugin with WordPress's personal-data tools and adds a
 * paragraph to the suggested privacy policy.
 */
final class Privacy
{
    public const KEY = 'turgor-exam-engine';

    public static function boot(): void
    {
        add_filter('wp_privacy_personal_data_exporters', [self::class, 'registerExporter']);
        add_filter('wp_privacy_personal_data_erasers', [self::class, 'registerEraser']);
        add_action('deleted_user', [Eraser::class, 'onUserDeleted']);
        add_action('admin_init', [self::class, 'addPolicyText']);
    }

    /**
     * @param array<string, mixed> $exporters
     * @return array<string, mixed>
     */
    public static function registerExporter(array $exporters): array
    {
        $exporters[self::KEY] = [
            'exporter_friendly_name' => __('Turgor Exam Engine', 'turgor-exam-engine'),
            'callback'               => [Exporter::class, 'export'],
        ];

        return $exporters;
    }

    /**
     * @param array<string, mixed> $erasers
     * @return array<string, mixed>
     */
    public static function registerEraser(array $erasers): array
    {
        $erasers[self::KEY] = [
            'eraser_friendly_name' => __('Turgor Exam Engine', 'turgor-exam-engine'),
            'callback'             => [Eraser::class, 'erase'],
        ];

        return $erasers;
    }

    public static function addPolicyText(): void
    {
        if (! function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        wp_add_privacy_policy_content(
            __('Turgor Exam Engine', 'turgor-exam-engine'),
            wp_kses_post(
                '<h2>' . __('Courses and quizzes', 'turgor-exam-engine') . '</h2>'
                . '<p class="privacy-policy-tutorial">' . __('Suggested text. Edit it to match how your site uses the plugin.', 'turgor-exam-engine') . '</p>'
                . '<p>' . __('When a signed-in student takes a quiz or follows a course, this site stores their quiz attempts and the answers they gave, the lessons they have completed, how long they spent on lessons, any ratings or problem reports they send, and the courses they have access to. This data is kept in this site\'s own database and is not sent to any other service by the plugin. Students can ask for a copy of it, or for it to be erased, through the site\'s privacy contact. Records of purchases are kept for as long as the law requires.', 'turgor-exam-engine') . '</p>'
            )
        );
    }
}
