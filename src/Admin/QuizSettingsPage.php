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
use Turgor\LMS\Write\ReviewPolicy;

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
 * Full design: the quiz settings design notes.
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
        $errors = [];

        if (isset($_POST['turgee_quiz_settings_save'])) {
            if (! isset($_POST['_wpnonce']) || wp_verify_nonce(sanitize_key(wp_unslash($_POST['_wpnonce'])), self::SLUG) === false) {
                $errors[] = __('Security check failed. Reload the page and try again.', 'turgor-exam-engine');
            } else {
                $posted = static fn (string $key): string => isset($_POST[$key])
                    ? sanitize_text_field(wp_unslash($_POST[$key]))
                    : '';

                // Minutes on the form; seconds from anything older.
                $raw = [
                    'time_limit'         => isset($_POST['turgee_time_limit_minutes'])
                        ? QuizSettings::minutesToSeconds($posted('turgee_time_limit_minutes'))
                        : $posted('turgee_time_limit'),
                    'passing_percent'    => $posted('turgee_passing_percent'),
                    'max_attempts'       => $posted('turgee_max_attempts'),
                    'questions_per_page' => $posted('turgee_questions_per_page'),
                ];

                $clean = [];

                foreach ($raw as $setting => $value) {
                    try {
                        $clean[$setting] = QuizSettings::clean($setting, $value);
                    } catch (\InvalidArgumentException $e) {
                        $errors[] = $e->getMessage();
                    }
                }

                // All or nothing: half a set of defaults saved under a
                // "fix this" message would leave the page showing values
                // that are partly new and partly not.
                if ($errors === []) {
                    QuizSettings::setDefaults($clean);

                    ReviewPolicy::setSiteDefault($posted('turgee_review_policy'));

                    $notice = __('Saved. Every quiz that follows the site default for a setting now uses the new value; a quiz with its own value set keeps it.', 'turgor-exam-engine');
                }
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

        if ($errors !== []) {
            echo '<div class="notice notice-error"><p>' . esc_html__('Nothing was saved:', 'turgor-exam-engine') . '</p><ul>';

            foreach ($errors as $error) {
                echo '<li>' . esc_html($error) . '</li>';
            }

            echo '</ul></div>';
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
        echo '<p class="description">' . esc_html__(
            'A new quiz follows these. On any quiz\'s own edit screen, untick "Use site default" next to a setting to give that quiz its own value instead.',
            'turgor-exam-engine'
        ) . '</p>';

        echo '<form method="post">';
        wp_nonce_field(self::SLUG);
        echo '<div class="tg-quiz-settings__grid">';

        self::field(
            'tg-time-limit',
            'turgee_time_limit_minutes',
            'Time limit',
            QuizSettings::secondsToMinutes($defaults['time_limit']),
            'minutes',
            'Leave blank for untimed by default.',
            ['min' => '0', 'step' => 'any']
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
            'How many questions the player shows at once, by default. 0 shows them all on one page.',
            ['min' => '0', 'max' => '255']
        );

        echo '</div>'; // .tg-quiz-settings__grid

        echo '<p class="tg-quiz-settings__row"><label for="tg-review-policy"><strong>'
            . esc_html__('Show answers to students', 'turgor-exam-engine') . '</strong></label><br>'
            . '<select id="tg-review-policy" name="turgee_review_policy">';

        foreach (ReviewPolicy::labels() as $policy => $label) {
            printf(
                '<option value="%s"%s>%s</option>',
                esc_attr($policy),
                selected(ReviewPolicy::siteDefault(), $policy, false),
                esc_html($label)
            );
        }

        echo '</select><br><span class="description">' . esc_html__(
            'When a student can open the marked paper with the right answers. Hold them back for an exam that can be retaken or is still running. The score is always shown.',
            'turgor-exam-engine'
        ) . '</span></p>';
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
