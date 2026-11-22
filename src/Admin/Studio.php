<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\Roles;
use Turgor\LMS\Assets;
use Turgor\LMS\Content\QuizPage;
use Turgor\LMS\Render\Kses;

/**
 * Turgor Exam Engine -> Questions: the Question Studio, where questions are
 * written one after another without a page load between them. The quiz
 * screen opens the same app in a drawer (QuizBuilder, enqueueApp()).
 *
 * The page is a mount point; the app is assets/studio/index.js, built from
 * studio/src/ (see package.json). Everything it saves goes through the
 * turgee/v1 question routes (Api\Handlers\Questions), which go through
 * QuestionWriter - the same rules as the importers.
 */
final class Studio
{
    public const SLUG = 'turgee-studio';

    public const CAPABILITY = Roles::MANAGE_QUESTIONS;

    private const HANDLE = 'turgee-studio';

    /** MathLive, vendored at assets/vendor/mathlive/ (MIT licence) by tools/vendor-studio.mjs. */
    public const MATHLIVE_VERSION = '0.111.4';

    /**
     * TinyMCE's table plugin, from the TinyMCE release WordPress bundles
     * (core ships TinyMCE without it), vendored at assets/vendor/tinymce-table/
     * (LGPL-2.1).
     */
    public const TINYMCE_TABLE_VERSION = '4.9.11';

    public static function boot(): void
    {
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
    }

    public static function url(string $hash = ''): string
    {
        return add_query_arg(['page' => self::SLUG], admin_url('admin.php')) . $hash;
    }

    public static function enqueue(string $hook): void
    {
        if (strpos($hook, self::SLUG) === false) {
            return;
        }

        Chrome::enqueue();
        self::addHelp();
        self::enqueueApp();
    }

    /** The Help tab at the top of the Studio page: the keyboard shortcuts. */
    public static function addHelp(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if ($screen === null) {
            return;
        }

        $keys = [
            [__('Ctrl+Enter', 'turgor-exam-engine'), __('Save the question.', 'turgor-exam-engine')],
            [__('Ctrl+Shift+Enter', 'turgor-exam-engine'), __('Save, then start the next question with the same settings.', 'turgor-exam-engine')],
            [__('Ctrl+D', 'turgor-exam-engine'), __('Duplicate the question.', 'turgor-exam-engine')],
            [__('Alt+1 to Alt+9', 'turgor-exam-engine'), __('Mark that answer correct.', 'turgor-exam-engine')],
            [__('Ctrl+M', 'turgor-exam-engine'), __('In a formatted field: insert a formula.', 'turgor-exam-engine')],
            [__('Ctrl+Shift+M', 'turgor-exam-engine'), __('In a formatted field: insert a chemical formula.', 'turgor-exam-engine')],
            [__('/', 'turgor-exam-engine'), __('Search the question list (when you are not typing in a field).', 'turgor-exam-engine')],
        ];

        $rows = '';
        foreach ($keys as [$key, $does]) {
            $rows .= sprintf('<li><kbd>%s</kbd> %s</li>', esc_html($key), esc_html($does));
        }

        $screen->add_help_tab([
            'id'      => 'turgee-studio-keys',
            'title'   => __('Keyboard shortcuts', 'turgor-exam-engine'),
            'content' => '<p>' . esc_html__('On a Mac, use Cmd for Ctrl and Option for Alt.', 'turgor-exam-engine') . '</p><ul>' . $rows . '</ul>',
        ]);
        $screen->add_help_tab([
            'id'      => 'turgee-studio-about',
            'title'   => __('About the Studio', 'turgor-exam-engine'),
            'content' => '<p>' . esc_html__('Every question on the site, whichever quizzes it is on. A change saved here reaches every quiz that uses the question. To add questions to a quiz, open the quiz: its question list can search this bank or write a new question in a drawer.', 'turgor-exam-engine') . '</p>',
        ]);
    }

    public static function available(): bool
    {
        return is_file(self::assetFile());
    }

