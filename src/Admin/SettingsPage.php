<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\FreeCourseAccess;
use Turgor\LMS\Assets;
use Turgor\LMS\Access\SharedContent;
use Turgor\LMS\Api\Handlers\CataloguePreview;
use Turgor\LMS\Auth\Landing;
use Turgor\LMS\Auth\Signup;
use Turgor\LMS\Auth\StudentPages;
use Turgor\LMS\Content\Brand;
use Turgor\LMS\Content\LessonComments;
use Turgor\LMS\Content\LessonVideoDisplay;
use Turgor\LMS\Content\SignIn;
use Turgor\LMS\Render\Kses;
use Turgor\LMS\Schema\DataRemoval;
use Turgor\LMS\Write\CompletionRules;
use Turgor\LMS\Write\Notifications;
use Throwable;

/**
 * One page for the switches an admin comes back to - as opposed to Tools (a
 * diagnostic console visited during migration) and Import (a wizard walked
 * through once). the site owner: "create a setting menu and put different settings
 * under them in a nice modern ui and button."
 *
 * EVERY TOGGLE IS ITS OWN SINGLE-CLICK FORM, not a checkbox behind one
 * shared Save button - the same reasoning ToolsPage::toggleRoute()'s own
 * docblock gives for one-button-one-change: there is no unsaved state for a
 * page reload to silently discard, and a screenshot of the page always
 * matches what is actually configured.
 *
 * THE WORKER METHODS ARE NOT HERE. CompletionRules::setQuizGate() stays
 * exactly where it already is, tested - this only calls it.
 *
 * PLAY BILLING MOVED TO TURGOR LMS PRO - same 'turgee_lms_play_billing_settings_ui'
 * action and 'turgee_lms_play_billing_action_*' filters ImportPage's own "Go
 * live" step uses, so a Free-only install shows "Requires Turgor Exam Engine Pro"
 * here instead of a fatal. See renderPlayBilling() and requirePro().
 *
 * SHARES SetupPage::NONCE_ACTION rather than inventing a second nonce
 * domain: Turgor Exam Engine Pro's own Play Billing forms are rendered inline on
 * this page (via the action above) and post back into this page's own
 * maybeHandleAction(), so using a different nonce for its OWN toggles would
 * mean checking two different nonce actions depending which form on this
 * one page was submitted. Pro's PlayBillingSettings::NONCE_ACTION is the
 * same string, kept in sync by hand rather than a shared constant, since
 * Free must never import a Pro class.
 */
final class SettingsPage
{
    private const SLUG       = 'turgee-settings';
    private const CAPABILITY = 'manage_options';

    public static function slug(): string
    {
        return self::SLUG;
    }

    public static function boot(): void
    {
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_filter('plugin_action_links_' . plugin_basename(TURGEE_FILE), [self::class, 'actionLinks']);
    }

    /**
     * "Settings" next to Deactivate on the Plugins screen, where most
     * plugins put a shortcut to their own settings.
     *
     * @param array<int|string, string> $links
     * @return array<int|string, string>
     */
    public static function actionLinks(array $links): array
    {
        if (! current_user_can('manage_options')) {
            return $links;
        }

        return [
            'settings' => sprintf(
                '<a href="%s">%s</a>',
                esc_url(admin_url('admin.php?page=' . self::SLUG)),
                esc_html__('Settings', 'turgor-exam-engine')
            ),
        ] + $links;
    }

    public static function enqueue(string $hook): void
    {
        if (strpos($hook, self::SLUG) === false) {
            return;
        }

        Chrome::enqueue();

        wp_enqueue_style(
            'turgee-settings',
            Assets::url() . 'settings.css',
            [Chrome::HANDLE],
            Assets::version('settings.css')
        );
    }

