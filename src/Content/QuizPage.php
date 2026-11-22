<?php
declare(strict_types=1);

namespace Turgor\LMS\Content;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Assets;
use Turgor\LMS\Render\Kses;
use Turgor\LMS\Render\QuizPlayer;

/**
 * Putting the quiz player where LearnDash used to put the quiz.
 *
 * HOW A QUIZ GETS ON A QUIZ PAGE TODAY
 *
 * Not through a widget. The content survey found four Elementor templates
 * carrying LearnDash widgets and none of them carries a quiz - the quiz
 * template has only `ld-course-infobar` on it. LearnDash puts the quiz there
 * with a `the_content` filter (class-ld-cpt-instance.php, `template_content`),
 * so the quiz body is not in the post and not in the template. It is appended
 * at render time.
 *
 * Which means removing LearnDash removes the quiz from 355 quiz pages and
 * leaves the post's own content behind - usually nothing at all. A blank page
 * where a quiz was, returning 200, with nothing on it saying why.
 *
 * So this appends in the same place, by the same mechanism. Same rule as
 * PostTypes, ElementorWidgets and Shortcodes: stand aside entirely while
 * LearnDash is active, take over the moment it is gone.
 *
 * THE PROBE FOR "IS LEARNDASH STILL DOING THIS"
 *
 * There is no registration to inspect for a content filter the way there is
 * for a post type or a widget, so this asks whether `[ld_quiz]` is registered.
 * That is a proxy rather than the thing itself, and it is named as one - but
 * it is a good one: the shortcode and the content filter are registered by the
 * same plugin in the same load, so one being present means the other is. If
 * they ever came apart, the failure is two quizzes on one page, which is
 * loud - not zero, which is silent.
 *
 * BOTH SHORTCODES, FOR TWO DIFFERENT REASONS
 *
 * `[turgee_quiz]` is ours and always registered: it is how a quiz gets deliberately
 * placed on a page that is not a quiz post.
 *
 * `[ld_quiz]` is LearnDash's and this plugin never registers it: a plugin
 * may only register names under its own prefix. Its presence is only read,
 * as the sign that LearnDash is still serving quizzes (see
 * learnDashIsServingQuizzes()). A migrated page using [ld_quiz] is pointed at
 * [turgee_quiz] by the Migration pre-check.
 */
final class QuizPage
{
    public const SHORTCODE = 'turgee_quiz';

    /** The Quiz block, which renders the same shortcode. */
    public const BLOCK = 'turgor-exam-engine/quiz';

    /** LearnDash's own tag, read but never registered. Confirmed against sfwd-lms/includes/shortcodes/ld_quiz.php. */
    public const LEARNDASH_SHORTCODE = 'ld_quiz';


    public const HANDLE = 'turgee-quiz-player';

    /** The KaTeX release vendored at assets/vendor/katex/ (MIT licence). */
    public const KATEX_VERSION = '0.16.11';

    /**
     * Where a formula starts and ends in question HTML, for KaTeX's
     * auto-render. THE one list: the quiz player gets it in
     * window.turgeeMath and Question Studio in window.turgeeStudio.math, so
     * a formula an author previews renders the same for students. A single
     * $ is not a delimiter, so a price in a question stays a price.
     */
    public const MATH_DELIMITERS = [
        ['left' => '$$', 'right' => '$$', 'display' => true],
        ['left' => '\\[', 'right' => '\\]', 'display' => true],
        ['left' => '\\(', 'right' => '\\)', 'display' => false],
    ];

    public static function boot(): void
    {
        // Priority 20 on init, after LearnDash's default-priority registration.
        // At equal priority the winner would be load order, which is a
        // coincidence rather than a rule.
        add_action('init', [self::class, 'registerShortcodes'], 20);
        add_action('wp_enqueue_scripts', [self::class, 'registerAssets']);
        add_filter('the_content', [self::class, 'appendPlayer'], 20);
    }

    public static function registerShortcodes(): void
    {
        add_shortcode(self::SHORTCODE, [self::class, 'shortcode']);
    }

    /**
     * [turgee_quiz] and, when nobody else answers to it, [ld_quiz].
     *
     * `quiz_id` is accepted under LearnDash's own attribute name too, so a
     * page that already says `[ld_quiz quiz_id="123"]` keeps working without
     * being edited.
     *
     * @param array<string, string>|string $atts
     */
    public static function shortcode($atts = []): string
    {
        $atts = shortcode_atts(
            ['quiz_id' => 0, 'id' => 0],
            is_array($atts) ? $atts : [],
            self::SHORTCODE
        );

        $quizPostId = (int) $atts['quiz_id'] ?: (int) $atts['id'];

        if ($quizPostId <= 0) {
            $quizPostId = (int) get_the_ID();
        }

        return Kses::html(self::render($quizPostId));
    }