    /**
     * The Studio's script, styles and what it reaches for (KaTeX, TinyMCE, the
     * media library), on whatever screen hosts it: the Studio page, or the
     * quiz edit screen's drawer. Safe to call twice.
     */
    public static function enqueueApp(): void
    {
        if (! is_file(self::assetFile()) || wp_script_is(self::HANDLE, 'enqueued')) {
            return;
        }

        /** @var array{dependencies: string[], version: string} $asset */
        $asset = require self::assetFile();

        $base = Assets::url();

        // Formulas in fields and in the preview are drawn by the same KaTeX
        // copy the quiz player uses.
        wp_register_script('turgee-katex', $base . 'vendor/katex/katex.min.js', [], QuizPage::KATEX_VERSION, true);
        wp_enqueue_style('turgee-katex', $base . 'vendor/katex/katex.min.css', [], QuizPage::KATEX_VERSION);

        // The preview uses the player's own classes, so its stylesheet.
        wp_enqueue_style('turgee-studio-player', $base . 'quiz-player.css', [], Assets::version('quiz-player.css'));

        // TinyMCE for formatted fields; the media library for images. Both
        // print in the footer after the app, which only reaches for them
        // when an author focuses a field. Core prints TinyMCE (in the footer,
        // at admin_print_footer_scripts priority 45) only when
        // user_can_richedit(), which is false for an author who ticked
        // "Disable the visual editor when writing" - and every formatted
        // field here needs it. So rich editing is allowed for that print
        // only; the rest of the request keeps the author's choice.
        wp_enqueue_editor();
        add_action('admin_print_footer_scripts', [self::class, 'allowRichEditing'], 44);
        add_action('admin_print_footer_scripts', [self::class, 'restoreRichEditing'], 46);
        wp_enqueue_media();

        wp_enqueue_script(
            self::HANDLE,
            $base . 'studio/index.js',
            array_merge($asset['dependencies'], ['turgee-katex']),
            $asset['version'],
            true
        );
        wp_add_inline_script(
            self::HANDLE,
            'window.turgeeStudio = ' . wp_json_encode([
                'userId'      => get_current_user_id(),
                'math'        => ['delimiters' => QuizPage::MATH_DELIMITERS],
                // Fetched the first time the formula popup opens, not before.
                'mathlive'    => [
                    'script' => $base . 'vendor/mathlive/mathlive.min.js?ver=' . self::MATHLIVE_VERSION,
                    'fonts'  => $base . 'vendor/mathlive/fonts',
                ],
                'tablePlugin' => $base . 'vendor/tinymce-table/plugin.min.js?ver=' . self::TINYMCE_TABLE_VERSION,
            ]) . ';',
            'before'
        );
        wp_set_script_translations(self::HANDLE, 'turgor-exam-engine');

        wp_enqueue_style('wp-components');
        wp_enqueue_style(self::HANDLE, $base . 'studio/index.css', ['wp-components'], $asset['version']);
        wp_style_add_data(self::HANDLE, 'rtl', 'replace');
    }

    /** @internal Hooked by enqueue() around core's editor script print. */
    public static function allowRichEditing(): void
    {
        add_filter('user_can_richedit', '__return_true', PHP_INT_MAX);
    }

    /** @internal Hooked by enqueue() around core's editor script print. */
    public static function restoreRichEditing(): void
    {
        remove_filter('user_can_richedit', '__return_true', PHP_INT_MAX);
    }

    public static function render(): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to view this page.', 'turgor-exam-engine'));
        }

        echo '<div class="wrap tg-admin">';
        echo wp_kses(
            Chrome::header(
                __('Question Studio', 'turgor-exam-engine'),
                'flag',
                __('Every question on the site, whichever quizzes it is on. Edit one here and every quiz that uses it changes with it.', 'turgor-exam-engine')
            ),
            Kses::allowed()
        );

        if (! is_file(self::assetFile())) {
            echo '<div class="notice notice-error"><p>'
                . esc_html__('Question Studio\'s files are missing from this copy of the plugin. Reinstall the plugin to restore them.', 'turgor-exam-engine')
                . '</p></div></div>';

            return;
        }

        echo '<div id="turgee-studio-root"><p>' . esc_html__('Loading…', 'turgor-exam-engine') . '</p></div>';
        echo '<noscript><p>' . esc_html__('Question Studio needs JavaScript.', 'turgor-exam-engine') . '</p></noscript>';
        echo '</div>';
    }

    private static function assetFile(): string
    {
        return dirname(__DIR__, 2) . '/assets/studio/index.asset.php';
    }
}
