<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * A site's own defaults for the four quiz settings that already have real
 * enforcement behind them (time limit, passing score, retake limit, question
 * pagination), plus the single place that resolves what one quiz actually
 * uses right now - its own stored value, or the site default when that
 * quiz's own "use the default" flag is on.
 *
 * WHY THIS EXISTS: the site owner, directly, looking at LearnDash's own ~30-toggle
 * quiz settings screen - "i want better ui than this with simplified and
 * global settings for quiz with option to overwrite individual quiz
 * setting." Full scoping in
 * the design notes, 2026-08-27-quiz-settings-design.md: these four are
 * the only settings with real backing to build a global/override layer on
 * top of; everything else on that screen is either dead weight the original
 * quiz engine deliberately never built, or a separate feature decision.
 *
 * WHY effective() EXISTS AT ALL, RATHER THAN LETTING EACH CALLER CHECK THE FLAG
 *
 * `QuizAttempt::start()/availability()/passed()`, `CompletionRules::
 * quizBlockers()` and `PaperReader` each currently read one of these four
 * columns directly. If each one grew its own "is the default flag set"
 * check, the whole feature is only as safe as four different pieces of code
 * agreeing - the same reasoning `CourseAccess`/`Entitlements` already follow
 * for access checks, and `Routes::claimed()` follows for route cutover: one
 * place decides, everything else asks it.
 *
 * WHY THE DEFAULT FLAG, NOT A SECOND MEANING FOR NULL
 *
 * `time_limit`/`passing_percent`/`max_attempts` are already nullable and
 * NULL already means something specific for every quiz imported so far
 * (untimed, always-passes, unlimited retakes). Reusing NULL to also mean
 * "inherit the site default" would silently change every existing quiz's
 * behaviour the moment a default is ever saved. `turgee_quizzes.uses_default_*`
 * defaults to 0 for every quiz - shipping this schema change is a no-op
 * until an editor explicitly opts a quiz in via the builder.
 */
final class QuizSettings
{
    public const OPTION = 'turgee_quiz_default_settings';

    /**
     * The only settings this class knows about - deliberately not "every
     * column on turgee_quizzes", so a typo'd setting name fails loudly rather
     * than silently querying a column that was never meant to be
     * overridable this way. Public so QuizBuilder can iterate the same list
     * when rendering and saving the per-quiz override UI, rather than
     * keeping a second copy of these four names.
     */
    public const MANAGED_SETTINGS = ['time_limit', 'passing_percent', 'max_attempts', 'questions_per_page'];

    /**
     * The site's own defaults, in the same raw string-or-null shape
     * `$wpdb->get_var()`/`get_row()` already return for these columns - so
     * a caller casts a default exactly the way it already casts a quiz's
     * own value, and effective() can hand back either one without the
     * caller needing to know which it got.
     *
     * @return array{time_limit:?string, passing_percent:?string, max_attempts:?string, questions_per_page:string}
     */
    public static function defaults(): array
    {
        $stored = get_option(self::OPTION);
        $stored = is_array($stored) ? $stored : [];

        return [
            'time_limit'         => self::normalize($stored['time_limit'] ?? null),
            'passing_percent'    => self::normalize($stored['passing_percent'] ?? null),
            'max_attempts'       => self::normalize($stored['max_attempts'] ?? null),
            // Matches turgee_quizzes.questions_per_page's own schema default -
            // this setting has no "unset" meaning the way the other three
            // do, so falling back to null here would just move the same
            // problem one layer up.
            'questions_per_page' => self::normalize($stored['questions_per_page'] ?? null) ?? '1',
        ];
    }

    /**
     * @param array{time_limit?:mixed, passing_percent?:mixed, max_attempts?:mixed, questions_per_page?:mixed} $values
     */
    public static function setDefaults(array $values): void
    {
        update_option(self::OPTION, [
            'time_limit'         => self::normalize($values['time_limit'] ?? null),
            'passing_percent'    => self::normalize($values['passing_percent'] ?? null),
            'max_attempts'       => self::normalize($values['max_attempts'] ?? null),
            'questions_per_page' => self::normalize($values['questions_per_page'] ?? null) ?? '1',
        ], false);
    }

