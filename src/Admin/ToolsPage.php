<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Api\Legacy;
use Turgor\LMS\Cli\ImportCommand;
use Turgor\LMS\Content\ElementorWidgets;
use Turgor\LMS\Content\PostTypes;
use Turgor\LMS\Render\CourseContent;
use Turgor\LMS\Render\CourseInfobar;
use Turgor\LMS\Render\Kses;
use Turgor\LMS\Render\Profile;
use Turgor\LMS\Cli\VerifyCommand;
use Turgor\LMS\Import\AppAttemptImporter;
use Turgor\LMS\Import\Cutover;
use Turgor\LMS\Verify\Preflight;
use Turgor\LMS\Import\MetaAttemptImporter;
use Turgor\LMS\Import\MetaProgressImporter;
use Turgor\LMS\Import\ProgressCacheRebuilder;
use Turgor\LMS\Import\AttemptImporter;
use Turgor\LMS\Import\QuestionImporter;
use Turgor\LMS\Import\QuizImporter;
use Turgor\LMS\Verify\AttemptDrillDown;
use Turgor\LMS\Verify\AttemptFidelity;
use Turgor\LMS\Verify\CodeDependencies;
use Turgor\LMS\Verify\CompletionAudit;
use Turgor\LMS\Verify\CompletionDryRun;
use Turgor\LMS\Verify\ContentDependencies;
use Turgor\LMS\Verify\DashboardComparison;
use Turgor\LMS\Verify\EndpointTiming;
use Turgor\LMS\Verify\LearnDashDependencies;
use Turgor\LMS\Verify\LearnDashInventory;
use Turgor\LMS\Verify\LessonContentSurvey;
use Turgor\LMS\Verify\ProgressComparison;
use Turgor\LMS\Verify\QuestionFidelity;
use Turgor\LMS\Verify\QuestionPointsAudit;
use Turgor\LMS\Verify\QuizGateImpact;
use Turgor\LMS\Verify\QuizPlayerReadiness;
use Turgor\LMS\Verify\ProgressDrillDown;
use Turgor\LMS\Verify\QuizSourceComparison;
use Turgor\LMS\Write\CompleteLesson;
use Turgor\LMS\Write\CompletionRules;
use Turgor\LMS\Schema\Installer;
use Turgor\LMS\Schema\Tables;

/**
 * A wp-admin equivalent of the WP-CLI commands, for hosts without SSH.
 *
 * The importer is small enough for this to be safe over HTTP: it touches
 * courses, lessons and enrollments, not the question bank. On a site with
 * hundreds of thousands of activity rows this would want a background
 * queue instead, and the row counts on the status screen are what would
 * tell you that you had crossed that line.
 */
final class ToolsPage
{
    /**
     * The "User ID" field of the console form, read once in render() after
     * the nonce check, for the per-user drill-downs in run().
     */
    private static int $userId = 0;

    private const SLUG       = 'turgee-tools';
    private const CAPABILITY = 'manage_options';

    /**
     * Every action this page accepts.
     *
     * PUBLIC BECAUSE THE TESTS HAVE TO ENUMERATE IT
     *
     * The smoke test that POSTs to every renderer used to work from a list
     * copied into the test file by hand. It drifted, silently and immediately:
     * four renderers were added and none of them was covered, so the next one
     * that returned nothing did so on a live server rather than in CI.
     *
     * A list maintained in two places is maintained in neither. The test now
     * derives its cases from this constant and subtracts the handful that
     * write data, so a new action is covered by default and skipping one has
     * to be a deliberate entry rather than a forgotten line.
     */
    public const ACTIONS = [
        'dry-run', 'import', 'products', 'verify', 'coverage', 'questions', 'quizzes',
        'attempts', 'quiz-sources', 'bundle-sources', 'storefront-sources', 'product-coverage', 'claim-routes', 'app-attempts',
        'meta-attempts', 'progress-check', 'progress-drill', 'meta-progress',
        'question-fidelity', 'attempt-fidelity', 'attempt-drill',
        'question-points', 'dashboard-compare', 'lesson-survey', 'quiz-gate',
        'quiz-gate-on', 'quiz-gate-off', 'mirror-failures', 'mirror-retry',
        'completion-audit', 'completion-dry-run', 'endpoint-timing',
        'ld-dependencies', 'post-types', 'post-types-capture',
        'post-types-rehearse', 'content-deps', 'preview-replacements', 'code-deps',
        'quiz-player', 'cutover-close', 'cutover-reopen', 'preflight', 'play-settings',
        'play-link',
    ];

    /**
     * Tools Turgor Exam Engine Pro renders through its
     * 'turgee_lms_tools_render_<action>' filters. Their buttons are drawn
     * only when Pro answers; otherwise one "More tools in Pro" link stands
     * in for all of them.
     */
    private const PRO_TOOLS = ['products', 'bundle-sources', 'storefront-sources', 'product-coverage'];

    /**
     * Actions the renderer smoke test does not POST to, and why.
     *
     * Each one either writes data or is handled outside run(). Anything not
     * named here is expected to render, so a new read-only tool joins the test
     * automatically.
     */
    public const NOT_RENDERERS = [
        // Importers: this test POSTs for real, and a data-changing action does
        // not belong in a test about renderers not fatalling.
        'import', 'products', 'questions', 'quizzes', 'attempts', 'app-attempts',
        'meta-attempts', 'meta-progress', 'mirror-retry',

        // Writes an option.
        'quiz-gate-on', 'quiz-gate-off', 'post-types-capture',

        // Handled in render(), not run(), because it needs the raw POST array.
        'claim-routes', 'play-settings', 'play-link',
    ];

