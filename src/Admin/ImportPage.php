<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Assets;
use Turgor\LMS\Content\PostTypes;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Import\Cutover;
use Turgor\LMS\Import\ImportRun;
use Turgor\LMS\Import\LearnDashPlugins;
use Turgor\LMS\Render\Kses;
use Turgor\LMS\Render\ProUpsell;
use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Verify\CodeDependencies;
use Turgor\LMS\Verify\Preflight;
use Throwable;

/**
 * Moving a site off LearnDash, as a thing somebody does rather than a report.
 *
 * WHAT THIS REPLACES
 *
 * The Tools page, which is a genuine diagnostic console - thirty-five buttons
 * in a row, each printing a wall of monospaced text - and is exactly right for
 * that job. It is the wrong first thing to hand somebody who has installed
 * this plugin because they want to leave LearnDash. They do not know which of
 * the thirty-five to press, in what order, or how to tell whether it worked.
 *
 * So the console stays where it is and this sits in front of it: three steps,
 * one primary button at a time, and a bar that finishes.
 *
 * IT SHOWS THE COST BEFORE THE BUTTON
 *
 * The preflight is not a link somebody might click - it IS the first screen,
 * and the import button is underneath it. What you lose, what changes and what
 * needs deciding are all above the thing that starts the migration, because
 * afterwards is too late to read them.
 *
 * ONE BATCH PER REQUEST, DRIVEN FROM THE BROWSER
 *
 * 27,035 questions do not fit in one PHP request. ImportRun knows the order of
 * the stages and where each has got to; this hands it to admin-ajax one batch
 * at a time and draws the result. A run that dies is a run that stopped at a
 * known point, and pressing the button again resumes rather than restarts,
 * because every importer is idempotent.
 */
final class ImportPage
{
    public const SLUG = 'turgee-import';

    public const CAPABILITY = 'manage_options';

    public const STEP_ACTION = 'turgee_import_step';

    public const DEACTIVATE_ACTION = 'turgee_import_deactivate_learndash';

    /**
     * CodeDependencies::run() walks the active theme and every other active
     * plugin's files looking for direct LearnDash function calls - up to
     * 1,500 files per source. Right to do once, on demand, from the Tools
     * page; wrong to redo on every load of THIS page, which is exactly what
     * would happen without a cache, since render() calls the warning check
     * below unconditionally.
     */
    private const DEPENDENCY_CACHE_KEY = 'turgee_import_code_deps_cache';

    public static function boot(): void
    {
        // Priority 20: Menu::addMenu runs at 0 and creates the parent. A
        // submenu registered before its parent exists is silently dropped.
        add_action('admin_menu', [self::class, 'addPage'], 20);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('wp_ajax_' . self::STEP_ACTION, [self::class, 'handleStep']);
    }

    /**
     * Whether Migration earns a row in the menu: LearnDash is active, a
     * migration already ran, or the site has LearnDash content. A site that
     * started fresh on this plugin has nothing to migrate, so the page is
     * still there (by URL, and from the overview's Migration card) but not
     * in the sidebar.
     */
    public static function relevant(): bool
    {
        return LearnDashPlugins::active() !== []
            || Cutover::done()
            || get_option(PostTypes::DEFAULTS_OPTION) !== 'yes';
    }

    public static function addPage(): void
    {
        $hook = add_submenu_page(
            self::relevant() ? Menu::SLUG : '',
            __('Migration from LearnDash', 'turgor-exam-engine'),
            __('Migration', 'turgor-exam-engine'),
            self::CAPABILITY,
            self::SLUG,
            [self::class, 'render']
        );

        // A page registered without a menu parent has no title for WordPress
        // to find, and its admin header then passes null to strip_tags()
        // (a deprecation notice under WP_DEBUG on PHP 8.1+). Give it one.
        if (is_string($hook) && $hook !== '') {
            add_action('load-' . $hook, static function (): void {
                $GLOBALS['title'] = __('Migration from LearnDash', 'turgor-exam-engine');
            });
        }
    }

