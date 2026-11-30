<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\Capabilities;
use Turgor\LMS\Assets;
use Turgor\LMS\Content\PostTypes;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Import\Cutover;
use Turgor\LMS\Import\LearnDashPlugins;
use Turgor\LMS\Render\Icon;
use Turgor\LMS\Render\Kses;
use Turgor\LMS\Render\ProUpsell;
use Turgor\LMS\Schema\Tables;

/**
 * The admin menu: one place to find courses, lessons, topics and quizzes.
 *
 * WHY IT VANISHED
 *
 * Not the content, and not the post types. LearnDash registers every type with
 * `show_ui => true` and `show_in_menu => true`, so WordPress builds an ordinary
 * top-level menu for each - and then LearnDash's own admin_menu handler moves
 * them all under a `learndash-lms` page.
 *
 * What it also passes is `capability_type => 'course'` WITH a `capabilities`
 * array and `map_meta_cap => true`. PostTypes::CAPTURED replays
 * `capability_type` and `map_meta_cap` and NOT `capabilities`, so the replayed
 * type derives its own capability names instead of LearnDash's mapping. A menu
 * whose `edit_posts` capability nobody holds is hidden by WordPress without
 * comment, which is why the content is all still there and reachable by URL -
 * `edit.php?post_type=sfwd-courses` works - with nothing to click.
 *
 * WHY THIS DOES NOT TRY TO REPRODUCE THAT MAPPING
 *
 * Because it cannot be measured any more. The snapshot was taken while
 * LearnDash was running and did not record `capabilities`; re-capturing now
 * would record the absence. Guessing at a capability mapping is exactly the
 * class of guess that has been wrong four times on this project, and getting it
 * wrong locks staff out of content rather than producing a visible error.
 *
 * So this menu stands on its own: it asks for a capability every administrator
 * has, and it links to the edit screens rather than reimplementing them.
 *
 * WHY PUBLIC API RATHER THAN LEARNDASH'S APPROACH
 *
 * LearnDash re-parents by writing the `$submenu` global directly:
 *
 *     $submenu['learndash-lms'][ $location++ ] = $_tmp_menu_item;
 *
 * That works, and it depends on the internal shape of a WordPress global -
 * position indices, the meaning of the fifth element - which is documented
 * nowhere and has changed before. add_submenu_page() and remove_menu_page()
 * express the same intent through the API that is maintained, so this survives
 * a WordPress release that rearranges the global.
 */
final class Menu
{
    public const SLUG = 'turgee';

    /**
     * The capability for the menu itself.
     *
     * Deliberately the one WordPress uses for the post types we are linking
     * to, rather than manage_options: an editor who may write lessons should
     * be able to find them. The individual screens enforce their own
     * capabilities regardless of what this menu shows.
     */
    public const CAPABILITY = 'edit_posts';

    /** LearnDash's own question post type, on a site moved from it. */
    public const LEARNDASH_QUESTIONS = 'sfwd-question';

    /**
     * Post type => menu label, in teaching order rather than alphabetical.
     *
     * Courses first because that is where somebody building a syllabus starts,
     * and questions last because they are reached from a quiz far more often
     * than they are browsed.
     *
     * @return array<string, string>
     */
    public static function types(): array
    {
        return [
            Types::course() => 'Courses',
            Types::lesson() => 'Lessons',
            Types::topic()  => 'Sub-lessons',
            Types::quiz()   => 'Quizzes',
            // LearnDash's question and group types, on a site migrated from it.
            'sfwd-question' => 'Questions',
            'groups'        => 'Groups',
        ];
    }

    public static function boot(): void
    {
        // Priority 0, the same as LearnDash's, and for the same reason: the
        // post type menus are built in wp-admin/menu.php BEFORE admin_menu
        // fires, so they already exist here and can be moved.
        add_action('admin_menu', [self::class, 'addMenu'], 0);
        add_filter('plugin_row_meta', [self::class, 'pluginRowMeta'], 10, 2);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
    }

    /**
     * overview.css only on this page's own hook suffix - a top-level
     * page's suffix is toplevel_page_{slug}, the same scoping rule
     * SettingsPage::enqueue() already follows for its own screen.
     */
    public static function enqueue(string $hook): void
    {
        if ($hook !== 'toplevel_page_' . self::SLUG) {
            return;
        }

        Chrome::enqueue();
        VideoGuide::enqueue();

        wp_enqueue_style(
            'turgee-overview',
            Assets::url() . 'overview.css',
            [Chrome::HANDLE],
            Assets::version('overview.css')
        );
    }

    /**
     * Whether this menu should exist at all.
     *
     * Same standing-aside rule as everything else in this plugin: while
     * LearnDash is active it is already providing this menu, and a second one
     * beside it would be two routes to the same screens with different labels.
     */
    public static function learnDashIsProviding(): bool
    {
        /**
         * Filters whether something else is already providing an LMS menu.
         *
         * The function probe cannot be exercised by a test - a function cannot
         * be undefined once declared - so without this seam the standing-aside
         * branch would be the one piece of this class never actually run
         * before it runs on somebody's site. That is the branch whose failure
         * mode is two LMS menus side by side.
         *
         * @param bool $providing Whether to stand aside.
         */
        return (bool) apply_filters(
            'turgee_learndash_provides_admin_menu',
            function_exists('learndash_get_post_type_slug')
        );
    }