    /**
     * What this quiz actually uses for ONE setting, right now: its own
     * stored value, or the site default when this quiz's own
     * `uses_default_<setting>` flag is on.
     *
     * @throws \InvalidArgumentException for a setting this class does not manage.
     * @throws \RuntimeException for a quiz id that does not exist.
     */
    public static function effective(int $quizId, string $setting): ?string
    {
        self::assertManaged($setting);

        global $wpdb;

        $flag = 'uses_default_' . $setting;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT %i, %i FROM %i WHERE id = %d',
            $setting,
            $flag,
            Tables::quizzes(),
            $quizId
        ));

        if ($row === null) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new \RuntimeException("Unknown quiz id: {$quizId}");
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        if ((int) $row->$flag === 1) {
            return self::defaults()[$setting];
        }

        return $row->$setting;
    }

    /**
     * This quiz's OWN stored values and override flags, straight off
     * turgee_quizzes - for an editor to see and change on the quiz's own
     * screen. Distinct from effective(): this is always what the quiz
     * itself holds, never substituted with the site default, so the
     * builder can show "your own value is X" even while the default flag
     * is on and X is not what's actually being applied.
     *
     * @return array{
     *     time_limit:?string, passing_percent:?string, max_attempts:?string, questions_per_page:string,
     *     uses_default_time_limit:bool, uses_default_passing_percent:bool,
     *     uses_default_max_attempts:bool, uses_default_questions_per_page:bool
     * }
     * @throws \RuntimeException for a quiz id that does not exist.
     */
    public static function ownValues(int $quizId): array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT time_limit, passing_percent, max_attempts, questions_per_page,
                    uses_default_time_limit, uses_default_passing_percent,
                    uses_default_max_attempts, uses_default_questions_per_page
               FROM %i WHERE id = %d',
            Tables::quizzes(),
            $quizId
        ));

        if ($row === null) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new \RuntimeException("Unknown quiz id: {$quizId}");
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return [
            'time_limit'                      => $row->time_limit,
            'passing_percent'                 => $row->passing_percent,
            'max_attempts'                     => $row->max_attempts,
            'questions_per_page'               => $row->questions_per_page,
            'uses_default_time_limit'          => (int) $row->uses_default_time_limit === 1,
            'uses_default_passing_percent'     => (int) $row->uses_default_passing_percent === 1,
            'uses_default_max_attempts'        => (int) $row->uses_default_max_attempts === 1,
            'uses_default_questions_per_page'  => (int) $row->uses_default_questions_per_page === 1,
        ];
    }

    /**
     * Writes this quiz's own value for one setting. Never touches the
     * uses_default_* flag - the builder calls this only when an editor has
     * left "use the site default" unticked, and setUsesDefault() below is
     * the only thing that flips the flag itself.
     */
    public static function setOwnValue(int $quizId, string $setting, ?string $value): void
    {
        self::assertManaged($setting);

        global $wpdb;

        $wpdb->update(Tables::quizzes(), [$setting => $value], ['id' => $quizId]);
    }

    /**
     * Flips ONE setting's "use the site default" flag, without touching the
     * quiz's own stored value - so ticking the box and later unticking it
     * hands back exactly what was there before, per the design's own
     * "unlosable" rule (it is still just a column, never overwritten while
     * the flag is on).
     */
    public static function setUsesDefault(int $quizId, string $setting, bool $usesDefault): void
    {
        self::assertManaged($setting);

        global $wpdb;

        $wpdb->update(
            Tables::quizzes(),
            ['uses_default_' . $setting => $usesDefault ? 1 : 0],
            ['id' => $quizId]
        );
    }

    private static function assertManaged(string $setting): void
    {
        if (! in_array($setting, self::MANAGED_SETTINGS, true)) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new \InvalidArgumentException("QuizSettings does not manage \"{$setting}\".");
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
    }

    /**
     * '' and null both mean "nothing configured" for these settings - a
     * form field left blank posts as '', and treating that differently from
     * never having been set at all would be a distinction with no use.
     */
    /**
     * One setting's typed value, checked and in the shape its column takes.
     *
     * The columns are integers and decimals, and a value written to them
     * unchecked is coerced by MySQL rather than refused - "abc" becomes 0,
     * which for max_attempts reads as unlimited and for time_limit as a
     * zero-second paper. So every editor-typed value comes through here.
     *
     * Blank means "not set" (untimed, no pass mark, unlimited), except for
     * questions_per_page, whose column is NOT NULL and whose blank means
     * the schema's own default of one.
     *
     * @throws \InvalidArgumentException with a message an editor can act on.
     */
    public static function clean(string $setting, string $raw): ?string
    {
        self::assertManaged($setting);

        $raw = trim($raw);

        if ($raw === '') {
            return $setting === 'questions_per_page' ? '1' : null;
        }

        if (! is_numeric($raw)) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new \InvalidArgumentException(sprintf(
                /* translators: 1: the setting's name, 2: what was typed */
                __('%1$s must be a number, not "%2$s".', 'turgor-exam-engine'),
                self::label($setting),
                $raw
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $number = (float) $raw;

        switch ($setting) {
            case 'passing_percent':
                if ($number < 0 || $number > 100) {
                    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
                    throw new \InvalidArgumentException(
                        __('The passing score must be between 0 and 100.', 'turgor-exam-engine')
                    );
                    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
                }

                return (string) round($number, 2);

            case 'time_limit':
                $seconds = (int) round($number);

                if ($seconds < 1) {
                    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
                    throw new \InvalidArgumentException(
                        __('The time limit must be more than zero. Leave it blank for an untimed quiz.', 'turgor-exam-engine')
                    );
                    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
                }

                return (string) $seconds;

            case 'max_attempts':
                if ($number < 0 || floor($number) !== $number) {
                    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
                    throw new \InvalidArgumentException(
                        __('The retake limit must be a whole number, 0 or more (0 or blank means unlimited).', 'turgor-exam-engine')
                    );
                    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
                }

                return (string) (int) $number;

            default: // questions_per_page
                if ($number < 0 || $number > 255 || floor($number) !== $number) {
                    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
                    throw new \InvalidArgumentException(
                        __('Questions per page must be a whole number from 0 to 255 (0 shows every question on one page).', 'turgor-exam-engine')
                    );
                    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
                }

                return (string) (int) $number;
        }
    }

    /**
     * Minutes, as an editor types them, to the seconds the column stores.
     * Blank stays blank, and anything that is not a number is passed through
     * untouched so clean() can refuse it with the editor's own text.
     */
    public static function minutesToSeconds(string $minutes): string
    {
        $minutes = trim($minutes);

        if ($minutes === '' || ! is_numeric($minutes)) {
            return $minutes;
        }

        return (string) (int) round((float) $minutes * 60);
    }

    /**
     * Stored seconds as minutes for a form - "90" seconds is "1.5".
     */
    public static function secondsToMinutes(?string $seconds): string
    {
        if ($seconds === null || $seconds === '' || ! is_numeric($seconds)) {
            return '';
        }

        return (string) round(((float) $seconds) / 60, 2);
    }

    public static function label(string $setting): string
    {
        switch ($setting) {
            case 'time_limit':
                return __('Time limit', 'turgor-exam-engine');
            case 'passing_percent':
                return __('Passing score', 'turgor-exam-engine');
            case 'max_attempts':
                return __('Retake limit', 'turgor-exam-engine');
            default:
                return __('Questions per page', 'turgor-exam-engine');
        }
    }

    private static function normalize(mixed $value): ?string
    {
        return ($value === null || $value === '') ? null : (string) $value;
    }
}
