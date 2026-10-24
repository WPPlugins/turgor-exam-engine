<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\Capabilities;
use Turgor\LMS\Assets;
use Turgor\LMS\Render\Icon;
use Turgor\LMS\Render\Kses;
use Turgor\LMS\Render\ProUpsell;

/**
 * Where a locked Pro menu item lands.
 *
 * WHY THE LOCKED ITEMS OPEN SOMETHING AT ALL
 *
 * the site owner asked for "PRO MENUS IN LMS MENU WHICH WILL NOT OPEN NOW". They do
 * not open the FEATURE - a Free install has no Products screen to show -
 * but a menu item that does literally nothing reads as a broken plugin,
 * and it throws away the most qualified signal this plugin ever gets:
 * somebody clicked "Certificates" because they want certificates. That
 * click is the conversion moment, so it lands on a page that answers it.
 *
 * DEEP-LINKED BY FEATURE. Each locked item passes ?feature=, and the page
 * leads with the one that was clicked rather than a generic pitch. Someone
 * who clicked Reports is asking about reports; opening with certificates
 * wastes the intent.
 *
 * IT UNREGISTERS ITSELF ONCE PRO IS ACTIVE. Menu::addMenu() only adds the
 * locked items whose capability is absent, so a licensed site sees Pro's
 * real Products/Reports submenus in the same slots and never this page.
 * That check lives there rather than here because the menu is the thing
 * that must not show two entries for one feature.
 *
 * NO PRICE ON THIS PAGE, AND NO FABRICATED PROOF. Every claim below names
 * a capability Turgor Exam Engine Pro actually ships today - the same discipline
 * Menu::renderHero() follows for its stats. Pricing was a deliberate
 * decision to leave out until there is a real number; see
 * ProUpsell::upgradeUrl() for the matching "no destination yet" handling.
 */
final class UpgradePage
{
    public const SLUG = 'turgee-upgrade';

    public const CAPABILITY = 'manage_options';