    public static function addMenu(): void
    {
        // The menu ITSELF is not conditional any more - it used to stand
        // aside completely whenever LearnDash was active, which took Import,
        // Quiz Settings and Reports down with it. None of those three has a
        // LearnDash equivalent to collide with, and Import exists
        // specifically FOR the period LearnDash is still active - hiding it
        // then is hiding it exactly when it is needed. Only the content
        // post-type submenus below (Courses/Lessons/Topics/Quizzes/
        // Questions/Groups) still stand aside, because those genuinely would
        // duplicate LearnDash's own menu for the same types.
        add_menu_page(
            'Turgor Exam Engine',
            'Turgor Exam Engine',
            self::CAPABILITY,
            self::SLUG,
            [self::class, 'renderOverview'],

            // A real inline SVG this plugin ships, not a dashicon borrowed
            // from wp-admin's own font - Icon::menuIconDataUri() is the
            // one place this plugin hands WordPress a URL instead of
            // markup, because add_menu_page() only accepts icons as one.
            // brand-mark is the plugin's own logo: a plant cell at full
            // turgor pressure, wall taut, vacuole punched through as a
            // cutout so it still reads as a single-colour glyph once
            // WordPress recolours it.
            Icon::menuIconDataUri('brand-mark')
        );

        if (! self::learnDashIsProviding()) {
            foreach (self::adoptable() as $type => $label) {
                // The type's own top-level entry, duplicated under ours or,
                // for questions, replaced by the question bank.
                remove_menu_page('edit.php?post_type=' . $type);

                // LearnDash's question posts are not what the exam engine
                // reads - an edit there saves and changes nothing a student
                // sees. The Questions row below is the real bank.
                if ($type === self::LEARNDASH_QUESTIONS) {
                    continue;
                }

                add_submenu_page(
                    self::SLUG,
                    $label,
                    $label,
                    self::CAPABILITY,
                    'edit.php?post_type=' . $type
                );
            }
        }

        add_submenu_page(
            self::SLUG,
            __('Question Studio', 'turgor-exam-engine'),
            __('Questions', 'turgor-exam-engine'),
            Studio::CAPABILITY,
            Studio::SLUG,
            [Studio::class, 'render']
        );

        add_submenu_page(
            self::SLUG,
            __('Results', 'turgor-exam-engine'),
            __('Results', 'turgor-exam-engine'),
            Results::CAPABILITY,
            Results::SLUG,
            [Results::class, 'render']
        );

        add_submenu_page(
            self::SLUG,
            __('Assignments', 'turgor-exam-engine'),
            __('Assignments', 'turgor-exam-engine'),
            AssignmentsPage::CAPABILITY,
            AssignmentsPage::SLUG,
            [AssignmentsPage::class, 'render']
        );

        add_submenu_page(
            // Pro's Admin\NestedMenu shows this page as a flyout under
            // Quizzes; without Pro it is a row of its own.
            class_exists('Turgor\\LMS\\Pro\\Admin\\NestedMenu') ? '' : self::SLUG,
            __('Quiz Settings', 'turgor-exam-engine'),
            __('Quiz Settings', 'turgor-exam-engine'),
            'manage_options',
            QuizSettingsPage::slug(),
            [QuizSettingsPage::class, 'render']
        );

        add_submenu_page(
            self::SLUG,
            __('Settings', 'turgor-exam-engine'),
            __('Settings', 'turgor-exam-engine'),
            'manage_options',
            SettingsPage::slug(),
            [SettingsPage::class, 'render']
        );

        // Pro's own screens (Products, Reports, Feedback, ...) are added by
        // Pro. Without it, one "Pro add-on" row describes them.
        self::addLockedProItems();

        // TOOLS IS NOT A SUBMENU HERE ANY MORE. the site owner: "THE TOOLS MENU IS
        // NOT SO RELEVANT I THINK. IT SHOULD BE PLACED IN SETTINGS MENU
        // UNDER ADVANCED." It is a diagnostic console - thirty-five
        // buttons somebody presses while debugging a migration - and
        // giving it equal billing with Settings and Quiz Settings in a
        // five-item menu overstated how often anyone needs it.
        //
        // The PAGE is untouched: ToolsPage::addPage() still registers it
        // with add_management_page() and then unlists it, so it keeps its
        // tools.php?page= URL while appearing in no menu at all. Its one
        // entry point is now ImportPage::renderToolsPanel() - a collapsed
        // Advanced panel on the Migration page, which is the page the
        // console actually diagnoses.
    }

    /**
     * One plain "Pro add-on" entry at the bottom of this plugin's own menu,
     * and only while there is something Pro offers that is not installed.
     *
     * Everything in this plugin works without Pro. The page only describes
     * what the separate Pro plugin adds; no feature in this plugin is
     * listed as locked, and nothing here is shown outside this plugin's
     * own menu.
     */
    private static function addLockedProItems(): void
    {
        if (! UpgradePage::hasAnythingLocked()) {
            return;
        }

        add_submenu_page(
            self::SLUG,
            __('Pro add-on', 'turgor-exam-engine'),
            __('Pro add-on', 'turgor-exam-engine'),
            self::CAPABILITY,
            UpgradePage::SLUG,
            [UpgradePage::class, 'render']
        );
    }