    public static function render(): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to view this page.', 'turgor-exam-engine'));
        }

        $notice = self::maybeHandleAction();

        echo '<div class="wrap tg-admin tg-settings">';

        echo wp_kses(
            Chrome::header(
                __('Settings', 'turgor-exam-engine'),
                'gear',
                __(
                    'Sitewide behaviour for course completion, free courses, sign-in links and student email. Every switch here takes effect the moment you click it.',
                    'turgor-exam-engine'
                )
            ),
            Kses::allowed()
        );

        if ($notice !== '') {
            echo wp_kses($notice, Kses::allowed());
        }

        // A grid, not a stack - see settings.css's .tg-settings__cards for
        // why a single narrow column was the wrong shape for a page of
        // one-switch cards.
        echo '<div class="tg-settings__cards">';

        self::renderBrand();
        self::renderContentProtection();
        self::renderCourseCompletion();
        self::renderFreeCourses();
        self::renderLessonComments();
        self::renderLessonVideos();
        self::renderSignup();
        self::renderInstructorsShare();
        self::renderStudentPages();
        self::renderSignInLink();
        self::renderLoginButton();
        self::renderNotifications();
        self::renderEnrollmentNotification();
        self::renderPlayBilling();
        self::renderAppPreview();
        self::renderDeleteData();

        echo '</div>';

        echo '</div>';
    }

    private static function maybeHandleAction(): string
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

        $known = [
            'brand-color', 'brand-font', 'content-protection', 'quiz-gate', 'free-auto-enroll', 'allow-signup', 'instructors-share', 'sign-in-link', 'student-pages', 'play-settings', 'play-link',
            'notify-quiz-passed', 'notify-quiz-failed',
            'notify-template-quiz-passed', 'notify-template-quiz-failed',
            'notify-enrollment', 'notify-template-enrollment',
            'notify-course-completed', 'notify-template-course-completed',
            'notify-assignment-graded', 'notify-template-assignment-graded',
            'lesson-comments',
            'lesson-videos-website', 'lesson-videos-app', 'lesson-videos-below-text',
            'app-preview',
            'delete-data',
        ];

        if (! in_array($action, $known, true)) {
            return '';
        }

        // Every field any of the forms on this page posts, read and
        // sanitized once here, after the nonce and capability checks above.
        $enabled = isset($_POST['turgee_enabled']) && sanitize_key(wp_unslash($_POST['turgee_enabled'])) === '1';
        $text    = static fn (string $key): string => isset($_POST[$key])
            ? sanitize_text_field(wp_unslash($_POST[$key]))
            : '';

        try {
            $output = match ($action) {
                // Content protection is a Turgor Exam Engine Pro feature; Pro
                // answers this filter, and null means Pro is not active.
                'content-protection' => self::requirePro(apply_filters(
                    'turgee_lms_content_protection_action',
                    null,
                    $enabled
                )),
                'brand-color'         => self::saveBrand($text('turgee_brand_color'), isset($_POST['turgee_brand_reset'])),
                'brand-font'          => self::saveBrandFont($text('turgee_brand_font'), isset($_POST['turgee_brand_font_reset'])),
                'quiz-gate'           => self::toggleQuizGate($enabled),
                'free-auto-enroll'    => self::toggleFreeAutoEnroll($enabled),
                'allow-signup'        => self::toggleSignup($enabled),
                'instructors-share'   => self::toggleInstructorsShare($enabled),
                'delete-data'         => self::toggleDeleteData($enabled),
                'lesson-comments'     => self::toggleLessonComments($enabled),
                'lesson-videos-website' => self::toggleLessonVideosOnWebsite($enabled),
                'lesson-videos-app'   => self::toggleLessonVideosInApp($enabled),
                'lesson-videos-below-text' => self::toggleLessonVideosBelowText($enabled),
                'app-preview'         => self::toggleAppPreview($enabled),
                'sign-in-link'        => self::saveSignInLink($text('turgee_sign_in_url'), $text('turgee_sign_in_class')),
                'student-pages'       => self::saveStudentPages(
                    isset($_POST['turgee_dashboard_page']) ? absint($_POST['turgee_dashboard_page']) : 0,
                    sanitize_key($text('turgee_after_login')),
                    sanitize_key($text('turgee_after_logout')),
                    $text('turgee_account_menu_location')
                ),
                // Play Billing moved to Turgor Exam Engine Pro - see the matching
                // 'turgee_lms_play_billing_settings_ui' hook in renderPlayBilling().
                // Pro's own bootstrap filters these to the real result;
                // null means Pro is not active.
                'play-settings' => self::requirePro(apply_filters(
                    'turgee_lms_play_billing_action_play-settings',
                    null,
                    $text('turgee_play_package_name'),
                    $text('turgee_play_key_file')
                )),
                'play-link' => self::requirePro(apply_filters(
                    'turgee_lms_play_billing_action_play-link',
                    null,
                    isset($_POST['turgee_play_group']) ? absint($_POST['turgee_play_group']) : 0,
                    $text('turgee_play_sku')
                )),
                'notify-quiz-passed' => self::toggleNotification('quiz_passed', $enabled),
                'notify-quiz-failed' => self::toggleNotification('quiz_failed', $enabled),
                'notify-template-quiz-passed' => self::saveNotificationTemplate('quiz_passed', $text('turgee_subject'), self::textarea('turgee_body')),
                'notify-template-quiz-failed' => self::saveNotificationTemplate('quiz_failed', $text('turgee_subject'), self::textarea('turgee_body')),
                'notify-enrollment' => self::toggleNotification('enrollment_granted', $enabled),
                'notify-template-enrollment' => self::saveNotificationTemplate('enrollment_granted', $text('turgee_subject'), self::textarea('turgee_body')),
                'notify-assignment-graded' => self::toggleNotification('assignment_graded', $enabled),
                'notify-template-assignment-graded' => self::saveNotificationTemplate('assignment_graded', $text('turgee_subject'), self::textarea('turgee_body')),
                'notify-course-completed' => self::toggleNotification('course_completed', $enabled),
                'notify-template-course-completed' => self::saveNotificationTemplate('course_completed', $text('turgee_subject'), self::textarea('turgee_body')),
            };
        } catch (Throwable $e) {
            return '<div class="notice notice-error"><p>' . esc_html($e->getMessage()) . '</p></div>';
        }

        return '<div class="notice notice-success"><p>' . esc_html($output) . '</p></div>';
    }

    private static function saveBrand(string $color, bool $reset): string
    {
        if ($reset || Brand::normalise($color) === null) {
            Brand::save('');

            return $reset
                ? __('Brand colour cleared. Student pages follow your theme again.', 'turgor-exam-engine')
                : __('That is not a valid colour, so the brand colour was cleared. Student pages follow your theme.', 'turgor-exam-engine');
        }

        Brand::save($color);

        return __('Brand colour saved. Every student page now uses it.', 'turgor-exam-engine');
    }

    private static function saveBrandFont(string $font, bool $reset): string
    {
        if ($reset || trim($font) === '') {
            Brand::saveFont('');

            return __('Font cleared. Student pages follow your theme again.', 'turgor-exam-engine');
        }

        if (! Brand::saveFont($font)) {
            return __('That font list was not saved: use family names separated by commas, without quotes, for example "Inter, Arial, sans-serif". Student pages follow your theme.', 'turgor-exam-engine');
        }

        return __('Font saved. Every student page now uses it.', 'turgor-exam-engine');
    }

    /**
     * The colour behind every button, progress bar and highlight a student
     * sees. Blank follows the theme.
     */
    private static function renderBrand(): void
    {
        $saved   = (string) get_option(Brand::OPTION, '');
        $current = Brand::normalise($saved) ?? '';
        $preview = $current !== ''
            ? sprintf('--tg-brand:%1$s;--tg-brand-contrast:%2$s;', $current, Brand::contrastOn($current))
            : '';

        echo '<section class="tg-tile tg-settings__card">';
        echo '<h2>' . esc_html__('Brand colour and font', 'turgor-exam-engine') . '</h2>';
        echo '<p class="description">' . esc_html__(
            'The colour of buttons, progress bars, selected answers and highlights on every student-facing page: courses, lessons, quizzes, the profile and the catalog. Leave it unset to follow your theme. The text on top of the colour switches between white and dark automatically so it stays readable.',
            'turgor-exam-engine'
        ) . '</p>';
        echo '<form method="post">';
        wp_nonce_field(SetupPage::NONCE_ACTION);
        echo '<input type="hidden" name="turgee_action" value="brand-color">';
        printf(
            '<p><label>%s<br><input type="color" name="turgee_brand_color" value="%s"></label> <code>%s</code></p>',
            esc_html__('Colour', 'turgor-exam-engine'),
            esc_attr($current !== '' ? $current : '#2563eb'),
            esc_html($current !== '' ? $current : __('theme colour', 'turgor-exam-engine'))
        );
        echo '<p><button type="submit" class="button button-primary">' . esc_html__('Save brand colour', 'turgor-exam-engine') . '</button> ';
        echo '<button type="submit" name="turgee_brand_reset" value="1" class="button">' . esc_html__('Use theme colour', 'turgor-exam-engine') . '</button></p>';
        echo '</form>';

        // The font, in its own form so saving one never clears the other.
        $font = Brand::normaliseFont((string) get_option(Brand::FONT_OPTION, '')) ?? '';

        echo '<form method="post">';
        wp_nonce_field(SetupPage::NONCE_ACTION);
        echo '<input type="hidden" name="turgee_action" value="brand-font">';
        printf(
            '<p><label>%1$s<br><input type="text" class="regular-text" name="turgee_brand_font" value="%2$s" placeholder="%3$s"></label></p>',
            esc_html__('Font (optional)', 'turgor-exam-engine'),
            esc_attr($font),
            esc_attr__('Blank follows your theme', 'turgor-exam-engine')
        );
        echo '<p class="description">' . esc_html__(
            'Font family names separated by commas, for example "Inter, Arial, sans-serif". The font must already be loaded by your theme or a font plugin; this only tells the course, lesson, quiz and profile screens to use it.',
            'turgor-exam-engine'
        ) . '</p>';
        echo '<p><button type="submit" class="button button-primary">' . esc_html__('Save font', 'turgor-exam-engine') . '</button> ';
        echo '<button type="submit" name="turgee_brand_font_reset" value="1" class="button">' . esc_html__('Use theme font', 'turgor-exam-engine') . '</button></p>';
        echo '</form>';

        // What students will see, drawn with the saved colour.
        if ($current !== '') {
            printf(
                '<div class="tg-settings__brand-preview" style="%s">'
                . '<span class="tg-settings__brand-button">%s</span>'
                . '<span class="tg-settings__brand-bar"><span></span></span>'
                . '<span class="tg-settings__brand-chip">%s</span></div>',
                esc_attr($preview),
                esc_html__('Start course', 'turgor-exam-engine'),
                esc_html__('In progress', 'turgor-exam-engine')
            );
        }

        echo '</section>';
    }

    private static function saveStudentPages(int $page, string $afterLogin, string $afterLogout, string $menu): string
    {
        StudentPages::save($page, $afterLogin, $afterLogout, $menu);

        return __('Student pages saved.', 'turgor-exam-engine');
    }

    /**
     * See Auth\StudentPages: the student's My courses page, where signing in
     * and out lands, and the optional My courses / Sign in menu link.
     */
    private static function renderStudentPages(): void
    {
        echo '<section class="tg-tile tg-settings__card">';
        echo '<h2>' . esc_html__('Student pages', 'turgor-exam-engine') . '</h2>';
        echo '<p class="description">' . esc_html__(
            'The My courses page is the home page for each student: their courses with a Continue link, then their quiz results. Students who sign in from the Sign in page itself, or from the WordPress login, land there instead of a dead end, and every My courses link points to it. Staff who can edit posts are not redirected.',
            'turgor-exam-engine'
        ) . '</p>';
        echo '<form method="post">';
        wp_nonce_field(SetupPage::NONCE_ACTION);
        echo '<input type="hidden" name="turgee_action" value="student-pages">';

        $pageOptions = ['0' => __('Automatic (the My account page from Setup)', 'turgor-exam-engine')];

        foreach (get_pages(['post_status' => 'publish', 'sort_column' => 'post_title']) as $page) {
            $pageOptions[(string) $page->ID] = $page->post_title !== '' ? $page->post_title : '#' . $page->ID;
        }

        self::select('turgee_dashboard_page', __('My courses page', 'turgor-exam-engine'), $pageOptions, (string) (int) get_option(StudentPages::DASHBOARD_OPTION, 0));

        $home = StudentPages::dashboardUrl();

        if ($home !== null && $home !== StudentPages::ownPageUrl()) {
            echo '<p class="description">' . esc_html(sprintf(
                /* translators: %s: page address */
                __('Another plugin (such as the Pro Student Dashboard) has set the student home page to %s. Sign-in and the My courses links go there; the page above is used if that plugin is turned off.', 'turgor-exam-engine'),
                $home
            )) . '</p>';
        }

        if ($home === null) {
            echo '<p class="description">' . esc_html__('No My courses page yet: choose a page carrying the Profile block or [turgee_profile], or create the standard pages on the Setup screen. Until then sign-in works as before.', 'turgor-exam-engine') . '</p>';
        }

        self::select('turgee_after_login', __('After signing in, students go to', 'turgor-exam-engine'), [
            Landing::AFTER_LOGIN_RETURN    => __('The page they came from (My courses if none)', 'turgor-exam-engine'),
            Landing::AFTER_LOGIN_DASHBOARD => __('Always the My courses page', 'turgor-exam-engine'),
        ], StudentPages::afterLoginMode());

        self::select('turgee_after_logout', __('After signing out, go to', 'turgor-exam-engine'), [
            Landing::AFTER_LOGOUT_CURRENT => __('The page they were on (a lesson or quiz goes to its course page)', 'turgor-exam-engine'),
            Landing::AFTER_LOGOUT_HOME    => __('The home page', 'turgor-exam-engine'),
            Landing::AFTER_LOGOUT_SIGN_IN => __('The Sign in page', 'turgor-exam-engine'),
        ], StudentPages::afterLogoutMode());

        $menus = ['' => __('Do not add a link', 'turgor-exam-engine')] + array_map('strval', (array) get_registered_nav_menus());

        self::select('turgee_account_menu_location', __('Add "Sign in" / "My courses" to this menu', 'turgor-exam-engine'), $menus, StudentPages::menuLocation());

        echo '<p><button type="submit" class="button">' . esc_html__('Save student pages', 'turgor-exam-engine') . '</button></p>';
        echo '</form>';
        echo '</section>';
    }

    /**
     * @param array<string, string> $options value => label
     */
    private static function select(string $name, string $label, array $options, string $selected): void
    {
        echo '<p><label>' . esc_html($label) . '<br><select name="' . esc_attr($name) . '">';

        foreach ($options as $value => $text) {
            printf(
                '<option value="%s"%s>%s</option>',
                esc_attr((string) $value),
                selected((string) $value, $selected, false),
                esc_html($text)
            );
        }

        echo '</select></label></p>';
    }

    private static function saveSignInLink(string $url, string $class): string
    {
        SignIn::save($url, $class);

        return __('Sign-in link saved.', 'turgor-exam-engine');
    }

    /**
     * How to put a Sign in / Create account button or popup trigger on the
     * site - the part a site owner cannot guess from the "Sign-in link" card.
     */
    private static function renderLoginButton(): void
    {
        echo '<section class="tg-tile tg-settings__card">';
        echo '<h2>' . esc_html__('Sign in button and popup', 'turgor-exam-engine') . '</h2>';
        echo '<p class="description">' . esc_html__(
            'The Sign in links on course, lesson and quiz pages already open the sign-in popup. To add your own button anywhere - a page, the header or a menu - use any of these. The shortcode opens the popup and, if JavaScript is off, falls back to a link to the sign-in page. The #turgor-login and #turgor-signup addresses have no fallback: they only work while the popup is on and JavaScript is enabled (the popup is on while you have not set your own sign-in page address above).',
            'turgor-exam-engine'
        ) . '</p>';
        echo '<ul class="ul-disc">';

        $items = [
            /* translators: 1: shortcode, 2: shortcode */
            sprintf(__('Shortcode: put %1$s in a page, widget or Shortcode block. For a Create account button use %2$s. Signed-in visitors see a Sign out link instead (add logout="no" to hide it). Add account="yes" to show a My courses link next to Sign out. Other options: label, class, redirect.', 'turgor-exam-engine'), '<code>[turgee_login_button]</code>', '<code>[turgee_login_button view="signup"]</code>'),
            /* translators: 1: address, 2: address */
            sprintf(__('Menu (Appearance → Menus, or the Navigation block): add a Custom link with the address %1$s (or %2$s for Create account) and the text "Sign in". It does nothing without the popup.', 'turgor-exam-engine'), '<code>#turgor-login</code>', '<code>#turgor-signup</code>'),
            /* translators: %s: CSS class */
            sprintf(__('Any button or link (Elementor, a Button block, your theme): give it the CSS class %s, or set its link to one of the addresses above (both need the popup).', 'turgor-exam-engine'), '<code>tg-auth-open</code>'),
            /* translators: 1: address */
            sprintf(__('A link that opens the popup when someone arrives, for emails and social posts: add %1$s to the end of any page address. It needs the popup, and the address is removed once the popup opens.', 'turgor-exam-engine'), '<code>#turgor-login</code>'),
        ];

        foreach ($items as $item) {
            echo '<li>' . wp_kses($item, ['code' => []]) . '</li>';
        }

        echo '</ul></section>';
    }

    /**
     * See Content\SignIn: Turgor has no login system of its own, so where
     * its Sign in buttons go is the site's choice, not wp-login.php.
     */
    private static function renderSignInLink(): void
    {
        echo '<section class="tg-tile tg-settings__card">';
        echo '<h2>' . esc_html__('Sign-in link', 'turgor-exam-engine') . '</h2>';
        echo '<p class="description">' . esc_html__(
            'Where the Sign in buttons on course, lesson and quiz pages send visitors. Leave the address blank to use the Turgor login page (the page carrying [turgee_login]) if you have one, otherwise the WordPress login. If you use a login plugin or your own login page, enter its address - the page to return to is added as redirect_to, or put {return} where your login system expects it. If your login plugin opens a popup from a CSS class, enter that class too; the address stays as a fallback.',
            'turgor-exam-engine'
        ) . '</p>';
        echo '<form method="post">';
        wp_nonce_field(SetupPage::NONCE_ACTION);
        echo '<input type="hidden" name="turgee_action" value="sign-in-link">';
        printf(
            '<p><label>%s<br><input type="text" name="turgee_sign_in_url" value="%s" class="large-text" placeholder="%s"></label></p>',
            esc_html__('Sign-in page address', 'turgor-exam-engine'),
            esc_attr(SignIn::configuredUrl()),
            esc_attr(wp_login_url())
        );
        printf(
            '<p><label>%s<br><input type="text" name="turgee_sign_in_class" value="%s" class="regular-text"></label></p>',
            esc_html__('Extra CSS class (optional, for popup login plugins)', 'turgor-exam-engine'),
            esc_attr(SignIn::configuredClass())
        );
        echo '<p><button type="submit" class="button">' . esc_html__('Save sign-in link', 'turgor-exam-engine') . '</button></p>';
        echo '</form>';
        echo '</section>';
    }

    private static function toggleFreeAutoEnroll(bool $enabled): string
    {
        FreeCourseAccess::setEnabled($enabled);

        return $enabled
            ? __(
                'Free courses now open for any signed-in student, with no Enroll click. Their enrolment is recorded the first time they open a lesson or quiz.',
                'turgor-exam-engine'
            )
            : __('Free courses are back to needing an Enroll click.', 'turgor-exam-engine');
    }

    /**
     * See FreeCourseAccess for why this exists: an app with no Enroll button
     * of its own could otherwise only show a free course as free by making
     * it Open, which also drops the sign-in on the website.
     */
    private static function renderFreeCourses(): void
    {
        echo '<section class="tg-tile tg-settings__card">';
        echo '<h2>' . esc_html__('Free courses', 'turgor-exam-engine') . '</h2>';
        echo '<p class="description">' . esc_html__(
            'Let any signed-in student open a course set to Restricted + Free straight away, on the website and in the app, without clicking Enroll. The enrolment is recorded the first time they open a lesson or quiz. Off by default: normally a free course asks the student to enrol. Visitors who are not signed in are still asked to sign in.',
            'turgor-exam-engine'
        ) . '</p>';
        self::toggleForm('free-auto-enroll', FreeCourseAccess::enabled());
        echo '</section>';
    }

    private static function toggleLessonComments(bool $enabled): string
    {
        LessonComments::setEnabled($enabled);

        return $enabled
            ? __('Students can now discuss each lesson and sub-lesson they have access to.', 'turgor-exam-engine')
            : __('Lesson discussions are turned off.', 'turgor-exam-engine');
    }

    private static function renderLessonComments(): void
    {
        echo '<section class="tg-tile tg-settings__card">';
        echo '<h2>' . esc_html__('Lesson discussions', 'turgor-exam-engine') . '</h2>';
        echo '<p class="description">' . esc_html__(
            'Let students comment under each lesson and sub-lesson. These are ordinary WordPress comments, so your moderation and spam settings apply. Only someone who can open the lesson can read or write in its discussion. Needs a theme that shows comments on lessons. Off by default.',
            'turgor-exam-engine'
        ) . '</p>';
        self::toggleForm('lesson-comments', LessonComments::enabled());
        echo '</section>';
    }

    private static function toggleLessonVideosOnWebsite(bool $enabled): string
    {
        LessonVideoDisplay::setOnWebsite($enabled);

        return $enabled
            ? __('Lesson videos are showing inside lessons on the website again.', 'turgor-exam-engine')
            : __('Lesson videos are hidden inside lessons on the website. They are kept, and come back when you switch this on.', 'turgor-exam-engine');
    }

    private static function toggleLessonVideosInApp(bool $enabled): string
    {
        LessonVideoDisplay::setInApp($enabled);

        return $enabled
            ? __('Lesson videos are showing inside lessons in the app again.', 'turgor-exam-engine')
            : __('Lesson videos are hidden inside lessons in the app. They are kept, and come back when you switch this on.', 'turgor-exam-engine');
    }

    private static function toggleLessonVideosBelowText(bool $enabled): string
    {
        LessonVideoDisplay::setBelowText($enabled);

        return $enabled
            ? __('Videos not placed in the lesson text now play below it, above the Mark Complete button.', 'turgor-exam-engine')
            : __('Videos not placed in the lesson text now play above it again.', 'turgor-exam-engine');
    }

    private static function renderLessonVideos(): void
    {
        echo '<section class="tg-tile tg-settings__card">';
        echo '<h2>' . esc_html__('Videos inside lessons', 'turgor-exam-engine') . '</h2>';
        echo '<p class="description">' . esc_html__(
            'Where the videos in each lesson\'s "Lesson videos" box play inside the lesson, above the text and at [turgee_video] tags. Switch one off to hide them there - for example, keep them on the website but off in an app that has its own video screen. Nothing is deleted: the videos stay in the lesson editor and come back when you switch it on. Both on by default.',
            'turgor-exam-engine'
        ) . '</p>';
        echo '<h3>' . esc_html__('On the website', 'turgor-exam-engine') . '</h3>';
        self::toggleForm('lesson-videos-website', LessonVideoDisplay::onWebsite());
        echo '<h3>' . esc_html__('In the app', 'turgor-exam-engine') . '</h3>';
        self::toggleForm('lesson-videos-app', LessonVideoDisplay::inApp());
        echo '<h3>' . esc_html__('Play below the lesson text', 'turgor-exam-engine') . '</h3>';
        echo '<p class="description">' . esc_html__(
            'For videos with no [turgee_video] tag in the lesson text: on, they play after the text, above the Mark Complete button; off, they play above the text. A video whose tag is in the text always plays at its tag. Website only. Off by default.',
            'turgor-exam-engine'
        ) . '</p>';
        self::toggleForm('lesson-videos-below-text', LessonVideoDisplay::belowText());
        echo '</section>';
    }

    private static function toggleDeleteData(bool $enabled): string
    {
        DataRemoval::setEnabled($enabled);

        return $enabled
            ? __('When the plugin is deleted, its tables and settings will be deleted.', 'turgor-exam-engine')
            : __('When the plugin is deleted, its tables and settings will be kept.', 'turgor-exam-engine');
    }

    private static function renderDeleteData(): void
    {
        echo '<section class="tg-tile tg-settings__card">';
        echo '<h2>' . esc_html__('When the plugin is deleted', 'turgor-exam-engine') . '</h2>';
        echo '<p class="description">' . esc_html__(
            'Off by default: deleting the plugin leaves every quiz attempt, result and setting in your database, so reinstalling it brings them back. Switch this on to delete them for good when you delete the plugin: all Turgor Exam Engine tables (including those Turgor Exam Engine Pro uses, such as products and access), its settings, and the Instructor role. Courses, lessons and quizzes are kept as ordinary posts. This cannot be undone.',
            'turgor-exam-engine'
        ) . '</p>';
        self::toggleForm('delete-data', DataRemoval::enabled());
        echo '</section>';
    }

    private static function toggleSignup(bool $enabled): string
    {
        Signup::setEnabled($enabled);

        return $enabled
            ? __('Sign-up is now on. Visitors can create a student account from the login page and popup.', 'turgor-exam-engine')
            : __('Sign-up is now off. The sign-up form and link are hidden.', 'turgor-exam-engine');
    }

    private static function renderSignup(): void
    {
        echo '<section class="tg-tile tg-settings__card">';
        echo '<h2>' . esc_html__('Student sign-up', 'turgor-exam-engine') . '</h2>';
        echo '<p class="description">' . esc_html__(
            'Let visitors create their own account from the login page and the sign-in popup. New accounts get the Subscriber role. This is separate from the WordPress setting "Anyone can register", which only controls wp-login.php; until you choose here, it follows that setting. Switch it off to hide the sign-up form and link. Failed sign-in, sign-up and password-reset attempts are limited per visitor IP address (10 in 15 minutes), and failed sign-ins per account as well, so a stranger cannot keep guessing a password. Accounts created successfully are not counted against the address limit. Behind a proxy such as Cloudflare, the turgee_auth_client_ip filter tells the plugin the real address of the visitor; the turgee_auth_rate_limit filter changes the limits.',
            'turgor-exam-engine'
        ) . '</p>';
        self::toggleForm('allow-signup', Signup::enabled());
        echo '</section>';
    }

    private static function toggleInstructorsShare(bool $enabled): string
    {
        SharedContent::setEnabled($enabled);

        return $enabled
            ? __('Instructors can now edit each other\'s courses, lessons, sub-lessons and quizzes.', 'turgor-exam-engine')
            : __('Instructors are back to editing only their own courses, lessons, sub-lessons and quizzes.', 'turgor-exam-engine');
    }

    private static function toggleAppPreview(bool $enabled): string
    {
        CataloguePreview::setEnabled($enabled);

        return $enabled
            ? __('App preview is on. Your published course titles, images and lesson counts can now be read for an app preview.', 'turgor-exam-engine')
            : __('App preview is off. Your course list is no longer shared for previews.', 'turgor-exam-engine');
    }

    private static function renderAppPreview(): void
    {
        echo '<section class="tg-tile tg-settings__card">';
        echo '<h2>' . esc_html__('App preview', 'turgor-exam-engine') . '</h2>';
        echo '<p class="description">' . esc_html__(
            'Let an app preview tool show your real courses. It shares only what your course pages already show visitors: published course titles, short descriptions, images and lesson counts, plus your site name, icon and brand colour. No lesson text, prices or student data. Off by default.',
            'turgor-exam-engine'
        ) . '</p>';
        self::toggleForm('app-preview', CataloguePreview::enabled());
        echo '</section>';
    }

    private static function renderInstructorsShare(): void
    {
        echo '<section class="tg-tile tg-settings__card">';
        echo '<h2>' . esc_html__('Instructors share content', 'turgor-exam-engine') . '</h2>';
        echo '<p class="description">' . esc_html__(
            'Let anyone with the Instructor role edit courses, lessons, sub-lessons and quizzes that another instructor wrote, and the questions in the question bank. It does not let them edit blog posts or pages, delete other people\'s content, or see other instructors\' students\' results: Results still shows an instructor only their own quizzes. Off by default.',
            'turgor-exam-engine'
        ) . '</p>';
        self::toggleForm('instructors-share', SharedContent::enabled());
        echo '</section>';
    }

    private static function toggleQuizGate(bool $enabled): string
    {
        CompletionRules::setQuizGate($enabled);

        return $enabled
            ? __(
                'Done. A lesson with a quiz can now only be marked complete once that quiz is passed.',
                'turgor-exam-engine'
            )
            : __('Done. Lessons can be marked complete without passing their quiz.', 'turgor-exam-engine');
    }

    private const NOTIFICATION_LABELS = [
        'quiz_passed'        => 'Quiz passed',
        'quiz_failed'        => 'Quiz not passed',
        'enrollment_granted' => 'New course access',
        'course_completed'   => 'Course completed',
        'assignment_graded'  => 'Assignment marked',
    ];

    private static function toggleNotification(string $event, bool $enabled): string
    {
        Notifications::setEnabled($event, $enabled);

        $label = self::NOTIFICATION_LABELS[$event] ?? $event;

        return $enabled
            ? sprintf(
                /* translators: %s: the event's label, e.g. "Quiz passed" */
                __('"%s" emails are now on.', 'turgor-exam-engine'),
                $label
            )
            : sprintf(
                /* translators: %s: the event's label, e.g. "Quiz passed" */
                __('"%s" emails are now off.', 'turgor-exam-engine'),
                $label
            );
    }

    private static function saveNotificationTemplate(string $event, string $subject, string $body): string
    {
        Notifications::setTemplate($event, $subject, $body);

        return __('Email text saved.', 'turgor-exam-engine');
    }

    /**
     * A multi-line plain-text field (the notification email body). Only
     * called from maybeHandleAction(), after its nonce check.
     */
    private static function textarea(string $key): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in maybeHandleAction() before this is reached
        return isset($_POST[$key]) ? sanitize_textarea_field(wp_unslash($_POST[$key])) : '';
    }

    /**
     * Content protection lives in Turgor Exam Engine Pro. Pro renders its own
     * switch through 'turgee_lms_content_protection_settings_ui'; without Pro
     * there is no card at all. A settings card for a switch the free plugin
     * cannot flip reads as a locked feature, which WordPress.org's guidelines
     * do not allow - the Pro add-on page is where it is described.
     */
    private static function renderContentProtection(): void
    {
        if (! has_action('turgee_lms_content_protection_settings_ui')) {
            return;
        }

        echo '<section class="tg-tile tg-settings__card">';
        echo '<h2>' . esc_html__('Content protection', 'turgor-exam-engine') . '</h2>';
        do_action('turgee_lms_content_protection_settings_ui');
        echo '</section>';
    }

    private static function renderCourseCompletion(): void
    {
        echo '<section class="tg-tile tg-settings__card">';
        echo '<h2>' . esc_html__('Course completion', 'turgor-exam-engine') . '</h2>';
        echo '<p class="description">' . esc_html__(
            'Require a lesson\'s own quiz to be passed before the lesson itself can be marked complete. Off by default. On a site that already has students, turning this on can stop some of them completing lessons - the "Who would quiz gating stop?" check in Advanced tools lists them first.',
            'turgor-exam-engine'
        ) . '</p>';
        self::toggleForm('quiz-gate', CompletionRules::quizGateEnabled());
        echo '</section>';
    }

    /**
     * The gap the parity audit named directly: "only certificate emails
     * exist; no rule-based 'email on quiz fail' type engine." See
     * Notifications' own docblock for why this covers exactly two events
     * rather than every LMS moment at once.
     */
    private static function renderNotifications(): void
    {
        echo '<section class="tg-tile tg-settings__card">';
        echo '<h2>' . esc_html__('Quiz result emails', 'turgor-exam-engine') . '</h2>';
        echo '<p class="description">' . esc_html__(
            'Email a student the moment their quiz is graded. Off by default.',
            'turgor-exam-engine'
        ) . '</p>';

        $quizTags = '{student_name} {quiz_title} {percent} {score} {max_score} {site_name}';

        self::renderNotificationEvent(
            'quiz_passed',
            'notify-quiz-passed',
            'notify-template-quiz-passed',
            __('When a student passes a quiz', 'turgor-exam-engine'),
            $quizTags
        );
        self::renderNotificationEvent(
            'quiz_failed',
            'notify-quiz-failed',
            'notify-template-quiz-failed',
            __('When a student does not pass a quiz', 'turgor-exam-engine'),
            $quizTags
        );

        echo '</section>';
    }

    /**
     * enrollment_granted fires from EntitlementGrant::grant() - the one
     * place a live purchase (WooCommerce or Google Play, today) actually
     * turns into course access, regardless of which of those two was
     * used. See Notifications' own docblock for what this deliberately
     * does not cover (bulk migration import, and an admin retroactively
     * adding a course to a product).
     */
    private static function renderEnrollmentNotification(): void
    {
        echo '<section class="tg-tile tg-settings__card">';
        echo '<h2>' . esc_html__('Enrollment emails', 'turgor-exam-engine') . '</h2>';
        echo '<p class="description">' . esc_html__(
            'Email a student the moment they gain access to a course - by enrolling, by an admin adding them, or by a purchase. Off by default.',
            'turgor-exam-engine'
        ) . '</p>';

        self::renderNotificationEvent(
            'enrollment_granted',
            'notify-enrollment',
            'notify-template-enrollment',
            __('When a student gains access to a course', 'turgor-exam-engine'),
            '{student_name} {course_titles} {site_name}'
        );

        self::renderNotificationEvent(
            'course_completed',
            'notify-course-completed',
            'notify-template-course-completed',
            __('When a student completes a course', 'turgor-exam-engine'),
            '{student_name} {course_title} {site_name}'
        );

        self::renderNotificationEvent(
            'assignment_graded',
            'notify-assignment-graded',
            'notify-template-assignment-graded',
            __('When an assignment is marked', 'turgor-exam-engine'),
            '{student_name} {assignment_title} {score} {max_score} {feedback} {site_name}'
        );

        echo '</section>';
    }

    private static function renderNotificationEvent(
        string $event,
        string $toggleAction,
        string $templateAction,
        string $label,
        string $mergeTagsHint
    ): void {
        echo '<div class="tg-settings__notification">';
        printf('<div class="tg-settings__notification-row"><strong>%s</strong>', esc_html($label));
        self::toggleForm($toggleAction, Notifications::enabled($event));
        echo '</div>';

        $template = Notifications::template($event);

        echo '<details class="tg-settings__advanced">'
            . '<summary>' . esc_html__('Customise the email', 'turgor-exam-engine') . '</summary>'
            . '<div>';
        echo '<form method="post">';
        wp_nonce_field(SetupPage::NONCE_ACTION);
        printf('<input type="hidden" name="turgee_action" value="%s">', esc_attr($templateAction));
        printf(
            '<p><label>%s<br><input type="text" name="turgee_subject" value="%s" class="large-text"></label></p>',
            esc_html__('Subject', 'turgor-exam-engine'),
            esc_attr($template['subject'])
        );
        printf(
            '<p><label>%s<br><textarea name="turgee_body" rows="5" class="large-text">%s</textarea></label></p>',
            esc_html__('Body', 'turgor-exam-engine'),
            esc_textarea($template['body'])
        );
        printf(
            '<p class="description">%s %s</p>',
            esc_html__('Available in either field:', 'turgor-exam-engine'),
            esc_html($mergeTagsHint)
        );
        echo '<p><button type="submit" class="button">' . esc_html__('Save email text', 'turgor-exam-engine') . '</button></p>';
        echo '</form>';
        echo '</div></details>';
        echo '</div>';
    }

    /**
     * No heading of its own here, unlike the other cards - Turgor Exam Engine Pro's
     * PlayBillingSettings::render() already prints "Google Play Billing
     * settings" and "Link a Play SKU to a course group" as their own
     * headings. Requires Turgor Exam Engine Pro - see the class docblock.
     */
    private static function renderPlayBilling(): void
    {
        // Without Pro, no card: see renderContentProtection().
        if (! has_action('turgee_lms_play_billing_settings_ui')) {
            return;
        }

        // Full width: Pro's form (a label column, a key file path, a push
        // URL) does not fit a half-width grid cell and was cut off at the
        // card's edge.
        echo '<section class="tg-tile tg-settings__card tg-settings__card--wide">';
        do_action('turgee_lms_play_billing_settings_ui');
        echo '</section>';
    }

    /**
     * A Pro-only filter (turgee_lms_play_billing_action_*) returned null,
     * meaning nothing answered it - Turgor Exam Engine Pro is not active. Thrown
     * rather than returned so maybeHandleAction()'s existing try/catch
     * renders it the same way any other action failure shows up.
     */
    private static function requirePro(?string $result): string
    {
        if ($result === null) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, never echoed directly
            throw new \RuntimeException(__('Requires Turgor Exam Engine Pro.', 'turgor-exam-engine'));
        }

        return $result;
    }

    private static function toggleForm(string $action, bool $enabled): void
    {
        echo '<form method="post">';
        wp_nonce_field(SetupPage::NONCE_ACTION);
        printf('<input type="hidden" name="turgee_action" value="%s">', esc_attr($action));
        printf('<input type="hidden" name="turgee_enabled" value="%s">', $enabled ? '0' : '1');
        printf(
            '<button type="submit" class="tg-toggle %s">'
                . '<span class="tg-toggle__track"></span>'
                . '<span class="tg-toggle__label">%s</span>'
                . '</button>',
            $enabled ? 'tg-toggle--on' : 'tg-toggle--off',
            $enabled ? esc_html__('On', 'turgor-exam-engine') : esc_html__('Off', 'turgor-exam-engine')
        );
        echo '</form>';
    }
}