    /**
     * Appends the player to a single quiz post, where LearnDash used to.
     */
    public static function appendPlayer(string $content): string
    {
        // is_singular / in_the_loop / is_main_query, together, are what stop
        // this from firing inside an excerpt, a related-posts widget, or a
        // secondary query on some other page - each of which calls the_content
        // and none of which wants a quiz appended to it.
        $inScope = is_singular(Types::quiz()) && in_the_loop() && is_main_query();

        if (! self::shouldAppend($content, $inScope)) {
            return $content;
        }

        return $content . Kses::html(self::render((int) get_the_ID()));
    }

    /**
     * The part of appendPlayer() worth testing, with the WordPress
     * conditionals passed in rather than asked for.
     *
     * `$inScope` is one line of plumbing in the caller. The two decisions here
     * are the ones that can actually be wrong, and they are the ones that
     * produce a visible defect when they are: a second quiz on the page, or a
     * quiz on a page that never asked for one.
     */
    public static function shouldAppend(string $content, bool $inScope): bool
    {
        if (! $inScope) {
            return false;
        }

        if (self::learnDashIsServingQuizzes()) {
            return false;
        }

        // Somebody has already placed the player by hand. Appending as well
        // would put the same quiz on the page twice - two attempt buttons, two
        // clocks - and it is the sort of thing that gets fixed by removing the
        // shortcode, which then silently changes nothing.
        return ! has_shortcode($content, self::SHORTCODE)
            && ! has_shortcode($content, Shortcodes::legacyName(self::SHORTCODE))
            && ! has_block(self::BLOCK, $content);
    }

    /**
     * A proxy, and named as one. See the class docblock. [ld_quiz] can only
     * be registered by LearnDash, since this plugin never registers it.
     */
    public static function learnDashIsServingQuizzes(): bool
    {
        return shortcode_exists(self::LEARNDASH_SHORTCODE);
    }

    /**
     * Assets are registered on every front-end request and enqueued only where
     * the player renders. Registering is cheap - it adds a row to an array -
     * and it means enqueueing from inside a shortcode works, which it does not
     * if the handle is unknown at that point.
     */
    public static function registerAssets(): void
    {
        $base = Assets::url();

        wp_register_style(self::HANDLE, $base . 'quiz-player.css', [], Assets::version('quiz-player.css'));

        // In the footer, and with no dependencies. The player is plain DOM -
        // pulling jQuery in for it would be adding a dependency to a page that
        // may well not have one.
        wp_register_script(self::HANDLE, $base . 'quiz-player.js', [], Assets::version('quiz-player.js'), true);

        // Where the player finds KaTeX if a question uses a formula. Only the
        // addresses are given here: the files are fetched by the player, and
        // only when a paper actually contains math, so a quiz without any
        // loads nothing extra.
        wp_add_inline_script(
            self::HANDLE,
            'window.turgeeMath = ' . wp_json_encode([
                'css'  => $base . 'vendor/katex/katex.min.css?ver=' . self::KATEX_VERSION,
                'js'   => $base . 'vendor/katex/katex.min.js?ver=' . self::KATEX_VERSION,
                'auto' => $base . 'vendor/katex/auto-render.min.js?ver=' . self::KATEX_VERSION,
                'delimiters' => self::MATH_DELIMITERS,
            ]) . ';',
            'before'
        );
    }

    /**
     * Renders, and enqueues what it needs.
     *
     * Both assets go out for every state, including the ones that draw only a
     * sentence. The alternative is asking QuizPlayer::state() here and again
     * inside html(), which is a second query and a second place for the two
     * answers to disagree - for the sake of not sending a few KB of script to
     * a page that will not use it. The script does nothing at all when there
     * is no [data-tg-quiz] element to find.
     */
    private static function render(int $quizPostId): string
    {
        wp_enqueue_style(self::HANDLE);
        wp_enqueue_script(self::HANDLE);

        return QuizPlayer::html($quizPostId, get_current_user_id());
    }

    private static function pluginFile(): string
    {
        return defined('TURGEE_FILE')
            ? (string) TURGEE_FILE
            : dirname(__DIR__, 2) . '/turgor-exam-engine.php';
    }
}