    /**
     * The types that exist on this site, in menu order.
     *
     * Registration is the test, not the constant. sfwd-certificates and the
     * rest are in PostTypes::KNOWN but are zero on this site and were never
     * migrated, and a menu item leading to an empty list of something the site
     * does not use is clutter that makes the real ones harder to find.
     *
     * @return array<string, string>
     */
    public static function adoptable(): array
    {
        return array_filter(
            self::types(),
            static fn (string $type): bool => post_type_exists($type),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * @return array<string, int>
     */
    public static function counts(): array
    {
        $counts = [];

        foreach (array_keys(self::adoptable()) as $type) {
            $counted = wp_count_posts($type);

            $counts[$type] = (int) ($counted->publish ?? 0) + (int) ($counted->draft ?? 0);
        }

        return $counts;
    }

    /**
     * The first thing on the page - which of the two situations an admin is
     * in, then what this plugin is and how to build with it, in the admin's
     * own words rather than a link to documentation that does not exist.
     *
     * the site owner, across two rounds: first, after the page read as "only the
     * LearnDash import page" on a screenshot of a fully migrated site -
     * "a good info about our lms with instructions how to use and build
     * course, products, or other things" - then, after seeing the first
     * version's plain stacked list: "two options come where user wants to
     * migrate from learndash or build from scratch... though features and
     * how to use are shown to both type of users in main page... make them
     * in cards arranged horizontally with modern ui."
     *
     * TWO PATHS, ONE SHARED GUIDE BELOW THEM
     *
     * The migrate/build-from-scratch choice only changes which of the two
     * path cards' buttons an admin presses next - it is not a fork that
     * hides content from either kind of user. Someone migrating still
     * needs to know how Products and Access & Pricing work once their
     * content is in, and someone starting fresh still benefits from the
     * "Start migration" card being there in case they later inherit a
     * LearnDash site. So the getting-started cards render for both, always.
     *
     * EVERY CARD LINKS SOMEWHERE REAL. Nothing here names a feature this
     * plugin does not have - each card's button is the actual screen that
     * does the thing it describes, so the guide cannot go stale the way a
     * separate written manual would the next time one of those screens
     * changes.
     */
    private static function renderWelcome(): void
    {
        // WHAT THE PLUGIN DOES COMES FIRST; HOW TO DRIVE IT COMES AFTER.
        // This method used to open with a two-card chooser - "Migrating
        // from LearnDash?" beside "Building from scratch?" - which made a
        // competitor's product the first noun on our own product's front
        // page and framed the whole plugin as a way out of LearnDash.
        // the site owner: "IMPORTING FROM LEARNDASH IS A FEATURE NOT SOLE PURPOSE
        // OF LMS. SOME OTHER BRAND SHOULD NOT BE IN OUR PLUGIN FEATURE...
        // AND THERE IS NO FATURE OF OUR LMS, ONLY HOW TO USE IT."
        //
        // Both halves of that are the same mistake: the page led with
        // navigation and never actually said what the product was.
        // LearnDash now appears exactly once, as the migration feature
        // among the others - which is what it is.
        echo '<div class="tg-welcome">';

        self::renderFeatures();

        // The getting-started guide is a narrow column on the right of
        // the whole page (renderOverview()), not beside the comparison:
        // it is the first thing a new admin needs, so it starts at the top.
        self::renderComparison();

        echo '</div>';
    }

    /**
     * The four things to do after installing, as a vertical checklist.
     *
     * EVERY STEP LINKS SOMEWHERE REAL. Nothing here names a feature this
     * plugin does not have - each step's link is the actual screen that
     * does the thing it describes, so the guide cannot go stale the way a
     * separate written manual would the next time one of those screens
     * changes.
     */
    private static function renderGettingStarted(): void
    {
        $steps = [
            [
                __('Build or import your courses', 'turgor-exam-engine'),
                __('Start from scratch, or bring existing content across.', 'turgor-exam-engine'),
                admin_url('post-new.php?post_type=' . Types::course()),
                __('Add a course', 'turgor-exam-engine'),
            ],
            [
                __('Decide how each course is entered', 'turgor-exam-engine'),
                __('Open, free one-click, paid or subscription - set per course.', 'turgor-exam-engine'),
                admin_url('edit.php?post_type=' . Types::course()),
                __('Go to Courses', 'turgor-exam-engine'),
            ],
            [
                __('Fine-tune quizzes', 'turgor-exam-engine'),
                __('Sitewide defaults, with room to override any single quiz.', 'turgor-exam-engine'),
                admin_url('admin.php?page=' . QuizSettingsPage::slug()),
                __('Quiz Settings', 'turgor-exam-engine'),
            ],
            [
                __('Set the rules and notify students', 'turgor-exam-engine'),
                __('Course completion rules and email notifications.', 'turgor-exam-engine'),
                admin_url('admin.php?page=' . SettingsPage::slug()),
                __('Settings', 'turgor-exam-engine'),
            ],
        ];

        echo '<div class="tg-gs">';
        echo '<h2 id="tg-getting-started">' . esc_html__('Getting started', 'turgor-exam-engine') . '</h2>';
        echo '<p class="tg-gs__sub">' . esc_html__('Four steps to your first exam', 'turgor-exam-engine') . '</p>';

        echo '<ol class="tg-steps">';

        foreach ($steps as $index => [$title, $description, $url, $linkLabel]) {
            printf(
                '<li class="tg-steps__item">'
                    . '<span class="tg-steps__number">%d</span>'
                    . '<div class="tg-steps__body">'
                    . '<strong>%s</strong><p>%s</p>'
                    . '<a class="tg-steps__link" href="%s">%s &rarr;</a>'
                    . '</div></li>',
                (int) $index + 1,
                esc_html($title),
                esc_html($description),
                esc_url($url),
                esc_html($linkLabel)
            );
        }

        echo '</ol>';

        // The whole manual, for a new admin who wants more than four steps.
        $docs = self::docsUrl();

        if ($docs !== '') {
            printf(
                '<p class="tg-gs__docs">%s <a href="%s" target="_blank" rel="noopener noreferrer">%s &rarr;</a></p>',
                esc_html__('New to Turgor Exam Engine?', 'turgor-exam-engine'),
                esc_url($docs),
                esc_html__('Read the full guide', 'turgor-exam-engine')
            );
        }

        echo '</div>';
    }

    /**
     * What the plugin actually does, for the admin who lands on this page
     * having never touched Turgor Exam Engine before - the site owner: "the main plugin
     * page... it has no intro in it, like what is our lms, how it works,
     * different features, pro features, it all should be in main plugin
     * page." Static, descriptive copy - the one section on this page that
     * is not read from live state (see renderHero()'s docblock for why
     * that card stays real-numbers-only; this is a different kind of
     * content, not an exception to that rule).
     *
     * Organised by FEATURE AREA, not as two parallel Free/Pro lists -
     * the site owner, after the first version scattered "turn a LearnDash group
     * into a sellable Product" into a generic Pro column: "i think we
     * should focus on feature list of lms under which migration section
     * can include all migration options and what will be handled in
     * pro." Migration is one area below, and its own Pro line sits right
     * next to what Free already does for it, rather than several
     * sections away in an unrelated column. Every area always shows its
     * Pro line, whether or not Pro is active - the same way a settings
     * page lists Pro features it does not gate the LIST on, only the
     * functionality.
     */
    private static function renderFeatures(): void
    {
        $areas = [
            [
                'icon'  => 'check',
                'title' => __('Exam engine', 'turgor-exam-engine'),
                'free'  => __(
                    'Eight question types (single and multiple choice, fill in the blank, free answer, sorting, matching, rating scale and teacher-marked essays), negative marking, timed papers in sections, numeric-range answers, retake limits, shuffling, a question bank you can search and edit, and a results screen with re-marking.',
                    'turgor-exam-engine'
                ),
                'pro'   => __(
                    'Exam Mode: the real computer-based exam screen - question palette, mark for review, a timer per section (SSC CGL, IBPS PO), sectional cut-offs, English / Hindi questions and a GATE-style calculator. Plus a Student Dashboard and the Quiz Toolkit for Excel, Word and Google Sheets.',
                    'turgor-exam-engine'
                ),
            ],
            [
                'icon'  => 'dashboard',
                'title' => __('Course builder', 'turgor-exam-engine'),
                'free'  => __(
                    'Courses, lessons and sub-lessons in a drag-and-drop outline, with prerequisites and completion rules you set per course, and a course grid for any page.',
                    'turgor-exam-engine'
                ),
            ],
            [
                'icon'  => 'lock',
                'title' => __('Access & enrollment', 'turgor-exam-engine'),
                'free'  => __(
                    'Open, no-signup courses and one-click free enrollment, with completion rules you set per course.',
                    'turgor-exam-engine'
                ),
                'pro'   => __(
                    'Bulk-import students from a CSV, and switch on copy protection for lesson and quiz content.',
                    'turgor-exam-engine'
                ),
            ],
            [
                'icon'  => 'star',
                'title' => __('Selling', 'turgor-exam-engine'),
                'pro'   => __(
                    'WooCommerce one-time purchases and subscriptions, courses bundled into Products, and Google Play Billing for a companion Android app.',
                    'turgor-exam-engine'
                ),
            ],
            [
                'icon'  => 'chart-bar',
                'title' => __('Certificates & reporting', 'turgor-exam-engine'),
                'pro'   => __(
                    'Certificates issued on completion, class reports for instructors and admins, and continue-learning and time-spent shortcodes.',
                    'turgor-exam-engine'
                ),
            ],
            [
                // The ONE place a competitor's name belongs on this page:
                // as a feature we have, not as what this product is for.
                'icon'  => 'play',
                'title' => __('Migration', 'turgor-exam-engine'),
                'free'  => __(
                    'Already running LearnDash? A guided import brings courses, lessons, quizzes and enrolled students across, with verification tools to prove it worked. The Migration screen appears in this menu while LearnDash is active.',
                    'turgor-exam-engine'
                ),
                'pro'   => __('Bring what you sold courses with - groups, bundles and WooCommerce products - across too, and keep selling. The Migration screen shows how.', 'turgor-exam-engine'),
            ],
        ];

        echo '<h2 class="tg-admin__section">' . esc_html__('What Turgor Exam Engine does', 'turgor-exam-engine') . '</h2>';

        echo '<div class="tg-welcome__features">';

        foreach ($areas as $area) {
            // tg-tile is the shared "showcase surface" treatment - deep
            // moss, white text - as opposed to .tg-card, the white
            // working surface a settings form uses. See admin.css on why
            // the two exist and which content belongs on which.
            echo '<div class="tg-tile tg-welcome__feature">';

            echo wp_kses(
                sprintf(
                    '<div class="tg-welcome__feature-head">%s<h3>%s</h3></div>',
                    Icon::html($area['icon'], [
                        'class'       => 'tg-tile__icon',
                        'aria-hidden' => 'true',
                    ]),
                    esc_html($area['title'])
                ),
                Kses::allowed()
            );

            if (isset($area['free'])) {
                echo wp_kses(
                    sprintf(
                        '<p class="tg-welcome__feature-line">%s %s</p>',
                        ProUpsell::freeBadge(),
                        esc_html($area['free'])
                    ),
                    Kses::allowed()
                );
            }

            if (isset($area['pro'])) {
                echo wp_kses(
                    sprintf(
                        '<p class="tg-welcome__feature-line">%s %s</p>',
                        ProUpsell::badge(),
                        esc_html($area['pro'])
                    ),
                    Kses::allowed()
                );
            }

            echo '</div>';
        }

        echo '</div>'; // .tg-welcome__features
    }

    /**
     * Every shortcode this plugin answers to, with what it shows - the one
     * place an admin can find them without reading the readme.
     */
    private static function renderShortcodes(): void
    {
        $codes = [
            ['[turgee_courses]', __('A grid of your published courses, with lesson counts and each student\'s progress. Options: limit, orderby (menu_order, title, date), order.', 'turgor-exam-engine')],
            ['[turgee_quizzes]', __('A grid of your standalone mock tests - quizzes ticked "Open to every signed-in student" - with question count, time limit and each student\'s best score. Options: limit, orderby (date, title, menu_order), order.', 'turgor-exam-engine')],
            ['[turgee_quiz id="123"]', __('A quiz, anywhere. On a quiz\'s own page it appears without this.', 'turgor-exam-engine')],
            ['[turgee_quiz_results]', __('The signed-in student\'s quiz scores over time, as a chart.', 'turgor-exam-engine')],
            ['[turgee_course_progress course_id="123"]', __('A course\'s progress bar for the signed-in student.', 'turgor-exam-engine')],
            ['[turgee_course_content course_id="123"]', __('A course\'s lessons and quizzes, with what is done and what is locked.', 'turgor-exam-engine')],
            ['[turgee_breadcrumbs]', __('Course > Lesson > Sub-lesson > Quiz trail on those pages.', 'turgor-exam-engine')],
            ['[turgee_login]', __('Sign-in, sign-up, lost-password and reset-password screens.', 'turgor-exam-engine')],
            ['[turgee_login_button]', __('A Sign in / Create account button that opens the sign-in popup.', 'turgor-exam-engine')],
            ['[turgee_profile]', __('The signed-in student\'s profile: quiz stats, activity, their courses with progress, and scores over time.', 'turgor-exam-engine')],
            ['[turgee_if_logged_in]...[/turgee_if_logged_in]', __('Shows what is inside only to signed-in visitors.', 'turgor-exam-engine')],
            ['[turgee_if_logged_out]...[/turgee_if_logged_out]', __('Shows what is inside only to signed-out visitors.', 'turgor-exam-engine')],
        ];

        // Pro's product cards, listed only while Pro answers them, so the
        // list stays true for a site without Pro.
        $proCards = shortcode_exists('turgee_product');

        if ($proCards) {
            $codes[0] = ['[turgee_courses type="paid" limit="3" columns="3"]', __('Your courses as product cards, with price, savings and an Add to cart button (Turgor Exam Engine Pro). Options: ids (in that order), limit, columns (1-4), type (all, paid, free).', 'turgor-exam-engine')];
            array_splice($codes, 1, 0, [
                ['[turgee_product id="12"]', __('One product\'s card (Turgor Exam Engine Pro). Each product\'s own shortcode is under Turgor Exam Engine > Products.', 'turgor-exam-engine')],
            ]);
        }

        echo '<h2 class="tg-admin__section">' . esc_html__('Show it on your site', 'turgor-exam-engine') . '</h2>';
        $archive = get_post_type_archive_link(Types::course());

        echo '<p>' . esc_html__(
            'Courses, lessons and quizzes have their own pages. To place them anywhere else, paste one of these into a page, post or shortcode block.',
            'turgor-exam-engine'
        );

        if (is_string($archive) && $archive !== '') {
            printf(
                ' %s <a href="%s">%s</a>',
                esc_html__('Every published course is also listed at', 'turgor-exam-engine'),
                esc_url($archive),
                esc_html($archive)
            );
        }

        echo '</p>';

        echo '<table class="widefat striped tg-shortcodes"><thead><tr><th>'
            . esc_html__('Shortcode', 'turgor-exam-engine') . '</th><th>'
            . esc_html__('What it shows', 'turgor-exam-engine') . '</th></tr></thead><tbody>';

        foreach ($codes as [$code, $what]) {
            printf('<tr><td><code>%s</code></td><td>%s</td></tr>', esc_html($code), esc_html($what));
        }

        echo '</tbody></table>';

        if ($proCards) {
            echo '<p>' . esc_html__(
                'In the block editor, the Product cards block shows the same cards; in Elementor, the Product cards (Turgor) widget does.',
                'turgor-exam-engine'
            ) . '</p>';
        }
    }

    /**
     * Free against Pro, as a table.
     *
     * THE ONE THING A FEATURE GRID CANNOT DO. Cards say what exists; a
     * table says what you are missing, line by line, which is the
     * question somebody deciding whether to pay is actually asking. It is
     * the highest-converting element on almost every SaaS pricing page
     * for exactly that reason, and this page had nothing like it.
     *
     * EVERY ROW IS TRUE TODAY. No row names a capability neither plugin
     * ships - the same rule renderHero() follows for its stats. A
     * comparison table that overstates the paid tier is found out on the
     * first day of use, and it is the last thing a buyer forgives.
     */
    private static function renderComparison(): void
    {
        if (! UpgradePage::hasAnythingLocked()) {
            return;
        }

        /*
         * GROUPED, NOT ONE FLAT RUN OF FIFTEEN ROWS. A flat list makes a
         * reader carry every line individually; grouped, the shape of the
         * offer is visible at a glance - the first group is almost all
         * Free, the last two almost all Pro. That contrast IS the pitch,
         * and a flat table hides it.
         *
         * Each label also carries a short "what it actually means" line.
         * The bare label was doing two jobs badly: too terse to sell
         * anything, and too vague to be checked against reality.
         *
         * @var array<string, array<int, array{0:string, 1:string, 2:bool}>> [label, detail, in Free]
         */
        $groups = [
            __('Exams and quizzes', 'turgor-exam-engine') => [
                [
                    __('Full exam engine', 'turgor-exam-engine'),
                    __('Eight question types, including sorting, matching and teacher-marked essays, retake limits you can reset per student, question and answer shuffling, and sitewide defaults any quiz can override.', 'turgor-exam-engine'),
                    true,
                ],
                [
                    __('Negative marking and timed papers', 'turgor-exam-engine'),
                    __('Take marks off for wrong answers (per question or as a share of its marks) and put a clock on an attempt.', 'turgor-exam-engine'),
                    true,
                ],
                [
                    __('Standalone mock tests', 'turgor-exam-engine'),
                    __('Open any quiz to every signed-in student from its own page, with no course or enrollment around it.', 'turgor-exam-engine'),
                    true,
                ],
                [
                    __('Numeric-range answers', 'turgor-exam-engine'),
                    __('Accept any number in a range, the way GATE and IIT JAM publish their answer keys.', 'turgor-exam-engine'),
                    true,
                ],
                [
                    __('Question bank', 'turgor-exam-engine'),
                    __('Every question on one screen: search, filter by category, difficulty and type, edit, and reuse across quizzes.', 'turgor-exam-engine'),
                    true,
                ],
                [
                    __('Import and export whole papers', 'turgor-exam-engine'),
                    __('Bring a paper in from Excel, CSV, Word or a live Google Sheet, and export it back (Quiz Toolkit).', 'turgor-exam-engine'),
                    false,
                ],
                [
                    __('Score history for students', 'turgor-exam-engine'),
                    __('Each student\'s past attempts as a chart, on any page.', 'turgor-exam-engine'),
                    true,
                ],
            ],
            __('Building courses', 'turgor-exam-engine') => [
                [
                    __('Courses, lessons and sub-lessons', 'turgor-exam-engine'),
                    __('A drag-and-drop outline, with prerequisites and completion rules.', 'turgor-exam-engine'),
                    true,
                ],
                [
                    __('Course grid and progress on any page', 'turgor-exam-engine'),
                    __('Shortcodes for a grid of your courses, a course\'s progress bar and its lesson list.', 'turgor-exam-engine'),
                    true,
                ],
                [
                    __('Duplicate any course, lesson or quiz', 'turgor-exam-engine'),
                    __('Deep-clone a whole course as the starting point for the next one.', 'turgor-exam-engine'),
                    false,
                ],
            ],
            __('Students and access', 'turgor-exam-engine') => [
                [
                    __('Open and one-click free enrollment', 'turgor-exam-engine'),
                    __('Let anyone read a course, or join it without leaving the page.', 'turgor-exam-engine'),
                    true,
                ],
                [
                    __('Course completion rules', 'turgor-exam-engine'),
                    __('Require a lesson\'s own quiz to be passed before the lesson completes.', 'turgor-exam-engine'),
                    true,
                ],
                [
                    __('Content protection', 'turgor-exam-engine'),
                    __('Discourage copying, right-clicking and dragging images out of lessons and quizzes.', 'turgor-exam-engine'),
                    false,
                ],
                [
                    __('Email notifications', 'turgor-exam-engine'),
                    __('Tell a student when their quiz is graded or access is granted.', 'turgor-exam-engine'),
                    true,
                ],
                [
                    __('Bulk student import from CSV', 'turgor-exam-engine'),
                    __('Create accounts and grant course access from a spreadsheet.', 'turgor-exam-engine'),
                    false,
                ],
            ],
            __('Selling', 'turgor-exam-engine') => [
                [
                    __('Sell with WooCommerce', 'turgor-exam-engine'),
                    __('One-time purchases and subscriptions, with access granted automatically.', 'turgor-exam-engine'),
                    false,
                ],
                [
                    __('Course bundles with their own price', 'turgor-exam-engine'),
                    __('Package several courses as one Product people can buy.', 'turgor-exam-engine'),
                    false,
                ],
                [
                    __('Google Play Billing', 'turgor-exam-engine'),
                    __('Sell the same course through a companion Android app.', 'turgor-exam-engine'),
                    false,
                ],
            ],
            __('Proving it worked', 'turgor-exam-engine') => [
                [
                    __('PDF certificates', 'turgor-exam-engine'),
                    __('Generated and emailed the moment a course is completed.', 'turgor-exam-engine'),
                    false,
                ],
                [
                    __('Class reports and rosters', 'turgor-exam-engine'),
                    __('Completion rates, score distribution, and where each student stopped.', 'turgor-exam-engine'),
                    false,
                ],
                [
                    __('Storefront, continue-learning and time-spent shortcodes', 'turgor-exam-engine'),
                    __('A course grid with prices and bundles, a "pick up where you left off" card, and time spent per course.', 'turgor-exam-engine'),
                    false,
                ],
                [
                    __('Course ratings and reviews', 'turgor-exam-engine'),
                    __('A star rating on every course page, from students who actually have access.', 'turgor-exam-engine'),
                    false,
                ],
                [
                    __('Students report broken content', 'turgor-exam-engine'),
                    __('A wrong answer or a broken lesson, flagged where they hit it, into one queue.', 'turgor-exam-engine'),
                    false,
                ],
            ],
            __('Moving in', 'turgor-exam-engine') => [
                [
                    __('Guided import from LearnDash', 'turgor-exam-engine'),
                    __('Courses, lessons, quizzes and enrolled students, with verification tools.', 'turgor-exam-engine'),
                    true,
                ],
            ],
            __('Pro add-ons', 'turgor-exam-engine') => array_map(
                static fn (array $addon): array => [$addon['name'], $addon['detail'], false],
                self::proAddons()
            ),
        ];

        echo '<h2 class="tg-admin__section">' . esc_html__('Free vs Pro', 'turgor-exam-engine') . '</h2>';

        // TWO CARDS FIRST, THE FULL TABLE FOLDED. The table this replaces
        // ran to about 3,000px - every row a full-width band - so the one
        // thing it existed to show, what Pro adds, was a scroll away from
        // everything else. The cards say it at a glance; the table is one
        // click away for anybody checking a specific feature.
        $free    = [];
        $proOnly = [];

        foreach ($groups as $groupLabel => $rows) {
            foreach ($rows as [$label, , $inFree]) {
                if ($inFree) {
                    $free[] = $label;
                } elseif ($groupLabel !== __('Pro add-ons', 'turgor-exam-engine')) {
                    $proOnly[] = $label;
                }
            }
        }

        echo '<div class="tg-plans">';

        // Free: what this site already has.
        echo '<div class="tg-plan tg-plan--free">';
        echo '<h3>' . esc_html__('Free', 'turgor-exam-engine') . '</h3>';
        echo '<p class="tg-plan__tag">' . esc_html__('Already on this site - every exam and course feature', 'turgor-exam-engine') . '</p>';
        echo '<ul class="tg-plan__list">';

        foreach ($free as $label) {
            echo '<li>' . esc_html($label) . '</li>';
        }

        echo '</ul>';
        echo '<p class="tg-plan__foot"><strong>' . esc_html__('No limits.', 'turgor-exam-engine') . '</strong> '
            . esc_html__('No student caps, no time limit, no watermark.', 'turgor-exam-engine') . '</p>';
        echo '</div>';

        // Pro: the add-ons first, because Exam Mode is what an exam site
        // is actually shopping for; the rest as a row of tags.
        $addons = self::proAddons();
        $shown  = array_slice($proOnly, 0, 9);

        echo '<div class="tg-plan tg-plan--pro">';
        echo '<span class="tg-plan__ribbon">' . esc_html__('Pro', 'turgor-exam-engine') . '</span>';
        echo '<h3>' . esc_html__('Run real exams.', 'turgor-exam-engine') . ' <em>' . esc_html__('Sell them.', 'turgor-exam-engine') . '</em></h3>';
        printf(
            '<p class="tg-plan__tag">%s</p>',
            esc_html(sprintf(
                /* translators: 1: number of Pro add-ons, 2: number of other Pro features */
                __('Everything in Free, plus %1$d add-ons and %2$d more features', 'turgor-exam-engine'),
                count($addons),
                count($proOnly)
            ))
        );

        echo '<div class="tg-addons">';

        foreach ($addons as $addon) {
            echo wp_kses(
                sprintf(
                    '<div class="tg-addon"><span class="tg-addon__icon">%s</span><em>%s</em><strong>%s</strong><span class="tg-addon__text">%s</span></div>',
                    Icon::html($addon['icon']),
                    esc_html__('Add-on', 'turgor-exam-engine'),
                    esc_html($addon['name']),
                    esc_html($addon['detail'])
                ),
                Kses::allowed()
            );
        }

        echo '</div>';

        echo '<p class="tg-plan__chips">';

        foreach ($shown as $label) {
            echo '<span>' . esc_html($label) . '</span>';
        }

        if (count($proOnly) > count($shown)) {
            printf(
                '<span>%s</span>',
                esc_html(sprintf(
                    /* translators: %d: number of further Pro features */
                    __('+%d more', 'turgor-exam-engine'),
                    count($proOnly) - count($shown)
                ))
            );
        }

        echo '</p>';

        // The full comparison is folded directly under this card, so no
        // second link to it here.
        printf(
            '<p class="tg-plan__cta"><a class="tg-plan__buy" href="%s" target="_blank" rel="noopener noreferrer">%s &rarr;</a></p>',
            esc_url(ProUpsell::upgradeUrl()),
            esc_html__('Get Turgor Exam Engine Pro', 'turgor-exam-engine')
        );

        echo '</div>';
        echo '</div>';

        // The full list, folded. One line per feature with its detail in
        // the title tooltip - the cards above are the pitch, this is the
        // reference.
        $total = array_sum(array_map('count', $groups));

        printf(
            '<details class="tg-compare" id="tg-compare-all"><summary>%s</summary><div class="tg-compare__groups">',
            esc_html(sprintf(
                /* translators: %d: number of features in the comparison */
                __('Compare every feature (%d)', 'turgor-exam-engine'),
                $total
            ))
        );

        foreach ($groups as $groupLabel => $rows) {
            printf(
                '<div class="tg-compare__group"><div class="tg-compare__head"><strong>%s</strong><span>%s</span><span class="tg-compare__pro">%s</span></div>',
                esc_html($groupLabel),
                esc_html__('Free', 'turgor-exam-engine'),
                esc_html__('Pro', 'turgor-exam-engine')
            );

            foreach ($rows as [$label, $detail, $inFree]) {
                echo wp_kses(
                    sprintf(
                        '<div class="tg-compare__row" title="%s"><span>%s</span><span>%s</span><span class="tg-compare__pro">%s</span></div>',
                        esc_attr($detail),
                        esc_html($label),
                        $inFree ? self::tick() : '<span class="tg-compare__no" aria-label="'
                            . esc_attr__('Not included', 'turgor-exam-engine') . '">&ndash;</span>',
                        // Pro is a superset: everything Free has, Pro has too.
                        self::tick()
                    ),
                    Kses::allowed()
                );
            }

            echo '</div>';
        }

        echo '</div></details>';
    }

    /**
     * Turgor Exam Engine Pro's add-ons, as the homepage pitches them.
     *
     * @return list<array{name:string, detail:string, icon:string}>
     */
    private static function proAddons(): array
    {
        return [
            [
                'name'   => __('Exam Mode', 'turgor-exam-engine'),
                'detail' => __('The real computer-based exam screen: question palette, countdown, mark for review, a timer and negative marking per section, partial marks for multiple choice (JEE Advanced style) and answer-by-answer analysis.', 'turgor-exam-engine'),
                'icon'   => 'play',
            ],
            [
                'name'   => __('Student Dashboard', 'turgor-exam-engine'),
                'detail' => __('Scores over time, course progress, a study streak and a question-by-question review of every attempt.', 'turgor-exam-engine'),
                'icon'   => 'dashboard',
            ],
            [
                'name'   => __('Quiz Toolkit', 'turgor-exam-engine'),
                'detail' => __('Import and export questions from Excel, CSV and Word, and sync live from Google Sheets.', 'turgor-exam-engine'),
                'icon'   => 'chart-bar',
            ],
        ];
    }

    /**
     * The Buy Pro card in the right-hand column. Only on this page, only
     * while something is still unlicensed - same rule as the comparison.
     */
    private static function renderBuyCard(): void
    {
        if (! UpgradePage::hasAnythingLocked()) {
            return;
        }

        $points = [
            __('Exam Mode, the full exam screen', 'turgor-exam-engine'),
            __('Student Dashboard with streaks', 'turgor-exam-engine'),
            __('Quiz Toolkit: Excel, Word, Google Sheets', 'turgor-exam-engine'),
            __('Sell with WooCommerce and Google Play', 'turgor-exam-engine'),
            __('PDF certificates and class reports', 'turgor-exam-engine'),
        ];

        echo '<div class="tg-buy">';
        echo wp_kses('<span class="tg-buy__badge">' . Icon::html('star') . ' ' . esc_html__('PRO', 'turgor-exam-engine') . '</span>', Kses::allowed());
        echo '<h3>' . esc_html__('Turgor Exam Engine Pro', 'turgor-exam-engine') . '</h3>';
        echo '<p>' . esc_html__('The exam screen your students sit in the real test - and a way to sell it.', 'turgor-exam-engine') . '</p>';
        echo '<ul>';

        foreach ($points as $point) {
            echo '<li>' . esc_html($point) . '</li>';
        }

        echo '</ul>';
        printf(
            '<a class="tg-buy__go" href="%s" target="_blank" rel="noopener noreferrer">%s &rarr;</a>',
            esc_url(ProUpsell::upgradeUrl()),
            esc_html__('Buy Pro', 'turgor-exam-engine')
        );
        echo '<small>' . esc_html__('Installs alongside this plugin. Nothing to migrate.', 'turgor-exam-engine') . '</small>';
        echo '</div>';
    }

    private static function tick(): string
    {
        return Icon::html('check', [
            'class'       => 'tg-compare__yes',
            'role'        => 'img',
            'aria-label'  => esc_attr__('Included', 'turgor-exam-engine'),
        ]);
    }

    /**
     * The card at the top of the overview page: a badge, five real stats,
     * a centred illustration, and a checklist of real migration status -
     * never invented copy. the site owner shared an ad with this shape (badge,
     * headline stat, feature boxes, checkmarks, a centred illustration,
     * a CTA) and asked for "this type in my lms backend for admins" -
     * same visual structure, every number and checkmark here reads from
     * this site's actual state instead of a marketing claim.
     */
    private static function renderHero(): void
    {
        $counts   = self::counts();
        $students = self::enrolledStudentCount();
        $checks   = self::statusChecks();
        $allGood  = ! in_array(false, array_column($checks, 'ok'), true);

        $statCards = [
            self::statCard($counts[Types::course()] ?? 0, __('Courses', 'turgor-exam-engine')),
            self::statCard($counts[Types::lesson()] ?? 0, __('Lessons', 'turgor-exam-engine')),
            self::statCard($counts[Types::quiz()] ?? 0, __('Quizzes', 'turgor-exam-engine')),
        ];

        // Products come from the separate Pro plugin, so the card only
        // appears when that plugin is installed and has products to count.
        if (Capabilities::has('products')) {
            $statCards[] = self::statCard(self::productCount(), __('Products', 'turgor-exam-engine'));
        }

        $statCards[] = self::statCard($students, __('Students enrolled', 'turgor-exam-engine'));

        // The other showcase surface on this page - real counts, so it is
        // the one thing worth looking at rather than reading. Same moss
        // tile as the feature blocks above it.
        echo '<div class="tg-tile tg-hero">';

        // FOUR BADGES, NOT TWO - see everHadLearnDash(). A site that never
        // ran LearnDash must never be told a migration is in progress, and
        // has nothing to be congratulated for being independent OF.
        if (self::everHadLearnDash()) {
            $badge = $allGood
                ? __('Fully independent of LearnDash', 'turgor-exam-engine')
                : __('Migration in progress', 'turgor-exam-engine');
        } else {
            $badge = $allGood
                ? __('Your LMS is up and running', 'turgor-exam-engine')
                : __('Setting up', 'turgor-exam-engine');
        }

        printf(
            '<span class="tg-hero__badge%s">%s</span>',
            $allGood ? ' is-good' : '',
            esc_html($badge)
        );

        echo '<div class="tg-hero__grid">';

        echo '<div class="tg-hero__stats">';
        foreach ($statCards as $card) {
            echo wp_kses($card, Kses::allowed());
        }
        echo '</div>';

        echo wp_kses(
            sprintf(
                '<div class="tg-hero__art">%s</div>',
                Icon::html('hero-courses', ['aria-hidden' => 'true', 'role' => 'img'])
            ),
            Kses::allowed()
        );

        echo '<ul class="tg-hero__checks">';
        foreach ($checks as $check) {
            echo wp_kses(
                sprintf(
                    '<li class="%s">%s<span>%s</span></li>',
                    $check['ok'] ? 'is-good' : '',
                    Icon::html('check', ['aria-hidden' => 'true']),
                    esc_html($check['label'])
                ),
                Kses::allowed()
            );
        }
        echo '</ul>';

        echo '</div>'; // .tg-hero__grid

        echo '<div class="tg-hero__actions">';

        // THE PRIMARY BUTTON IS THE NEXT THING TO DO, WHICH IS NOT THE
        // SAME NEXT THING FOR EVERYONE. On a site with LearnDash it is
        // finishing the migration; on a fresh one it is building the
        // first course. Pointing every install at "Import from LearnDash"
        // made the loudest control on the dashboard useless to precisely
        // the audience this plugin most needs to win.
        if (self::everHadLearnDash()) {
            printf(
                '<a class="button button-primary" href="%s">%s</a>',
                esc_url(admin_url('admin.php?page=' . ImportPage::SLUG)),
                esc_html__('Continue migration', 'turgor-exam-engine')
            );
        } else {
            printf(
                '<a class="button button-primary" href="%s">%s</a>',
                esc_url(admin_url('post-new.php?post_type=' . Types::course())),
                esc_html__('Create a course', 'turgor-exam-engine')
            );
        }

        printf(
            '<a class="button" href="%s">%s</a>',
            esc_url(admin_url('admin.php?page=' . SettingsPage::slug())),
            esc_html__('Settings', 'turgor-exam-engine')
        );
        echo '</div>';

        echo '</div>'; // .tg-hero
    }

    private static function statCard(int $value, string $label): string
    {
        return sprintf(
            '<div class="tg-hero__stat"><strong>%s</strong><span>%s</span></div>',
            esc_html(number_format_i18n($value)),
            esc_html($label)
        );
    }

    /**
     * @return int Every user with at least one live turgee_enrollment row -
     *             an approximation, not the same figure CourseReport
     *             gives for one course, but the right shape for a single
     *             headline number across the whole site.
     */
    private static function enrolledStudentCount(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(DISTINCT user_id) FROM %i', Tables::enrollment()));
    }

    /**
     * Every Product built so far, any status - a draft one still counts as
     * something an admin has started, the same reasoning Menu::counts()
     * already applies by summing publish + draft for post-type content.
     */
    private static function productCount(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', Tables::products()));
    }

    /**
     * Whether LearnDash has ever been part of this site's story.
     *
     * THE WHOLE HERO CARD TURNS ON THIS. the site owner, looking at the card:
     * "WHAT WILL HAPPEN TO THIS CARD IF THE USER HAS NO LEARNDASH WILL IT
     * ALSO SHOW THEM." It did, and it was wrong for them in every part at
     * once: the badge said "Migration in progress" on a site with no
     * migration, two of the three checks showed as unmet failures for an
     * import nobody ran, the third congratulated them on having
     * deactivated a plugin they never installed, and the loudest button
     * on the dashboard was "Import from LearnDash".
     *
     * That is the FIRST screen of a plugin whose whole job is to win
     * people who are not on LearnDash, so it has to be right for them
     * first - see statusChecks() and renderHero() for the two shapes.
     *
     * ACTIVE OR CUT OVER, NOT "HAS COURSE STRUCTURE ROWS". turgee_course_
     * structure fills up just as happily from the native course builder,
     * so it says nothing about where a site came from. These two do: one
     * means LearnDash is here now, the other that this plugin was
     * deliberately switched in front of it.
     */
    private static function everHadLearnDash(): bool
    {
        return LearnDashPlugins::active() !== [] || Cutover::done();
    }

    /**
     * Three real facts about where this site actually is, in the order
     * they matter. Never marketing copy - see renderHero()'s docblock.
     * Which three depends on whether a migration is even in the picture;
     * see everHadLearnDash().
     *
     * @return array<int, array{label:string, ok:bool}>
     */
    private static function statusChecks(): array
    {
        global $wpdb;

        $counts = self::counts();

        if (! self::everHadLearnDash()) {
            // SETUP MILESTONES, NOT MIGRATION STATUS. Same shape, same
            // honesty rule - every one reads from real state - but they
            // answer the question a fresh install is actually asking,
            // which is "am I set up yet", not "did the import finish".
            return [
                [
                    'label' => __('First course created', 'turgor-exam-engine'),
                    'ok'    => ($counts[Types::course()] ?? 0) > 0,
                ],
                [
                    'label' => __('A quiz to test what they learned', 'turgor-exam-engine'),
                    'ok'    => ($counts[Types::quiz()] ?? 0) > 0,
                ],
                [
                    'label' => __('Students enrolled', 'turgor-exam-engine'),
                    'ok'    => self::enrolledStudentCount() > 0,
                ],
            ];
        }

        $imported = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', Tables::courseStructure())) > 0;
        $free     = LearnDashPlugins::active() === [];

        return [
            ['label' => __('Course content imported', 'turgor-exam-engine'), 'ok' => $imported],
            ['label' => __('Edits protected from re-import', 'turgor-exam-engine'), 'ok' => Cutover::done()],
            ['label' => __('LearnDash deactivated', 'turgor-exam-engine'), 'ok' => $free],
        ];
    }

    public static function renderOverview(): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to view this page.', 'turgor-exam-engine'));
        }

        echo '<div class="wrap tg-admin tg-overview">';

        // POSITIONED BY WHAT IT IS, NOT BY WHAT IT REPLACES. This line
        // used to read "Build and sell courses without LearnDash" -
        // the site owner: "SOME OTHER BRAND SHOULD NOT BE IN OUR PLUGIN FEATURE."
        // A product whose one-line description names a competitor has
        // let that competitor define it. Migration is a feature; see
        // renderFeatures(), which is the one place LearnDash is named.
        echo wp_kses(
            Chrome::header(
                'Turgor Exam Engine',
                'brand-mark-color',
                __(
                    'Mock tests and exams for WordPress - negative marking, timed papers and numeric-range answers - with the courses around them.',
                    'turgor-exam-engine'
                ),
                self::docsAction()
            ),
            Kses::allowed()
        );

        // STATUS FIRST, THEN THE PITCH. the site owner: "MAKE THIS CARD AT TOP OF
        // PAGE." It is the only section on this page built from THIS
        // site's real numbers, and an admin opening a dashboard is asking
        // "where am I" before "what else could I buy". Leading with the
        // capability grid meant scrolling past marketing copy to reach
        // your own course count.
        echo '<div class="tg-layout"><div class="tg-layout__main">';

        self::renderHero();

        // WHAT TO DO NEXT COMES BEFORE WHAT THE PRODUCT IS. A new admin sees
        // their checklist and the four steps first; the feature tour, the
        // Free-against-Pro comparison and the shortcode list are folded below
        // for whoever wants them.
        Onboarding::render();
        VideoGuide::render();
        self::renderGettingStarted();

        echo '<details class="tg-fold"><summary>' . esc_html__('What Turgor Exam Engine does', 'turgor-exam-engine') . '</summary>';
        self::renderWelcome();
        echo '</details>';

        echo '<details class="tg-fold"><summary>' . esc_html__('Shortcodes and blocks', 'turgor-exam-engine') . '</summary>';
        self::renderShortcodes();
        echo '</details>';

        // THE MISSING-SNAPSHOT NOTICE LIVED HERE AND IS GONE ON PURPOSE.
        //
        // It printed a red error - "No post type snapshot was captured, so
        // these types are registered by something else" - across the top
        // of the product's front page whenever PostTypes::snapshot() was
        // empty on a site that had ever run LearnDash. the site owner, seeing it on
        // a working, fully migrated site: "REMOVE IT."
        //
        // He is right, and the reason is not that the check is wrong: it
        // is that this was the wrong page for it. A snapshot is only ever
        // captured at the moment LearnDash is deactivated, so a site that
        // migrated and cut over BEFORE that capture existed - this one -
        // is permanently in the state the notice complains about, with
        // nothing broken and nothing to do about it. An error nobody can
        // act on, on the page every admin lands on, is noise that teaches
        // people to ignore real errors.
        //
        // The underlying fact is still visible where it is actionable and
        // in context: the Tools page prints "Post types registered from
        // the snapshot: N" in its own diagnostics, which exist to be read
        // by somebody actively debugging a migration.

        // A label, because this table used to simply appear under the hero
        // with nothing saying what it counted - the page went from a
        // designed dashboard to a bare wp-list-table with no seam.
        echo '<h2 class="tg-admin__section">' . esc_html__('Content on this site', 'turgor-exam-engine') . '</h2>';

        echo '<table class="widefat striped" style="max-width:40em"><thead><tr><th>'
            . esc_html__('Content', 'turgor-exam-engine') . '</th><th>'
            . esc_html__('Posts', 'turgor-exam-engine') . '</th></tr></thead><tbody>';

        foreach (self::counts() as $type => $count) {
            printf(
                '<tr><td><a href="%s">%s</a></td><td>%d</td></tr>',
                esc_url($type === self::LEARNDASH_QUESTIONS ? Studio::url() : admin_url('edit.php?post_type=' . $type)),
                esc_html(self::types()[$type] ?? $type),
                (int) $count
            );
        }

        echo '</tbody></table>';

        // A "Tools & verification" button used to sit here. the site owner, on
        // where the console belongs: "PLACE IT IN MIGRATION MENU ONLY."
        // Only means only - a second door on the front page would put the
        // thirty-five-button console back in front of every admin who
        // never needs it, which is the thing being fixed. It now lives in
        // one place: a collapsed Advanced panel on the Migration page,
        // ImportPage::renderToolsPanel().

        echo '</div>';

        // The right-hand column: how to get going, then Pro. After the
        // main column in the markup, so a screen reader meets what the
        // plugin does before how to drive it.
        echo '<aside class="tg-layout__rail">';
        self::renderBuyCard();
        echo '</aside></div>';

        echo '</div>';
    }

