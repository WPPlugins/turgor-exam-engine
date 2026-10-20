<?php
declare(strict_types=1);

namespace Turgor\LMS\Content;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Assets;

/**
 * Gutenberg blocks for the plugin's shortcodes.
 *
 * Each block is a thin, server-rendered wrapper: it builds the shortcode and
 * lets the shortcode's own handler draw it, so a block and the shortcode it
 * stands for can never disagree, and the shortcode's access checks and escaping
 * apply unchanged. Nothing is stored in the block beyond its settings.
 *
 * No build step: the editor side is plain JavaScript (assets/blocks.js) that
 * reads the list below from the page.
 */
final class Blocks
{
    public const CATEGORY = 'turgee';

    public const HANDLE = 'turgee-blocks';

    /**
     * Block slug => title, shortcode tag, and the settings it takes
     * (setting => label).
     *
     * @return array<string, array{title:string, tag:string, atts:array<string, string>}>
     */
    public static function definitions(): array
    {
        return [
            'courses'         => ['title' => __('Course list', 'turgor-exam-engine'), 'tag' => 'turgee_courses', 'atts' => []],
            'quizzes'         => ['title' => __('Quiz list', 'turgor-exam-engine'), 'tag' => 'turgee_quizzes', 'atts' => []],
            'quiz'            => ['title' => __('Quiz', 'turgor-exam-engine'), 'tag' => 'turgee_quiz', 'atts' => ['quiz_id' => __('Quiz ID', 'turgor-exam-engine')]],
            'course-progress' => ['title' => __('Course progress', 'turgor-exam-engine'), 'tag' => 'turgee_course_progress', 'atts' => ['course_id' => __('Course ID (blank: current course)', 'turgor-exam-engine')]],
            'course-content'  => ['title' => __('Course contents', 'turgor-exam-engine'), 'tag' => 'turgee_course_content', 'atts' => ['course_id' => __('Course ID (blank: current course)', 'turgor-exam-engine')]],
            'quiz-results'    => ['title' => __('My quiz results', 'turgor-exam-engine'), 'tag' => 'turgee_quiz_results', 'atts' => []],
            'profile'         => ['title' => __('Student profile', 'turgor-exam-engine'), 'tag' => 'turgee_profile', 'atts' => []],
            'login'           => ['title' => __('Sign-in form', 'turgor-exam-engine'), 'tag' => 'turgee_login', 'atts' => []],
            'breadcrumbs'     => ['title' => __('Breadcrumbs', 'turgor-exam-engine'), 'tag' => 'turgee_breadcrumbs', 'atts' => []],
        ];
    }

    public static function boot(): void
    {
        add_action('init', [self::class, 'register'], 25);
        add_filter('block_categories_all', [self::class, 'category']);
    }

    public static function register(): void
    {
        $definitions = self::definitions();

        wp_register_script(
            self::HANDLE,
            Assets::url() . 'blocks.js',
            ['wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n'],
            Assets::version('blocks.js'),
            true
        );

        $editor = [];

        foreach ($definitions as $slug => $definition) {
            $attributes = [];

            foreach (array_keys($definition['atts']) as $att) {
                $attributes[$att] = ['type' => 'string', 'default' => ''];
            }

            register_block_type('turgor-exam-engine/' . $slug, [
                'api_version'     => 3,
                'title'           => $definition['title'],
                'category'        => self::CATEGORY,
                'attributes'      => $attributes,
                'editor_script'   => self::HANDLE,
                'render_callback' => static fn (array $attributes): string => self::render($slug, $attributes),
            ]);

            $editor[] = [
                'name'  => 'turgor-exam-engine/' . $slug,
                'title' => $definition['title'],
                'atts'  => $definition['atts'],
            ];
        }

        wp_add_inline_script(self::HANDLE, 'window.turgeeBlocks = ' . wp_json_encode($editor) . ';', 'before');
    }

    /**
     * @param array<int, array<string, mixed>> $categories
     * @return array<int, array<string, mixed>>
     */
    public static function category(array $categories): array
    {
        $categories[] = ['slug' => self::CATEGORY, 'title' => __('Turgor Exam Engine', 'turgor-exam-engine')];

        return $categories;
    }

    /**
     * The shortcode for a block and its settings, run through do_shortcode().
     * A tag nobody registered (an add-on that is not active) draws nothing.
     *
     * @param array<string, mixed> $attributes
     */
    public static function render(string $slug, array $attributes): string
    {
        $definition = self::definitions()[$slug] ?? null;

        if ($definition === null || ! shortcode_exists($definition['tag'])) {
            return '';
        }

        $shortcode = $definition['tag'];

        foreach (array_keys($definition['atts']) as $att) {
            $value = isset($attributes[$att]) ? absint($attributes[$att]) : 0;

            if ($value > 0) {
                $shortcode .= ' ' . $att . '="' . $value . '"';
            }
        }

        return do_shortcode('[' . $shortcode . ']');
    }
}
