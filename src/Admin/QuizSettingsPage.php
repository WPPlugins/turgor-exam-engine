<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Assets;
use Turgor\LMS\Render\Icon;
use Turgor\LMS\Render\Kses;
use Turgor\LMS\Write\QuizSettings;

/**
 * The global defaults for the four quiz settings that have real backing in
 * the engine - time limit, passing score, retake limit, question
 * pagination. Per-quiz OVERRIDE of any of these lives on the quiz's own
 * edit screen (QuizBuilder), not here - this page only ever sets what a
 * quiz falls back to when it hasn't been told to use its own value.
 *
 * WHY ITS OWN PAGE, NOT A SECTION ON THE TOOLS PAGE
 *
 * the site owner, directly: "settings in quiz menu would be better for global
 * settings." The Tools page is a diagnostic/migration console someone
 * visits once to run an import or flip a cutover switch; this is a real
 * settings screen an admin returns to, the same distinction that puts it
 * under the LMS menu next to Quizzes rather than folded into Tools.
 *
 * SAME CARD LANGUAGE AS SettingsPage AND THE OVERVIEW HERO, NOT ITS OWN
 * LOOK. the site owner: "do like this for every admin page." The logic below is
 * byte-for-byte what it was - same field names, same nonce action, same
 * QuizSettings::setDefaults() call - only the markup and the CSS changed.
 *
 * Full design: the design notes, 2026-08-27-quiz-settings-design.md.
 */
final class QuizSettingsPage
{
    private const SLUG       = 'turgee-quiz-settings';
    private const CAPABILITY = 'manage_options';

    public static function slug(): string
    {
        return self::SLUG;
    }

    public static function boot(): void
    {
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
    }

    public static function enqueue(string $hook): void
    {
        if (strpos($hook, self::SLUG) === false) {
            return;
        }

        Chrome::enqueue();

        wp_enqueue_style(
            'turgee-quiz-settings',
            Assets::url() . 'quiz-settings.css',
            [Chrome::HANDLE],
            Assets::version('quiz-settings.css')
        );
    }

    public static function render(): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            wp_die('You do not have permission to view this page.');
        }

        $notice = '';

        if (isset($_POST['turgee_quiz_settings_save'])) {
            if (! isset($_POST['_wpnonce']) || wp_verify_nonce(sanitize_key(wp_unslash($_POST['_wpnonce'])), self::SLUG) === false) {
                $notice = 'Security check failed. Reload the page and try again.';
            } else {
                QuizSettings::setDefaults([
                    'time_limit'         => isset($_POST['turgee_time_limit']) ? sanitize_text_field(wp_unslash($_POST['turgee_time_limit'])) : '',
                    'passing_percent'    => isset($_POST['turgee_passing_percent']) ? sanitize_text_field(wp_unslash($_POST['turgee_passing_percent'])) : '',
                    'max_attempts'       => isset($_POST['turgee_max_attempts']) ? sanitize_text_field(wp_unslash($_POST['turgee_max_attempts'])) : '',
                    'questions_per_page' => isset($_POST['turgee_questions_per_page']) ? sanitize_text_field(wp_unslash($_POST['turgee_questions_per_page'])) : '',
                ]);

                $notice = 'Saved. A quiz only uses these when its own "use the site default" '
                    . 'box is ticked on its edit screen - nothing changes for a quiz that '
                    . 'still has its own value set.';
            }
        }

        $defaults = QuizSettings::defaults();

        echo '<div class="wrap tg-admin tg-quiz-settings">';

        echo wp_kses(
            Chrome::header(
                __('Quiz Settings', 'turgor-exam-engine'),
                'gear',
                __('Starting values for every new quiz. An individual quiz can still override any of them.', 'turgor-exam-engine')
            ),
            Kses::allowed()
        );

        if ($notice !== '') {
            echo '<div class="notice notice-success"><p>' . esc_html($notice) . '</p></div>';
        }

        echo '<section class="tg-settings__card">';
        echo wp_kses(
            sprintf(
                '<h2>%s %s</h2>',
                Icon::html('gear', ['aria-hidden' => 'true']),
                esc_html__('Sitewide quiz defaults', 'turgor-exam-engine')
            ),
            Kses::allowed()
        );
        echo '<p class="description">Sitewide defaults for the four quiz settings this engine '
            . 'actually enforces. A quiz keeps using its own value unless an editor explicitly '
            . 'ticks "use the site default" for that setting on the quiz\'s own edit screen.</p>';

        echo '<form method="post">';
        wp_nonce_field(self::SLUG);
        echo '<div class="tg-quiz-settings__grid">';

        self::field(
            'tg-time-limit',
            'turgee_time_limit',
            'Time limit',
            (string) ($defaults['time_limit'] ?? ''),
            'seconds',
            'Leave blank for untimed by default.'
        );

        self::field(
            'tg-passing-percent',
            'turgee_passing_percent',
            'Passing score',
            (string) ($defaults['passing_percent'] ?? ''),
            '%',
            'Leave blank to pass on any submitted attempt by default.',
            ['min' => '0', 'max' => '100', 'step' => '0.01']
        );

        self::field(
            'tg-max-attempts',
            'turgee_max_attempts',
            'Retake limit',
            (string) ($defaults['max_attempts'] ?? ''),
            'attempts',
            'Leave blank for unlimited attempts by default.'
        );

        self::field(
            'tg-questions-per-page',
            'turgee_questions_per_page',
            'Questions per page',
            (string) $defaults['questions_per_page'],
            '',
            'How many questions the player shows at once, by default.',
            ['min' => '1']
        );

        echo '</div>'; // .tg-quiz-settings__grid
        echo '<p><button type="submit" name="turgee_quiz_settings_save" value="1" '
            . 'class="button button-primary">Save defaults</button></p>';
        echo '</form>';
        echo '</section>';
        echo '</div>';
    }

    /**
     * One field, one card cell - the same value/name/id/description every
     * field always had, just laid out in a grid instead of a form-table
     * row. $extra carries the odd attribute a specific field needs
     * (passing_percent's 0-100 range, questions_per_page's minimum of 1)
     * without every OTHER field's call site needing to pass empty ones.
     *
     * @param array<string, string> $extra
     */
    private static function field(
        string $id,
        string $name,
        string $label,
        string $value,
        string $suffix,
        string $description,
        array $extra = []
    ): void {
        $attrs = '';

        foreach ($extra as $attribute => $attrValue) {
            $attrs .= sprintf(' %s="%s"', esc_attr($attribute), esc_attr($attrValue));
        }

        echo '<div class="tg-quiz-settings__field">';
        printf('<label for="%s">%s</label>', esc_attr($id), esc_html($label));
        $field = sprintf(
            '<div class="tg-quiz-settings__input"><input type="number" id="%s" name="%s" value="%s"%s>%s</div>',
            esc_attr($id),
            esc_attr($name),
            esc_attr($value),
            $attrs,
            $suffix === '' ? '' : '<span>' . esc_html($suffix) . '</span>'
        );

        echo wp_kses($field, Kses::allowed());
        printf('<p class="description">%s</p>', esc_html($description));
        echo '</div>';
    }
}