    /**
     * Where the documentation link in the overview header's top-right
     * corner points - filterable for the same "generic product" reason
     * ProUpsell::upgradeUrl() is, so a reseller or a translated site can
     * point it somewhere else. Empty (from an explicit filter, never by
     * default) means "no docs link" - docsAction() below omits the button
     * entirely rather than rendering one that goes nowhere.
     */
    public static function docsUrl(string $page = ''): string
    {
        $url = (string) apply_filters('turgee_lms_docs_url', 'https://turgorlabs.com/documentation/complete-guide/');

        if ($url !== '' && $page !== '') {
            $url = trailingslashit($url) . $page . '/';
        }

        // esc_url_raw() rather than trusting the filter, same reasoning as
        // ProUpsell::upgradeUrl(): this lands in an href on an admin page.
        return $url === '' ? '' : esc_url_raw($url);
    }

    /**
     * A "Help" button for a screen's header, opening that screen's page of
     * the documentation in a new tab ('' when the docs link is turned off
     * through 'turgee_lms_docs_url').
     */
    public static function helpButton(string $page): string
    {
        $url = self::docsUrl($page);

        if ($url === '') {
            return '';
        }

        return sprintf(
            '<a class="button" href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
            esc_url($url),
            esc_html__('Help', 'turgor-exam-engine')
        );
    }