    /**
     * The Tools page's own slug, for anything that needs to link to it.
     *
     * Admin\Menu puts a link to this page under the LMS menu, and a second
     * copy of the string there would be a second thing to change.
     */
    public static function slug(): string
    {
        return self::SLUG;
    }

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'addPage']);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
    }

    /**
     * The shared admin chrome only - this page has no stylesheet of its
     * own and wants none (see render()'s own comment: a diagnostic
     * console is dense and undecorated on purpose). What it does want is
     * the palette, the buttons and the table styling every other screen
     * has, so thirty-five wp-default-blue buttons stop being the one
     * place this plugin still looks like stock WordPress.
     *
     * This is a management page, so its hook suffix is tools_page_{slug}.
     */
    public static function enqueue(string $hook): void
    {
        if ($hook !== 'tools_page_' . self::SLUG) {
            return;
        }

        Chrome::enqueue();
    }

    /**
     * REGISTERED, THEN IMMEDIATELY UNLISTED - and the two halves do
     * different jobs.
     *
     * add_management_page() is what makes the page EXIST: it puts the
     * slug in WordPress's $_registered_pages, which is the only thing
     * standing between tools.php?page=turgee-tools and "You do not have
     * sufficient permissions to access this page". remove_submenu_page()
     * takes the menu ITEM back out of $submenu['tools.php'] without
     * touching that registration.
     *
     * So the page keeps working and keeps its URL - referenced from the
     * Migration page's Advanced panel, from several notices and from this
     * plugin's docs - while no longer appearing in a menu at all. the site owner,
     * after it left this plugin's own menu: "YES REMOVE FROM WORDPRESS
     * TOOL." One entry point, on the page this console actually
     * diagnoses; see ImportPage::renderToolsPanel().
     *
     * NOT add_submenu_page(null, ...) INSTEAD, which is the other way to
     * register a hidden page: that would move the URL to admin.php?page=
     * and break every existing link to it, for no gain.
     */
    public static function addPage(): void
    {
        add_management_page(
            'Turgor Exam Engine',
            'Turgor Exam Engine',
            self::CAPABILITY,
            self::SLUG,
            [self::class, 'render']
        );

        remove_submenu_page('tools.php', self::SLUG);
    }

    /**
     * Decides what a request is asking for, after authorising it.
     *
     * Split out from render() so the authorisation rules are testable
     * without an admin request: this is the only thing standing between a
     * forged request and a full re-import, so "it looked right in the
     * browser" is not good enough evidence that it is correct.
     *
     * @param array<string,mixed> $post
     * @return array{action:string, course_id:int|null}
     * @throws \RuntimeException if the request is not authorised.
     */
    public static function resolveRequest(array $post, bool $userCan, bool $nonceValid): array
    {
        if ($post === [] || ! isset($post['turgee_action'])) {
            return ['action' => 'none', 'course_id' => null];
        }

        // Capability is checked BEFORE the nonce. A valid nonce proves the
        // request came from our form, not that the person behind it is
        // allowed to import anything.
        if (! $userCan) {
            throw new \RuntimeException('You do not have permission to run this.');
        }

        if (! $nonceValid) {
            throw new \RuntimeException('Security check failed. Reload the page and try again.');
        }

        $action = (string) $post['turgee_action'];

        if (! in_array($action, self::ACTIONS, true)) {
            throw new \RuntimeException('Unknown action.');
        }

        $courseId = isset($post['turgee_course']) && trim((string) $post['turgee_course']) !== ''
            ? (int) $post['turgee_course']
            : null;

        return ['action' => $action, 'course_id' => $courseId];
    }

    /**
     * @return array<string,int>
     */
    public static function tableCounts(): array
    {
        global $wpdb;

        $counts = [];
        foreach ([
            'sections'             => Tables::sections(),
            'course_structure'     => Tables::courseStructure(),
            'lesson_structure'     => Tables::lessonStructure(),
            'progress'             => Tables::progress(),
            'enrollment'           => Tables::enrollment(),
            'course_progress_cache' => Tables::progressCache(),
            'course_access'        => Tables::courseAccess(),
            'quizzes'              => Tables::quizzes(),
            'quiz_sections'        => Tables::quizSections(),
            'questions'            => Tables::questions(),
            'question_answers'     => Tables::questionAnswers(),
            'question_categories'  => Tables::questionCategories(),
            'quiz_questions'       => Tables::quizQuestions(),
            'attempts'             => Tables::attempts(),
            'attempt_sections'     => Tables::attemptSections(),
            'attempt_answers'      => Tables::attemptAnswers(),
        ] as $label => $table) {
            // Table may not exist yet if activation did not fire cleanly.
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
            $counts[$label] = $exists === null
                ? -1
                : (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i", $table));
        }

        return $counts;
    }

    public static function render(): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            wp_die('You do not have permission to view this page.');
        }

        $output = '';
        $notice = '';

        // Whether the action actually finished. Without this, an exception and
        // a renderer that genuinely returned "" are indistinguishable further
        // down - and the empty-output notice used to assert "It did not fail"
        // for both, which is a claim it had no way to make. It said exactly
        // that about a renderer that HAD thrown, and sent the next hour looking
        // for a bug in the wrong place.
        $completed = false;

        try {
            $nonceValid = isset($_POST['_wpnonce'])
                && wp_verify_nonce(sanitize_key(wp_unslash($_POST['_wpnonce'])), self::SLUG) !== false;

            // Only the fields this page's form posts, each sanitized. Read
            // only when the nonce is valid; resolveRequest() refuses the
            // request otherwise, before anything runs.
            $post = [];

            if ($nonceValid) {
                foreach (['turgee_action', 'turgee_course'] as $field) {
                    if (isset($_POST[$field])) {
                        $post[$field] = sanitize_text_field(wp_unslash($_POST[$field]));
                    }
                }

                self::$userId = isset($_POST['turgee_user']) ? absint($_POST['turgee_user']) : 0;
            } elseif (isset($_POST['turgee_action'])) {
                $post['turgee_action'] = 'unverified';
            }

            $request = self::resolveRequest(
                $post,
                current_user_can(self::CAPABILITY),
                $nonceValid
            );

            // claim-routes / play-settings / play-link are no longer
            // submitted from THIS page's own form - Play Billing settings,
            // Play SKU linking and Route cutover are now the "Go live" step
            // on the Import page (see ImportPage::goLiveSection() and
            // SetupPage, the shared renderer behind it). Their worker
            // methods (toggleRoute()/savePlaySettings()/linkPlaySku(), all
            // below) stayed here deliberately: moving tested,
            // production-critical logic for a UI reorganisation is how a
            // cosmetic change grows a new bug in something that controls
            // live traffic. ImportPage calls them directly instead.
            //
            // STILL EXPLICITLY INTERCEPTED HERE, not merely absent. run()'s
            // own fallthrough for an action it does not recognise is
            // renderImport() - a real, data-changing import - so a stale
            // bookmark or a forged request naming one of these three must
            // be refused outright rather than silently falling through
            // into that default.
            $movedToImportPage = ['claim-routes', 'play-settings', 'play-link'];

            if ($request['action'] === 'claim-routes') {
                $output = 'Every API route is always served now; there is nothing to switch. Nothing changed here.';
            } elseif (in_array($request['action'], $movedToImportPage, true)) {
                $output = 'This moved to Turgor Exam Engine -> Import ("Go live"). Nothing changed here.';
            } elseif ($request['action'] !== 'none') {
                self::reportFatals($request['action']);

                $output = self::run($request['action'], $request['course_id']);
            }

            $completed = true;
        } catch (\Throwable $e) {
            // The class, file and line as well as the message. Several of the
            // exceptions these tools can raise carry a message that is useless
            // on its own - "Undefined array key 0" names nothing at all - and
            // this page is read over a screenshot from a live server, where
            // nobody is going to go and find the log.
            $notice = sprintf(
                '%s: %s (%s:%d)',
                (new \ReflectionClass($e))->getShortName(),
                $e->getMessage(),
                str_replace(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR, '', $e->getFile()),
                $e->getLine()
            );
        }

        // Only the header and the shared chrome change here, not the
        // console itself. the site owner: "do like this for every admin page" -
        // but this page's own docblock (and several incidents behind it)
        // is what a diagnostic console is FOR: dense, scannable, no
        // decoration between an admin and thirty-five buttons that each
        // do one real thing. The header and the palette are the parts of
        // the shared visual language that cost this page nothing to
        // adopt; the layout below stays exactly as dense as it was.
        //
        // The icon used to carry its size and colour inline, because this
        // page had no stylesheet to put a class in. It has one now
        // (Chrome::enqueue()), and the inline colour was the reason this
        // header was still wp-admin blue three palette changes after the
        // rest of the plugin moved to moss - a hardcoded hex in a
        // printf() is invisible to every later search for the old accent.
        echo '<div class="wrap tg-admin">';

        echo wp_kses(
            Chrome::header(
                'Turgor Exam Engine',
                'gear',
                __(
                    'Advanced tools: checks and one-off fixes, mainly for moving off LearnDash. Each button does one thing and shows what it found.',
                    'turgor-exam-engine'
                )
            ),
            Kses::allowed()
        );

        if ($notice !== '') {
            echo '<div class="notice notice-error"><p>' . esc_html($notice) . '</p></div>';
        }

        echo '<h2>Current state</h2><table class="widefat striped" style="max-width:520px"><tbody>';
        // Which BUILD is installed, not just which schema.
        //
        // Several zips a day go to a live site over cPanel, and "did that fix
        // reach the server" has been guessed at more than once. A build stamp
        // is one line and it turns that guess into a glance.
        echo '<tr><td><strong>Plugin build</strong></td><td>'
            . esc_html(defined('TURGEE_VERSION') ? TURGEE_VERSION : 'unknown')
            . ' &middot; ' . esc_html(self::buildStamp()) . '</td></tr>';

        echo '<tr><td><strong>Schema version</strong></td><td>'
            . esc_html((string) get_option(Installer::VERSION_OPTION, 'not installed'))
            . ' (expected ' . esc_html(Installer::SCHEMA_VERSION) . ')</td></tr>';

        foreach (self::tableCounts() as $label => $count) {
            echo '<tr><td>turgee_' . esc_html($label) . '</td><td>'
                . ($count < 0 ? '<em>table missing</em>' : esc_html((string) $count) . ' rows')
                . '</td></tr>';
        }
        echo '</tbody></table>';

        // Google Play Billing, the Play SKU linker and Route cutover used to
        // render here directly. They no longer do - Play Billing moved to
        // Settings (SettingsPage), Route cutover to Import's "Go live" step
        // (ImportPage::goLiveSection() / SetupPage) - but this block kept
        // printing the old forms anyway, wired to the SAME 'play-settings' /
        // 'play-link' / 'claim-routes' actions render() already intercepts
        // above with "This moved to...". A form that submits to a dead end
        // is worse than no form: it looks like it works. Found while
        // building the Settings page and confirmed by grepping this file -
        // the forms were still here, unreachable except by a button that
        // did nothing.
        printf(
            '<h2>%s</h2><p class="description">%s</p>',
            esc_html__('Moved: Google Play settings and switching over', 'turgor-exam-engine'),
            wp_kses(
                sprintf(
                    /* translators: 1: link to the Settings page, 2: link to the Import page */
                    __(
                        'Google Play Billing settings are now on %1$s. Switching the site over is now the "Switch the site over" step on %2$s.',
                        'turgor-exam-engine'
                    ),
                    sprintf(
                        '<a href="%s">%s</a>',
                        esc_url(admin_url('admin.php?page=' . SettingsPage::slug())),
                        esc_html__('Settings', 'turgor-exam-engine')
                    ),
                    sprintf(
                        '<a href="%s">%s</a>',
                        esc_url(admin_url('admin.php?page=' . ImportPage::SLUG)),
                        esc_html__('Import', 'turgor-exam-engine')
                    )
                ),
                ['a' => ['href' => []]]
            )
        );

        echo '<h2>Run</h2>';
        echo '<form method="post">';
        wp_nonce_field(self::SLUG);
        echo '<p><label>Course ID (leave blank for all published courses): '
            . '<input type="text" name="turgee_course" value="" size="10"></label></p>';
        echo '<p><label>User ID (only used by the progress drill-down): '
            . '<input type="text" name="turgee_user" value="" size="10"></label></p>';
        // Deliberately NOT submit_button(). That helper writes its own name=
        // and value= and then appends $other_attributes verbatim, so asking it
        // for a shared name with a per-button value emits each attribute twice
        // and the browser keeps the first - which silently submitted
        // turgee_action_dry="Dry run" and left $_POST['turgee_action'] unset, so every
        // click did nothing at all. A plain <button> carries a distinct label
        // and value without fighting the helper.
        echo '<p>';
        foreach ([
            'dry-run' => ['Dry run', 'button'],
            'import'  => ['Import', 'button button-primary'],
            'products' => ['Import products (groups + bundles)', 'button button-primary'],
            'verify'  => ['Verify', 'button'],
            'coverage' => ['LearnDash coverage', 'button'],
            'questions' => ['Import questions', 'button'],
            'quizzes' => ['Import quizzes', 'button'],
            'attempts' => ['Import attempts', 'button'],
            'app-attempts' => ['Import app attempts', 'button'],
            'meta-attempts' => ['Import usermeta attempts', 'button'],
            'meta-progress' => ['Import usermeta progress', 'button'],
            'preflight' => ['Preflight: what will this import do?', 'button button-primary'],
            'cutover-close' => ['Cut over: stop rebuilding from LearnDash', 'button'],
            'cutover-reopen' => ['Reopen importing from LearnDash', 'button'],
            'quiz-sources' => ['Compare quiz sources', 'button'],
            'bundle-sources' => ['Compare bundle course sources', 'button'],
            'storefront-sources' => ['Compare storefront sources', 'button'],
            'product-coverage' => ['Check product coverage', 'button'],
            'question-fidelity' => ['Check question content', 'button'],
            'attempt-fidelity' => ['Check attempt history', 'button'],
            'attempt-drill' => ['Drill into one student\'s attempts (needs User)', 'button'],
            'question-points' => ['What is each question worth?', 'button'],
            'dashboard-compare' => ['New dashboard vs old (needs User)', 'button button-primary'],
            'lesson-survey' => ['How are lessons authored?', 'button button-primary'],
            'quiz-gate' => ['Who would quiz gating stop?', 'button'],
            'quiz-gate-on' => ['Turn quiz gating ON', 'button'],
            'quiz-gate-off' => ['Turn quiz gating OFF', 'button'],
            'mirror-failures' => ['Completions not in LearnDash', 'button'],
            'mirror-retry' => ['Retry those completions', 'button'],
            'completion-audit' => ['Audit completions against the rule', 'button'],
            'completion-dry-run' => ['Dry-run a completion (needs User + Course)', 'button'],
            'endpoint-timing' => ['Time it against the legacy (needs User + Course)', 'button'],
            'ld-dependencies' => ['What breaks without LearnDash', 'button'],
            'post-types' => ['Will URLs survive without LearnDash?', 'button button-primary'],
            'post-types-capture' => ['Capture post type registration (do this NOW)', 'button button-primary'],
            'post-types-rehearse' => ['Rehearse the switch-off', 'button button-primary'],
            'content-deps' => ['LearnDash inside the content?', 'button button-primary'],
            'code-deps' => ['Does the theme call LearnDash?', 'button button-primary'],
            'quiz-player' => ['Which quizzes can students actually sit?', 'button button-primary'],
            'preview-replacements' => ['Preview the replacements (needs Course)', 'button button-primary'],
            'progress-check' => ['Check progress against LearnDash', 'button'],
            'progress-drill' => ['Drill into one user + course', 'button'],
        ] as $value => [$label, $class]) {
            if (in_array($value, self::PRO_TOOLS, true) && ! self::proTool($value)) {
                continue;
            }

            // These two measure against code that only ever existed on the
            // site this plugin was first built for; anywhere else they have
            // nothing to compare with.
            if (in_array($value, ['dashboard-compare', 'endpoint-timing'], true)
                && ! Legacy::has(Legacy::LESSON_DETAIL)
                && ! Legacy::has(Legacy::DASHBOARD_DATA)) {
                continue;
            }

            printf(
                '<button type="submit" name="turgee_action" value="%s" class="%s">%s</button> ',
                esc_attr($value),
                esc_attr($class),
                esc_html($label)
            );
        }
        echo '</p>';
        echo '</form>';

        echo '<p class="description">Import reads LearnDash and writes only this plugin\'s own turgee_ tables. '
            . 'Verify writes nothing at all.</p>';

        // One plain link in place of the Pro tools' buttons: a row of
        // buttons that only say "Pro" when clicked reads as locked features.
        if (array_filter(self::PRO_TOOLS, static fn (string $tool): bool => ! self::proTool($tool)) !== []) {
            printf(
                '<p class="tg-tools__more-pro"><a href="%s">%s</a></p>',
                esc_url(admin_url('admin.php?page=' . UpgradePage::SLUG . '&feature=tools')),
                esc_html__('More tools in Pro', 'turgor-exam-engine') . ' &rarr;'
            );
        }

        // An action that ran ALWAYS gets an Output block, even an empty one.
        //
        // This used to be `if ($output !== '')`, which meant a renderer
        // returning an empty string left the page looking exactly as it did
        // before the click - no error, no box, nothing. Reported twice from the
        // live site as "NO OUTPUT" and "STILL EMPTY", and both times the first
        // thing to establish was whether the button had even run. The page
        // should answer that itself.
        //
        // The action name is in the heading for the same reason: a page that
        // says which button produced the box below it can be read from a
        // screenshot.
        if ($request['action'] !== 'none') {
            printf('<h2>Output &mdash; %s</h2>', esc_html($request['action']));

            if ($output === '' && ! $completed) {
                echo '<div class="notice notice-error"><p><strong>That action threw and produced '
                    . 'no output.</strong> The error is in the red box above - it is the '
                    . 'explanation, not a footnote. This is a bug in the tool, not a finding '
                    . 'about your data.</p></div>';
            } elseif ($output === '') {
                echo '<div class="notice notice-warning"><p>That action ran to completion and '
                    . 'returned nothing. No error was raised, so this is a renderer with an '
                    . 'empty result - a bug in the tool rather than a finding about your '
                    . 'data.</p></div>';
            }

            echo '<textarea readonly style="width:100%;height:420px;font-family:monospace;font-size:12px">'
                . esc_textarea($output) . '</textarea>';
        }

        echo '</div>';
    }

    /**
     * savePlaySettings()/linkPlaySku() moved to Turgor Exam Engine Pro along with
     * Play Billing - see ImportPage::maybeHandleSetupAction(), which now
     * reaches these through the 'turgee_lms_play_billing_action_*' filters
     * Pro's own bootstrap answers.
     */

    /**
     * Turns a blank Tools page into something with a message on it.
     *
     * WHY THIS IS NOT DEFENSIVE CLUTTER
     *
     * The try/catch above catches Throwables, which covers most of what a
     * renderer can do wrong. It does not cover the two that actually happened:
     * a missing `use` statement, which is a fatal rather than an exception, and
     * exhausting memory or the execution limit, which most of these tools can
     * do because they read the whole site.
     *
     * A fatal in wp-admin renders as an empty page. Not an error, not a partial
     * screen - nothing. Reported from the live site as "NO OUTPUT", which is
     * precisely as much as PHP gave anyone to work with, and it took a test
     * that POSTs to every renderer to find out which one it was.
     *
     * PHP reserves a little memory for shutdown handlers, so a short message
     * usually survives even an out-of-memory kill, which is the case where this
     * is worth the most.
     */
    /**
     * When this copy of the plugin was last modified on disk.
     *
     * The version constant only moves when someone remembers to bump it, and
     * nobody has. The newest file's mtime moves every deploy, so it is the
     * honest answer to "is the fix I just uploaded actually running".
     */
    private static function buildStamp(): string
    {
        $newest = 0;

        foreach ([__FILE__, dirname(__DIR__, 2) . '/turgor-exam-engine.php'] as $file) {
            $time = is_readable($file) ? (int) filemtime($file) : 0;

            $newest = max($newest, $time);
        }

        return $newest > 0 ? gmdate('Y-m-d H:i', $newest) . ' UTC' : 'unknown';
    }

    private static function reportFatals(string $action): void
    {
        register_shutdown_function(static function () use ($action): void {
            $error = error_get_last();

            if ($error === null) {
                return;
            }

            $fatal = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];

            if (! in_array($error['type'], $fatal, true)) {
                return;
            }

            printf(
                '<div class="notice notice-error"><p><strong>%s</strong> stopped before it '
                . 'could report anything.</p><p>%s</p><p><code>%s:%d</code></p><p>Memory limit '
                . '%s, time limit %ss. Several of these tools read the whole site, so those two '
                . 'are the usual cause.</p></div>',
                esc_html($action),
                esc_html((string) $error['message']),
                esc_html((string) $error['file']),
                (int) $error['line'],
                esc_html((string) ini_get('memory_limit')),
                esc_html((string) ini_get('max_execution_time'))
            );
        });
    }

    private static function run(string $action, ?int $courseId): string
    {
        // Site-wide, and deliberately ahead of course resolution: the
        // question it answers is what LearnDash holds that the importer
        // never touches, which is not a per-course question.
        if ($action === 'coverage') {
            return self::renderCoverage();
        }

        if ($action === 'preflight') {
            return self::renderPreflight();
        }

        if ($action === 'cutover-close' || $action === 'cutover-reopen') {
            return self::renderCutover($action === 'cutover-close');
        }

        if ($action === 'questions') {
            return self::renderQuestionImport();
        }

        if ($action === 'quizzes') {
            return self::renderQuizImport();
        }

        if ($action === 'attempts') {
            return self::renderAttemptImport();
        }

        if ($action === 'completion-audit') {
            return self::renderCompletionAudit();
        }

        if ($action === 'ld-dependencies') {
            return self::renderLearnDashDependencies();
        }

        if ($action === 'post-types' || $action === 'post-types-capture') {
            return self::renderPostTypes($action === 'post-types-capture');
        }

        if ($action === 'post-types-rehearse') {
            return self::renderPostTypeRehearsal();
        }

        if ($action === 'content-deps') {
            return self::renderContentDependencies();
        }

        if ($action === 'code-deps') {
            return self::renderCodeDependencies();
        }

        if ($action === 'quiz-player') {
            return self::renderQuizPlayerReadiness();
        }

        if ($action === 'preview-replacements') {
            $userId = self::$userId;

            if ($courseId === null) {
                return 'This needs a Course ID, and a User ID is worth adding too - it renders '
                    . 'the replacement widgets for THAT course as THAT student would see them.';
            }

            return self::renderReplacementPreview($courseId, $userId);
        }

        if ($action === 'endpoint-timing') {
            $userId = self::$userId;

            if ($userId <= 0 || $courseId === null) {
                return 'Timing needs BOTH a User ID and a Course ID - it measures what THAT '
                    . 'student would wait for in THAT course.';
            }

            return self::renderEndpointTiming($userId, $courseId);
        }

        if ($action === 'completion-dry-run') {
            $userId = self::$userId;

            if ($userId <= 0 || $courseId === null) {
                return 'The dry-run needs BOTH a User ID and a Course ID - it answers '
                    . 'what would happen if THAT student tapped Mark Complete in THAT course.';
            }

            return self::renderCompletionDryRun($userId, $courseId);
        }

        if ($action === 'mirror-failures') {
            return self::renderMirrorFailures();
        }

        if ($action === 'mirror-retry') {
            return self::renderMirrorRetry();
        }

        if ($action === 'question-fidelity') {
            return self::renderQuestionFidelity();
        }

        if ($action === 'attempt-fidelity') {
            return self::renderAttemptFidelity();
        }

        if ($action === 'question-points') {
            return self::renderQuestionPoints();
        }

        if ($action === 'lesson-survey') {
            return self::renderLessonSurvey();
        }

        if ($action === 'quiz-gate' || $action === 'quiz-gate-on' || $action === 'quiz-gate-off') {
            if ($action !== 'quiz-gate') {
                CompletionRules::setQuizGate($action === 'quiz-gate-on');
            }

            return self::renderQuizGate($action !== 'quiz-gate');
        }

        if ($action === 'dashboard-compare') {
            $userId = self::$userId;

            if ($userId <= 0) {
                return 'This needs a User ID - it builds BOTH dashboards for that student '
                    . 'and shows where they disagree. Use a student with real history.';
            }

            return self::renderDashboardComparison($userId);
        }

        if ($action === 'attempt-drill') {
            $userId = self::$userId;

            if ($userId <= 0) {
                return 'The drill-down needs a User ID - it prints one student\'s attempts '
                    . 'from all three sources side by side.';
            }

            return self::renderAttemptDrillDown($userId);
        }

        if ($action === 'meta-progress') {
            return self::renderMetaProgressImport();
        }

        if ($action === 'progress-drill') {
            $userId = self::$userId;

            if ($userId <= 0 || $courseId === null) {
                return 'The drill-down needs BOTH a User ID and a Course ID - '
                    . 'it answers a question about one student on one course.';
            }

            return self::renderProgressDrillDown($userId, $courseId);
        }

        if ($action === 'progress-check') {
            return self::renderProgressComparison();
        }

        if ($action === 'app-attempts') {
            return self::renderAppAttemptImport();
        }

        if ($action === 'meta-attempts') {
            return self::renderMetaAttemptImport();
        }

        if ($action === 'quiz-sources') {
            return self::renderQuizSourceComparison();
        }

        if ($action === 'products') {
            return self::renderProducts();
        }

        if ($action === 'bundle-sources') {
            return self::renderProductBundleComparison();
        }

        if ($action === 'storefront-sources') {
            return self::renderProductStorefrontComparison();
        }

        if ($action === 'product-coverage') {
            return self::renderProductCoverage();
        }

        $assoc = $courseId !== null ? ['course' => (string) $courseId] : [];

        try {
            $courseIds = ImportCommand::resolveCourseIds($assoc);
        } catch (\InvalidArgumentException $e) {
            return 'ERROR: ' . $e->getMessage();
        }

        if ($courseIds === []) {
            return 'No published courses found.';
        }

        if ($action === 'dry-run') {
            return sprintf(
                "Would process %d course(s):\n  %s\n\nNothing was written.",
                count($courseIds),
                implode("\n  ", $courseIds)
            );
        }

        if ($action === 'verify') {
            return self::renderVerify($courseIds);
        }

        return self::renderImport($courseIds);
    }

    /**
     * Imports quiz attempt history.
     *
     * The smallest of the three by a wide margin - 113 attempts against a
     * bank of 27,035 questions - and the only one whose loss would cost
     * analytics rather than content.
     */
    private static function renderAttemptImport(): string
    {
        $offsetOption = 'turgee_lms_attempt_import_offset';
        $offset       = (int) get_option($offsetOption, 0);
        $deadline     = microtime(true) + 20.0;

        $attempts = 0; $answers = 0; $skipped = 0; $errors = []; $done = false;

        do {
            $result = AttemptImporter::importAll(100, $offset);
            $attempts += $result['attempts'];
            $answers  += $result['answers'];
            $skipped  += $result['skipped'];
            $errors    = array_merge($errors, $result['errors']);
            $offset   += 100;
            $done      = $result['done'];
        } while (! $done && microtime(true) < $deadline);

        if ($done) { delete_option($offsetOption); } else { update_option($offsetOption, $offset, false); }

        $lines = [
            sprintf('Imported %d attempt(s) and %d answer(s) this pass.', $attempts, $answers),
            sprintf('Skipped %d - attempts whose quiz no longer exists.', $skipped),
            // NOT "%d of %d". turgee_attempts also holds attempts the app recorded
            // itself, which LearnDash's statistics table has never seen, so the
            // total is legitimately HIGHER than the source - and "159 of 113"
            // reads as a counting error rather than as the two rails it is.
            sprintf('turgee_attempts now holds %d row(s); LearnDash\'s statistics table has %d.',
                (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT COUNT(*) FROM %i', Tables::attempts())),
                AttemptImporter::sourceCount()),
            'The difference is attempts recorded natively by the app. Use "Check '
                . 'attempt history" to account for it.',
            '',
        ];

        foreach (array_slice($errors, 0, 20) as $error) { $lines[] = '    - ' . $error; }
        if (count($errors) > 20) { $lines[] = sprintf('    ... and %d more.', count($errors) - 20); }

        $lines[] = $done ? 'Finished.' : sprintf('Not finished - stopped at offset %d. Click again to continue.', $offset);

        return implode("
", $lines);
    }

    /**
     * Imports quizzes, their sections and question placement.
     *
     * Far smaller than the bank - 462 quizzes rather than 27,035 questions -
     * so it runs to completion in one pass on all but the slowest host, and
     * still resumes if it does not.
     */
    private static function renderQuizImport(): string
    {
        $offsetOption = 'turgee_lms_quiz_import_offset';
        $offset       = (int) get_option($offsetOption, 0);
        $deadline     = microtime(true) + 20.0;

        $quizzes = 0; $sections = 0; $placements = 0; $skipped = 0; $errors = []; $done = false;

        do {
            $result = QuizImporter::importAll(50, $offset);
            $quizzes    += $result['quizzes'];
            $sections   += $result['sections'];
            $placements += $result['placements'];
            $skipped    += $result['skipped'];
            $errors      = array_merge($errors, $result['errors']);
            $offset     += 50;
            $done        = $result['done'];
        } while (! $done && microtime(true) < $deadline);

        if ($done) { delete_option($offsetOption); } else { update_option($offsetOption, $offset, false); }

        $lines = [
            sprintf('Imported %d quiz(zes), %d section(s), %d question placement(s) this pass.', $quizzes, $sections, $placements),
            sprintf('Skipped %d.', $skipped),
            sprintf('Now holds %d of %d quiz(zes) in LearnDash.',
                (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT COUNT(*) FROM %i', Tables::quizzes())),
                QuizImporter::sourceCount()),
            '',
        ];

        foreach (array_slice($errors, 0, 20) as $error) { $lines[] = '    - ' . $error; }
        if (count($errors) > 20) { $lines[] = sprintf('    ... and %d more.', count($errors) - 20); }

        $lines[] = $done ? 'Finished.' : sprintf('Not finished - stopped at offset %d. Click again to continue.', $offset);

        return implode("
", $lines);
    }

    /**
     * Imports the question bank, resuming across clicks.
     *
     * 27,035 questions will not fit in one PHP request on shared hosting, and
     * a run that dies halfway through leaving no record of where it got to is
     * worse than one that never started. So the offset is persisted between
     * clicks and cleared when the run completes; the import itself is
     * idempotent, so a repeated batch costs time and changes nothing.
     */
    /**
     * The one screen somebody reads before they migrate anything.
     *
     * Every other button here answers a question you have to already know to
     * ask. This one is for the person who has just installed the plugin,
     * has a LearnDash site they care about, and wants to know what pressing
     * Import is going to do to it.
     *
     * The verdict goes first and the numbers after, because a report that
     * opens with counts is one somebody skims and then runs the import anyway.
     */
    private static function renderPreflight(): string
    {
        $report = Preflight::run();

        $lines   = [];
        $lines[] = strtoupper((string) $report['headline']);
        $lines[] = '';

        foreach ($report['source'] as $label => $value) {
            $lines[] = sprintf('  %-14s %s', $label, (string) $value);
        }

        if ($report['blockers'] !== []) {
            $lines[] = '';
            $lines[] = 'BLOCKING';

            foreach ($report['blockers'] as $blocker) {
                $lines[] = '';
                $lines[] = '  ' . $blocker['label'];

                foreach (self::wrapped($blocker['detail']) as $line) {
                    $lines[] = '    ' . $line;
                }
            }

            return implode("\n", $lines);
        }

        if ($report['caveats'] !== []) {
            $lines[] = '';
            $lines[] = 'WORTH KNOWING FIRST';

            foreach ($report['caveats'] as $caveat) {
                $lines[] = '';
                $lines[] = sprintf('  %s: %d', $caveat['label'], $caveat['count']);

                foreach (self::wrapped($caveat['detail']) as $line) {
                    $lines[] = '    ' . $line;
                }
            }
        }

        $lines[] = '';
        $lines[] = 'COMES ACROSS';

        foreach ($report['migrates'] as $row) {
            $lines[] = sprintf('  %-28s %d', $row['label'], $row['count']);
        }

        $lines[] = '';
        $lines[] = 'STAYS IN LEARNDASH';

        foreach ($report['stays_behind'] as $row) {
            $lines[] = sprintf('  %-28s %d', $row['label'], $row['count']);
        }

        $lines[] = '';
        $lines[] = 'Nothing above was written. This only reads.';

        return implode("\n", $lines);
    }

    /**
     * @return string[]
     */
    private static function wrapped(string $text): array
    {
        return explode("\n", wordwrap($text, 92, "\n", false));
    }

    /**
     * Closing the door on rebuilding this site from LearnDash.
     *
     * WHAT THE BUTTON ACTUALLY DOES, said in full on the page, because the
     * thing it prevents is invisible until somebody has already lost work: the
     * import buttons sit an inch apart on this same screen, they report
     * success, and a course tree rearranged in the builder does not exist in
     * `ld_course_steps` for them to put back.
     */
    private static function renderCutover(bool $close): string
    {
        $lines = [];

        if ($close) {
            $at = Cutover::close();

            $lines[] = 'CUT OVER at ' . $at . '.';
            $lines[] = '';
            $lines[] = 'Course structure, lesson structure and quiz papers will no longer be';
            $lines[] = 'rebuilt from LearnDash. Those three importers now refuse, because after';
            $lines[] = 'this point they cannot refresh anything - the arrangement lives here, and';
            $lines[] = 'LearnDash has no copy of it to restore.';
            $lines[] = '';
            $lines[] = 'STILL ALLOWED, deliberately:';
            $lines[] = '  - Importing questions. They are matched on LearnDash\'s own question ID,';
            $lines[] = '    so a question written here has no counterpart and is never touched.';
            $lines[] = '    Repairing the 36 corrupt questions over there and re-importing them is';
            $lines[] = '    a real thing somebody may still want to do.';
            $lines[] = '  - Importing attempts and progress. Those tables carry a `source` column';
            $lines[] = '    so the importer prunes only rows it wrote.';
            $lines[] = '';
            $lines[] = 'NOT DECIDED HERE: enrollment and course access. They project a deactivated';
            $lines[] = 'plugin, so they are probably stale - but whether enrollments are now owned';
            $lines[] = 'by purchases or still by LearnDash groups is a question about how students';
            $lines[] = 'get access, and not one to answer as a side effect of this.';

            return implode("
", $lines);
        }

        Cutover::reopen();

        $lines[] = 'REOPENED. Importing course structure, lesson structure and quiz papers is';
        $lines[] = 'allowed again.';
        $lines[] = '';
        $lines[] = 'BE CLEAR ABOUT WHAT THAT MEANS. Running those imports now REPLACES what the';
        $lines[] = 'builders hold with what LearnDash holds. Any course reordered here, any topic';
        $lines[] = 'moved between lessons, any section named here, and the order of every quiz';
        $lines[] = 'paper goes back to LearnDash\'s version. Questions written here stay in the';
        $lines[] = 'bank and stay on their papers - that is the one thing the importer was taught';
        $lines[] = 'to spare - but nothing else is.';

        $history = Cutover::history();

        if ($history !== []) {
            $lines[] = '';
            $lines[] = 'This site was previously cut over at: ' . implode(', ', $history);
        }

        return implode("
", $lines);
    }

    private static function renderQuestionImport(): string
    {
        $offsetOption = 'turgee_lms_question_import_offset';
        $offset       = (int) get_option($offsetOption, 0);
        $batchSize    = 200;

        // Leave headroom under a typical 30s limit rather than racing it.
        $deadline  = microtime(true) + 20.0;
        $questions = 0;
        $answers   = 0;
        $skipped   = 0;
        $errors    = [];
        $flagged   = [];
        $done      = false;

        do {
            $result = QuestionImporter::importAll($batchSize, $offset);

            $questions += $result['questions'];
            $answers   += $result['answers'];
            $skipped   += $result['skipped'];
            $errors     = array_merge($errors, $result['errors']);
            $flagged    = array_merge($flagged, $result['flagged'] ?? []);
            $offset    += $batchSize;
            $done       = $result['done'];
        } while (! $done && microtime(true) < $deadline);

        if ($done) {
            delete_option($offsetOption);
        } else {
            update_option($offsetOption, $offset, false);
        }

        // "Imported 1517" was reported as a success when the source held
        // 27,035. A count with nothing to measure it against cannot be read
        // as right or wrong, so the total travels with it.
        $sourceTotal = QuestionImporter::sourceCount();
        $imported    = (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT COUNT(*) FROM %i', Tables::questions()));

        $lines = [
            sprintf('Imported %d question(s) and %d answer(s) this pass.', $questions, $answers),
            sprintf('Skipped %d question(s) that could not be imported.', $skipped),
            sprintf('Bank now holds %d of %d question(s) in LearnDash.', $imported, $sourceTotal),
            '',
        ];

        if ($errors !== []) {
            $lines[] = sprintf('%d question(s) could not be read:', count($errors));

            // Capped: a systemic problem produces thousands of identical
            // lines, and a textarea nobody scrolls to the end of is not a
            // report.
            foreach (array_slice($errors, 0, 20) as $error) {
                $lines[] = '    - ' . $error;
            }

            if (count($errors) > 20) {
                $lines[] = sprintf('    ... and %d more.', count($errors) - 20);
            }

            $lines[] = '';
        }

        if ($flagged !== []) {
            // Imported, but unanswerable: a single- or multiple-choice
            // question with nothing to choose from. Repairable in place,
            // which is why they are imported rather than dropped.
            $lines[] = sprintf("%d imported question(s) have no answer options:", count($flagged));

            foreach (array_slice($flagged, 0, 20) as $note) {
                $lines[] = '    - ' . $note;
            }

            if (count($flagged) > 20) {
                $lines[] = sprintf("    ... and %d more.", count($flagged) - 20);
            }

            $lines[] = '';
        }

        $lines[] = $done
            ? 'Finished. The whole bank has been walked.'
            : sprintf('Not finished - stopped at offset %d. Click "Import questions" again to continue.', $offset);

        return implode("\n", $lines);
    }

    /**
     * What breaks the day LearnDash is switched off?
     *
     * The benchmark answered the plan's question and retired its premise: speed
     * is not what this rewrite delivers. Surviving LearnDash's removal is - and
     * that claim had never been checked either.
     */
    /**
     * The one Tools action that must be run BEFORE LearnDash is deactivated
     * rather than after, because what it captures cannot be read back once
     * LearnDash has gone.
     */
    private static function renderPostTypes(bool $capture): string
    {
        $lines = [];

        if ($capture) {
            $result = PostTypes::storeSnapshot();

            $lines[] = $result['stored'] ? 'CAPTURED' : 'NOT CAPTURED';
            $lines[] = str_repeat('-', 12);
            $lines[] = '  ' . $result['reason'];

            if ($result['stored']) {
                $lines[] = sprintf(
                    '  %d post types and %d taxonomies recorded.',
                    $result['types'],
                    $result['taxonomies']
                );
            }

            $lines[] = '';
        }

        $status = PostTypes::status();

        $lines[] = 'Will course, lesson and quiz URLs survive without LearnDash?';
        $lines[] = str_repeat('-', 60);
        $lines[] = '';
        $lines[] = '  ' . ($status['ready']
            ? 'YES. Every LearnDash post type registered on this site has been'
            : 'NO. See below - this is a blocker, and it is only fixable while');
        $lines[] = '  ' . ($status['ready']
            ? 'captured, so this plugin can stand them back up.'
            : 'LearnDash is still active.');
        $lines[] = '';
        $lines[] = sprintf('  Captured:          %d type(s)', $status['captured']);

        if ($status['captured_at_names'] !== []) {
            $lines[] = '                     ' . implode(', ', $status['captured_at_names']);
        }

        $lines[] = sprintf(
            '  Not captured:      %s',
            $status['missing'] === [] ? 'none' : implode(', ', $status['missing'])
        );
        $lines[] = sprintf(
            '  LearnDash serves:  %s',
            $status['held_by_others'] === [] ? 'none' : implode(', ', $status['held_by_others'])
        );
        $lines[] = sprintf(
            '  We serve:          %s',
            $status['registered_by_us'] === [] ? 'none' : implode(', ', $status['registered_by_us'])
        );
        $lines[] = '';
        $lines[] = '  Why this matters:';
        $lines[] = '    An unregistered post type still returns rows from get_posts(), which is';
        $lines[] = '    why this looked settled for a long time. What it does NOT survive is';
        $lines[] = '    get_permalink(), which degrades to ?p=ID - and WordPress refuses to';
        $lines[] = '    serve a single post whose type is not registered. Those URLs are what';
        $lines[] = '    the app opens in a WebView, so each one becomes a blank screen.';
        $lines[] = '';
        $lines[] = '    Capturing does not change anything today. While LearnDash is active';
        $lines[] = '    this plugin stands aside for every type it owns.';

        $urls = PostTypes::verifyUrls();

        $lines[] = '';
        $lines[] = '  Real URLs, checked against what they were when captured:';

        if (! $urls['recorded']) {
            $lines[] = '    Nothing recorded yet - capture first.';
        } elseif (! $urls['meaningful']) {
            // Saying "0 moved" here would be a true measurement of the wrong
            // thing - which is precisely the mistake that had the post types
            // written down as settled.
            $lines[] = sprintf(
                '    %d URLs recorded, and this check CANNOT FAIL yet: LearnDash is still',
                $urls['checked']
            );
            $lines[] = '    serving every captured type, so it is comparing LearnDash against';
            $lines[] = '    LearnDash\'s own recording of itself. It becomes a real test only';
            $lines[] = '    once LearnDash is off - which is too late to find out.';
            $lines[] = '';
            $lines[] = '    Use "Rehearse the switch-off" to get the answer now.';
        } elseif ($urls['moved'] === []) {
            $lines[] = sprintf(
                '    %d of %d unchanged. Nothing has moved.',
                $urls['unchanged'],
                $urls['checked']
            );
        } else {
            $lines[] = sprintf(
                '    %d MOVED, out of %d checked. These are broken bookmarks, broken',
                count($urls['moved']),
                $urls['checked']
            );
            $lines[] = '    search results, and broken URLs in the app\'s cache:';

            foreach (array_slice($urls['moved'], 0, 10) as $moved) {
                $lines[] = sprintf('      #%d  was: %s', $moved['id'], $moved['was']);
                $lines[] = sprintf('           now: %s', $moved['now']);
            }

            $lines[] = '';
            $lines[] = '    A slug alone does not decide a URL - WordPress runs every permalink';
            $lines[] = '    through the post_type_link filter, and LearnDash builds its nested';
            $lines[] = '    course-step URLs there rather than in the rewrite rules. Replaying';
            $lines[] = '    the registration cannot reproduce a filter, which is exactly why';
            $lines[] = '    this check records real URLs instead of trusting the arguments.';
        }

        if ($urls['gone'] !== []) {
            $lines[] = sprintf('    %d sampled post(s) no longer exist.', count($urls['gone']));
        }

        return implode("\n", $lines);
    }

    /**
     * Runs the replacement renderers against real data, without deactivating
     * anything.
     *
     * THE GAP THIS CLOSES
     *
     * The replacements register only when LearnDash is absent, which is
     * correct and means that on a live site none of them has ever executed.
     * Four renderers, a full test suite, and zero runs against 194 lessons and
     * 27,035 questions - the fixtures are small and tidy and production is
     * neither.
     *
     * Calling them directly is the cheapest way to find out, and it is
     * completely safe: every one is read-only and none of this touches
     * registration, so LearnDash keeps serving the site while this runs.
     */
    private static function renderReplacementPreview(int $courseId, int $userId): string
    {
        $lines = [
            'The replacements, run against real data',
            str_repeat('-', 39),
            '',
            sprintf('  Course %d, as user %d.', $courseId, $userId),
            '',
            '  This calls the renderers directly - read-only, and it changes no',
            '  registration, so whatever is serving the site carries on doing so',
            '  while this runs.',
            '',
        ];

        $lines[] = '  WOULD ELEMENTOR ACCEPT THEM?';

        $existing = self::registeredWidgetTypes();

        if ($existing === null) {
            $lines[] = '    Elementor is not loaded on this request, so this cannot be checked.';
        } else {
            $ours = ElementorWidgets::registeredByUs();

            foreach (array_keys(ElementorWidgets::supplies()) as $type) {
                $lines[] = sprintf('    %-24s %s', $type, self::widgetState($type, $existing, $ours));
            }
        }

        foreach ([
            'ld-course-content' => CourseContent::html($courseId, $userId),
            'ld-course-infobar' => CourseInfobar::html($courseId, $userId),
            'ld-profile'        => Profile::html($userId),
        ] as $widget => $html) {
            $lines[] = '';
            $lines[] = sprintf('  %s', $widget);
            $lines[] = '  ' . str_repeat('-', strlen($widget));

            if (trim($html) === '') {
                // Empty is a real answer for some of these and a bug for
                // others, so it is reported rather than passed over: an empty
                // syllabus on a course with lessons is exactly the silent
                // failure this whole exercise is about.
                $lines[] = '    EMPTY - nothing rendered. Correct only if you expect nothing here.';
                continue;
            }

            $lines[] = sprintf('    %d characters, %d links', strlen($html), substr_count($html, '<a '));
            $lines[] = '';

            foreach (explode("\n", wordwrap(self::readable($html), 100, "\n", true)) as $line) {
                $lines[] = '    ' . $line;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @return string[]|null Null when Elementor is not loaded.
     */
    /**
     * Who is answering to this Elementor widget type - THREE answers, not two.
     *
     * Asking Elementor whether a type is registered cannot tell you who
     * registered it, and this line used to report every registered type as
     * "currently provided by LearnDash - we stand aside". That was right while
     * we supplied nothing and wrong the moment we did: with LearnDash
     * deactivated we register all three, and the page credited LearnDash for
     * our own registrations - on a site where LearnDash was not running.
     *
     * Note the middle case says "something else" rather than "LearnDash". The
     * widgets can come from the learndash-elementor add-on rather than
     * LearnDash itself, and naming a specific culprit is the same
     * over-claiming in a smaller font.
     *
     * @param string[] $existing Types Elementor currently has.
     * @param string[] $ours     Types this plugin registered this request.
     */
    public static function widgetState(string $type, array $existing, array $ours): string
    {
        if (in_array($type, $ours, true)) {
            return 'WE are providing this one - LearnDash is not';
        }

        if (in_array($type, $existing, true)) {
            return 'provided by something else - we stand aside';
        }

        return 'NOT provided by anyone - we would register it';
    }

    private static function registeredWidgetTypes(): ?array
    {
        if (! class_exists('\Elementor\Plugin')) {
            return null;
        }

        $plugin = \Elementor\Plugin::$instance ?? null;

        if ($plugin === null || ! isset($plugin->widgets_manager)) {
            return null;
        }

        $types = $plugin->widgets_manager->get_widget_types();

        return is_array($types) ? array_keys($types) : null;
    }

    /**
     * Markup with the tags spaced out, so a person can read the structure in a
     * textarea without a browser rendering it.
     */
    private static function readable(string $html): string
    {
        $spaced = (string) preg_replace('/></', ">\n<", $html);

        return trim((string) preg_replace('/\n{2,}/', "\n", $spaced));
    }

    private static function renderCodeDependencies(): string
    {
        $r = CodeDependencies::run();

        $lines = [
            'Does anything else call LearnDash directly?',
            str_repeat('-', 43),
            '',
            '  Every other check so far covers something that degrades quietly - a',
            '  missing widget leaves a gap, a missing shortcode prints its own name.',
            '',
            '  A theme calling learndash_get_course_id() does not degrade. It is a call',
            '  to an undefined function, which is a fatal, which is a white screen on',
            '  every page that runs it. In header.php that is the whole site.',
            '',
        ];

        if ($r['addons'] !== []) {
            foreach (self::addonLines($r['addons'], (int) $r['addon_calls']) as $line) {
                $lines[] = $line;
            }
        }

        $lines[] = sprintf(
            '  %d source(s) that OUTLIVE LearnDash and reference it.',
            count($r['sources'])
        );

        return self::renderCodeDependencyBody($r, $lines);
    }

    /**
     * The add-on section, split by what is MEASURED rather than by what the
     * plugin is called.
     *
     * THE ADVICE THAT WAS A TRAP. Add-on classification is a name match - the
     * header or the folder says learndash - and this report used to print
     * "DEACTIVATE THESE AT THE SAME TIME" over the whole list. On this site
     * that list included learndash-exam-mode, which is the plugin that runs
     * and grades the exams, and the student dashboard plugin. Following the report
     * would have switched off two things the site is built on.
     *
     * A name cannot tell a third-party extension apart from first-party code
     * that mentions LearnDash. The unguarded call count can, for the only
     * question this report is entitled to answer: does LearnDash leaving
     * FATAL this plugin. Zero unguarded calls means no, so there is no safety
     * argument for deactivating it and the report must not make one.
     *
     * @param array<int, array{name:string, unguarded:array<int, mixed>}> $addons
     * @return string[]
     */
    private static function addonLines(array $addons, int $addonCalls): array
    {
        $lines = [];

        $lines[] = sprintf(
            '  %d LEARNDASH ADD-ON(S), set aside - %d call(s) not counted below.',
            count($addons),
            $addonCalls
        );
        $lines[] = '';
        $lines[] = '  Their calls are not counted in the total below, because the plan is';
            $lines[] = '  that they are deactivated in the same operation and never run again.';
            $lines[] = '  Counting them would turn a short list of real problems into hundreds.';
            $lines[] = '';
            $lines[] = '  THAT ASSUMES YOU ACTUALLY DID DEACTIVATE THEM. This list is read from';
            $lines[] = '  active_plugins, so everything named here is switched ON right now. If';
            $lines[] = '  LearnDash is already gone, these calls are not hypothetical.';
            $lines[] = '';

        $mustGo = array_values(array_filter(
            $addons,
            static fn (array $a): bool => count($a['unguarded']) > 0
        ));

        $optional = array_values(array_filter(
            $addons,
            static fn (array $a): bool => count($a['unguarded']) === 0
        ));

        foreach ($mustGo as $addon) {
            $lines[] = sprintf(
                '    %-34s %d unguarded call(s)',
                $addon['name'],
                count($addon['unguarded'])
            );
        }

        if ($mustGo !== []) {
            $lines[] = '';
            $lines[] = '  DEACTIVATE THESE AT THE SAME TIME, not afterwards. Any one of them left';
            $lines[] = '  running is the white screen this check is looking for.';
            $lines[] = '';
        }

        if ($optional !== []) {
            $lines[] = sprintf(
                '  AND %d THAT THIS ADVICE DOES NOT APPLY TO - DO NOT DEACTIVATE ON MY SAY-SO:',
                count($optional)
            );
            $lines[] = '';

            foreach ($optional as $addon) {
                $lines[] = sprintf('    %-34s 0 unguarded call(s)', $addon['name']);
            }

            $lines[] = '';
            $lines[] = '  These were sorted into "add-on" by NAME - the plugin header or the';
            $lines[] = '  folder says learndash. That is a guess about who wrote it, and it';
            $lines[] = '  cannot tell a third-party LearnDash extension apart from your own';
            $lines[] = '  code that happens to mention LearnDash. An earlier version of this';
            $lines[] = '  report named learndash-exam-mode here and said "deactivate" - and';
            $lines[] = '  that is the plugin that runs and grades the exams.';
            $lines[] = '';
            $lines[] = '  What IS measured: they make no unguarded call, so LearnDash leaving';
            $lines[] = '  does not fatal them. Nothing here needs deactivating for safety.';
            $lines[] = '  Whether you want what they do is a product decision, and yours.';
            $lines[] = '';
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $r
     * @param string[]             $lines
     */
    private static function renderCodeDependencyBody(array $r, array $lines): string
    {
        $lines[] = '';

        if ($r['sources'] === []) {
            $lines[] = '  Nothing found. No theme, must-use plugin or independent plugin calls a';
            $lines[] = '  LearnDash function or class anywhere in its PHP.';

            return implode("\n", $lines);
        }

        foreach ($r['sources'] as $source) {
            $lines[] = sprintf(
                '  %s (%s) - %d PHP file(s)%s',
                $source['name'],
                $source['type'],
                $source['files'],
                $source['capped'] ? ', CAPPED - not all read' : ''
            );

            foreach ($source['unguarded'] as $hit) {
                $lines[] = sprintf(
                    '      FATAL RISK  %s:%d  %s()',
                    $hit['file'],
                    $hit['line'],
                    $hit['symbol']
                );
            }

            foreach ($source['probably_guarded'] as $hit) {
                $lines[] = sprintf(
                    '      probably ok %s:%d  %s()',
                    $hit['file'],
                    $hit['line'],
                    $hit['symbol']
                );
            }

            foreach ($source['guarded'] as $hit) {
                $lines[] = sprintf(
                    '      guarded     %s:%d  %s()',
                    $hit['file'],
                    $hit['line'],
                    $hit['symbol']
                );
            }

            $lines[] = '';
        }

        $lines[] = sprintf(
            '  %d unguarded, %d probably guarded, %d guarded.',
            $r['unguarded_total'],
            $r['probable_total'],
            $r['guarded_total']
        );

        $lines[] = '';

        if ($r['probable_total'] > 0) {
            $lines[] = '  PROBABLY OK means this file checks for that symbol somewhere, but not on';
            $lines[] = '  a path this scan can follow - nearly always an early-return helper:';
            $lines[] = '';
            $lines[] = '      $check = my_access_check();          // returns WP_Error without LearnDash';
            $lines[] = '      if ( is_wp_error( $check ) ) return $check;';
            $lines[] = '      ...';
            $lines[] = '      learndash_get_course_id( $id );      // never reached, but looks bare';
            $lines[] = '';
            $lines[] = '  Reading files cannot answer that; only running the code can. They are';
            $lines[] = '  listed apart rather than being guessed into either column - an earlier';
            $lines[] = '  version called four of these a white screen and all four were wrong.';
            $lines[] = '';
        }

        if ($r['guarded_total'] > 0) {
            $lines[] = '  A GUARDED call is not the same as a safe one. The branch stops running,';
            $lines[] = '  so the site stays up - but whatever it was doing stops happening, and if';
            $lines[] = '  it was drawing the course navigation the page still loses it. Listed';
            $lines[] = '  separately rather than filtered out.';
            $lines[] = '';
        }

        if ($r['severity'] === 'handled') {
            $lines[] = '  RESULT: nothing that outlives LearnDash would fatal.';

            return implode("\n", $lines);
        }

        $lines[] = sprintf(
            '  RESULT: %d unguarded call(s) in code that KEEPS RUNNING after LearnDash',
            $r['unguarded_total']
        );
        $lines[] = '  is gone. Each is a white screen on every page that reaches it.';
        $lines[] = '';
        $lines[] = '  Two questions to ask of each, in order:';
        $lines[] = '';
        $lines[] = '    1. Is the file even loaded without LearnDash? A call inside an';
        $lines[] = '       integrations/learndash/ folder is usually included only when';
        $lines[] = '       LearnDash is present, in which case it never runs. This check reads';
        $lines[] = '       files and cannot follow includes, so it cannot answer that - but the';
        $lines[] = '       path is usually a strong hint.';
        $lines[] = '';
        $lines[] = '    2. If it does load, guard it or remove it.';

        return implode("\n", $lines);
    }

    private static function renderContentDependencies(): string
    {
        $r = ContentDependencies::run();

        $lines = [
            'LearnDash inside the content itself',
            str_repeat('-', 35),
            '',
            '  The rehearsal proved the ADDRESSES survive. This asks a different',
            '  question: what is written inside the pages?',
            '',
        ];

        if ($r['plugin_dir'] === null) {
            $lines[] = '  LearnDash could not be located on this site, so its shortcodes cannot';
            $lines[] = '  be told apart from anyone else\'s. Run this while LearnDash is ACTIVE.';

            return implode("\n", $lines);
        }

        $lines[] = sprintf('  LearnDash found at: %s', $r['plugin_dir']);
        $lines[] = sprintf('  Shortcodes it registers: %d', $r['registered']);
        $lines[] = '';

        if ($r['used_total'] === 0) {
            $lines[] = '  SHORTCODES: none of them appear in any published content.';
        } elseif ($r['unanswered_shortcodes'] === []) {
            $lines[] = sprintf(
                '  SHORTCODES: %d published post(s) contain one, and every tag in use has a',
                $r['used_total']
            );
            $lines[] = '  replacement. Nothing here is outstanding.';
        } else {
            $lines[] = sprintf(
                '  SHORTCODES: %d published post(s) contain one, %d tag(s) with no replacement.',
                $r['used_total'],
                count($r['unanswered_shortcodes'])
            );
            $lines[] = '  An unregistered shortcode is not hidden and does not error - WordPress';
            $lines[] = '  prints the tag as literal text, so the page loads, returns 200, and';
            $lines[] = '  shows the raw tag to a customer.';
        }

        $lines[] = '';

        foreach ($r['shortcodes'] as $shortcode) {
            if ($shortcode['used'] === 0) {
                continue;
            }

            $lines[] = sprintf(
                '    [%s]  in %d post(s)   (%s)   %s',
                $shortcode['tag'],
                $shortcode['used'],
                $shortcode['source'],
                $shortcode['supplied'] ? 'REPLACED by this plugin' : 'NO REPLACEMENT'
            );

            foreach ($shortcode['samples'] as $sample) {
                $lines[] = sprintf('        #%d  %s  %s', $sample['id'], $sample['type'], $sample['title']);
            }
        }

        $unused = array_values(array_filter($r['shortcodes'], static fn (array $s): bool => $s['used'] === 0));

        if ($unused !== []) {
            $lines[] = '';
            $lines[] = sprintf(
                '    Registered but unused (%d): %s',
                count($unused),
                implode(', ', array_slice(array_column($unused, 'tag'), 0, 30))
            );
        }

        $e = $r['elementor'];

        $lines[] = '';
        $lines[] = sprintf('  ELEMENTOR: %d published page(s) built with it, %d carrying a', $e['scanned'], $e['affected']);
        $lines[] = '  LearnDash widget.';

        if ($e['affected'] > 0) {
            $lines[] = '';
            $lines[] = '  This one fails SILENTLY. Elementor skips a widget whose type is not';
            $lines[] = '  registered, so the section simply is not there - nothing appears where';
            $lines[] = '  something used to be, and no text on the page betrays it.';
            $lines[] = '';

            foreach ($e['widgets'] as $widget => $count) {
                if (in_array($widget, $e['supplied'], true)) {
                    $state = 'REPLACED by this plugin';
                } elseif (isset($e['inert'][$widget])) {
                    $state = 'INERT';
                } else {
                    $state = 'NO REPLACEMENT';
                }

                $lines[] = sprintf('    %-40s %d use(s)   %s', $widget, $count, $state);

                if (isset($e['inert'][$widget])) {
                    $lines[] = sprintf('        %s', $e['inert'][$widget]);
                }
            }

            $lines[] = '';
            $lines[] = '  Where they are:';

            foreach ($e['pages'] as $page) {
                $lines[] = sprintf(
                    '    [%s] #%-6d %-14s %s',
                    $page['covered'] ? 'OK  ' : 'RISK',
                    $page['id'],
                    $page['post_type'],
                    $page['title']
                );

                if (! $page['covered']) {
                    $lines[] = '            Still unanswered: ' . implode(', ', $page['uncovered']);
                }

                if ($page['template'] !== null) {
                    $lines[] = sprintf(
                        '            TEMPLATE type "%s", bound by: %s',
                        $page['template'],
                        $page['bound_by']
                    );

                    $lines[] = $page['applies_to'] === []
                        ? '            Applies to: UNKNOWN - no binding this tool can read. That is'
                            . "\n            not the same as \"nothing\". Treat it as live until you have"
                            . "\n            opened one and looked."
                        : '            Applies to: ' . implode(', ', $page['applies_to']);
                }
            }

            if ($e['reach'] === []) {
                $lines[] = '';
                $lines[] = '  Every LearnDash widget in use has a replacement, so no page loses a';
                $lines[] = '  section. Nothing here is outstanding.';
            } else {
                $lines[] = '';
                $lines[] = '  READ THIS BEFORE READING THE COUNT ABOVE.';
                $lines[] = '';
                $lines[] = '  A template is not a page. It is every page rendered through it, so';
                $lines[] = '  the documents still at risk above reach:';
                $lines[] = '';

                $total = 0;

                foreach ($e['reach'] as $postType => $count) {
                    $total += $count;

                    $lines[] = sprintf('    %-22s %d published post(s)', $postType, $count);
                }

                $lines[] = '';
                $lines[] = sprintf(
                    '    %d pages still lose a section, silently, with no error anywhere.',
                    $total
                );
                $lines[] = '';
                $lines[] = '    Only pages with an UNANSWERED widget are counted. A template whose';
                $lines[] = '    widgets are all replaced has left this list, which is the only way';
                $lines[] = '    the number can ever reach zero.';
            }
        }

        if ($e['unscannable'] !== []) {
            $lines[] = '';
            $lines[] = sprintf(
                '  %d Elementor document(s) were too large for the pattern matcher and are',
                count($e['unscannable'])
            );
            $lines[] = '  counted as clean without having been read: '
                . implode(', ', array_map(static fn ($id): string => '#' . $id, $e['unscannable']));
        }

        $lines[] = '';

        if ($r['severity'] === 'handled') {
            $lines[] = '  RESULT: nothing in the content is left depending on LearnDash.';

            return implode("\n", $lines);
        }

        $lines[] = '  RESULT: content WOULD still break. Outstanding:';
        $lines[] = '';

        foreach ($r['uncovered'] as $widget) {
            $lines[] = sprintf('    widget    %s', $widget);
        }

        foreach ($r['unanswered_shortcodes'] as $tag) {
            $lines[] = sprintf('    shortcode [%s]', $tag);
        }

        $lines[] = '';
        $lines[] = '  Each needs a replacement registered under the same name, or the';
        $lines[] = '  content editing, before LearnDash is deactivated.';

        return implode("\n", $lines);
    }

    private static function renderPostTypeRehearsal(): string
    {
        $r = PostTypes::rehearse();

        $lines = [
            'Rehearsing the switch-off',
            str_repeat('-', 25),
            '',
        ];

        if (! $r['ran']) {
            $lines[] = '  ' . $r['reason'];

            return implode("\n", $lines);
        }

        $lines[] = '  For the length of this one page load, LearnDash\'s post types, its';
        $lines[] = '  taxonomies and its post_type_link / term_link filters were taken out';
        $lines[] = '  of play and the captured registration was used instead. Both sides of';
        $lines[] = '  the comparison were measured in this request, so nothing depends on a';
        $lines[] = '  sample recorded earlier. Everything is already back.';
        $lines[] = '';
        $lines[] = sprintf('  Post types registered from the snapshot: %d', $r['types']);
        $lines[] = sprintf('  Taxonomies registered:                   %d', $r['taxonomies']);
        $lines[] = sprintf('  Post URLs recomputed:                    %d', $r['checked']);
        $lines[] = sprintf('  Term URLs recomputed:                    %d', $r['terms']['checked']);
        $lines[] = '';
        $lines[] = '  Coverage, per type (checked / published):';

        foreach ($r['coverage'] as $type => $counts) {
            $lines[] = sprintf(
                '    %-22s %d / %d%s',
                $type,
                $counts['checked'],
                $counts['total'],
                $counts['checked'] < $counts['total']
                    ? '   (sampled: oldest, middle and newest)'
                    : ''
            );
        }

        $lines[] = '';

        $movedTotal = count($r['moved']) + count($r['terms']['moved']);

        if ($movedTotal === 0) {
            $lines[] = '  RESULT: every one identical.';
            $lines[] = '';

            if ($r['informative']) {
                $lines[] = '  This is the real test, not the inert one. LearnDash was not producing';
                $lines[] = '  these URLs when they were measured - this plugin was.';

                return implode("\n", $lines);
            }

            $lines[] = '  BUT READ THAT NARROWLY. THIS PLUGIN IS ALREADY SERVING THESE TYPES.';
            $lines[] = '';
            $lines[] = '  The "before" side is measured live, and live is now us - LearnDash is';
            $lines[] = '  not registering anything to compare against. So both sides came from';
            $lines[] = '  the same snapshot, and identical is what that arrangement produces';
            $lines[] = '  whether or not the snapshot is right. It proves re-registration is';
            $lines[] = '  repeatable. It cannot prove the URLs still match LearnDash\'s.';
            $lines[] = '';
            $lines[] = '  The check that still answers that is "What LearnDash registers": it';
            $lines[] = '  compares live permalinks against samples recorded WHILE LEARNDASH WAS';
            $lines[] = '  PRODUCING THEM, so the two sides have different authors. Run that one -';
            $lines[] = '  this one had its day before the switch-off.';

            return implode("\n", $lines);
        }

        $lines[] = sprintf('  RESULT: %d URL(s) WOULD MOVE. Do not deactivate yet.', $movedTotal);
        $lines[] = '';

        foreach (array_slice(array_merge($r['moved'], $r['terms']['moved']), 0, 15) as $moved) {
            $lines[] = sprintf('    #%d  was: %s', $moved['id'], $moved['was']);
            $lines[] = sprintf('         now: %s', $moved['now']);
        }

        $lines[] = '';
        $lines[] = '  A slug alone does not decide a URL. WordPress runs every permalink';
        $lines[] = '  through post_type_link, and LearnDash builds its nested course-step';
        $lines[] = '  URLs there rather than in the rewrite rules - so re-registering the';
        $lines[] = '  post type brings back the type and not the address.';
        $lines[] = '';
        $lines[] = '  Fixing it means reproducing that URL shape ourselves. Tell me the';
        $lines[] = '  output above and I will build it.';

        return implode("\n", $lines);
    }

    private static function renderLearnDashDependencies(): string
    {
        $summary = LearnDashDependencies::summary();

        $lines = [
            'What the serving code still needs',
            '---------------------------------',
            sprintf(
                '  %d of %d present right now.',
                $summary['present'],
                $summary['present'] + $summary['missing']
            ),
            '',
        ];

        foreach (LearnDashDependencies::all() as $dependency) {
            $lines[] = sprintf(
                '  [%s] %s',
                $dependency['present'] ? 'present' : 'MISSING',
                $dependency['name']
            );
            $lines[] = sprintf('        %s', $dependency['kind']);
            $lines[] = sprintf('        needed by: %s', $dependency['routes']);
            $lines[] = sprintf(
                '        if gone:   [%s] %s',
                strtoupper($dependency['severity']),
                $dependency['consequence']
            );
            $lines[] = '';
        }

        $lines[] = 'SEVERITY';
        $lines[] = '  handled  - the route keeps working, with a narrower rule.';
        $lines[] = '  degrades - part of the response disappears; the rest is fine.';
        $lines[] = '  blocks   - the route stops answering.';
        $lines[] = '';

        if ($summary['blocking'] > 0) {
            $lines[] = sprintf(
                'RIGHT NOW: %d dependency(ies) are missing that BLOCK a route.',
                $summary['blocking']
            );
            $lines[] = '';
        }

        $lines[] = 'Nothing here is about LearnDash post types. Nothing in the test suite';
        $lines[] = 'registers sfwd-courses, sfwd-lessons or sfwd-quiz, and every read test';
        $lines[] = 'passes - so get_posts() returns rows for an unregistered post type, and';
        $lines[] = 'the reads have been running in a LearnDash-absent world since the day';
        $lines[] = 'they were written. That is evidence, not an assumption.';
        $lines[] = '';
        $lines[] = 'The two that BLOCK are not LearnDash at all - they are Turgor\'s own';
        $lines[] = 'legacy files, which switching LearnDash off does not touch. They are the';
        $lines[] = 'real remaining work, and neither has been reimplemented.';

        return implode("\n", $lines);
    }

    /**
     * Is the replacement actually faster?
     *
     * Speed is the entire premise of this rewrite, every route is claimed, and
     * until now nobody had measured anything. Measuring after shipping is worse
     * than measuring before and far better than never.
     */
    private static function renderEndpointTiming(int $userId, int $courseId): string
    {
        $rows = EndpointTiming::run($userId, $courseId);

        $lines = [
            sprintf('Endpoint timing: user %d, course %d', $userId, $courseId),
            '-------------------------------------------------------------',
            '  Median of 7, first run discarded, both implementations',
            '  alternated so a slow moment lands on each equally.',
            '  Object cache reset before EVERY timed call, so each iteration',
            '  starts the way a real request does.',
            '',
            sprintf(
                '  %-12s %10s %10s %9s %10s',
                'ENDPOINT',
                'OURS',
                'LEGACY',
                'SPEEDUP',
                'TARGET'
            ),
        ];

        $anyMeasured   = false;
        $anyNotFaster  = false;
        $anyOverTarget = false;

        foreach ($rows as $row) {
            if ($row['error'] !== null) {
                $lines[] = sprintf('  %-12s FAILED: %s', $row['name'], $row['error']);
                continue;
            }

            $anyMeasured = true;

            $ratio = $row['ratio'];

            if ($ratio !== null && ! EndpointTiming::isDecisive($ratio)) {
                $anyNotFaster = true;
            }

            if ($row['meets_target'] === false) {
                $anyOverTarget = true;
            }

            $lines[] = sprintf(
                '  %-12s %9.1fms %9s %9s %10s',
                $row['name'],
                $row['ours_ms'],
                $row['legacy_ms'] === null ? '-' : sprintf('%.1fms', $row['legacy_ms']),
                $ratio === null ? '-' : sprintf('%.2fx', $ratio),
                $row['target_ms'] === null
                    ? '-'
                    : sprintf('%dms %s', $row['target_ms'], $row['meets_target'] ? 'OK' : 'OVER')
            );
        }

        $lines[] = '';
        $lines[] = '  "-" under LEGACY means no legacy handler exists to compare against.';
        $lines[] = sprintf(
            '  SPEEDUP is legacy/ours. Below %.2fx the plan does not count it as',
            EndpointTiming::decisiveRatio()
        );
        $lines[] = '  decisive - a small edge on a shared host is the same number twice.';
        $lines[] = '';

        if (! $anyMeasured) {
            $lines[] = 'Nothing could be measured. Check the User ID and Course ID exist.';

            return implode("\n", $lines);
        }

        if ($anyNotFaster) {
            // The plan's own words, applied to its own result.
            $lines[] = 'READ THIS. At least one endpoint is not DECISIVELY faster. The plan';
            $lines[] = 'says: "If the new implementation is not decisively faster, do not ship';
            $lines[] = 'it. A rewrite that merely matches has added a second source of truth';
            $lines[] = 'for nothing."';
            $lines[] = '';
            $lines[] = 'It is already shipped, so the honest options are to make it faster, or';
            $lines[] = 'to stop claiming speed and justify the rewrite on what it actually';
            $lines[] = 'delivers - surviving LearnDash\'s removal, and owning the rules.';
            $lines[] = '';
        }

        if ($anyOverTarget) {
            $lines[] = 'At least one endpoint is over its design target.';
            $lines[] = '';
        }

        if (! $anyNotFaster && ! $anyOverTarget) {
            $lines[] = 'Every measured endpoint is decisively faster than the legacy and';
            $lines[] = 'inside its target. The premise holds.';
        }

        $lines[] = '';

        if (EndpointTiming::cacheResetMode() === 'none') {
            // Better to say the number cannot be trusted than to print it as
            // though it can.
            $lines[] = 'WARNING: an external object cache (Redis/Memcached) is in use and this';
            $lines[] = 'WordPress is too old to clear only the in-process copy. Flushing the';
            $lines[] = 'shared cache would slow the site for every visitor, so it was NOT';
            $lines[] = 'flushed - which means the legacy is being timed against its own warm';
            $lines[] = 'memoised results and these numbers understate it. Treat them as';
            $lines[] = 'indicative only.';
            $lines[] = '';
        }

        $lines[] = 'NOTE: the write endpoint is deliberately not measured. Timing it means';
        $lines[] = 'running it, and running it seven times means seven completions a student';
        $lines[] = 'did not earn.';

        return implode("\n", $lines);
    }

    /**
     * Where a completion request would stop, without sending one.
     *
     * "This endpoint has never written a row of any kind" is consistent with a
     * quiet week AND with a request that never arrives, and an empty table
     * cannot tell them apart. This walks the same gates the real endpoint walks
     * and names the one that would stop it - so if every gate passes, the
     * search moves to the app instead of to PHP that turns out to be fine.
     */
    private static function renderCompletionDryRun(int $userId, int $courseId): string
    {
        $result = CompletionDryRun::run($userId, $courseId);

        $lines = [
            sprintf('Dry-run: user %d, course %d', $userId, $courseId),
            '--------------------------------------------',
            '',
        ];

        foreach ($result['steps'] as $step) {
            $lines[] = sprintf(
                '  [%s] %s',
                $step['ok'] ? ' OK ' : 'STOP',
                $step['name']
            );
            $lines[] = '         ' . $step['detail'];
        }

        $lines[] = '';
        $lines[] = 'Verdict: ' . $result['verdict'];
        $lines[] = '';
        $lines[] = 'Nothing was written. This asked what would happen, and asking must not';
        $lines[] = 'be the thing that makes it happen.';

        return implode("\n", $lines);
    }

    /**
     * Completions recorded before the rule existed to refuse them.
     *
     * The completion route was claimed before CompletionRules did, so in that
     * window a lesson could be completed with its topics unfinished. The window
     * was short and may well be empty - but a wrongly-completed lesson does not
     * announce itself, and "probably empty" is not a finding.
     *
     * Reports only. Taking a completion back from a student is a decision about
     * their record, not something a verification screen should do by itself.
     */
    private static function renderCompletionAudit(): string
    {
        $result = CompletionAudit::run();

        $lines = [
            'Completions audited against the rule',
            '------------------------------------',
            sprintf('  %-44s %6d', 'Recorded by this plugin', $result['checked']),
            sprintf('  %-44s %6d', 'Would now be refused', $result['offending']),
            '',
        ];

        // Answers the question a zero actually raises: has this endpoint ever
        // written ANYTHING? The headline counts lessons, because the rule is
        // about a lesson's children - so a student completing a topic left the
        // headline at zero, and a working endpoint looked exactly like an
        // unreachable one.
        $lines[] = '  Every row this endpoint has written:';

        if ($result['by_type'] === []) {
            $lines[] = '      none, of any kind';
        } else {
            foreach ($result['by_type'] as $type => $count) {
                $lines[] = sprintf('      %-12s %6d', $type, $count);
            }
        }

        $lines[] = '';

        if ($result['checked'] === 0) {
            if ($result['by_type'] === []) {
                $lines[] = 'This endpoint has never written a row of any kind. That is what a';
                $lines[] = 'quiet week looks like AND what an unreachable endpoint looks like,';
                $lines[] = 'so it does not distinguish them: complete one lesson in the app and';
                $lines[] = 'look again. A row here proves the whole path works.';

                return implode("\n", $lines);
            }

            $lines[] = 'No LESSON completions yet, so nothing could have skipped the rule -';
            $lines[] = 'but the endpoint is demonstrably working, since the rows above came';
            $lines[] = 'from it.';

            return implode("\n", $lines);
        }

        if ($result['offending'] === 0) {
            $lines[] = 'Clean. Every completion this plugin recorded satisfies the rule it';
            $lines[] = 'would be held to today - no lesson was completed with its topics';
            $lines[] = 'still outstanding.';

            return implode("\n", $lines);
        }

        $lines[] = 'These lessons were marked complete while their topics were not:';
        $lines[] = '';

        foreach ($result['rows'] as $row) {
            $lines[] = sprintf(
                '  user %d, course %d - %s (completed %s)',
                $row['user_id'],
                $row['course_id'],
                $row['title'] !== '' ? $row['title'] : 'step ' . $row['step_id'],
                $row['completed_at']
            );

            foreach ($row['outstanding'] as $outstanding) {
                $lines[] = sprintf(
                    '      still outstanding: %s (%s %d)',
                    $outstanding['title'] !== '' ? $outstanding['title'] : 'untitled',
                    $outstanding['type'],
                    $outstanding['id']
                );
            }
        }

        if ($result['truncated']) {
            $lines[] = '';
            $lines[] = sprintf(
                '  ... and %d more not shown.',
                $result['offending'] - count($result['rows'])
            );
        }

        $lines[] = '';
        $lines[] = 'Nothing has been changed. Deciding what a student keeps is not a';
        $lines[] = 'verification tool\'s call - the options are to leave them (the student';
        $lines[] = 'did reach the lesson), or to remove the completion so the topics must';
        $lines[] = 'be done. Say which and it can be scripted.';

        return implode("\n", $lines);
    }

    /**
     * Completions this plugin recorded that LearnDash never heard about.
     *
     * The completion endpoint commits our row first and tells LearnDash after,
     * because a transaction cannot unsend the emails LearnDash's hooks trigger.
     * That trade means LearnDash can fall behind - which is recoverable, but
     * only if somebody can see it. Without this screen the log was write-only,
     * which is barely better than not keeping one.
     *
     * An empty list is the expected state, not a broken screen.
     */
    private static function renderMirrorFailures(): string
    {
        $failures = CompleteLesson::recordedFailures();

        if ($failures === []) {
            return "Completions not mirrored into LearnDash\n"
                . "---------------------------------------\n"
                . '  None. Every completion recorded by this plugin also reached LearnDash.';
        }

        $lines = [
            'Completions not mirrored into LearnDash',
            '---------------------------------------',
            sprintf('  %d recorded here but missing from LearnDash.', count($failures)),
            '',
            '  The student KEEPS the completion either way - it is in turgee_progress,',
            '  which is what the app reads. What is behind is LearnDash\'s own copy,',
            '  so the website and anything driven by it will not show these.',
            '',
            sprintf('  %-8s %-10s %-10s %-20s %s', 'USER', 'LESSON', 'COURSE', 'WHEN (UTC)', 'WHY'),
        ];

        foreach ($failures as $failure) {
            $lines[] = sprintf(
                '  %-8s %-10s %-10s %-20s %s',
                (string) ($failure['user_id'] ?? '?'),
                (string) ($failure['lesson_id'] ?? '?'),
                (string) ($failure['course_id'] ?? '?'),
                (string) ($failure['at'] ?? '?'),
                (string) ($failure['reason'] ?? '')
            );
        }

        $lines[] = '';
        $lines[] = 'Click "Retry those completions" to try telling LearnDash again.';

        // The cap is stated so a list of exactly 50 is not read as "only 50
        // happened".
        if (count($failures) >= 50) {
            $lines[] = '';
            $lines[] = 'NOTE: only the 50 most recent are kept, so there may have been more.';
        }

        return implode("\n", $lines);
    }

    /**
     * Tries the failed mirrors again.
     *
     * Entries whose turgee_progress row is no longer 'completed' are dropped rather
     * than pushed: an admin reset or a corrected import means the site has
     * already decided the student is not owed that completion, and a retry
     * would resurrect it.
     */
    private static function renderMirrorRetry(): string
    {
        $before = count(CompleteLesson::recordedFailures());

        if ($before === 0) {
            return 'Nothing to retry - no completion is waiting to reach LearnDash.';
        }

        $result = CompleteLesson::retryFailures();

        $lines = [
            'Retrying completions into LearnDash',
            '-----------------------------------',
            sprintf('  %-40s %6d', 'Waiting before', $before),
            sprintf('  %-40s %6d', 'Retried', $result['retried']),
            sprintf('  %-40s %6d', 'Now in LearnDash', $result['fixed']),
            sprintf('  %-40s %6d', 'Dropped (no longer completed here)', $result['dropped']),
            sprintf('  %-40s %6d', 'Still waiting', $result['remaining']),
            '',
        ];

        $lines[] = $result['remaining'] === 0
            ? 'LearnDash is level with this plugin again.'
            : 'Some are still failing. Check "Completions not in LearnDash" for the reason - '
                . 'a reason that does not change between attempts will not fix itself by retrying.';

        return implode("\n", $lines);
    }

    /**
     * Did the question bank arrive intact, or merely arrive?
     *
     * 27,035 questions were verified BY COUNT and never by content. This walks
     * the bank in batches, comparing text, options and - above all - which
     * option is correct, against LearnDash's own answer_data.
     *
     * It can only be run while LearnDash is installed. After that its blobs are
     * the only place the truth lives and this comparison is impossible.
     */
    /**
     * Does turgee_attempts say the same thing about a student's history as
     * LearnDash does?
     *
     * Run this BEFORE the dashboard is rebuilt. Every figure on that screen -
     * average, best, streaks, distribution, percentile, leaderboard - comes
     * from one number per attempt, and that number has never been compared
     * against its source. The window closes when LearnDash does.
     */
    /**
     * The three sources for one student, printed rather than reconciled.
     *
     * The fidelity check found two patterns that are far too regular to be
     * noise - percentages off by almost exactly four and five, and start times
     * that are ALWAYS later than LearnDash's, never earlier. Each has two
     * plausible causes with opposite fixes. Every number needed to tell them
     * apart is already in the database, so this prints them together and lets
     * the answer be read off.
     */
    /**
     * The usermeta attempt rail.
     *
     * Separate from "Import attempts" for the same reason "Import usermeta
     * progress" is separate from "Import": they are two rails, they hold
     * different populations, and merging the buttons would hide that one of
     * them was missed. On this site usermeta holds 132 completed attempts
     * against 113 in the statistics table.
     */
    private static function renderMetaAttemptImport(): string
    {
        $offsetOption = 'turgee_meta_attempt_offset';
        $state        = get_option($offsetOption, 0);
        $offset       = is_numeric($state) ? (int) $state : 0;

        $deadline  = microtime(true) + 20.0;
        $corrected = 0;
        $inserted  = 0;
        $skipped   = 0;
        $students  = 0;
        $errors    = [];

        do {
            $result     = MetaAttemptImporter::importAll(50, $offset);
            $corrected += $result['corrected'];
            $inserted  += $result['inserted'];
            $skipped   += $result['skipped'];
            $students  += $result['students'];
            $errors     = array_merge($errors, $result['errors']);
            $offset     = $result['next_offset'];
            $done       = $result['done'];
        } while (! $done && microtime(true) < $deadline);

        if ($done) { delete_option($offsetOption); } else { update_option($offsetOption, $offset, false); }

        $lines = [
            'Usermeta attempt import',
            '-----------------------',
            sprintf('  %-44s %6d', 'Existing attempts corrected', $corrected),
            sprintf('  %-44s %6d', 'Attempts that existed ONLY in usermeta', $inserted),
            sprintf('  %-44s %6d', 'Skipped (quiz not in turgee_quizzes)', $skipped),
            sprintf('  %-44s %6d', 'Students read', $students),
            '',
            'Corrected means: started_at replaced with the REAL start, and the',
            'whole-attempt duration filled in. Both live only in usermeta.',
            '',
            'The SCORE is never overwritten - that is the statistics rail\'s.',
            '',
            'The DENOMINATOR is, wherever LearnDash recorded a usable one. score holds',
            'LearnDash\'s awarded points, so max_score has to be LearnDash\'s too or the',
            'fraction mixes two scales: two correct out of forty-five is 4.4% as 2/45',
            'and 4.4% as 8/180, but 1.1% as 2/180, which is neither. Our derived figure',
            'is used only where LearnDash\'s is impossible - `of 0` or `of 4` on a',
            '45-question paper.',
        ];

        if ($errors !== []) {
            $lines[] = '';
            $lines[] = sprintf('Problems (%d):', count($errors));

            foreach (array_slice($errors, 0, 20) as $error) {
                $lines[] = '  ' . $error;
            }
        }

        $lines[] = '';
        $lines[] = $done
            ? 'Finished. Run "Check attempt history" again - the start-time differences'
                . ' and the missing attempts should both be gone.'
            : sprintf('More to do - click again to continue from %d.', $offset);

        return implode("\n", $lines);
    }

    /**
     * The question-bank defect that an analytics check found.
     *
     * This is not really about the four wrong percentages any more. The points
     * in turgee_questions are what the NEW quiz engine will score with, so a
     * question worth 0 in the bank is worth 0 to every future student who
     * answers it - and it would look internally consistent the whole time.
     */
    /**
     * The last thing LearnDash can still be asked about.
     *
     * The route is already switched, so this is not a gate - it is the only
     * chance to see what actually changed for a real student while the old
     * implementation is still there to produce the comparison.
     */
    private static function renderDashboardComparison(int $userId): string
    {
        $data = DashboardComparison::run($userId);

        if (! $data['available']) {
            return "The legacy dashboard class is not loaded, so there is nothing to compare\n"
                . "against.\n\n" . $data['reason'];
        }

        $lines = [
            sprintf('New dashboard vs old, for user %d', $userId),
            str_repeat('-', 40),
            sprintf(
                '  The legacy took %.2fs to build. Ours is not timed separately because it is '
                . 'not the expensive half.',
                $data['legacy_seconds']
            ),
            '',
        ];

        if ($data['missing_keys'] !== []) {
            $lines[] = 'KEYS THE APP READS THAT WE NO LONGER SEND';
            $lines[] = '  ' . implode(', ', $data['missing_keys']);
            $lines[] = '  This is the one failure that breaks installed builds outright. Gson';
            $lines[] = '  leaves a null in a field declared non-null and the crash lands';
            $lines[] = '  nowhere near the dashboard.';
            $lines[] = '';
        } else {
            $lines[] = '  Every key the legacy sent is still sent.';
            $lines[] = '';
        }

        if ($data['extra_keys'] !== []) {
            $lines[] = 'New keys (harmless - Gson ignores what it does not know)';
            $lines[] = '  ' . implode(', ', $data['extra_keys']);
            $lines[] = '';
        }

        $lines[] = 'Sizes';
        $lines[] = sprintf('  %-20s %8s %8s', '', 'ours', 'legacy');

        foreach ($data['counts'] as $row) {
            $lines[] = sprintf(
                '  %-20s %8d %8d %s',
                $row['key'],
                $row['ours'],
                $row['theirs'],
                $row['ours'] === $row['theirs'] ? '' : '  <-- differs'
            );
        }

        $lines[] = '';

        if ($data['scalars'] === []) {
            $lines[] = 'Every compared figure agrees.';
        } else {
            $lines[] = 'Figures that differ';

            foreach ($data['scalars'] as $row) {
                $lines[] = sprintf(
                    '  %-22s ours %-12s legacy %-12s %s',
                    $row['key'],
                    $row['ours'],
                    $row['theirs'],
                    $row['expected'] ? 'EXPECTED' : 'UNEXPLAINED'
                );

                if ($row['note'] !== '') {
                    $lines[] = '      ' . $row['note'];
                }
            }
        }

        if ($data['courses_lost'] !== []) {
            $lines[] = '';
            $lines[] = 'COURSES THIS STUDENT WOULD STOP SEEING';

            foreach ($data['courses_lost'] as $course) {
                $lines[] = sprintf('  %d  %s', $course['course_id'], $course['title']);
            }

            $lines[] = '  A student opening the dashboard and finding a course gone is not the';
            $lines[] = '  same event as gaining one. Check each of these has genuinely ended -';
            $lines[] = '  the risk case is progress without an enrolment row, which LearnDash';
            $lines[] = '  tolerated and CourseAccess does not.';
        }

        if ($data['courses_gained'] !== []) {
            $lines[] = '';
            $lines[] = 'Courses this student would start seeing';

            foreach ($data['courses_gained'] as $course) {
                $lines[] = sprintf('  %d  %s', $course['course_id'], $course['title']);
            }
        }

        if ($data['attempt_diffs'] !== []) {
            $lines[] = '';
            $lines[] = sprintf('Per-attempt differences (%d)', count($data['attempt_diffs']));
            $lines[] = '  An aggregate that is a few seconds out says something is wrong and';
            $lines[] = '  gives no way to find it. These are paired on quiz and date.';

            foreach (array_slice($data['attempt_diffs'], 0, 25) as $row) {
                $lines[] = sprintf(
                    '  %-10s %-28s %-11s ours %-10s legacy %s',
                    $row['date'],
                    substr($row['quiz'], 0, 28),
                    $row['field'],
                    $row['ours'],
                    $row['theirs']
                );
            }
        }

        $lines[] = '';
        $lines[] = sprintf('  %-44s %6d', 'Differences with no explanation', $data['unexplained']);
        $lines[] = '';

        if ($data['unexplained'] === 0 && $data['missing_keys'] === []
            && $data['courses_lost'] === [] && $data['attempt_diffs'] === []) {
            $lines[] = 'Nothing here needs explaining. The differences that remain are the ones';
            $lines[] = 'that were decided on purpose: the course SET is now ours, and the';
            $lines[] = 'percentages no longer reproduce LearnDash dividing by an impossible';
            $lines[] = 'denominator.';
        } elseif ($data['unexplained'] === 0 && $data['missing_keys'] === []) {
            $lines[] = 'No unexplained FIGURES, but the sections above are not nothing: a lost';
            $lines[] = 'course and a per-attempt difference are both things a student would';
            $lines[] = 'notice, and neither shows up in a scalar comparison.';
        } else {
            $lines[] = 'Look at the UNEXPLAINED rows before trusting this screen. Every';
            $lines[] = 'difference on this migration that turned out to matter looked small';
            $lines[] = 'first - a count that balanced, a percentage off by a factor of four.';
        }

        $lines[] = '';
        $lines[] = 'NOTE: sizes are expected to differ on my_courses. The legacy asks';
        $lines[] = 'LearnDash which courses a student is enrolled in; we ask CourseAccess.';
        $lines[] = 'Course 33730 has five students with progress and no enrolment rows, so';
        $lines[] = 'that course is the one worth checking by hand.';

        return implode("\n", $lines);
    }

    /**
     * How much of lesson_detail is actually an Elementor problem.
     *
     * The last blocking dependency is a RENDERER, and a renderer is a very
     * different size of job depending on how much of the content needs it. If
     * most lessons are ordinary post_content with a shortcode in them, most of
     * this route is `the_content` and the Elementor path is a minority that can
     * keep deferring to the legacy while the rest moves.
     */
    /**
     * Quiz gating, with the number that makes it a decision.
     *
     * It used to be switched on by adding a filter to a PHP file on the live
     * server, which is a poor way to change who may complete a lesson and a
     * worse way to change it back in a hurry. As a checkbox it needs a preview,
     * because the effect is otherwise invisible until a student taps Mark
     * Complete and is refused - by which point whoever threw the switch is not
     * in the room.
     */
    private static function renderQuizGate(bool $justChanged): string
    {
        $data = QuizGateImpact::run();

        $lines = [
            'Quiz gating',
            '-----------',
            sprintf('  Currently: %s', $data['enabled'] ? 'ON' : 'OFF'),
        ];

        if ($justChanged) {
            $lines[] = sprintf('  (just switched %s)', $data['enabled'] ? 'on' : 'off');
        }

        $lines[] = '';
        $lines[] = '  The rule: a lesson cannot be completed until every child quiz has a';
        $lines[] = '  PASSING attempt, measured against turgee_quizzes.passing_percent - the same';
        $lines[] = '  value LearnDash compares against. A quiz with no pass mark recorded';
        $lines[] = '  passes on any submitted attempt, which is the safe direction: an unknown';
        $lines[] = '  threshold must not lock a student out of a quiz they have already sat.';
        $lines[] = '';
        $lines[] = sprintf('  %-44s %6d', 'Lessons with a child quiz', $data['lessons_with_quizzes']);
        $lines[] = sprintf('  %-44s %6d', 'Students with any progress', $data['students']);
        $lines[] = '';
        $lines[] = sprintf('  %-44s %6d', 'WOULD BE BLOCKED from here', $data['would_now_be_blocked']);
        $lines[] = sprintf('  %-44s %6d', 'Already completed without passing', $data['already_completed_without_passing']);
        $lines[] = '';
        $lines[] = '  The first number is what this rule prevents from now on: a student part';
        $lines[] = '  way through a lesson whose quiz they have never passed.';
        $lines[] = '';
        $lines[] = '  The second is NOT undone by switching this on. The rule is checked when a';
        $lines[] = '  completion is attempted, never re-checked afterwards, so those lessons';
        $lines[] = '  stay completed. It is reported because it says how far this rule sits';
        $lines[] = '  from what the site has actually been allowing.';

        if ($data['samples'] !== []) {
            $lines[] = '';
            $lines[] = sprintf('Examples (showing %d)', count($data['samples']));

            foreach ($data['samples'] as $row) {
                $lines[] = sprintf(
                    '  student %-6d %-34s needs %s',
                    $row['user_id'],
                    substr($row['lesson'], 0, 34),
                    $row['quiz']
                );
            }
        }

        $lines[] = '';

        if ($data['enabled']) {
            $lines[] = 'ON. "Turn quiz gating OFF" reverses this immediately - it is an option,';
            $lines[] = 'not a deploy, and no data changes either way.';
        } else {
            $lines[] = 'OFF. Topics still gate their parent lesson; quizzes do not.';
        }

        $lines[] = '';
        $lines[] = 'A filter still overrides this either way:';
        $lines[] = "  add_filter('turgee_completion_required_child_types', fn() => ['topic','quiz']);";

        return implode("\n", $lines);
    }

    private static function renderLessonSurvey(): string
    {
        $data = LessonContentSurvey::run();

        $lines = [
            'How are lessons authored?',
            '-------------------------',
            sprintf('  %-44s %6d', 'Published lessons and topics', $data['total']),
        ];

        foreach ($data['by_type'] as $type => $count) {
            $lines[] = sprintf('  %-44s %6d', '  ' . $type, $count);
        }

        $lines[] = '';
        $lines[] = sprintf('  %-44s %6d', 'Have Elementor data', $data['elementor']);
        $lines[] = sprintf('  %-44s %6d', '  of those, edit mode is "builder"', $data['elementor_builder']);
        $lines[] = sprintf('  %-44s %6d', 'Ordinary post_content only', $data['plain']);
        $lines[] = sprintf('  %-44s %6d', 'Both Elementor data AND post_content', $data['both']);
        $lines[] = sprintf('  %-44s %6d', 'Empty post_content', $data['empty']);
        $lines[] = '';
        $lines[] = sprintf('  %-44s %6d', 'NOTHING in either column', $data['nothing_at_all']);
        $lines[] = sprintf('  %-44s %6d', 'Marked "builder" with no Elementor data', $data['builder_without_data']);
        $lines[] = '';
        $lines[] = sprintf('  %-44s %6d', 'Contain an [h5p] SHORTCODE', $data['h5p_shortcode']);
        $lines[] = sprintf('  %-44s %6d', 'Contain a rendered h5p_embed IFRAME', $data['h5p_iframe']);
        $lines[] = '';
        $lines[] = sprintf('  %-44s %6s', 'Elementor loaded here', $data['elementor_active'] ? 'yes' : 'no');
        $lines[] = sprintf('  %-44s %6s', 'H5P loaded here', $data['h5p_active'] ? 'yes' : 'no');

        if ($data['shortcodes'] !== []) {
            $lines[] = '';
            $lines[] = 'Shortcodes found in lesson bodies';
            $lines[] = '  Every one of these has to go through the shortcode pipeline. A tag';
            $lines[] = '  nobody remembered is what turns "just return the content" into a';
            $lines[] = '  support ticket.';
            $lines[] = '';

            foreach ($data['shortcodes'] as $row) {
                $lines[] = sprintf('    %-24s %6d lesson(s)', '[' . $row['tag'] . ']', $row['lessons']);
            }
        }

        $lines[] = '';

        if ($data['elementor'] === 0) {
            $lines[] = 'NO Elementor documents. The pipeline the legacy exists to run has';
            $lines[] = 'nothing to run on, and lesson_detail is `the_content` plus the H5P';
            $lines[] = 'contract below. That would make this the smallest of the remaining';
            $lines[] = 'jobs rather than the largest.';
        } elseif ($data['elementor'] === $data['total']) {
            $lines[] = 'EVERY lesson is an Elementor document, so the pipeline IS the job.';
            $lines[] = 'Reimplementing it means reproducing wrapper-stripping and CSS scoping';
            $lines[] = 'that currently exist only in lb-app-api.php.';
        } else {
            $lines[] = sprintf(
                'MIXED: %d of %d lessons are Elementor documents. The other %d need only',
                $data['elementor'],
                $data['total'],
                $data['total'] - $data['elementor']
            );
            $lines[] = 'the_content and the shortcode pipeline, so they can move first and the';
            $lines[] = 'Elementor minority can keep deferring to the legacy - which is what the';
            $lines[] = 'hybrid handler already does for the whole route today.';
        }

        if ($data['nothing_at_all'] > 0) {
            $lines[] = '';
            $lines[] = sprintf(
                'STOP ON THIS FIRST: %d lesson(s) have no post_content AND no Elementor',
                $data['nothing_at_all']
            );
            $lines[] = 'data. A replacement that reads both columns would serve them BLANK, and';
            $lines[] = 'so would the legacy - unless their body lives somewhere neither column';
            $lines[] = 'looks. Open two or three in the app before assuming they are';
            $lines[] = 'placeholders, because if they render today then this survey is looking';
            $lines[] = 'in the wrong place and every number above is suspect.';
            $lines[] = '';
            $lines[] = '  ' . implode(', ', array_slice($data['nothing_at_all_ids'], 0, 30));

            if (count($data['nothing_at_all_ids']) > 30) {
                $lines[] = sprintf('  ... and %d more', count($data['nothing_at_all_ids']) - 30);
            }
        }

        if ($data['builder_without_data'] > 0) {
            $lines[] = '';
            $lines[] = sprintf(
                'Marked Elementor-built with nothing behind it: %s',
                implode(', ', $data['builder_without_data_ids'])
            );
            $lines[] = '  These render blank through an Elementor pipeline and fine through';
            $lines[] = '  the_content, so which path they take decides whether they work.';
        }

        $lines[] = '';
        $lines[] = 'THE CONTRACT ANY REPLACEMENT MUST KEEP: the app scans the returned HTML';
        $lines[] = 'for `action=h5p_embed...id=N`, downloads those decks, and renders them as';
        $lines[] = 'a native carousel before stripping the iframes out of the WebView. An';
        $lines[] = 'unrendered [h5p] shortcode produces no iframe, so the regex finds nothing';
        $lines[] = 'and the carousel is empty on a lesson that otherwise looks fine. That is';
        $lines[] = 'what the shortcode count above is measuring.';

        return implode("\n", $lines);
    }

    private static function renderQuestionPoints(): string
    {
        $data = QuestionPointsAudit::run();

        $lines = [
            'What is each question worth?',
            '----------------------------',
            sprintf('  %-44s %6d', 'Questions in the bank', $data['questions']),
            sprintf('  %-44s %6d', 'Worth 0 at question level', $data['zero']),
            '',
            sprintf('  %-44s %6d', 'RECOVERABLE - answers carry the marks', $data['recoverable']),
            sprintf('  %-44s %6d', 'Answers carry a DEDUCTION, not a mark', $data['negative_answers']),
            sprintf('  %-44s %6d', 'Genuinely 0 - no marks anywhere', $data['genuinely_zero']),
            sprintf('  %-44s %6.2f', 'Marks recoverable from answers', $data['recoverable_marks']),
            '',
            sprintf('  %-44s %6d', 'Quizzes containing at least one', $data['quizzes_affected']),
            sprintf('  %-44s %6d', 'Attempts left with no denominator', $data['attempts_with_no_max']),
            sprintf('  %-44s %6d', 'Attempts scored out of too little', $data['attempts_understated']),
            '',
        ];

        if ($data['source_available']) {
            $lines[] = sprintf(
                '  %-44s %6d',
                'Of the zeroes, LearnDash flags per-answer',
                $data['source_answer_points_flagged']
            );
            $lines[] = '  answer_points_activated = 1 means the marks legitimately live on the';
            $lines[] = '  answers, so those were imported correctly and only the SUMMING was';
            $lines[] = '  wrong - already fixed.';
            $lines[] = '';
            $lines[] = sprintf(
                '  %-44s %6d',
                'Flagged per-answer, but NO answer has marks',
                $data['source_flagged_but_empty']
            );

            if ($data['source_flagged_but_empty'] > 0) {
                $lines[] = '  LearnDash has the per-answer flag set and our answers carry no';
                $lines[] = '  marks. The last column settles whether that is our fault:';
                $lines[] = '';
                $lines[] = sprintf(
                    '    %-10s %-12s %5s %-12s  %s',
                    'ld id',
                    'type',
                    'ans',
                    'LD says',
                    'title'
                );

                $reallyBroken = 0;
                $deductions   = 0;

                foreach ((array) $data['source_flagged_but_empty_ids'] as $row) {
                    $best = $row['source_best'];

                    if ($best !== null && $best > 0) {
                        $reallyBroken++;
                    } elseif ($best !== null && $best < 0) {
                        $deductions++;
                    }

                    $lines[] = sprintf(
                        '    %-10d %-12s %5d %-12s  %s',
                        $row['ld_question_id'],
                        $row['type'],
                        $row['answers'],
                        $best === null ? 'unreadable' : number_format((float) $best, 2),
                        $row['title']
                    );
                }

                $lines[] = '';

                if ($reallyBroken === 0 && $deductions === 0) {
                    $lines[] = '  LearnDash says 0.00 too, on every one of them. The reader defaults';
                    $lines[] = '  a MISSING value to 1.00, so a zero can only have come from a blob';
                    $lines[] = '  that said zero - the flag is set and no marks were ever entered.';
                    $lines[] = '  Nothing was lost in the import, and these belong with the';
                    $lines[] = '  unscored questions rather than on a deadline.';
                } elseif ($reallyBroken === 0) {
                    // Said "0.00 on every one of them" while printing -1.00 in
                    // the row above, because the check asked `best > 0` and
                    // filed everything else as "no marks". A negative is not an
                    // absence.
                    $lines[] = sprintf(
                        '  %d of them carry a NEGATIVE mark - a deduction, not a blank. Nothing',
                        $deductions
                    );
                    $lines[] = '  was lost in the import: the value is in turgee_question_answers and';
                    $lines[] = '  it is what LearnDash holds. But it is not a mark either, so the';
                    $lines[] = '  question awards nothing for a right answer and costs something';
                    $lines[] = '  for a wrong one, which is almost certainly not intended.';
                    $lines[] = '';
                    $lines[] = '  The rest say 0.00, which the reader can only produce from a blob';
                    $lines[] = '  that said 0.00 - flag set, marks never entered.';
                } else {
                    $lines[] = sprintf(
                        '  %d of them DO carry marks in LearnDash that we did not import. Those',
                        $reallyBroken
                    );
                    $lines[] = '  are a real defect with a real deadline - the value exists only';
                    $lines[] = '  in LearnDash and goes when it does.';
                }

                $lines[] = '';
                $lines[] = '  NOTE: "LD says" is re-read with the same reader the import used, so';
                $lines[] = '  a bug in THAT reader is invisible here. What it does distinguish is';
                $lines[] = '  "the blob said 0" from "the blob said 4 and we stored 0".';
            }
        } else {
            $lines[] = '  LearnDash\'s question table was not found, so its own view cannot be';
            $lines[] = '  asked. That reading is worth distrusting: every other check on this';
            $lines[] = '  page finds LearnDash present, and 27,035 questions were imported out';
            $lines[] = '  of this very table.';
            $lines[] = sprintf('    looked for:  %s', $data['source_looked_for'] ?? '(unknown)');

            $found = (array) ($data['source_tables_found'] ?? []);

            $lines[] = '    actually there:';

            foreach ($found === [] ? ['(no table matching %pro_quiz%)'] : $found as $name) {
                $lines[] = '      ' . $name;
            }
        }

        if ($data['samples'] !== []) {
            $lines[] = '';
            $lines[] = 'Examples, best-answer first';
            $lines[] = sprintf('  %-10s %-14s %7s %8s %5s  %s', 'ld id', 'type', 'points', 'best ans', 'ans', 'title');

            foreach ($data['samples'] as $row) {
                $lines[] = sprintf(
                    '  %-10d %-14s %7.2f %8.2f %5d  %s',
                    $row['ld_question_id'],
                    $row['type'],
                    $row['points'],
                    $row['best_answer'],
                    $row['answers'],
                    $row['title']
                );
            }
        }

        $lines[] = '';

        if ($data['zero'] === 0) {
            $lines[] = 'Every question carries a mark. The four percentage differences are';
            $lines[] = 'something else, and this was the wrong tree.';
        } elseif ($data['recoverable'] > 0 && $data['genuinely_zero'] === 0) {
            $lines[] = 'THE GOOD OUTCOME. Every zero-points question has its marks on the';
            $lines[] = 'answers, so nothing was lost in the import - max_score is summing the';
            $lines[] = 'wrong column. Fixable without touching the bank.';
        } elseif ($data['source_available']) {
            // LearnDash has been asked, so the genuinely-zero pile is no longer
            // one undifferentiated worry. Saying "these need a decision and it
            // has a deadline" when the flag has already settled all but a
            // handful would be leaving an alarm running after it was answered.
            $settled = max(0, $data['genuinely_zero'] - $data['source_flagged_but_empty']);

            $lines[] = 'SETTLED, except for a handful.';
            $lines[] = '';
            $lines[] = sprintf(
                '  %d question(s) carry no per-answer flag in LearnDash either, so both',
                $settled
            );
            $lines[] = '  systems agree they are unscored. That is a content decision with no';
            $lines[] = '  deadline attached - nothing is lost by leaving them.';
            $lines[] = '';
            $lines[] = sprintf(
                '  %d have the flag and no marks on our side, and the table above says',
                $data['source_flagged_but_empty']
            );
            $lines[] = '  whether LearnDash has marks for them that we failed to import. Only';
            $lines[] = '  those would carry a deadline.';
        } else {
            $lines[] = 'MIXED, and LearnDash cannot be asked which is which.';
            $lines[] = 'The genuinely-zero questions need a decision: either they really are';
            $lines[] = 'unscored, or their marks never left LearnDash - and without the';
            $lines[] = 'answer_points_activated flag there is no way to tell them apart.';
        }

        $lines[] = '';
        $lines[] = 'WHY THIS MATTERS BEYOND THE DASHBOARD: these points are what the new';
        $lines[] = 'quiz engine scores with. A question worth 0 in the bank is worth 0 to';
        $lines[] = 'every future student who answers it.';

        return implode("\n", $lines);
    }

    private static function renderAttemptDrillDown(int $userId): string
    {
        $data = AttemptDrillDown::run($userId);

        $lines = [
            sprintf('Attempt drill-down for user %d', $userId),
            str_repeat('-', 34),
            '',
        ];

        if (! $data['available']) {
            $lines[] = 'LearnDash\'s statistic_ref table is absent, so only our own rows can be shown.';
            $lines[] = '';
        }

        $lines[] = 'LEARNDASH usermeta (_sfwd-quizzes), completed attempts only';
        $lines[] = sprintf(
            '  %-19s %-19s %7s %7s %8s %8s %7s %6s %5s %5s',
            'started', 'completed', 'elapsed', 'spent', 'points', 'of', 'pct', 'score', 'count', 'skip'
        );

        foreach ($data['legacy'] as $row) {
            $lines[] = sprintf(
                '  %-19s %-19s %7d %7d %8s %8s %7s %6s %5s %5s   quiz %d / pro %d / ref %d',
                $row['started_utc'],
                $row['completed_utc'],
                $row['elapsed'],
                $row['timespent'],
                self::scalar($row['points']),
                self::scalar($row['total_points']),
                self::scalar($row['percentage']),
                self::scalar($row['score']),
                self::scalar($row['count']),
                self::scalar($row['skipped']),
                $row['quiz_post'],
                $row['pro_quiz'],
                $row['ref_id']
            );
        }

        if ($data['legacy'] === []) {
            $lines[] = '  (none)';
        }

        $lines[] = '';
        $lines[] = 'LEARNDASH statistic_ref (what the importer reads)';
        $lines[] = sprintf('  %-19s %12s %8s %6s', 'create_time', 'raw', 'pro quiz', 'is_old');

        foreach ($data['ref'] as $row) {
            $lines[] = sprintf(
                '  %-19s %12d %8d %6d   ref %d',
                $row['create_utc'],
                $row['create_time'],
                $row['pro_quiz'],
                $row['is_old'],
                $row['ref_id']
            );
        }

        if ($data['ref'] === []) {
            $lines[] = '  (none)';
        }

        $lines[] = '';
        $lines[] = 'OURS (turgee_attempts)';
        $lines[] = sprintf(
            '  %-19s %-19s %8s %8s %5s %5s %5s %5s %9s %9s',
            'started_at', 'submitted_at', 'score', 'max', 'ok', 'wrong', 'unans', 'ans', 'ans secs', 'longest'
        );

        foreach ($data['ours'] as $row) {
            $lines[] = sprintf(
                '  %-19s %-19s %8s %8s %5d %5d %5d %5d %9d %9d   quiz %d / pro %d',
                $row['started_at'],
                $row['submitted_at'],
                self::scalar($row['score']),
                self::scalar($row['max_score']),
                $row['correct'],
                $row['wrong'],
                $row['unanswered'],
                $row['answers'],
                $row['answer_seconds'],
                $row['longest_answer'],
                $row['quiz_post'],
                $row['pro_quiz']
            );
        }

        if ($data['ours'] === []) {
            $lines[] = '  (none)';
        }

        $lines[] = '';
        $lines[] = 'Per-question times that cannot be durations (site-wide)';
        $lines[] = sprintf(
            '  %d row(s) over %d seconds, largest %d, together %d of the site total.',
            $data['implausible']['rows'],
            AttemptDrillDown::IMPLAUSIBLE_SECONDS,
            $data['implausible']['largest'],
            $data['implausible']['total']
        );

        if ($data['implausible']['largest'] > 1_000_000_000) {
            $lines[] = '  That largest value is a Unix timestamp, not an elapsed count. Time';
            $lines[] = '  spent cannot be summed from answers until this is understood.';
        }

        $lines[] = '';

        foreach ($data['notes'] as $note) {
            $lines[] = $note;
        }

        return implode("\n", $lines);
    }

    /** @param mixed $value */
    private static function scalar($value): string
    {
        if ($value === null) {
            return 'null';
        }

        return is_scalar($value) ? (string) $value : gettype($value);
    }

    private static function renderAttemptFidelity(): string
    {
        $result = AttemptFidelity::compare();

        if (! $result['available']) {
            return 'No LearnDash quiz history is present in usermeta, so there is nothing '
                . 'to compare against. Either this site has no attempts, or LearnDash has '
                . 'already been removed - and if it has, this check can never be run again.';
        }

        $lines = [
            'Attempt history check',
            '---------------------',
            sprintf('  %-44s %6d', 'Attempts LearnDash has (completed only)', $result['legacy_attempts']),
            sprintf('  %-44s %6d', 'Rows in turgee_attempts', $result['our_attempts']),
            sprintf('  %-44s %6d', 'Students with history', $result['students']),
            '',
            sprintf('  %-44s %6d', 'Agree on every compared field', $result['intact']),
            '',
            sprintf('  %-44s %6d', 'Paired exactly, on the completion instant', $result['paired_exactly']),
            sprintf('  %-44s %6d', 'Paired by date order only (a guess)', $result['paired_by_order']),
            '',
        ];

        foreach ([
            ['percentage', 'PERCENTAGE DIFFERS', 'every dashboard figure is built from this'],
            ['theirs_implausible', 'Differs, but THEIR denominator is impossible', 'fewer marks than questions - we are the correct one'],
            ['missing', 'In LearnDash, not in turgee_attempts', 'history the dashboard is about to lose'],
            ['no_denominator_paired', 'No max_score on an attempt LearnDash HAS', 'neither side knows - the paper is worth 0 in both'],
            ['no_denominator', 'No max_score anywhere in turgee_attempts', 'includes app attempts LearnDash never saw'],
            ['counts', 'Correct / total question counts differ', 'the per-attempt breakdown'],
            ['course', 'Filed under a different course', 'changes the series and the leaderboard'],
            ['timestamp', 'Start time differs by more than a second', 'affects streaks and the activity map'],
            ['extra', 'In turgee_attempts, not in LearnDash', 'EXPECTED - attempts the app recorded itself'],
            ['unreadable', 'usermeta could not be unserialized', 'broken in LearnDash too'],
        ] as [$key, $label, $note]) {
            $lines[] = sprintf(
                '  %-44s %6d   %s',
                $label,
                $result[$key],
                $result[$key] === 0 ? '' : $note
            );
        }

        $lines[] = '';
        $lines[] = 'Time spent, both sources';
        $lines[] = sprintf('  %-44s %6d s', 'LearnDash (whole-quiz, from usermeta)', $result['legacy_time_total']);
        $lines[] = sprintf('  %-44s %6d s', 'Ours (turgee_attempts.time_spent_seconds)', $result['our_time_total']);
        $lines[] = '  These should now AGREE - ours is imported from the same usermeta figure.';
        $lines[] = '  It is no longer summed from per-question times: that came to 3,539,023,034';
        $lines[] = '  seconds site-wide, because 180 answer rows hold a Unix timestamp instead';
        $lines[] = '  of an elapsed count. A shortfall here means "Import usermeta attempts" has';
        $lines[] = '  not been run, or could not match those attempts.';

        if ($result['samples'] !== []) {
            $lines[] = '';
            $lines[] = sprintf('Examples (showing %d)', count($result['samples']));

            foreach ($result['samples'] as $sample) {
                $lines[] = sprintf('  student %d  %s  -  %s', $sample['student'], $sample['quiz'], $sample['field']);
                $lines[] = sprintf('    ours:      %s', $sample['ours']);
                $lines[] = sprintf('    LearnDash: %s', $sample['theirs']);
            }
        }

        $lines[] = '';

        if ($result['theirs_implausible'] > 0) {
            $lines[] = sprintf(
                '%d attempt(s) differ because LEARNDASH is wrong, not us: its denominator',
                $result['theirs_implausible']
            );
            $lines[] = 'is smaller than the number of questions asked - `of 0` and `of 4` on a';
            $lines[] = '45-question paper. LearnDash divides by that zero and shows the student';
            $lines[] = '0% for an attempt they scored 28 points on. Those are not a reason to';
            $lines[] = 'stop; they are the reason to stop deferring to it.';
            $lines[] = '';
        }

        if ($result['percentage'] > 0 || $result['missing'] > 0) {
            $lines[] = 'STOP before rebuilding the dashboard. A wrong percentage or a missing';
            $lines[] = 'attempt is not a display bug - it is the input every figure is derived';
            $lines[] = 'from, and it would be reproduced faithfully by a perfect rewrite.';
            $lines[] = '';
            $lines[] = 'These are the ones where LearnDash\'s own denominator is BELIEVABLE and';
            $lines[] = 'we still disagree, so the difference is ours to explain.';
        } else {
            $lines[] = 'turgee_attempts is a faithful record of what LearnDash holds. The dashboard';
            $lines[] = 'can be rebuilt on it.';
        }

        $lines[] = '';
        $lines[] = 'NOTE: attempts are paired per (student, quiz) on the completion instant,';
        $lines[] = 'which both importers write to submitted_at and LearnDash records as';
        $lines[] = '`completed`. Anything that cannot be matched that way falls back to date';
        $lines[] = 'order, and the count above says how many did. Date order ALONE used to be';
        $lines[] = 'the whole method, and where a student had two attempts in LearnDash and';
        $lines[] = 'three rows here, the app\'s row displaced the others and every attempt was';
        $lines[] = 'compared against a different one.';

        return implode("\n", $lines);
    }

    private static function renderQuestionFidelity(): string
    {
        if (! QuestionFidelity::sourceExists()) {
            return 'LearnDash\'s question table is not present, so there is nothing to '
                . 'compare against. This check can only ever run while LearnDash is '
                . 'still installed.';
        }

        $state  = get_option('turgee_question_fidelity_offset', 0);
        $offset = is_numeric($state) ? (int) $state : 0;

        // Batches run back to back until the budget is spent, so the whole bank
        // takes a handful of clicks rather than fifty-five.
        $result = QuestionFidelity::compareUntil($offset, QuestionFidelity::safeBudget());

        update_option('turgee_question_fidelity_offset', $result['next_offset'], false);

        $lines = [
            'Question content check',
            '----------------------',
            sprintf(
                '  Checked %d of %d, starting at %d.',
                $offset + $result['checked'],
                $result['source_total'],
                $offset
            ),
            sprintf(
                '  %d batches in %.1f seconds.',
                $result['batches'],
                $result['elapsed']
            ),
            sprintf('  %-44s %6d', 'Identical to LearnDash', $result['intact']),
            '',
        ];

        // Ranked, not summed. A single "N differ" would hide four correctness
        // failures inside twelve hundred cosmetic ones.
        foreach ([
            ['correctness', 'WRONG ANSWER MARKED CORRECT', 'silently marks students wrong; corrupts every score'],
            ['options', 'Option text or count differs', 'changes what the student is choosing between'],
            ['missing', 'In LearnDash, not imported', 'the question is simply absent'],
            ['text', 'Question text differs', 'visible, reportable, fixable from the original'],
            ['points', 'Points differ', 'a scoring difference'],
            ['metadata', 'Title / hint / explanation / type', 'cosmetic'],
            ['unreadable', 'answer_data could not be re-read', 'broken in LearnDash too'],
        ] as [$key, $label, $note]) {
            $lines[] = sprintf(
                '  %-44s %6d   %s',
                $label,
                $result[$key],
                $result[$key] === 0 ? '' : $note
            );
        }

        if ($result['samples'] !== []) {
            $lines[] = '';
            $lines[] = sprintf('Examples (showing %d)', count($result['samples']));

            foreach ($result['samples'] as $sample) {
                $lines[] = sprintf('  question %d  %s', $sample['ld_question_id'], $sample['field']);
                $lines[] = sprintf('    ours:      %s', $sample['ours']);
                $lines[] = sprintf('    LearnDash: %s', $sample['theirs']);
            }
        }

        $lines[] = '';

        if ($result['correctness'] > 0) {
            $lines[] = 'STOP. A correctness mismatch means a student answering correctly is';
            $lines[] = 'marked wrong, and every score derived from that question is invalid.';
            $lines[] = 'Nothing else on this page matters until these are understood.';
            $lines[] = '';
        }

        $lines[] = $result['done']
            ? 'Finished - the whole bank has been checked. Click again to start over.'
            : sprintf('More to check - click again to continue from %d.', $result['next_offset']);

        // The limitation, stated in the output rather than only in the code.
        $lines[] = '';
        $lines[] = 'NOTE: the expected answers are re-read from answer_data with the same';
        $lines[] = 'reader the importer used, so a bug in THAT reader is invisible here -';
        $lines[] = 'both sides would make it identically. What this does catch is';
        $lines[] = 'everything after the read: truncation, character mangling, lost';
        $lines[] = 'ordering, answers written against the wrong question, and rows that';
        $lines[] = 'never wrote at all.';

        return implode("\n", $lines);
    }

    /**
     * The lesson and topic completions that live only in
     * `_sfwd-course_progress` usermeta.
     *
     * Separate from "Import", which reads wp_learndash_user_activity, because
     * they are two rails and merging the buttons would hide that one of them
     * was missed. The drill-down proved it on real data: LearnDash's own
     * completion check agreed with the usermeta on all ten of one student's
     * lessons while turgee_progress held five.
     */
    private static function renderMetaProgressImport(): string
    {
        $before = MetaProgressImporter::missingCount();

        $state  = get_option('turgee_meta_progress_offset', 0);
        $offset = is_numeric($state) ? (int) $state : 0;

        $result = MetaProgressImporter::importAll(50, $offset);

        update_option('turgee_meta_progress_offset', $result['done'] ? 0 : $offset + 50, false);

        $lines = [
            sprintf(
                'Imported %d completion(s) this pass, from %d user record(s).',
                $result['written'],
                $result['users']
            ),
            sprintf(
                'Left alone %d already held by the activity import - those carry a real '
                . 'completed_at and this store has none.',
                $result['already']
            ),
        ];

        if ($result['orphaned'] > 0) {
            $lines[] = sprintf(
                'Ignored %d completion(s) for steps this plugin has no structure row for - '
                . 'writing them would let completed_steps exceed total_steps.',
                $result['orphaned']
            );

            foreach ($result['orphaned_by']['not_imported'] as $courseId => $count) {
                $lines[] = sprintf(
                    '  %-8d %4d step(s)   course never imported (draft, or deleted) - expected',
                    $courseId,
                    $count
                );
            }

            // The row that would matter. A course we DID import, still holding
            // usermeta completions for steps our structure does not list, means
            // ld_course_steps and the usermeta disagree about what the course
            // contains - and our structure follows ld_course_steps.
            foreach ($result['orphaned_by']['imported'] as $courseId => $count) {
                $lines[] = sprintf(
                    '  %-8d %4d step(s)   COURSE WAS IMPORTED - our structure is missing these',
                    $courseId,
                    $count
                );
            }
        }

        if ($result['errors'] !== []) {
            $lines[] = '';
            $lines[] = sprintf('%d problem(s):', count($result['errors']));

            foreach (array_slice($result['errors'], 0, 20) as $error) {
                $lines[] = '  ' . $error;
            }

            if (count($result['errors']) > 20) {
                $lines[] = sprintf('  ... and %d more', count($result['errors']) - 20);
            }
        }
        // Rebuilt here rather than left for a later click. A progress row with
        // no matching cache row is invisible to every screen that reads the
        // cache, so an import that stopped short would look like it had done
        // nothing at all.
        $rebuilt = 0;

        foreach ($result['courses'] as $courseId) {
            $rebuilt += ProgressCacheRebuilder::rebuildCourse((int) $courseId)['written'];
        }

        $lines[] = '';
        $lines[] = sprintf(
            'Rebuilt %d cache row(s) across %d course(s).',
            $rebuilt,
            count($result['courses'])
        );
        $lines[] = '';
        $lines[] = sprintf(
            'Completions in usermeta but not in turgee_progress: %d before this pass, %d now.',
            $before,
            MetaProgressImporter::missingCount()
        );
        $lines[] = '';
        $lines[] = $result['done'] ? 'Finished.' : 'More user records to read - click again.';

        return implode("\n", $lines);
    }

    /**
     * Step by step, for one student on one course.
     *
     * The aggregate check said 37 rows had a different total_steps and 7 a
     * different completed_steps - and completed differed in BOTH directions,
     * which a merely wider denominator cannot produce. So there are at least
     * two things going on, and this lists the steps rather than inferring.
     */
    private static function renderProgressDrillDown(int $userId, int $courseId): string
    {
        $result = ProgressDrillDown::forUser($userId, $courseId);

        if (! $result['available']) {
            return 'LearnDash is not loaded, so there is nothing to compare against.';
        }

        $lines = [
            sprintf('User %d on course %d - %s', $userId, $courseId, get_the_title($courseId)),
            str_repeat('-', 60),
            sprintf('  %-28s %6d completed of %d', 'Ours (tg_*)', $result['ours_completed'], $result['ours_total']),
            sprintf('  %-28s %6d completed of %d', 'LearnDash', $result['ld_completed'], $result['ld_total']),
            sprintf(
                '  %-28s %6s completed of %s   (its arrays mark %d lesson(s) + %d topic(s))',
                'usermeta own counters',
                $result['raw_meta']['completed'] ?? 'none',
                $result['raw_meta']['total'] ?? 'none',
                $result['raw_meta']['lessons_marked'],
                $result['raw_meta']['topics_marked']
            ),
            '',
            sprintf('  %-14s %8s %8s %8s %8s', 'step type', 'total', 'ours', 'meta', 'theirs'),
        ];

        foreach ($result['by_type'] as $type => $counts) {
            $lines[] = sprintf(
                '  %-14s %8d %8d %8d %8s',
                $type,
                $counts['total'],
                $counts['ours'],
                $counts['meta'],
                str_contains($type, 'quiz') ? 'n/a' : (string) $counts['theirs']
            );
        }

        $lines[] = '';
        $lines[] = sprintf('  %-8s %-14s %-16s %s', 'step', 'we call it', 'WordPress says', 'title');

        foreach ($result['steps'] as $step) {
            $lines[] = sprintf(
                '  %-8d %-14s %-16s %s',
                $step['id'],
                $step['our_type'],
                $step['post_type'],
                $step['title']
            );
        }

        $lines[] = '';

        if ($result['differing'] === []) {
            $lines[] = 'Every step this course contains gets the same verdict from both.';
            $lines[] = 'Any difference in the totals is therefore about WHICH STEPS ARE';
            $lines[] = 'COUNTED, or about a counter that no longer matches what it counts.';
            $lines[] = '';
            $lines[] = 'Compare the usermeta line above: if its scalar `completed` exceeds';
            $lines[] = 'the number its own arrays mark, that scalar is stale - LearnDash';
            $lines[] = 'is contradicting itself and our figure is the more correct one.';
            return implode("\n", $lines);
        }

        $lines[] = sprintf('Steps where the two disagree (%d)', count($result['differing']));

        foreach ($result['differing'] as $step) {
            $lines[] = sprintf(
                '  %-12s %-8d ours=%-5s meta=%-5s theirs=%-5s  %s',
                $step['type'],
                $step['step_id'],
                $step['ours'] ? 'done' : 'no',
                $step['meta'] ? 'done' : 'no',
                $step['theirs'] ? 'done' : 'no',
                $step['title']
            );
        }

        $lines[] = '';
        $lines[] = 'ours  = turgee_progress, built from wp_learndash_user_activity.';
        $lines[] = 'meta  = LearnDash\'s OTHER store, _sfwd-course_progress usermeta.';
        $lines[] = 'theirs= what LearnDash itself answers today.';
        $lines[] = '';
        $lines[] = 'ours=no meta=done  -> the completion is in the usermeta rail and the';
        $lines[] = '                      importer never read it. A second importer, not';
        $lines[] = '                      a rule change.';
        $lines[] = 'ours=no meta=no    -> LearnDash is DERIVING the completion from';
        $lines[] = '                      something else. A missing rule.';
        $lines[] = '';
        $lines[] = 'Quizzes are shown n/a: learndash_course_progress() does not count';
        $lines[] = 'them as course steps at all, so there is no verdict to compare.';

        return implode("\n", $lines);
    }

    /**
     * Does turgee_course_progress_cache agree with LearnDash?
     *
     * `percentage` is the most student-visible number in the migration - the
     * course list, the dashboard, the continue-learning tile. A quiz on the
     * wrong lesson is a support ticket; a progress bar that drops overnight is
     * every student at once.
     *
     * Compared against learndash_course_progress(), which counts STEPS and
     * caps - the honest one. NOT against /courses, which divides completed
     * steps by total lessons uncapped and can show 111%.
     */
    private static function renderProgressComparison(): string
    {
        $result = ProgressComparison::compare();

        if ($result['unavailable']) {
            return 'LearnDash is not loaded, so there is nothing to compare against. '
                . 'Run this while LearnDash is still active - after it is switched off, '
                . 'this check can never be run again.';
        }

        $lines = [
            'Progress cache vs LearnDash',
            '---------------------------',
            sprintf('  %-38s %6d', 'Cached rows compared', $result['compared']),
            sprintf('  %-38s %6d', 'Agreeing on all three figures', $result['agree']),
            '',
            sprintf('  %-38s %6d', 'percent differs', $result['percent_differs']),
            sprintf('  %-38s %6d', 'completed_steps differs', $result['completed_differs']),
            sprintf('  %-38s %6d', 'total_steps differs', $result['total_differs']),
            '',
        ];

        if ($result['rows'] !== []) {
            $lines[] = sprintf(
                'Disagreements (showing %d of %d)',
                count($result['rows']),
                $result['disagreements']
            );
            $lines[] = sprintf(
                '  %-7s %-8s %-15s %-15s %-15s  %s',
                'user',
                'course',
                'percent',
                'completed',
                'total',
                'title'
            );

            foreach ($result['rows'] as $row) {
                $lines[] = sprintf(
                    '  %-7d %-8d %-15s %-15s %-15s  %s',
                    $row['user_id'],
                    $row['course_id'],
                    $row['ours_percent'] . ' vs ' . $row['theirs_percent'],
                    $row['ours_completed'] . ' vs ' . $row['theirs_completed'],
                    $row['ours_total'] . ' vs ' . $row['theirs_total'],
                    $row['course_title']
                );
            }

            $lines[] = '';
            $lines[] = '  "ours vs theirs" - ours is turgee_course_progress_cache, theirs is';
            $lines[] = '  learndash_course_progress().';
            $lines[] = '';
        }

        // The OTHER comparison, and the one that actually gates GET /courses.
        // Matching LearnDash is not the same as matching what the app renders:
        // /courses divides completed STEPS by total LESSONS and does not cap,
        // so it agrees with neither the dashboard nor the cache.
        $lines[] = 'What GET /courses shows today vs what the cache would show';
        $lines[] = sprintf('  %-38s %6d', 'Rows where the app figure differs', $result['app_differs']);
        $lines[] = sprintf('  %-38s %6d', 'Rows the app shows OVER 100%', $result['app_over_hundred']);
        $lines[] = '';

        if ($result['app_rows'] !== []) {
            $lines[] = sprintf(
                '  Would change on the course list (showing %d)',
                count($result['app_rows'])
            );

            foreach ($result['app_rows'] as $row) {
                $lines[] = sprintf(
                    '  user %-7d course %-8d %3d%% -> %3d%%   %s',
                    $row['user_id'],
                    $row['course_id'],
                    $row['app_percent'],
                    $row['ours_percent'],
                    $row['course_title']
                );
            }

            $lines[] = '';
        }

        $lines[] = $result['app_differs'] === 0
            ? '  The course list already shows the same number the cache holds.'
            : '  These are not errors to fix - they are a decision. The current figure '
                . 'divides steps by lessons and cannot exceed nothing; the cache counts '
                . 'steps and caps. Both describe the same student.';
        $lines[] = '';
        $lines[] = $result['disagreements'] === 0
            ? 'The cache matches LearnDash on every row. Serving my_courses from it '
                . 'changes no student\'s progress bar.'
            : sprintf(
                '%d row(s) disagree. Each one is a progress bar that would move the '
                . 'moment the dashboard is served from the cache - and progress is the '
                . 'number students notice first.',
                $result['disagreements']
            );

        return implode("\n", $lines);
    }

    /**
     * The attempts that live only in `_sfwd-quizzes` usermeta.
     *
     * Separate from "Import attempts", which reads LearnDash's statistics
     * tables, because they are genuinely two rails and merging the buttons
     * would hide that one of them was missed entirely.
     */
    private static function renderAppAttemptImport(): string
    {
        $state  = get_option('turgee_app_attempt_import_offset', 0);
        $offset = is_numeric($state) ? (int) $state : 0;

        $result = AppAttemptImporter::importAll(50, $offset);

        update_option(
            'turgee_app_attempt_import_offset',
            $result['done'] ? 0 : $offset + 50,
            false
        );

        $source   = AppAttemptImporter::sourceCount();
        $imported = (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT COUNT(*) FROM %i', Tables::attempts()));

        $lines = [
            sprintf(
                'Imported %d app attempt(s) and %d answer(s) this pass.',
                $result['attempts'],
                $result['answers']
            ),
            sprintf(
                'Skipped %d. Left alone %d native attempt(s) - those belong to '
                . '"Import attempts" and importing them here would double them.',
                $result['skipped'],
                $result['native']
            ),
            '',
            sprintf(
                'turgee_attempts now holds %d row(s); this site has %d app-submitted attempt(s).',
                $imported,
                $source
            ),
        ];

        if ($result['errors'] !== []) {
            $lines[] = '';
            $lines[] = 'Problems:';

            foreach (array_slice($result['errors'], 0, 20) as $error) {
                $lines[] = '  ' . $error;
            }

            if (count($result['errors']) > 20) {
                $lines[] = sprintf('  ... and %d more', count($result['errors']) - 20);
            }
        }

        $lines[] = '';
        $lines[] = $result['done']
            ? 'Finished.'
            : 'More users to read - click again.';

        return implode("\n", $lines);
    }

    /**
     * Does the course builder name the same quizzes as the `lesson_id`
     * postmeta?
     *
     * Asked BEFORE GET /quizzes is claimed. The live endpoint reads the
     * postmeta; the replacement reads turgee_lesson_structure, which came from
     * `ld_course_steps`. Where they disagree, claiming the route makes a quiz
     * appear on a lesson it was not on, or vanish from one it was.
     *
     * Read-only. Every count here is a total; every list is explicitly
     * labelled with how much of that total it is showing. The first version
     * printed the sample size as the headline and reported 29 where the answer
     * was 179 - which is the same failure the report exists to find.
     */
    private static function renderQuizSourceComparison(): string
    {
        $result = QuizSourceComparison::compare();

        $lines = [
            'Quiz source comparison',
            '----------------------',
            sprintf('  %-42s %6d', 'Placed by the course builder', $result['builder_total']),
            sprintf('  %-42s %6d', 'Claimed by lesson_id postmeta', $result['meta_total']),
            sprintf('  %-42s %6d', 'Agreeing on the same lesson', $result['agree']),
            '',
            sprintf('  %-42s %6d', 'In the builder, no lesson_id meta', $result['builder_only_count']),
            sprintf('  %-42s %6d', 'Has lesson_id meta, not in the builder', $result['meta_only_count']),
            sprintf('  %-42s %6d', 'In both, on DIFFERENT lessons', $result['reassigned_count']),
            '',
        ];

        if ($result['meta_only_by_course'] !== []) {
            // The row that turns a raw count into a decision. A draft course
            // nobody can reach explains itself; a published, imported course
            // does not.
            $lines[] = 'Quizzes with meta but no builder placement, by course (COMPLETE, not a sample)';
            $lines[] = sprintf(
                '  %-8s %-10s %-9s %7s %7s  %s',
                'course',
                'status',
                'imported',
                'lessons',
                'quizzes',
                'title'
            );

            foreach ($result['meta_only_by_course'] as $group) {
                $lines[] = sprintf(
                    '  %-8d %-10s %-9s %7d %7d  %s',
                    $group['course_id'],
                    $group['course_status'],
                    $group['imported'] ? 'yes' : 'NO',
                    $group['lessons'],
                    $group['quizzes'],
                    $group['course_title']
                );
            }

            $lines[] = '';
            $lines[] = '  imported=NO means the lesson is not in turgee_course_structure, so the';
            $lines[] = '  replacement was never going to show these - nothing regresses.';
            $lines[] = '  imported=yes is the row that needs a decision.';
            $lines[] = '';
        }

        foreach ([
            ['builder_only', 'builder_only_count', 'In the builder, no lesson_id meta',
                'the replacement would show these; the live endpoint never does'],
            ['meta_only', 'meta_only_count', 'Has lesson_id meta, not in the builder',
                'the live endpoint shows these; the replacement would not'],
        ] as [$key, $countKey, $heading, $note]) {
            if ($result[$key] === []) {
                continue;
            }

            $lines[] = sprintf(
                '%s - %s (showing %d of %d)',
                $heading,
                $note,
                count($result[$key]),
                $result[$countKey]
            );

            foreach ($result[$key] as $row) {
                $lines[] = sprintf(
                    '  quiz %-8d lesson %-8d %s',
                    $row['quiz_id'],
                    $row['lesson_id'],
                    $row['quiz_title']
                );
            }

            $lines[] = '';
        }

        if ($result['reassigned'] !== []) {
            $lines[] = sprintf(
                'On DIFFERENT lessons in each source - no count looks wrong, the quiz is '
                . 'just in the wrong place (showing %d of %d)',
                count($result['reassigned']),
                $result['reassigned_count']
            );

            foreach ($result['reassigned'] as $row) {
                $lines[] = sprintf('  quiz %-8d %s', $row['quiz_id'], $row['quiz_title']);
                $lines[] = sprintf(
                    '    builder lesson %-8d %s',
                    $row['builder_lesson_id'],
                    self::describeLesson($row['builder_course'])
                );
                $lines[] = sprintf(
                    '    meta    lesson %-8d %s',
                    $row['meta_lesson_id'],
                    self::describeLesson($row['meta_course'])
                );
            }

            $lines[] = '';
        }

        $lines[] = $result['disagreements'] === 0
            ? 'The two sources agree everywhere. GET /quizzes can be claimed without '
                . 'changing what any lesson shows.'
            : sprintf(
                '%d disagreement(s) in total. Each one changes which quizzes a lesson '
                . 'shows the moment GET /quizzes is claimed - decide these before claiming it.',
                $result['disagreements']
            );

        return implode("\n", $lines);
    }

    /**
     * Whether Turgor Exam Engine Pro answers this Pro tool's
     * 'turgee_lms_tools_render_<action>' filter. Without it the tool's
     * button is left out of the page (see render()).
     */
    private static function proTool(string $action): bool
    {
        return has_filter('turgee_lms_tools_render_' . $action) !== false;
    }

    /**
     * What a Pro tool returns when Pro does not answer its filter - reached
     * only by posting the action by hand, since its button is not drawn.
     */
    private static function proToolMissing(): string
    {
        return __('This tool comes with Turgor Exam Engine Pro.', 'turgor-exam-engine');
    }

    /**
     * Bundle/storefront/coverage source comparisons, and the products
     * importer below, all moved to Turgor Exam Engine Pro along with the Products
     * entity they check - see Pro\Admin\ToolsPage, which hooks these four
     * 'turgee_lms_tools_render_*' filters to render the real report.
     */
    private static function renderProductBundleComparison(): string
    {
        return (string) apply_filters('turgee_lms_tools_render_bundle-sources', self::proToolMissing());
    }

    private static function renderProductStorefrontComparison(): string
    {
        return (string) apply_filters('turgee_lms_tools_render_storefront-sources', self::proToolMissing());
    }

    private static function renderProductCoverage(): string
    {
        return (string) apply_filters('turgee_lms_tools_render_product-coverage', self::proToolMissing());
    }

    /** @param array<string, mixed> $lesson */
    private static function describeLesson(array $lesson): string
    {
        if ($lesson === []) {
            return '(lesson post not found)';
        }

        return sprintf(
            '%s  [course %d %s, %s, imported %s]',
            $lesson['lesson_title'],
            $lesson['course_id'],
            $lesson['course_title'],
            $lesson['course_status'],
            $lesson['lesson_imported'] ? 'yes' : 'NO'
        );
    }

    /**
     * What LearnDash holds, and how much of it survives an import.
     *
     * ImportVerifier answers "does the import agree with LearnDash". This
     * answers the other question, the one that only matters once LearnDash is
     * switched off: is there anything in there the importer does not touch at
     * all. A count sitting next to "not imported" is data that would not
     * survive the migration.
     */
    private static function renderCoverage(): string
    {
        $lines   = [];
        $missing = 0;

        foreach (LearnDashInventory::report() as $section => $rows) {
            $lines[] = $section;
            $lines[] = str_repeat('-', strlen($section));

            foreach ($rows as $row) {
                $count = $row['count'] < 0 ? 'n/a' : (string) $row['count'];

                $lines[] = sprintf(
                    '  %-34s %8s  %-14s %s',
                    $row['label'],
                    $count,
                    $row['status'],
                    $row['note']
                );

                // 'residue' is deliberately excluded: it is populated, and
                // it is not imported, but it belongs to a plugin the site
                // no longer runs. Counting it would make the headline
                // number look alarming for data nobody wants.
                if ($row['count'] > 0 && in_array($row['status'], ['not imported', 'UNKNOWN'], true)) {
                    $missing++;
                }
            }

            $lines[] = '';
        }

        $lines[] = $missing === 0
            ? 'Every populated LearnDash store is either imported or accounted for.'
            : sprintf(
                '%d populated store(s) are NOT imported. Each one is data that would not '
                . 'survive switching LearnDash off.',
                $missing
            );

        return implode("\n", $lines);
    }

    /**
     * "open (paynow_no_price)" rather than a bare "open".
     *
     * The distinction is the whole point of storing open_reason. A course open
     * because someone set its price type to Open is a decision; a course open
     * because it is Buy Now with an empty price is an accident that LearnDash
     * has been quietly honouring, and the admin screen gives no sign of it.
     * Printing only "open" would hide exactly the case worth acting on.
     *
     * @param array<string,mixed> $r
     */
    private static function accessLabel(array $r): string
    {
        return $r['access'] === 'open' && $r['open_reason'] !== ''
            ? sprintf('open (%s)', $r['open_reason'])
            : (string) $r['access'];
    }

    /**
     * The trailing note on a per-course import line.
     *
     * Both conditions are things a reader would otherwise have to go and
     * look for: a course with no structure imported, and a course carrying
     * the legacy empty course_join key that LearnDash would treat as open
     * while this import deliberately does not.
     *
     * @param array<string,mixed> $r
     */
    private static function accessNote(array $r): string
    {
        if ($r['structure'] === 0) {
            return '   <-- WARNING: no structure imported';
        }

        if ($r['open_reason'] === 'course_join_empty_not_honoured') {
            return '   <-- legacy empty course_join: LearnDash would open this, we do not';
        }

        return '';
    }

    /**
     * Imports every published `groups` post, bundle-shaped course, and
     * WooCommerce product carrying LearnDash course/group meta, as a
     * product (sub-project #7), then links migrated group-sourced
     * entitlements back to the products this run created.
     *
     * A SEPARATE BUTTON FROM "Import", DELIBERATELY
     *
     * "Import" (renderImport()) walks courses one at a time and needs a
     * course ID for a single-course run. This walks every group, every
     * course looking for bundle nesting, and every WooCommerce product -
     * three different axes entirely - so it gets its own button rather than
     * a hidden side effect of the existing one.
     */
    private static function renderProducts(): string
    {
        return (string) apply_filters('turgee_lms_tools_render_products', self::proToolMissing());
    }

    /**
     * @param int[] $courseIds
     */
    private static function renderImport(array $courseIds): string
    {
        $summary = ImportCommand::runCourses($courseIds);
        $lines   = [];

        foreach ($summary['results'] as $courseId => $r) {
            $lines[] = sprintf(
                'Course %d: access=%s structure=%d lesson_structure=%d enrollment=%d group=%d entitlements=%d progress=%d cache=%d pruned=%d%s',
                $courseId,
                self::accessLabel($r),
                $r['structure'],
                $r['lesson_structure'],
                $r['enrollment'],
                $r['group_enrollment'],
                $r['entitlements'],
                $r['progress'],
                $r['cache'],
                $r['pruned'],
                self::accessNote($r)
            );
        }

        foreach ($summary['failures'] as $courseId => $message) {
            $lines[] = sprintf('Course %d FAILED: %s', $courseId, $message);
        }

        $lines[] = '';
        $lines[] = sprintf(
            '%d succeeded, %d failed.',
            count($summary['results']),
            count($summary['failures'])
        );

        return implode("\n", $lines);
    }

    /**
     * @param int[] $courseIds
     */
    private static function renderVerify(array $courseIds): string
    {
        $summary  = VerifyCommand::verifyCourses($courseIds);
        $lines    = [];
        $problems = 0;

        foreach ($summary['reports'] as $courseId => $report) {
            if ($report['problems'] === []) {
                $lines[] = sprintf('Course %d: OK', $courseId);
            } else {
                $problems += count($report['problems']);
                $lines[]   = sprintf('Course %d: %d problem(s)', $courseId, count($report['problems']));

                foreach ($report['problems'] as $problem) {
                    $lines[] = '    - ' . $problem;
                }
            }

            // Findings about the site rather than the import: printed for a
            // passing course too, and deliberately not counted as problems.
            foreach ($report['notes'] ?? [] as $note) {
                $lines[] = sprintf('    note: course %d %s', $courseId, $note);
            }
        }

        foreach ($summary['failures'] as $courseId => $message) {
            $lines[] = sprintf('Course %d could not be verified: %s', $courseId, $message);
        }

        $lines[] = '';
        $lines[] = $problems === 0 && $summary['failures'] === []
            ? sprintf('%d course(s) match LearnDash.', count($summary['reports']))
            : sprintf(
                '%d problem(s) across %d course(s), %d unverifiable. Nothing was changed.',
                $problems,
                count($summary['reports']),
                count($summary['failures'])
            );

        return implode("\n", $lines);
    }

    /**
     * Which quizzes a student can actually sit, and what stops the rest.
     *
     * The player refuses a paper it cannot mark. That refusal is correct and it
     * is also a claim about scale that nobody has measured - it might block one
     * quiz or all 462, and those need completely different next steps. Guessing
     * either is the mistake already made twice here ("1,517 questions" when it
     * was 27,035; "347 blockers" when most were add-ons), so the number comes
     * out of the database.
     */
    private static function renderQuizPlayerReadiness(): string
    {
        $r = QuizPlayerReadiness::run();

        $lines = [
            'Which quizzes can students actually sit?',
            str_repeat('-', 40),
            '',
            '  Everything behind a quiz has been built and tested - the grader, the',
            '  negative marking, the attempt allowance, the server-stamped clock. This',
            '  is about whether a student can reach any of it.',
            '',
            sprintf('  %-38s %d', 'Quizzes imported', $r['quizzes']),
            sprintf('  %-38s %d', 'Sittable now', $r['sittable']),
            sprintf('  %-38s %d', 'Blocked: a question we cannot mark', $r['blocked']),
            sprintf('  %-38s %d', 'Blocked: no questions at all', $r['empty']),
            '',
        ];

        if ($r['orphan_posts'] > 0) {
            $lines[] = sprintf(
                '  %d published quiz page(s) have nothing imported behind them.',
                $r['orphan_posts']
            );
            $lines[] = '  Those render "not available" to everybody, whatever else is fixed.';
            $lines[] = '';
        }

        $lines[] = '  THE QUESTION BANK BY TYPE';
        $lines[] = '';
        $lines[] = '    A question is marked by comparing the answer POSITIONS a student';
        $lines[] = '    picked against the positions flagged correct. That is meaningful for a';
        $lines[] = '    question made of options and meaningless for one that is not - a free';
        $lines[] = '    text answer has no positions, so it is marked wrong, every time.';
        $lines[] = '';
        $lines[] = sprintf('    %-24s %10s %8s  %s', 'Type', 'Questions', 'Quizzes', 'Markable');
        $lines[] = '    ' . str_repeat('-', 58);

        foreach ($r['types'] as $type) {
            $lines[] = sprintf(
                '    %-24s %10d %8d  %s',
                // A blank type is not blank on screen. An empty cell reads as
                // a rendering fault rather than as the finding it is.
                $type['type'] === '' ? '(none)' : self::shorten($type['type'], 24),
                $type['questions'],
                $type['quizzes'],
                $type['auto_graded'] ? 'yes' : 'NO'
            );
        }

        $lines[] = '';
        $lines = array_merge($lines, self::clozeLines($r['cloze']));
        $lines = array_merge($lines, self::suspectTypeLines($r['suspect']));

        if ($r['blocked'] === 0 && $r['empty'] === 0) {
            $lines[] = sprintf('  RESULT: all %d quizzes can be sat on the website.', $r['quizzes']);

            return implode("\n", $lines);
        }

        if ($r['blocked'] > 0) {
            $lines[] = sprintf(
                '  RESULT: %d of %d quizzes carry a question this engine cannot mark.',
                $r['blocked'],
                $r['quizzes']
            );
            $lines[] = '';
            $lines[] = '  Those are refused rather than sat, because the alternative is handing a';
            $lines[] = '  student a zero on a question nobody marked - wrong in a way they cannot';
            $lines[] = '  see and cannot appeal. LearnDash could not mark them either; it left';
            $lines[] = '  them for a human. Building that is a decision, not a bug fix.';
            $lines[] = '';
            $lines[] = sprintf('  THE %d, TO EDIT RATHER THAN TO KNOW ABOUT:', count($r['blocked_quizzes']));
            $lines[] = '';

            foreach ($r['blocked_quizzes'] as $quiz) {
                $lines[] = sprintf(
                    '    #%d %s',
                    $quiz['quiz_post_id'] ?? 0,
                    $quiz['title'] !== '' ? $quiz['title'] : '(no post found)'
                );
                $lines[] = '      type(s): ' . implode(', ', $quiz['types']);

                if ($quiz['edit_url'] !== '') {
                    $lines[] = '      edit: ' . $quiz['edit_url'];
                }

                $lines[] = '';
            }
        } else {
            $lines[] = '  RESULT: nothing is blocked by question types.';
            $lines[] = '';
        }

        if ($r['empty'] > 0) {
            $lines[] = sprintf(
                '  %d of %d quizzes have no questions at all - a different repair from the',
                $r['empty'],
                $r['quizzes']
            );
            $lines[] = '  above: nothing to mark means nothing to edit, only content to add.';
            $lines[] = '  Either finish importing questions into it, or the quiz post is not';
            $lines[] = '  meant to be live yet.';
            $lines[] = '';
            $lines[] = sprintf('  THE %d WITH NOTHING IN THEM:', count($r['empty_quizzes']));
            $lines[] = '';

            foreach ($r['empty_quizzes'] as $quiz) {
                $lines[] = sprintf(
                    '    #%d %s',
                    $quiz['quiz_post_id'] ?? 0,
                    $quiz['title'] !== '' ? $quiz['title'] : '(no post found)'
                );

                if ($quiz['edit_url'] !== '') {
                    $lines[] = '      edit: ' . $quiz['edit_url'];
                }

                $lines[] = '';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Whether all-or-nothing marking on fill-in-the-blank questions actually
     * costs anybody anything.
     *
     * @param array{questions:int, multi_gap:int, most_gaps:int, broken:int} $cloze
     * @return string[]
     */
    private static function clozeLines(array $cloze): array
    {
        if ($cloze['questions'] === 0) {
            return [];
        }

        $lines = [
            sprintf('  FILL IN THE BLANKS: %d question(s), now markable', $cloze['questions']),
            '',
            '    Marked by comparing typed text against the words written into the',
            '    template, using LearnDash\'s own rules - entities decoded, trimmed,',
            '    compared case-insensitively. A student marked right there is marked',
            '    right here.',
            '',
        ];

        if ($cloze['broken'] > 0) {
            $lines[] = sprintf(
                '    %d have no template at all and cannot be answered by anybody. They are',
                $cloze['broken']
            );
            $lines[] = '    marked wrong rather than right - free marks for a defect would be the';
            $lines[] = '    worse error - and they are worth repairing in LearnDash.';
            $lines[] = '';
        }

        if ($cloze['multi_gap'] === 0) {
            $lines[] = '    Every one has a single gap, so "all gaps or nothing" is the same rule';
            $lines[] = '    as per-gap marking. There is nothing to decide.';
            $lines[] = '';

            return $lines;
        }

        $lines[] = sprintf(
            '    %d have more than one gap (most: %d), and THOSE are marked all-or-nothing.',
            $cloze['multi_gap'],
            $cloze['most_gaps']
        );
        $lines[] = '';
        $lines[] = '    Harsher than LearnDash, which can award per gap. Grader has no notion of';
        $lines[] = '    partial credit, and giving it one raises a question nobody has answered:';
        $lines[] = '    under negative marking, is two gaps of three a wrong answer that earns';
        $lines[] = '    the penalty, or a partial success that does not? That is a decision';
        $lines[] = '    about students\' marks, not a detail to settle inside a parser.';
        $lines[] = '';

        return $lines;
    }

    /**
     * The part of the type table that is not a feature gap.
     *
     * `cloze_answer` is a real WpProQuiz type we have not taught the engine to
     * mark - a decision about whether to build it. `iv. tongue` is an answer
     * option that has ended up in the type column, and no amount of building
     * would make it markable because there is nothing there to mark.
     *
     * Reported apart because listing them together turns a data-repair job
     * into a feature request and buries it.
     *
     * @param array{available:bool, rows:array<int, array{ours:string, source:string|null, questions:int, verdict:string}>, inherited:int, ours:int, unknown:int, no_source_id:int, orphan_source:int} $suspect
     * @return string[]
     */
    private static function suspectTypeLines(array $suspect): array
    {
        $total = $suspect['inherited'] + $suspect['ours'] + $suspect['unknown'];

        if ($total === 0) {
            return [];
        }

        $lines = [
            sprintf('  NOT A QUESTION TYPE AT ALL: %d question(s)', $total),
            '',
            '    WpProQuiz has exactly eight answer types. Anything else in this column',
            '    is not a type we have not built - it is data that does not belong here,',
            '    and no amount of building would make it markable.',
            '',
        ];

        if (! $suspect['available']) {
            $lines[] = '    The LearnDash source table is gone, so where these came from can no';
            $lines[] = '    longer be checked from here. Saying they are ours would be a guess.';
            $lines[] = '';

            return $lines;
        }

        $lines[] = sprintf('    %-30s %-22s %9s  %s', 'In turgee_questions.type', 'In LearnDash', 'Questions', 'Verdict');
        $lines[] = '    ' . str_repeat('-', 74);

        foreach ($suspect['rows'] as $row) {
            $lines[] = sprintf(
                '    %-30s %-22s %9d  %s',
                self::shorten($row['ours'] === '' ? '(none)' : $row['ours'], 30),
                $row['source'] === null
                    ? '(no source row)'
                    : self::shorten($row['source'] === '' ? '(none)' : $row['source'], 22),
                $row['questions'],
                $row['verdict'] === 'ours' ? 'OURS' : $row['verdict']
            );
        }

        $lines[] = '';
        $lines[] = sprintf(
            '    inherited %d   truncated %d   ours %d   cannot tell %d',
            $suspect['inherited'],
            $suspect['truncated'],
            $suspect['ours'],
            $suspect['unknown']
        );
        $lines[] = '';

        // Anything that is not simply inherited gets printed in FULL, on its
        // own lines, with lengths.
        //
        // The fixed-width table above cut both sides of a difference at
        // different widths, so the report announced "the importer wrote these"
        // about two values that were identical up to the byte where the column
        // ran out - and made that claim in a layout that hid the evidence for
        // it. A column width is a display choice; it must not be allowed to
        // decide what a finding says.
        $detail = array_values(array_filter(
            $suspect['rows'],
            static fn (array $row): bool => $row['verdict'] === 'ours' || $row['verdict'] === 'truncated'
        ));

        if ($detail !== []) {
            $lines[] = '    IN FULL, because the table above cuts both sides and can hide the';
            $lines[] = '    difference it is reporting:';
            $lines[] = '';

            foreach ($detail as $row) {
                $lines[] = sprintf('      %s, %d question(s)', strtoupper($row['verdict']), $row['questions']);
                $lines[] = sprintf('        ours   (%3d) %s', strlen($row['ours']), $row['ours']);
                $lines[] = sprintf(
                    '        theirs (%3d) %s',
                    strlen((string) $row['source']),
                    (string) $row['source']
                );
                $lines[] = '';
            }
        }

        // Every question compared against its own source row, so these are
        // counts rather than a sample generalised to a group - which is what
        // the first version of this section did, and it disagreed with the
        // table printed directly above it.
        if ($suspect['inherited'] > 0) {
            $lines[] = sprintf(
                '    %d question(s) hold the SAME value in LearnDash. The import copied those',
                $suspect['inherited']
            );
            $lines[] = '    faithfully and the corruption predates this plugin - re-importing would';
            $lines[] = '    reproduce them exactly. The repair is in the source data, or in a';
            $lines[] = '    sanitiser on the way in.';
            $lines[] = '';
        }

        if ($suspect['truncated'] > 0) {
            $lines[] = sprintf(
                '    %d question(s) arrived intact and were CUT by the column, which is',
                $suspect['truncated']
            );
            $lines[] = sprintf(
                '    turgee_questions.type at varchar(%d). MySQL truncates silently.',
                $suspect['width']
            );
            $lines[] = '';
            $lines[] = '    Ours, and a different fault from a parsing bug: the value was read';
            $lines[] = '    correctly and the schema lost the tail of it. It is also NOT an active';
            $lines[] = '    problem for real data - the longest genuine WpProQuiz type is';
            $lines[] = '    matrix_sort_answer at 18 characters, so this only ever bites values';
            $lines[] = '    that were already corrupt. That is why nothing has noticed.';
            $lines[] = '';
        }

        if ($suspect['ours'] > 0) {
            $lines[] = sprintf(
                '    %d question(s) DIFFER from LearnDash in a way truncation does not',
                $suspect['ours']
            );
            $lines[] = '    explain. Those the importer wrote: our bug, and fixable by us.';
            $lines[] = '';
        }

        if ($suspect['unknown'] > 0) {
            $lines[] = sprintf(
                '    %d question(s) cannot be checked either way, and are NOT being counted',
                $suspect['unknown']
            );
            $lines[] = '    against the importer on the strength of that.';
            $lines[] = '';

            if ($suspect['orphan_source'] > 0) {
                $lines[] = sprintf(
                    '      %d carry a source id whose LearnDash row is gone - deleted after the',
                    $suspect['orphan_source']
                );
                $lines[] = '      import, most likely.';
            }

            if ($suspect['no_source_id'] > 0) {
                $lines[] = sprintf(
                    '      %d carry no source id at all, so there is nothing to compare against.',
                    $suspect['no_source_id']
                );
            }

            $lines[] = '';
        }

        return $lines;
    }

    /**
     * Truncates for a fixed-width column without letting a long value silently
     * become a different, shorter value that looks legitimate.
     */
    private static function shorten(string $value, int $width): string
    {
        return strlen($value) <= $width
            ? $value
            : substr($value, 0, $width - 1) . '~';
    }
}