    /**
     * Every locked feature, in menu order: the submenu label, the
     * capability that unlocks it, the illustration, and the pitch.
     *
     * ONE TABLE, TWO CONSUMERS. Menu::addMenu() reads it to decide which
     * locked items to register, and render() reads it to build the page.
     * A second list would drift the moment a feature moved tiers - which
     * has already happened twice in this plugin.
     *
     * @return array<string, array{label:string, capability:string, art:string, title:string, body:string, points:array<int,string>}>
     */
    public static function features(): array
    {
        return [
            'products' => [
                'label'      => __('Products', 'turgor-exam-engine'),
                'capability' => 'products',
                'art'        => 'art-selling',
                'title'      => __('Sell your courses', 'turgor-exam-engine'),
                'body'       => __(
                    'Turn any course into something people can buy, without bolting a second plugin onto your checkout.',
                    'turgor-exam-engine'
                ),
                'points'     => [
                    __('One-time purchases and subscriptions through WooCommerce', 'turgor-exam-engine'),
                    __('Bundle several courses into a single Product with its own price', 'turgor-exam-engine'),
                    __('Google Play Billing, so an Android app can sell the same course', 'turgor-exam-engine'),
                    __('Access granted and revoked automatically as orders change', 'turgor-exam-engine'),
                ],
            ],
            'reports' => [
                'label'      => __('Reports', 'turgor-exam-engine'),
                'capability' => 'reports',
                'art'        => 'art-reports',
                'title'      => __('See how your students are doing', 'turgor-exam-engine'),
                'body'       => __(
                    'Completion rates, score distribution and a per-student roster - the answers you currently have to export a database to get.',
                    'turgor-exam-engine'
                ),
                'points'     => [
                    __('Completion rate and average score for any course', 'turgor-exam-engine'),
                    __('A roster showing exactly where each student stopped', 'turgor-exam-engine'),
                    __('Time-spent and continue-learning shortcodes for the front end', 'turgor-exam-engine'),
                ],
            ],
            /*
             * EVERY POINT BELOW IS A CONTROL PRO ACTUALLY SHIPS, checked
             * against its own source rather than written as a wishlist:
             * Pro\Render\CourseRating (the star block and its form),
             * Pro\Render\ReportProblem (the lesson disclosure, and the
             * reasons Turgor Exam Engine's own quiz player asks for before drawing
             * the same control per question), Pro\Api\Handlers\Reports
             * (POST lb/v1/reports) and Pro\Admin\FeedbackPage (the queue).
             * See the note above 'addons' for why this discipline matters
             * most on the entries whose names are container words.
             */
            'feedback' => [
                'label'      => __('Feedback', 'turgor-exam-engine'),
                'capability' => 'feedback',
                'art'        => 'art-feedback',
                'title'      => __('Let students tell you what is wrong', 'turgor-exam-engine'),
                'body'       => __(
                    'Star ratings on your course pages, and a way for a student to report a broken lesson or a wrongly-marked question from exactly where they hit it.',
                    'turgor-exam-engine'
                ),
                'points'     => [
                    __('A star rating and written review on every course page', 'turgor-exam-engine'),
                    __('Only students with access can rate, and each of them rates once', 'turgor-exam-engine'),
                    __('"Report a problem" under any lesson, and on any question in a quiz review', 'turgor-exam-engine'),
                    __('A question report names the exact attempt, so you see what the student saw', 'turgor-exam-engine'),
                    __('One queue in wp-admin to work through, close, and note what you fixed', 'turgor-exam-engine'),
                ],
            ],
            'certificates' => [
                'label'      => __('Certificates', 'turgor-exam-engine'),
                'capability' => 'certificates',
                'art'        => 'art-certificate',
                'title'      => __('Give students something to keep', 'turgor-exam-engine'),
                'body'       => __(
                    'A PDF certificate issued the moment a course is completed, and emailed without anybody pressing a button.',
                    'turgor-exam-engine'
                ),
                'points'     => [
                    __('Generated automatically on course completion', 'turgor-exam-engine'),
                    __('Emailed to the student as a PDF attachment', 'turgor-exam-engine'),
                    __('Nothing to run by hand and nothing to remember', 'turgor-exam-engine'),
                ],
            ],
            /*
             * EVERY POINT BELOW IS SOMETHING PRO SHIPS TODAY, checked
             * against its own source: Pro\Addons\Exam, Pro\Addons\Dashboard
             * and Pro\Addons\QuizToolkit (their own descriptions say the
             * same), and for 'integrations' Write\WooPurchaseGrant,
             * Write\WooSubscriptionGrant, Api\PlayPurchaseVerifier and
             * Content\ElementorWidgets. "Add-ons" is a container word, and
             * the temptation with one is to fill it with things that do
             * not exist yet - a buyer forgives a short list, not a false one.
             */
            'addons' => [
                'label'      => __('Add-ons', 'turgor-exam-engine'),
                'capability' => 'addons',
                'art'        => 'art-addons',
                'title'      => __('Three add-ons built for exam sites', 'turgor-exam-engine'),
                'body'       => __(
                    'A real computer-based exam screen, a dashboard students come back to, and question import from the files you already have.',
                    'turgor-exam-engine'
                ),
                'points'     => [
                    __('Exam Mode - question palette, mark for review, sectional timers and cut-offs, partial marks for multiple choice (JEE Advanced style), English / Hindi papers, GATE calculator', 'turgor-exam-engine'),
                    __('Student Dashboard - scores over time, course progress and a study streak', 'turgor-exam-engine'),
                    __('Quiz Toolkit - import from Excel, CSV, Word and live Google Sheets', 'turgor-exam-engine'),
                ],
            ],
            'integrations' => [
                'label'      => __('Integrations', 'turgor-exam-engine'),
                'capability' => 'products',
                'art'        => 'art-selling',
                'title'      => __('Connect the tools you already use', 'turgor-exam-engine'),
                'body'       => __(
                    'Course access follows what happens in the plugins already running your site.',
                    'turgor-exam-engine'
                ),
                'points'     => [
                    __('WooCommerce - access granted and revoked as orders change', 'turgor-exam-engine'),
                    __('WooCommerce Subscriptions - access follows the subscription', 'turgor-exam-engine'),
                    __('Google Play Billing - payments made inside your Android app', 'turgor-exam-engine'),
                    __('Elementor - Certificate and My Courses Grid widgets', 'turgor-exam-engine'),
                ],
            ],
            'tools' => [
                'label'      => __('Time-savers', 'turgor-exam-engine'),
                'capability' => 'products',
                'art'        => 'art-reports',
                'title'      => __('Hours back every week', 'turgor-exam-engine'),
                'body'       => __(
                    'The jobs that take an afternoon by hand, done in a click.',
                    'turgor-exam-engine'
                ),
                'points'     => [
                    __('Duplicate a whole course, lesson or quiz as the start of the next one', 'turgor-exam-engine'),
                    __('Import students from a CSV and grant their course access in one go', 'turgor-exam-engine'),
                    __('Copy protection for lesson and quiz content', 'turgor-exam-engine'),
                    __('Moving from LearnDash: bring groups, bundles and WooCommerce products across as Products, and check paid courses moved over correctly', 'turgor-exam-engine'),
                ],
            ],
        ];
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
            'turgee-upgrade',
            Assets::url() . 'upgrade.css',
            [Chrome::HANDLE],
            Assets::version('upgrade.css')
        );
    }

    /**
     * Which feature to lead with. Read from the query string, validated
     * against features() rather than trusted - this ends up selecting an
     * array key and printing copy, and ?feature= is user input like any
     * other.
     */
    private static function requestedFeature(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only view selector, changes nothing
        $asked = isset($_GET['feature']) ? sanitize_key(wp_unslash($_GET['feature'])) : '';

        return isset(self::features()[$asked]) ? $asked : 'products';
    }

    public static function render(): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to view this page.', 'turgor-exam-engine'));
        }

        // The add-ons have their own section above; listing them again
        // among the other features would say the same thing twice.
        $features = array_diff_key(self::features(), ['addons' => true]);
        $lead     = self::requestedFeature();
        $lead     = isset($features[$lead]) ? $lead : 'products';

        echo '<div class="wrap tg-admin tg-upgrade">';

        echo wp_kses(
            Chrome::header(
                __('Turgor Exam Engine Pro', 'turgor-exam-engine'),
                'star',
                __(
                    'Everything in Turgor Exam Engine, plus the parts that turn a course library into a business.',
                    'turgor-exam-engine'
                )
            ),
            Kses::allowed()
        );

        self::renderHero();
        self::renderAddons();

        echo '<h2 class="tg-admin__section" id="tg-upgrade-more">' . esc_html__('Everything else in Pro', 'turgor-exam-engine') . '</h2>';

        self::renderLead($features[$lead]);
        self::renderOthers($features, $lead);
        self::renderCompare();
        self::renderSteps();
        self::renderFaq();
        self::renderClose();

        echo '</div>';
    }

    /**
     * The buy button, or ProUpsell's inert stand-in when the upgrade URL
     * has been filtered away - never a link to nowhere.
     */
    private static function buyButton(string $label, string $class = 'tg-upgrade__buy'): string
    {
        $url = ProUpsell::upgradeUrl();

        if ($url === '') {
            return ProUpsell::cta($label);
        }

        return sprintf(
            '<a class="%s" href="%s" target="_blank" rel="noopener noreferrer">%s &rarr;</a>',
            esc_attr($class),
            esc_url($url),
            esc_html($label)
        );
    }

    /**
     * The headline, the button, and a drawing of Exam Mode's screen -
     * the add-on an exam site is actually shopping for. The drawing is
     * markup, not a screenshot, so it never shows a student's real data.
     */
    private static function renderHero(): void
    {
        echo '<section class="tg-upgrade__hero">';

        echo '<div class="tg-upgrade__hero-text">';
        echo '<p class="tg-upgrade__eyebrow">' . esc_html__('Turgor Exam Engine Pro', 'turgor-exam-engine') . '</p>';
        echo '<h2>' . esc_html__('Run real exams.', 'turgor-exam-engine') . ' <em>' . esc_html__('Sell them.', 'turgor-exam-engine') . '</em></h2>';
        echo '<p class="tg-upgrade__hero-body">' . esc_html__(
            'Give students the exam screen they will sit on the day, show them how they are improving, and sell your courses and test series - on top of everything you have already built.',
            'turgor-exam-engine'
        ) . '</p>';

        echo wp_kses(
            '<p class="tg-upgrade__hero-cta">' . self::buyButton(__('Get Turgor Exam Engine Pro', 'turgor-exam-engine'))
                . ' <a class="tg-upgrade__ghost" href="#tg-upgrade-addons">' . esc_html__('See what is included', 'turgor-exam-engine') . '</a></p>',
            Kses::allowed()
        );

        echo '<ul class="tg-upgrade__promises">';

        foreach ([
            __('Installs alongside the free plugin', 'turgor-exam-engine'),
            __('Your courses and results stay as they are', 'turgor-exam-engine'),
            __('Works on every site you license', 'turgor-exam-engine'),
        ] as $promise) {
            echo wp_kses('<li>' . Icon::html('check', ['aria-hidden' => 'true']) . esc_html($promise) . '</li>', Kses::allowed());
        }

        echo '</ul>';
        echo '</div>';

        // Exam Mode, drawn. Status colours follow the real screen:
        // answered, not answered, marked for review, not visited.
        $states = ['a', 'a', 'n', 'a', 'm', 'a', 'a', 'v', 'a', 'n', 'm', 'a', 'v', 'v', 'a', 'v', 'v', 'v', 'v', 'v'];

        echo '<div class="tg-exam" aria-hidden="true">';
        echo '<div class="tg-exam__bar"><span>' . esc_html__('Mock Test 4 - Life Sciences', 'turgor-exam-engine') . '</span><b>01:42:15</b></div>';
        echo '<div class="tg-exam__body">';
        echo '<div class="tg-exam__q"><small>' . esc_html__('Question 5 - Section B', 'turgor-exam-engine') . '</small>';
        echo '<p>' . esc_html__('Which enzyme unwinds the DNA double helix at the replication fork?', 'turgor-exam-engine') . '</p>';
        echo '<span class="tg-exam__opt">A. ' . esc_html__('Primase', 'turgor-exam-engine') . '</span>';
        echo '<span class="tg-exam__opt is-picked">B. ' . esc_html__('Helicase', 'turgor-exam-engine') . '</span>';
        echo '<span class="tg-exam__opt">C. ' . esc_html__('Ligase', 'turgor-exam-engine') . '</span>';
        echo '<div class="tg-exam__actions"><span>' . esc_html__('Mark for review', 'turgor-exam-engine') . '</span><span class="is-next">' . esc_html__('Save & next', 'turgor-exam-engine') . '</span></div>';
        echo '</div>';
        echo '<div class="tg-exam__palette">';

        foreach ($states as $index => $state) {
            printf('<span class="is-%s%s">%d</span>', esc_attr($state), $index === 4 ? ' is-current' : '', (int) $index + 1);
        }

        echo '</div></div></div>';

        echo '</section>';
    }

    /**
     * The three add-ons, each as a full card - they are what an exam site
     * is buying, so they get the most room on the page.
     */
    private static function renderAddons(): void
    {
        $addons = [
            [
                'icon'   => 'play',
                'name'   => __('Exam Mode', 'turgor-exam-engine'),
                'line'   => __('The exam screen they will sit on the day.', 'turgor-exam-engine'),
                'points' => [
                    __('Question palette with answered, marked and skipped at a glance', 'turgor-exam-engine'),
                    __('Countdown timer and mark-for-review', 'turgor-exam-engine'),
                    __('Sections, each with its own negative marking', 'turgor-exam-engine'),
                    __('Answer-by-answer analysis after submitting', 'turgor-exam-engine'),
                    __('Built from your existing question banks', 'turgor-exam-engine'),
                ],
            ],
            [
                'icon'   => 'dashboard',
                'name'   => __('Student Dashboard', 'turgor-exam-engine'),
                'line'   => __('A reason to come back tomorrow.', 'turgor-exam-engine'),
                'points' => [
                    __('Scores over time, so progress is visible', 'turgor-exam-engine'),
                    __('How each course is going', 'turgor-exam-engine'),
                    __('A study streak', 'turgor-exam-engine'),
                    __('Question-by-question review of any attempt', 'turgor-exam-engine'),
                ],
            ],
            [
                'icon'   => 'chart-bar',
                'name'   => __('Quiz Toolkit', 'turgor-exam-engine'),
                'line'   => __('Your question bank in, in minutes.', 'turgor-exam-engine'),
                'points' => [
                    __('Import and export Excel and CSV files', 'turgor-exam-engine'),
                    __('Import questions straight from Word documents', 'turgor-exam-engine'),
                    __('Sync live from a Google Sheet, on a schedule', 'turgor-exam-engine'),
                    __('Checked as it imports, so a bad row is reported, not saved', 'turgor-exam-engine'),
                ],
            ],
        ];

        echo '<h2 class="tg-admin__section" id="tg-upgrade-addons">' . esc_html__('Three add-ons built for exam sites', 'turgor-exam-engine') . '</h2>';

        echo '<div class="tg-upgrade__addons">';

        foreach ($addons as $addon) {
            $items = '';

            foreach ($addon['points'] as $point) {
                $items .= '<li>' . Icon::html('check', ['aria-hidden' => 'true']) . esc_html($point) . '</li>';
            }

            echo wp_kses(
                sprintf(
                    '<div class="tg-upgrade__addon"><span class="tg-upgrade__addon-icon">%s</span><em>%s</em><h3>%s</h3><p>%s</p><ul>%s</ul></div>',
                    Icon::html($addon['icon'], ['aria-hidden' => 'true']),
                    esc_html__('Add-on', 'turgor-exam-engine'),
                    esc_html($addon['name']),
                    esc_html($addon['line']),
                    $items
                ),
                Kses::allowed()
            );
        }

        echo '</div>';
    }

    /**
     * @param array{art:string, title:string, body:string, points:array<int,string>} $feature
     */
    private static function renderLead(array $feature): void
    {
        echo '<div class="tg-tile tg-upgrade__lead">';

        echo '<div class="tg-upgrade__lead-text">';
        printf('<h2>%s</h2>', esc_html($feature['title']));
        printf('<p class="tg-upgrade__lead-body">%s</p>', esc_html($feature['body']));

        echo '<ul class="tg-upgrade__points">';

        foreach ($feature['points'] as $point) {
            echo wp_kses(
                sprintf(
                    '<li>%s<span>%s</span></li>',
                    Icon::html('check', ['aria-hidden' => 'true']),
                    esc_html($point)
                ),
                Kses::allowed()
            );
        }

        echo '</ul>';

        echo wp_kses(sprintf('<div class="tg-upgrade__cta">%s</div>', self::buyButton(__('Get Turgor Exam Engine Pro', 'turgor-exam-engine'))), Kses::allowed());

        echo '</div>';

        echo wp_kses(
            sprintf(
                '<div class="tg-upgrade__art">%s</div>',
                Icon::html($feature['art'], ['aria-hidden' => 'true'])
            ),
            Kses::allowed()
        );

        echo '</div>';
    }

    /**
     * The features the visitor did NOT click, as smaller cards with their
     * points - present because somebody who came for certificates should
     * still learn that selling and reporting exist.
     *
     * @param array<string, array{label:string, art:string, title:string, body:string, points:array<int,string>}> $features
     */
    private static function renderOthers(array $features, string $lead): void
    {
        $others = array_diff_key($features, [$lead => true]);

        if ($others === []) {
            return;
        }

        echo '<div class="tg-upgrade__others">';

        foreach ($others as $key => $feature) {
            $items = '';

            foreach (array_slice($feature['points'], 0, 3) as $point) {
                $items .= '<li>' . esc_html($point) . '</li>';
            }

            echo wp_kses(
                sprintf(
                    '<a class="tg-upgrade__other" href="%s"><span class="tg-upgrade__other-art">%s</span><h3>%s</h3><p>%s</p><ul>%s</ul></a>',
                    esc_url(admin_url('admin.php?page=' . self::SLUG . '&feature=' . $key)),
                    Icon::html($feature['art'], ['aria-hidden' => 'true']),
                    esc_html($feature['title']),
                    esc_html($feature['body']),
                    $items
                ),
                Kses::allowed()
            );
        }

        echo '</div>';
    }

    /**
     * Free against Pro, row by row. Every row is something the plugin does
     * today - the free column from this plugin, the Pro column from the
     * features above - so the table can be trusted at a glance. Included or
     * not is said in words as well as by the mark, for screen readers.
     */
    private static function renderCompare(): void
    {
        $rows = [
            [__('Courses, lessons and quizzes with the course builder', 'turgor-exam-engine'), true, true],
            [__('Eight question types, negative marking, sections and retake limits', 'turgor-exam-engine'), true, true],
            [__('Question bank, Results screen and essay marking', 'turgor-exam-engine'), true, true],
            [__('Drip content, assignments and lesson discussions', 'turgor-exam-engine'), true, true],
            [__('Open and free-enrollment courses', 'turgor-exam-engine'), true, true],
            [__('LearnDash import with verification', 'turgor-exam-engine'), true, true],
            [__('Exam Mode: question palette, section timers, partial marks', 'turgor-exam-engine'), false, true],
            [__('Student Dashboard and study streak', 'turgor-exam-engine'), false, true],
            [__('Import questions from Excel, CSV, Word and Google Sheets', 'turgor-exam-engine'), false, true],
            [__('Sell courses: WooCommerce, subscriptions, Google Play Billing', 'turgor-exam-engine'), false, true],
            [__('Course reports and rosters', 'turgor-exam-engine'), false, true],
            [__('Certificates issued on completion', 'turgor-exam-engine'), false, true],
            [__('Course ratings and "report a problem"', 'turgor-exam-engine'), false, true],
            [__('Copy protection, course duplication, CSV student import', 'turgor-exam-engine'), false, true],
        ];

        $mark = static fn (bool $yes): string => $yes
            ? '<span aria-hidden="true">&#10003;</span><span class="screen-reader-text">' . esc_html__('Included', 'turgor-exam-engine') . '</span>'
            : '<span aria-hidden="true">&mdash;</span><span class="screen-reader-text">' . esc_html__('Not included', 'turgor-exam-engine') . '</span>';

        echo '<h2 class="tg-admin__section">' . esc_html__('Free and Pro, side by side', 'turgor-exam-engine') . '</h2>';
        echo '<div class="tg-upgrade__compare-wrap"><table class="tg-upgrade__compare"><thead><tr>';
        echo '<th scope="col">' . esc_html__('What you get', 'turgor-exam-engine') . '</th>';
        echo '<th scope="col">' . esc_html__('Free', 'turgor-exam-engine') . '</th>';
        echo '<th scope="col">' . esc_html__('Pro', 'turgor-exam-engine') . '</th>';
        echo '</tr></thead><tbody>';

        foreach ($rows as [$label, $free, $pro]) {
            echo wp_kses(
                '<tr><th scope="row">' . esc_html($label) . '</th><td>' . $mark($free) . '</td><td>' . $mark($pro) . '</td></tr>',
                ['tr' => [], 'th' => ['scope' => true], 'td' => [], 'span' => ['aria-hidden' => true, 'class' => true]]
            );
        }

        echo '</tbody></table></div>';
    }

    /**
     * The questions someone asks before buying, answered only with what is
     * already true of the plugin. Price, refund terms and licence details are
     * not here on purpose - they change, and the sales page on turgorlabs.com
     * is the one place they are kept.
     */
    private static function renderFaq(): void
    {
        $questions = [
            [
                __('Do I have to rebuild my courses?', 'turgor-exam-engine'),
                __('No. Pro installs next to this plugin and uses the same courses, quizzes, students and results.', 'turgor-exam-engine'),
            ],
            [
                __('Is the free plugin a trial?', 'turgor-exam-engine'),
                __('No. It is complete on its own and does not expire. Pro adds features; it does not unlock the ones you already have.', 'turgor-exam-engine'),
            ],
            [
                __('What happens to my content if I stop using Pro?', 'turgor-exam-engine'),
                __('Your courses, students and progress stay where they are. Only the Pro features switch off.', 'turgor-exam-engine'),
            ],
            [
                __('Where do I ask a question before buying?', 'turgor-exam-engine'),
                __('On turgorlabs.com, where Pro is sold and supported.', 'turgor-exam-engine'),
            ],
        ];

        echo '<h2 class="tg-admin__section">' . esc_html__('Questions people ask', 'turgor-exam-engine') . '</h2>';
        echo '<div class="tg-upgrade__faq">';

        foreach ($questions as [$question, $answer]) {
            printf(
                '<details><summary>%s</summary><p>%s</p></details>',
                esc_html($question),
                esc_html($answer)
            );
        }

        echo '</div>';
    }

    private static function renderSteps(): void
    {
        $steps = [
            [__('Get Pro', 'turgor-exam-engine'), __('From turgorlabs.com, for the sites you run.', 'turgor-exam-engine')],
            [__('Upload and activate', 'turgor-exam-engine'), __('Next to this plugin, from Plugins > Add New.', 'turgor-exam-engine')],
            [__('Start using it', 'turgor-exam-engine'), __('The add-ons switch on by themselves. Everything you built stays exactly as it is.', 'turgor-exam-engine')],
        ];

        echo '<h2 class="tg-admin__section">' . esc_html__('Up and running in three steps', 'turgor-exam-engine') . '</h2>';
        echo '<ol class="tg-upgrade__steps">';

        foreach ($steps as $index => [$title, $text]) {
            printf('<li><span>%d</span><strong>%s</strong><p>%s</p></li>', (int) $index + 1, esc_html($title), esc_html($text));
        }

        echo '</ol>';
    }

    private static function renderClose(): void
    {
        echo '<div class="tg-upgrade__close">';

        echo wp_kses(
            sprintf(
                '<h2>%s</h2><p>%s</p>%s',
                esc_html__('Ready when you are', 'turgor-exam-engine'),
                esc_html__(
                    'Turgor Exam Engine Pro installs alongside this plugin. Your courses, students and progress stay exactly where they are - nothing is migrated and nothing is switched off if you stop.',
                    'turgor-exam-engine'
                ),
                self::buyButton(__('Get Turgor Exam Engine Pro', 'turgor-exam-engine'))
            ),
            Kses::allowed()
        );

        echo '</div>';
    }

    /**
     * Whether any locked item should exist at all - false once every Pro
     * feature this page pitches is already unlocked, so a fully licensed
     * site has no upgrade page in its menu.
     */
    public static function hasAnythingLocked(): bool
    {
        foreach (self::features() as $feature) {
            if (! Capabilities::has($feature['capability'])) {
                return true;
            }
        }

        return false;
    }
}