    public static function enqueue(string $hook): void
    {
        if (strpos($hook, self::SLUG) === false) {
            return;
        }

        Chrome::enqueue();

        wp_enqueue_style('turgee-import', Assets::url() . 'import.css', [Chrome::HANDLE], Assets::version('import.css'));
        wp_enqueue_script('turgee-import', Assets::url() . 'import.js', [], Assets::version('import.js'), true);

        wp_localize_script('turgee-import', 'turgeeImport', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'action'  => self::STEP_ACTION,
            'nonce'   => wp_create_nonce(self::STEP_ACTION),
            'start'   => ImportRun::start(),
            'strings' => [
                'starting' => __('Starting…', 'turgor-exam-engine'),
                'failed'   => __('The import stopped. Nothing after this point ran.', 'turgor-exam-engine'),
                'network'  => __('The connection dropped. Press Resume to carry on from here.', 'turgor-exam-engine'),
                'resume'   => __('Resume import', 'turgor-exam-engine'),
                'done'     => __('Import finished.', 'turgor-exam-engine'),
            ],
        ]);
    }

    public static function render(): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to import.', 'turgor-exam-engine'));
        }

        $notice = self::maybeDeactivateLearnDash() . self::maybeHandleSetupAction();

        $report = Preflight::run();

        echo '<div class="wrap tg-admin tg-import">';

        echo wp_kses(
            Chrome::header(
                __('Migration from LearnDash', 'turgor-exam-engine'),
                'play',
                __(
                    'Brings your courses, lessons, quizzes and students across, one step at a time. Safe to stop and resume - nothing is duplicated by running it again.',
                    'turgor-exam-engine'
                ),
                Menu::helpButton('after-migrating')
            ),
            Kses::allowed()
        );

        self::renderSteps($report);

        if ($notice !== '') {
            echo wp_kses($notice, Kses::allowed());
        }

        self::renderVerdict($report);
        self::renderSource($report);

        if ($report['verdict'] === Preflight::BLOCKED) {
            self::renderBlockers($report);

            // Cut over is a blocker on RE-IMPORTING, not a reason to hide
            // every other action on an already-migrated site. Without
            // this, closing the door made Deactivate LearnDash - and the
            // Go-live status - permanently unreachable the moment
            // afterwards, since render() returns here and renderRunner()
            // (which is where both used to live) is never called again.
            // the site owner, after closing the door: "deactivating learndash
            // option gone".
            if (Cutover::done()) {
                echo '<div class="tg-done" data-tg-done>';
                echo wp_kses(self::postImportActions(), Kses::allowed());
                echo '</div>';
            }

            // Rendered on BOTH exit paths, and on the blocked one it
            // matters most: a blocked preflight is precisely when somebody
            // needs the diagnostics.
            self::renderToolsPanel();

            echo '</div>';

            return;
        }

        self::renderCaveats($report);
        self::renderColumns($report);
        self::renderRunner();
        self::renderToolsPanel();

        echo '</div>';
    }

    /**
     * The diagnostic console, one click away from the page it diagnoses.
     *
     * the site owner: "THE TOOLS MENU IS NOT SO RELEVANT I THINK" - it had its own
     * item in a five-item menu, level with Settings and Quiz Settings,
     * which put a thirty-five-button debugging console at the same weight
     * as the two screens an admin actually visits. Then, on where it
     * should go instead: "WE ALREADY HAVE MIGRATION MENU, PLACE IT IN
     * MIGRATION MENU ONLY, WITH COLLAPSIBLE SUBMENU OR A BUTTON."
     *
     * That is the right home on the merits, not just by elimination:
     * almost everything the console does is about a migration - what came
     * across, what did not, and how this plugin's answers compare to the
     * old system's. This page is where somebody asking those questions
     * already is.
     *
     * A <details>, MATCHING THE TWO ALREADY ON THIS PAGE. appSalesSection()
     * uses the same disclosure for Play Billing,
     * on the same principle: real controls, needed rarely, that would
     * crowd the one-thing-at-a-time wizard if they were always open.
     * Collapsed by default - nobody arriving to run an import needs it.
     *
     * THE PAGE ITSELF IS UNTOUCHED. ToolsPage::addPage() still registers
     * it with add_management_page(), so it keeps its tools.php?page= URL -
     * referenced from the overview and from several notices - and its
     * conventional home in WordPress's own Tools menu. Only the duplicate
     * entry point under this plugin's menu is gone.
     */
    private static function renderToolsPanel(): void
    {
        echo '<details class="tg-tools-panel">';
        echo '<summary>' . esc_html__('Advanced tools', 'turgor-exam-engine') . '</summary>';
        echo '<div>';

        echo '<p>' . esc_html__(
            'Checks and one-off fixes for after the import: compare what came across with LearnDash, and repair specific problems. Each button does one thing and shows what it found.',
            'turgor-exam-engine'
        ) . '</p>';

        printf(
            '<a class="button" href="%s">%s</a>',
            esc_url(admin_url('tools.php?page=' . ToolsPage::slug())),
            esc_html__('Open advanced tools', 'turgor-exam-engine')
        );

        echo '</div></details>';
    }

    /**
     * A progress tracker across the top of the wizard - the site owner: "the import
     * dashboard still does not look modern ui and simple... horizontal or
     * vertical line with steps will look good."
     *
     * EVERY STEP'S STATE COMES FROM A REAL SIGNAL ALREADY USED ELSEWHERE ON
     * THIS PAGE, not a flag of its own to keep in sync: Preflight's verdict,
     * hasExistingImport(), Cutover::done() and
     * LearnDashPlugins::active(). A separate "which step is this" option
     * would drift from the state those already describe the moment someone
     * reached a step by, say, the Tools page instead of this wizard.
     *
     * @param array<string, mixed> $report
     */
    private static function renderSteps(array $report): void
    {
        $steps = [
            [
                'label' => __('Check', 'turgor-exam-engine'),
                'done'  => self::hasExistingImport() || $report['verdict'] !== Preflight::BLOCKED,
            ],
            [
                'label' => __('Copy your content', 'turgor-exam-engine'),
                'done'  => self::hasExistingImport(),
            ],
            [
                'label' => __('Protect your edits', 'turgor-exam-engine'),
                'done'  => Cutover::done(),
            ],
            [
                'label' => __('Turn off LearnDash', 'turgor-exam-engine'),
                'done'  => LearnDashPlugins::active() === [],
            ],
        ];

        // Past the last step once every one of them is done, rather than
        // stuck labelling the last step "current" forever.
        $current = count($steps);

        foreach ($steps as $index => $step) {
            if (! $step['done']) {
                $current = $index;
                break;
            }
        }

        echo '<ol class="tg-steps">';

        foreach ($steps as $index => $step) {
            $state = $step['done'] ? 'done' : ($index === $current ? 'current' : 'upcoming');

            printf(
                '<li class="tg-steps__step is-%s"><span class="tg-steps__marker">%s</span>'
                    . '<span class="tg-steps__label">%s</span></li>',
                esc_attr($state),
                $step['done'] ? '&#10003;' : esc_html((string) ($index + 1)),
                esc_html($step['label'])
            );
        }

        echo '</ol>';
    }

    /**
     * @param array<string, mixed> $report
     */
    private static function renderVerdict(array $report): void
    {
        $tone = [
            Preflight::READY   => 'good',
            Preflight::CAVEATS => 'warn',
            Preflight::BLOCKED => 'stop',
        ][$report['verdict']] ?? 'warn';

        printf(
            '<div class="tg-verdict tg-verdict--%s"><p>%s</p></div>',
            esc_attr($tone),
            esc_html((string) $report['headline'])
        );
    }

    /**
     * @param array<string, mixed> $report
     */
    private static function renderSource(array $report): void
    {
        echo '<ul class="tg-facts">';

        $labels = [
            'quiz_tables' => __('Quiz questions', 'turgor-exam-engine'),
            'activity'    => __('Student progress', 'turgor-exam-engine'),
            'courses'     => __('Courses found', 'turgor-exam-engine'),
            'cut_over'    => __('Edits protected', 'turgor-exam-engine'),
        ];

        foreach ($report['source'] as $key => $value) {
            printf(
                '<li><span>%s</span><strong>%s</strong></li>',
                esc_html($labels[$key] ?? (string) $key),
                esc_html(self::factValue((string) $key, $value))
            );
        }

        echo '</ul>';
    }

    /**
     * Preflight::source() reports where LearnDash keeps its data - table
     * names and raw states, which mean nothing to a site owner. Shown here
     * as found / not found, or the date the edits were protected.
     */
    private static function factValue(string $key, mixed $value): string
    {
        return match ($key) {
            'quiz_tables' => $value === 'none found' ? __('Not found', 'turgor-exam-engine') : __('Found', 'turgor-exam-engine'),
            'activity'    => $value === 'present' ? __('Found', 'turgor-exam-engine') : __('Not found', 'turgor-exam-engine'),
            'cut_over'    => $value === 'no' ? __('Not yet', 'turgor-exam-engine') : (string) $value,
            default       => (string) $value,
        };
    }

    /**
     * @param array<string, mixed> $report
     */
    private static function renderBlockers(array $report): void
    {
        printf('<h2>%s</h2>', esc_html__('Fix this before importing', 'turgor-exam-engine'));

        echo '<div class="tg-cards">';

        foreach ($report['blockers'] as $blocker) {
            printf(
                '<div class="tg-card tg-card--stop"><h3>%s</h3><p>%s</p></div>',
                esc_html((string) $blocker['label']),
                esc_html((string) $blocker['detail'])
            );
        }

        echo '</div>';

        // The one blocker with a way out, and it lives here rather than on
        // the runner below: Preflight's own blocker text already promises
        // "Reopen importing on this page if that is genuinely what you
        // want", but render() returns right after this method runs and
        // never reaches the runner (or cutoverSection()'s "close the
        // door" form) while the site is cut over - so that promise had no
        // button behind it until this one.
        if (Cutover::done()) {
            echo '<form method="post" style="margin:1em 0 0">';
            wp_nonce_field(SetupPage::NONCE_ACTION);
            echo '<input type="hidden" name="turgee_action" value="cutover-reopen">';
            echo '<button type="submit" class="button">'
                . esc_html__('Allow importing from LearnDash again', 'turgor-exam-engine') . '</button>';
            echo '</form>';
        }
    }

    /**
     * @param array<string, mixed> $report
     */
    private static function renderCaveats(array $report): void
    {
        if ($report['caveats'] === []) {
            return;
        }

        printf('<h2>%s</h2>', esc_html__('Good to know before you start', 'turgor-exam-engine'));

        echo '<div class="tg-cards">';

        foreach ($report['caveats'] as $caveat) {
            printf(
                '<div class="tg-card tg-card--warn"><h3>%s <span class="tg-count">%d</span></h3><p>%s</p></div>',
                esc_html((string) $caveat['label']),
                (int) $caveat['count'],
                esc_html((string) $caveat['detail'])
            );
        }

        echo '</div>';
    }

    /**
     * What comes and what does not, side by side.
     *
     * Side by side deliberately. A page that lists everything it brings and
     * then, much further down, everything it does not, is a page where the
     * second list is read by nobody.
     *
     * @param array<string, mixed> $report
     */
    private static function renderColumns(array $report): void
    {
        echo '<div class="tg-columns">';

        printf(
            '<section class="tg-column"><h2>%s</h2><table class="tg-table">',
            esc_html__('Comes across', 'turgor-exam-engine')
        );

        foreach ($report['migrates'] as $row) {
            printf(
                '<tr><th>%s</th><td>%s</td></tr>',
                esc_html((string) $row['label']),
                esc_html(number_format_i18n((int) $row['count']))
            );
        }

        printf(
            '</table></section><section class="tg-column"><h2>%s</h2><table class="tg-table tg-table--muted">',
            esc_html__('Stays in LearnDash', 'turgor-exam-engine')
        );

        foreach ($report['stays_behind'] as $row) {
            printf(
                '<tr><th title="%s">%s</th><td>%s</td></tr>',
                esc_attr((string) $row['detail']),
                esc_html((string) $row['label']),
                esc_html(number_format_i18n((int) $row['count']))
            );
        }

        echo '</table></section></div>';
    }

    private static function renderRunner(): void
    {
        // Whether a previous visit already imported something, not whether
        // THIS page load did. The "done" block below - Go live, the
        // advanced route table, Play Billing, Deactivate LearnDash - used
        // to be revealed only by import.js at the moment a run finished in
        // that one browser tab, so reloading the page or coming back
        // tomorrow put a site that was already fully migrated back in
        // front of nothing but the start button, with every later step
        // hidden behind it. the site owner, seeing exactly that: "why this page
        // again" / "other settings option removed, are those done in
        // background?" - they were not; the markup was just never shown.
        $alreadyImported = self::hasExistingImport();

        echo '<div class="tg-runner" data-tg-runner>';

        if ($alreadyImported) {
            printf(
                '<p class="tg-runner__already">%s</p>',
                esc_html__(
                    'Already imported earlier. Running it again is safe - it updates from LearnDash without creating duplicates.',
                    'turgor-exam-engine'
                )
            );
        }

        printf(
            '<button type="button" class="button button-primary button-hero" data-tg-start>%s</button>',
            $alreadyImported
                ? esc_html__('Import from LearnDash again', 'turgor-exam-engine')
                : esc_html__('Import from LearnDash', 'turgor-exam-engine')
        );

        printf(
            '<p class="tg-runner__note">%s</p>',
            esc_html__(
                'Safe to stop and start again - nothing gets duplicated. Keep this tab open while it works.',
                'turgor-exam-engine'
            )
        );

        printf(
            '<div class="tg-progress" data-tg-progress hidden>'
            . '<div class="tg-progress__bar"><span data-tg-bar style="width:0%%"></span></div>'
            . '<p class="tg-progress__stage" data-tg-stage></p>'
            . '<ol class="tg-log" data-tg-log aria-live="polite"></ol>'
            . '</div>'
        );

        printf(
            '<div class="tg-done" data-tg-done%s><h2>%s</h2><p>%s</p>%s%s%s%s%s</div>',
            $alreadyImported ? '' : ' hidden',
            esc_html__('Content copied.', 'turgor-exam-engine'),
            esc_html__(
                'Your courses, quizzes and student progress are now in Turgor Exam Engine. Next, protect your edits below. When you later turn LearnDash off, deactivate it rather than deleting it - the comparison checks still read its data.',
                'turgor-exam-engine'
            ),
            wp_kses(self::resultSection(), Kses::allowed()),
            wp_kses(self::migrationProSection(), Kses::allowed()),
            wp_kses(self::appSalesSection(), Kses::allowed()),
            wp_kses(self::cutoverSection(), Kses::allowed()),
            wp_kses(self::deactivateLearnDashButton(), Kses::allowed())
        );

        echo '</div>';
    }

    /**
     * The app-sales panel and Deactivate LearnDash, without cutoverSection()
     * - used only by render()'s BLOCKED branch, where the edits are already
     * protected and "close the door" no longer applies (that state is what
     * renderBlockers() itself is already showing, reopen button included).
     */
    private static function postImportActions(): string
    {
        return self::resultSection() . self::migrationProSection()
            . self::appSalesSection() . self::deactivateLearnDashButton();
    }

    /**
     * "Did it work, and what does it look like now?" - answered with the
     * site itself rather than a report: links to the imported courses as
     * students see them, the shortcodes that put them on any page, and the
     * comparison checks for anybody who wants proof against LearnDash.
     */
    private static function resultSection(): string
    {
        $courses = get_posts([
            'post_type'        => Types::course(),
            'post_status'      => 'publish',
            'numberposts'      => 1,
            'orderby'          => ['menu_order' => 'ASC', 'date' => 'DESC'],
            'suppress_filters' => false,
        ]);
        $course  = $courses[0] ?? null;
        $archive = get_post_type_archive_link(Types::course());

        $links = '';

        if (is_string($archive) && $archive !== '') {
            $links .= sprintf(
                '<a class="button" href="%s" target="_blank" rel="noopener">%s</a> ',
                esc_url($archive),
                esc_html__('View all courses', 'turgor-exam-engine')
            );
        }

        if ($course instanceof \WP_Post) {
            $links .= sprintf(
                '<a class="button" href="%s" target="_blank" rel="noopener">%s</a> ',
                esc_url((string) get_permalink($course)),
                /* translators: %s: a course title */
                esc_html(sprintf(__('Open "%s"', 'turgor-exam-engine'), get_the_title($course)))
            );
        }

        $links .= sprintf(
            '<a class="button" href="%s">%s</a>',
            esc_url(admin_url('tools.php?page=' . ToolsPage::slug())),
            esc_html__('Compare with LearnDash', 'turgor-exam-engine')
        );

        $courseId   = $course instanceof \WP_Post ? (int) $course->ID : 123;
        $shortcodes = [
            '[turgee_courses]'                                        => __('a grid of your courses, with each student\'s progress', 'turgor-exam-engine'),
            '[turgee_course_content course_id="' . $courseId . '"]'  => __('a course\'s lessons and quizzes', 'turgor-exam-engine'),
            '[turgee_course_progress course_id="' . $courseId . '"]' => __('a course\'s progress bar', 'turgor-exam-engine'),
            '[turgee_quizzes]'                                        => __('your standalone mock tests', 'turgor-exam-engine'),
            '[turgee_profile]'                                        => __('the signed-in student\'s profile and scores', 'turgor-exam-engine'),
            '[turgee_login]'                                          => __('a sign-in form', 'turgor-exam-engine'),
        ];

        $rows = '';

        foreach ($shortcodes as $code => $what) {
            $rows .= sprintf('<li><code>%s</code> - %s</li>', esc_html($code), esc_html($what));
        }

        return '<div class="tg-result">'
            . '<h3>' . esc_html__('See it on your site', 'turgor-exam-engine') . '</h3>'
            . '<p>' . esc_html__(
                'Your courses already have their own pages. Open one the way a student would, or compare every course, lesson, quiz and student\'s progress with LearnDash.',
                'turgor-exam-engine'
            ) . '</p>'
            . '<p class="tg-result__links">' . $links . '</p>'
            . '<h4>' . esc_html__('Show courses on any page', 'turgor-exam-engine') . '</h4>'
            . '<p>' . esc_html__(
                'Paste one of these into a page or a Shortcode block. They replace LearnDash\'s own shortcodes, which stop working once LearnDash is off.',
                'turgor-exam-engine'
            ) . '</p>'
            . '<ul class="tg-result__codes">' . $rows . '</ul>'
            . '</div>';
    }

    /**
     * What Turgor Exam Engine Pro adds to a migration, shown only while Pro
     * is not active. Here rather than on the home screen: only a site
     * moving off LearnDash has groups, bundles and course products to bring
     * across, and this page only exists while LearnDash is active.
     */
    private static function migrationProSection(): string
    {
        if (ProUpsell::proActive()) {
            return '';
        }

        $points = [
            __('Bring LearnDash groups, course bundles and WooCommerce course products across as Products people can buy', 'turgor-exam-engine'),
            __('Keep selling: WooCommerce orders and subscriptions keep granting and removing course access', 'turgor-exam-engine'),
            __('Check paid courses moved over correctly - every bundle, group and product sells the same courses as before', 'turgor-exam-engine'),
            __('Sell the same courses in your Android app with Google Play Billing', 'turgor-exam-engine'),
        ];

        $items = '';

        foreach ($points as $point) {
            $items .= '<li>' . esc_html($point) . '</li>';
        }

        return '<div class="tg-upsell tg-result__pro">'
            . '<div class="tg-upsell__head">' . ProUpsell::badge() . ' <strong>'
            . esc_html__('Selling these courses?', 'turgor-exam-engine') . '</strong></div>'
            . '<p>' . esc_html__(
                'Your courses, lessons, quizzes and students are copied for free. What you sold them with - groups, bundles and WooCommerce products - comes across with Turgor Exam Engine Pro.',
                'turgor-exam-engine'
            ) . '</p>'
            . '<ul>' . $items . '</ul>'
            . sprintf(
                '<p><a href="%s">%s</a></p>',
                esc_url(admin_url('admin.php?page=' . UpgradePage::SLUG . '&feature=products')),
                esc_html__('See what Pro adds', 'turgor-exam-engine') . ' &rarr;'
            )
            . '</div>';
    }

    /**
     * A previous visit already ran the importer, judged from data rather
     * than a flag nothing ever set - ImportRun::step() is driven entirely
     * from the browser one AJAX batch at a time, so there is no server-side
     * "the run finished" event to record in the first place. Course
     * structure is the signal: it is the first thing any course actually
     * writes, so a non-empty table means at least one course has been
     * through the importer, on this visit or any earlier one.
     */
    private static function hasExistingImport(): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', Tables::courseStructure())) > 0;
    }

    /**
     * Google Play Billing settings, for a site selling through an Android
     * app - in a disclosure, because a form asking for a package name and a
     * service-account key file is not something most installs will ever
     * need to see. Turgor Exam Engine Pro renders the forms; without it
     * there is nothing here at all (a panel for settings the free plugin
     * cannot save reads as a locked feature).
     *
     * There used to be a "Switch the site over" step here, moving API
     * routes over from an older API. Every route is always served now (see
     * Api\Routes), so the site needs no switching.
     */
    private static function appSalesSection(): string
    {
        if (! has_action('turgee_lms_play_billing_settings_ui')) {
            return '';
        }

        ob_start();

        echo '<div class="tg-go-live">';

        echo '<details class="tg-go-live__advanced">'
            . '<summary>' . esc_html__('Selling courses through an Android app?', 'turgor-exam-engine') . '</summary>'
            . '<div>';

        /**
         * Renders the Google Play Billing settings + SKU-link forms.
         *
         * Play Billing (Turgor\LMS\Pro\Api\PlayPurchaseVerifier and the
         * Products entity it resolves purchases against) moved to Turgor
         * LMS Pro. Pro's own bootstrap hooks this action to render the
         * forms this "Advanced" panel used to render directly - a
         * Free-only install sees nothing here besides the fallback notice.
         */
        do_action('turgee_lms_play_billing_settings_ui');

        echo '</div></details>';

        echo '</div>';

        return (string) ob_get_clean();
    }

    /**
     * A Pro-only filter (turgee_lms_play_billing_action_*) returned null,
     * meaning nothing answered it - Turgor Exam Engine Pro is not active. Thrown
     * rather than returned so maybeHandleSetupAction()'s existing
     * try/catch renders it the same way any other setup-action failure
     * shows up, with no separate error path to keep in sync.
     */
    private static function requirePro(?string $result): string
    {
        if ($result === null) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new \RuntimeException(__('Requires Turgor Exam Engine Pro.', 'turgor-exam-engine'));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return $result;
    }

    /**
     * Cutover::reopen() returns void, so this exists purely to give the
     * match arm in maybeHandleSetupAction() an expression to return.
     */
    private static function reopenCutover(): string
    {
        Cutover::reopen();

        return __(
            'Importing is allowed again. Careful: running the import now REPLACES your course outlines, lesson contents and quiz questions here with what is in LearnDash.',
            'turgor-exam-engine'
        );
    }

    /**
     * The Go-live button, the advanced per-route table and the Play
     * Billing forms all post here (SetupPage's shared nonce domain), same
     * capability-then-nonce order as maybeDeactivateLearnDash().
     */
    private static function maybeHandleSetupAction(): string
    {
        if (! isset($_POST['turgee_action'], $_POST['_wpnonce'])) {
            return '';
        }

        if (! current_user_can(self::CAPABILITY)) {
            return '';
        }

        if (wp_verify_nonce(sanitize_key(wp_unslash($_POST['_wpnonce'])), SetupPage::NONCE_ACTION) === false) {
            return '<div class="notice notice-error"><p>'
                . esc_html__('Security check failed. Reload the page and try again.', 'turgor-exam-engine')
                . '</p></div>';
        }

        $action = sanitize_key(wp_unslash($_POST['turgee_action']));

        $known = ['play-settings', 'cutover-close', 'cutover-reopen'];

        if (! in_array($action, $known, true)) {
            return '';
        }

        try {
            $output = match ($action) {
                // Play Billing moved to Turgor Exam Engine Pro - see the matching
                // 'turgee_lms_play_billing_settings_ui' hook in appSalesSection().
                // Pro's own bootstrap filters these to the real result;
                // null means Pro is not active.
                'play-settings' => self::requirePro(apply_filters(
                    'turgee_lms_play_billing_action_play-settings',
                    null,
                    (isset($_POST['turgee_play_package_name']) ? sanitize_text_field(wp_unslash($_POST['turgee_play_package_name'])) : ''),
                    // A pasted Google service-account JSON key - sanitize_textarea_field()
                    // rather than sanitize_text_field(), which would collapse its newlines
                    // and break the JSON.
                    (isset($_POST['turgee_play_key_file']) ? sanitize_textarea_field(wp_unslash($_POST['turgee_play_key_file'])) : '')
                )),
                'cutover-close'  => sprintf(
                    /* translators: %s: date and time the edits were protected */
                    __(
                        'Protected on %s. Running the import again can no longer replace your course outlines, lesson contents or quiz questions.',
                        'turgor-exam-engine'
                    ),
                    Cutover::close()
                ),
                'cutover-reopen' => self::reopenCutover(),
            };
        } catch (Throwable $e) {
            return '<div class="notice notice-error"><p>' . esc_html($e->getMessage()) . '</p></div>';
        }

        return '<div class="notice notice-success"><p>' . esc_html($output) . '</p></div>';
    }

    /**
     * Nothing to click if there is nothing active to deactivate - a site
     * that has already turned LearnDash off, or never had it, gets no
     * button rather than one that errors when pressed.
     *
     * LISTS EVERY PLUGIN IT IS ABOUT TO TURN OFF, not just LearnDash core.
     * LearnDashPlugins::active() also catches add-ons (learndash-woocommerce,
     * ld-dashboard, powerpack-for-learndash and anything else built only to
     * extend LearnDash) - deactivating core and leaving those active would
     * leave them calling functions that no longer exist. Named on screen
     * rather than deactivated silently, because "what is this button about
     * to turn off" is exactly the kind of thing the preflight report above it
     * insists on showing before a button, not after.
     */
    private static function deactivateLearnDashButton(): string
    {
        $plugins = LearnDashPlugins::active();

        if ($plugins === []) {
            return '';
        }

        $names = array_values($plugins);

        $list = '<ul class="tg-deactivate-list">'
            . implode('', array_map(
                static fn (string $name): string => '<li>' . esc_html($name) . '</li>',
                $names
            ))
            . '</ul>';

        $confirmText = esc_js(sprintf(
            /* translators: %s: comma-separated list of plugin names */
            __('Turn off %s now? You can turn them back on later from Plugins - nothing is deleted.', 'turgor-exam-engine'),
            implode(', ', $names)
        ));

        $intro = count($plugins) === 1
            ? __('This will turn off:', 'turgor-exam-engine')
            : __('This turns off LearnDash and its add-ons, in one step:', 'turgor-exam-engine');

        // esc_js() alone is not enough here: it makes the text safe INSIDE
        // the single-quoted JS string, but the whole onsubmit value still
        // has to be safe inside a double-quoted HTML attribute, which is
        // what the esc_attr() around the finished JS snippet is for.
        return '<div class="tg-deactivate" style="margin-top:1em">'
            . self::undeclaredDependencyWarning()
            . '<p>' . esc_html($intro) . '</p>'
            . $list
            . '<form method="post" onsubmit="'
            . esc_attr("return window.confirm('" . $confirmText . "');")
            . '">'
            . wp_nonce_field(self::DEACTIVATE_ACTION, self::DEACTIVATE_ACTION, true, false)
            . '<input type="hidden" name="turgee_import_action" value="deactivate_learndash">'
            . '<button type="submit" class="button">'
            . esc_html__('Turn off LearnDash', 'turgor-exam-engine')
            . '</button></form>'
            . '</div>';
    }

    /**
     * LearnDashPlugins::active() only catches a plugin that names LearnDash
     * in its own metadata. It cannot catch a theme, or a plugin that never
     * declares the relationship, calling learndash_get_course_id() or
     * similar directly - CodeDependencies::run() is the check that finds
     * that, by reading source rather than a header. This does not block the
     * button (an undeclared caller might already be fully guarded, or dead
     * code) - it names the risk in the one place someone is about to press
     * deactivate, and points at the report that has the specifics.
     */
    private static function undeclaredDependencyWarning(): string
    {
        $deps = get_transient(self::DEPENDENCY_CACHE_KEY);

        if (! is_array($deps)) {
            $deps = CodeDependencies::run();
            set_transient(self::DEPENDENCY_CACHE_KEY, $deps, 5 * MINUTE_IN_SECONDS);
        }

        if (($deps['severity'] ?? 'handled') !== 'blocks') {
            return '';
        }

        return '<div class="notice notice-warning inline"><p>' . sprintf(
            /* translators: %d: how many places in other code use LearnDash directly */
            esc_html__(
                'Your theme or another plugin still uses LearnDash directly (%d place(s) found). Turning LearnDash off before fixing those could break the pages that use them. Advanced tools > Code dependencies shows exactly where.',
                'turgor-exam-engine'
            ),
            (int) ($deps['unguarded_total'] ?? 0)
        ) . '</p></div>';
    }

    /**
     * Runs before anything else on the page, same reason ToolsPage checks
     * capability before the nonce: a valid nonce proves the request came
     * from this page, not that the person behind it may turn off another
     * plugin site-wide.
     */
    private static function maybeDeactivateLearnDash(): string
    {
        // The form's own nonce field marks it as submitted.
        if (! isset($_POST[self::DEACTIVATE_ACTION])) {
            return '';
        }

        if (! current_user_can(self::CAPABILITY)) {
            return '';
        }

        if (wp_verify_nonce(sanitize_key(wp_unslash($_POST[self::DEACTIVATE_ACTION])), self::DEACTIVATE_ACTION) === false
            || ! isset($_POST['turgee_import_action'])
            || sanitize_key(wp_unslash($_POST['turgee_import_action'])) !== 'deactivate_learndash'
        ) {
            return '<div class="notice notice-error"><p>'
                . esc_html__('Security check failed. Reload the page and try again.', 'turgor-exam-engine')
                . '</p></div>';
        }

        $plugins = LearnDashPlugins::active();

        if ($plugins === []) {
            return '<div class="notice notice-info"><p>'
                . esc_html__('LearnDash is already inactive.', 'turgor-exam-engine')
                . '</p></div>';
        }

        // THE LAST MOMENT THIS CAN HAPPEN, so it happens automatically here
        // rather than depending on someone having already visited Tools &
        // verification. PostTypes::snapshot() is the ONLY thing that keeps
        // sfwd-courses (and every other LearnDash post type) registered -
        // and therefore keeps its admin menus, its edit screens and every
        // course/lesson/quiz URL working - once LearnDash itself is gone.
        // capture() can only read a real registration while LearnDash is
        // still the one producing it, which after deactivate_plugins()
        // below would already be too late: capture() would return nothing,
        // and there would be no way back to a real snapshot without
        // reactivating LearnDash first.
        //
        // storeSnapshot() itself may report failure for a reason that does
        // not actually matter here (it refuses to shrink an existing GOOD
        // snapshot) - so what gates deactivation is status()['ready']
        // AFTER attempting the capture, not storeSnapshot()'s own return.
        PostTypes::storeSnapshot();

        if (! PostTypes::status()['ready']) {
            return '<div class="notice notice-error"><p><strong>'
                . esc_html__('LearnDash was NOT turned off.', 'turgor-exam-engine')
                . '</strong> '
                . esc_html__(
                    'Turgor Exam Engine could not save how LearnDash sets up your course, lesson and quiz pages, so those pages - and the Courses and Lessons menus - would stop working once LearnDash was off. Advanced tools > Post types shows what is missing; fix that, then try again.',
                    'turgor-exam-engine'
                )
                . '</p></div>';
        }

        deactivate_plugins(array_keys($plugins));

        return '<div class="notice notice-success"><p>'
            . sprintf(
                /* translators: %s: comma-separated list of plugin names, already escaped */
                esc_html__(
                    'Turned off: %s. Their data is untouched, and you can turn any of them back on from Plugins at any time.',
                    'turgor-exam-engine'
                ),
                esc_html(implode(', ', $plugins))
            )
            . '</p></div>';
    }

    /**
     * The step after Go live: stop rebuilding course structure, lesson
     * structure and quiz papers from LearnDash, so an editor's change here
     * is never silently replaced by a later re-import (see Cutover's own
     * docblock for why the latch exists at all).
     *
     * USED TO BE A BARE LINK TO THE TOOLS PAGE. the site owner clicked it and landed
     * on the 35-button diagnostic console - the exact "not professional
     * looking... a simple admin without developer knowledge will be
     * confused" complaint that started the Go-live step, just for a
     * different button. Cutover::close() is called directly here instead -
     * the console keeps its
     * own full version for anyone who lands there first, this just stops
     * routing the wizard's own "next" link through it.
     *
     * NO "ALREADY CLOSED" BRANCH, AND THERE CANNOT BE ONE HERE. Once
     * Cutover::done() is true, Preflight::blockers() reports it and
     * render() returns at the BLOCKED screen before this method is ever
     * called again - reopening from that state is renderBlockers()'s job,
     * not this one's.
     */
    private static function cutoverSection(): string
    {
        ob_start();

        echo '<div class="tg-go-live">';
        echo '<h3>' . esc_html__('Protect your edits from re-imports', 'turgor-exam-engine') . '</h3>';
        echo '<p>' . esc_html__(
            'Once you are happy with what came across, turn this on. After that, running the import again will not replace the course outlines, lesson contents and quiz questions you change here with LearnDash\'s versions.',
            'turgor-exam-engine'
        ) . '</p>';
        echo '<form method="post" style="margin:0">';
        wp_nonce_field(SetupPage::NONCE_ACTION);
        echo '<input type="hidden" name="turgee_action" value="cutover-close">';
        echo '<button type="submit" class="button button-primary">'
            . esc_html__('Protect my edits', 'turgor-exam-engine') . '</button>';
        echo '</form>';
        echo '</div>';

        return (string) ob_get_clean();
    }

    /**
     * Runs one batch.
     *
     * BOTH CHECKS, and the capability one first: a valid nonce proves the
     * request came from our page, not that the person behind it may rewrite
     * every course on the site.
     */
    public static function handleStep(): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            wp_send_json_error(['message' => __('You do not have permission to import.', 'turgor-exam-engine')], 403);
        }

        if (check_ajax_referer(self::STEP_ACTION, 'nonce', false) === false) {
            wp_send_json_error(['message' => __('Security check failed. Reload the page.', 'turgor-exam-engine')], 400);
        }

        $state = [
            'stage'  => isset($_POST['stage']) ? sanitize_key(wp_unslash($_POST['stage'])) : '',
            'offset' => isset($_POST['offset']) ? absint($_POST['offset']) : 0,
        ];

        wp_send_json_success(ImportRun::step($state));
    }
}