    /**
     * "Documentation" beside "Visit plugin site" under this plugin on the
     * Plugins screen, where most people look for help first.
     *
     * @param array<int|string, string> $meta
     * @return array<int|string, string>
     */
    public static function pluginRowMeta($meta, $file): array
    {
        $meta = (array) $meta;
        $url  = self::docsUrl();

        if ($url !== '' && $file === plugin_basename(TURGEE_FILE)) {
            $meta[] = sprintf(
                '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                esc_url($url),
                esc_html__('Documentation', 'turgor-exam-engine')
            );
        }

        if ($file === plugin_basename(TURGEE_FILE)) {
            $meta[] = sprintf(
                '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                esc_url(ReviewPrompt::REVIEW_URL),
                esc_html__('Rate this plugin', 'turgor-exam-engine')
            );
        }

        return $meta;
    }

    /**
     * Markup for Chrome::header()'s $actions slot on the overview page -
     * the one place on this page an admin who already knows what the
     * plugin does, and just wants to look something up, can do that
     * without scrolling past the pitch below.
     */
    private static function docsAction(): string
    {
        $url = self::docsUrl();

        if ($url === '') {
            return '';
        }

        return sprintf(
            '<a class="button" href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
            esc_url($url),
            esc_html__('Documentation', 'turgor-exam-engine')
        );
    }
}
