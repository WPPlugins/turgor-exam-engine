<?php
declare(strict_types=1);
/**
 * Plugin Name: Turgor Exam Engine
 * Description: Mock tests and exams with negative marking, timed sections and numeric-range answers, plus the courses around them.
 * Version:     1.0.0
 * Requires PHP: 8.1
 * Requires at least: 6.7
 * Author:      Turgor Labs
 * Author URI:  https://turgorlabs.com/
 * License:     GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: turgor-exam-engine
 */

if (! defined('ABSPATH')) {
    exit;
}

define('TURGEE_VERSION', '1.0.0');
define('TURGEE_FILE', __FILE__);

// The oldest Turgor Exam Engine Pro this release works with - see
// Access\Capabilities::proIsTooOld(). 0.3.23 is the last Pro released before
// this check existed, so every Pro a customer can have today passes.
define('TURGEE_MIN_PRO_VERSION', '0.3.23');

$turgeeAutoload = __DIR__ . '/vendor/autoload.php';
if (file_exists($turgeeAutoload)) {
    require_once $turgeeAutoload;
}

register_activation_hook(__FILE__, [\Turgor\LMS\Schema\Installer::class, 'install']);

// Opens the LMS dashboard the moment this plugin is activated on its own -
// never for a bulk activation, see ActivationRedirect's own docblock.
register_activation_hook(__FILE__, [\Turgor\LMS\Admin\ActivationRedirect::class, 'markForRedirect']);

// The hourly event that closes expired attempts would otherwise keep firing
// into a plugin that is no longer loaded.
register_deactivation_hook(__FILE__, [\Turgor\LMS\Write\ExpiredAttempts::class, 'unschedule']);

add_action('plugins_loaded', static function (): void {
    if (get_option(\Turgor\LMS\Schema\Installer::VERSION_OPTION) !== \Turgor\LMS\Schema\Installer::SCHEMA_VERSION) {
        \Turgor\LMS\Schema\Installer::install();
    }

});

// Writes the Instructor role and the Results capabilities once per version,
// not on every request - see Access\Roles. On init, not plugins_loaded: the
// role's display name is translated, and WordPress 6.7 and later report a
// translation loaded before init as an error.
add_action('init', [\Turgor\LMS\Access\Roles::class, 'maybeSync'], 1);

// Off by default: lets Instructors edit each other's course content when a
// site switches it on in Settings. See Access\SharedContent.
\Turgor\LMS\Access\SharedContent::boot();

// A seam for replacing another plugin's REST responses route by route. It
// lists no routes today (Gate::defaultHandlers() is empty), and with none it
// hooks nothing.
add_action('rest_api_init', [\Turgor\LMS\Api\Gate::class, 'register']);

// The plugin's own REST API, under turgee/v1: courses, lessons, enrolment,
// completion and sitting a quiz. See Api\Routes.
\Turgor\LMS\Api\Routes::boot();

// Stands the LearnDash post types back up if - and only if - nothing else has
// registered them. While LearnDash is active this does nothing at all; the day
// it is deactivated it is what stops every course, lesson and quiz URL on the
// site from becoming a 404. Registers nothing until a snapshot has been
// captured, so it cannot invent an address it did not measure.
\Turgor\LMS\Content\PostTypes::boot();

// Registers the course-thumbnail and avatar sizes and converts THOSE TWO,
// and only those two, to WebP once WordPress has generated its normal
// sub-sizes - see the class docblock for why this is not the same thing
// as the site-wide image_editor_output_format filter.
\Turgor\LMS\Content\ImageSizes::boot();

// Answers to LearnDash's Elementor widget names when nothing else does. The
// four theme-builder templates on this site render 581 posts and ask for those
// names by string; Elementor skips a name it cannot resolve, in silence. While
// LearnDash is active this registers nothing.
\Turgor\LMS\Content\ElementorWidgets::boot();

// The two LearnDash shortcodes this site actually uses, both on one page.
// An unregistered shortcode is printed as literal text rather than hidden, so
// without these that page would show "[ld_profile]" to a customer. Registers
// nothing while LearnDash is active.
\Turgor\LMS\Content\Shortcodes::boot();

// [turgee_quiz_results] - a student's own score history as a chart. Chart.js
// loads only on a page that actually carries this shortcode, never
// site-wide - see the class docblock for why, and for the real library
// file this still needs before the chart itself will draw anything.
\Turgor\LMS\Content\QuizResultsPage::boot();

// The heartbeat behind turgee_time_log and [turgee_time_spent] - only fires its
// script on a lesson/topic page for a signed-in visitor, see its own
// docblock for why that gate is deliberately wider than CourseAccess's own.
\Turgor\LMS\Content\TimeTracking::boot();

// Rewrites the link inside WordPress's own password-reset email so it
// points at whatever page carries [turgee_login] instead of wp-login.php.
// Registered unconditionally: with no such page, loginPageUrl() finds
// nothing and the filter leaves the email exactly as core wrote it.
\Turgor\LMS\Render\FrontEndLogin::boot();

// Front-end signup, login and the sign-in popup; the hooks Turgor Exam Engine
// Pro's Login add-on builds on. See src/Auth/Auth.php.
\Turgor\LMS\Auth\Auth::boot();

// Where every Sign in link Turgor draws points - a site's own login page or
// popup plugin rather than always wp-login.php. See Content\SignIn.
\Turgor\LMS\Content\SignIn::boot();

// The site's brand colour as one CSS variable the whole front end reads. See
// Content\Brand.
\Turgor\LMS\Content\Brand::boot();

// Puts the quiz player where LearnDash used to put the quiz: a the_content
// filter on single sfwd-quiz posts, plus [turgee_quiz] for placing one by hand.
//
// This is the piece that makes everything behind a quiz reachable. The grader,
// the negative marking, the attempt allowance, the server-stamped clock and the
// five turgee/v1 attempt routes were all built and tested with nothing on the site
// able to start them. Stands aside entirely while LearnDash is active, and
// renders an explanation rather than a player when the routes are unclaimed.
\Turgor\LMS\Content\QuizPage::boot();

// Keeps a lesson's body out of the REST API, feeds and generated excerpts for
// anyone who may not open it - LessonPage only guards the lesson's own page.
\Turgor\LMS\Content\ContentGate::boot();

// Locks lesson and topic pages, and puts the mark-complete button and the
// next/previous links back under them.
//
// THE LOCK IS THE POINT. LearnDash does not add to a lesson page - it REPLACES
// the content with template output that decides whether to print the body at
// all. Take it away and WordPress prints post_content, which for a lesson is
// the lesson: every paid lesson on the site readable by anyone with the URL,
// returning 200, looking entirely normal. Stands aside while LearnDash is
// still rendering.
\Turgor\LMS\Content\LessonPage::boot();

// [turgee_video n="2"] - where in a lesson's text each of its videos goes.
\Turgor\LMS\Render\LessonVideoTag::boot();

// The course page. Nothing rendered one: CourseContent was reachable only as
// an Elementor widget, so a course whose template does not carry that widget
// showed its own description and no lesson list - no way into the course at
// all. Deliberately NOT gated: a course page is the shop window.
\Turgor\LMS\Content\CoursePage::boot();

// Entitlements (Access\Entitlements), the WooCommerce purchase/subscription
// grant hooks (Write\WooPurchaseGrant, Write\WooSubscriptionGrant), and the
// whole Products entity moved to Turgor Exam Engine Pro. The turgee_user_has_course_access
// filter they used to register still exists on CourseAccess - Pro's own
// plugins_loaded callback adds to it when Pro is active; a Free-only site
// simply never has anything answer it besides open/enrolled.

// Certificates (Render\Certificate, CertificatePdf, Write\CertificateMailer)
// moved to Turgor Exam Engine Pro. This plugin still fires 'turgee_course_completed'
// unconditionally from CompleteLesson - Pro's own CertificateMailer::boot()
// listens for it when Pro is active; nothing here needs to know that.

// Pass/fail quiz email, off until a Settings-page toggle turns it on for a
// given event - see Notifications::enabled(). Registered unconditionally:
// QuizAttempt::submit() fires turgee_quiz_graded regardless, and the listener
// itself decides whether to actually send anything.
\Turgor\LMS\Write\Notifications::boot();

// Submits timed attempts whose student never pressed Submit (a closed tab, a
// dead battery), once an hour, so they are marked instead of staying "in
// progress" for good. See Write\ExpiredAttempts.
\Turgor\LMS\Write\ExpiredAttempts::boot();
\Turgor\LMS\Content\LessonComments::boot();
\Turgor\LMS\Content\Blocks::boot();
\Turgor\LMS\Content\CourseArchive::boot();
\Turgor\LMS\Render\AssignmentForm::boot();

// Content protection (copy/right-click/drag deterrent) is a Turgor Exam Engine Pro
// feature. This plugin only fires 'turgee_lms_protect_content' from LessonPage
// and QuizPlayer; Pro answers it and loads its own CSS/JS.

// STUDENT FEEDBACK - course/product star ratings, and the "this lesson is
// wrong" / "this question is wrong" report queue - IS A TURGOR LMS PRO
// FEATURE. Every class is in that plugin; nothing boots here.
//
// This plugin still fires three filters while rendering, and nothing answers
// them on a Free-only install:
//
//   turgee_lms_course_rating_html   Content\CoursePage, below the syllabus
//   turgee_lms_step_report_html     Content\LessonPage, below the step chrome
//   turgee_lms_quiz_report_reasons  Render\QuizPlayer, into the boot payload
//
// The third is the odd one and worth knowing about: the per-question report
// control is drawn by assets/quiz-player.js, which is THIS plugin's file and
// cannot be split across two - so the markup ships here and is inert,
// because the player draws nothing when the reason list is empty. See
// QuizPlayer::reportReasons().
//
// turgee_ratings and turgee_content_reports stay in this plugin's own Installer,
// same as turgee_products: empty on a Free-only install, written by Pro, and
// nothing orphaned if a licence lapses.

if (is_admin()) {
    \Turgor\LMS\Admin\ToolsPage::register();

    // Opens the LMS dashboard automatically right after activation - see
    // ActivationRedirect's own docblock for why this is a flag-and-redirect
    // on the NEXT admin_init rather than a redirect from the activation
    // hook itself.
    \Turgor\LMS\Admin\ActivationRedirect::boot();

    // The LMS menu. LearnDash's post types are registered with show_ui, so
    // WordPress builds menus for them - and hides each one whose capability
    // the current user fails, which is every one of them once LearnDash's
    // capability mapping goes. The content stays reachable by URL and there is
    // nothing to click. Only the content-type submenus (Courses, Lessons...)
    // stand aside while LearnDash is active; the menu itself, and Import,
    // Quiz Settings and Reports under it, do not - see Menu::addMenu()'s own
    // comment for why hiding those while LearnDash is active hid Import
    // exactly when it is needed.
    \Turgor\LMS\Admin\Menu::boot();
    \Turgor\LMS\Admin\ReviewPrompt::boot();

    // Settings an admin comes back to (content protection, quiz gating,
    // Google Play Billing) - as opposed to Tools (a diagnostic console) and
    // Import (a wizard walked through once).
    \Turgor\LMS\Admin\SettingsPage::boot();

    // Sitewide quiz defaults - registers only its own scoped stylesheet;
    // Menu::addMenu() already registers the page itself as a submenu.
    \Turgor\LMS\Admin\QuizSettingsPage::boot();

    // Where the locked Products/Reports/Certificates menu items land on a
    // Free install. Same division as QuizSettingsPage: this registers the
    // stylesheet, Menu::addMenu() registers the page.
    \Turgor\LMS\Admin\UpgradePage::boot();

    // Feedback (course ratings, and the student content-report queue) moved
    // to Turgor Exam Engine Pro, along with its own submenu registration - it no
    // longer appears here. See the note above the is_admin() block.

    // "How is my class doing" (Class Reports) moved to Turgor Exam Engine Pro,
    // along with its own submenu registration - it no longer appears here.

    // Products (build/price a Product, WooCommerce, Play Billing, Groups as
    // a sellable product) moved to Turgor Exam Engine Pro, along with its own
    // submenu registration - it no longer appears here.

    // Migrating off LearnDash, as a thing somebody does rather than a report.
    // The Tools page is a diagnostic console and is right to be one; this is
    // what you hand to somebody who has just installed the plugin.
    \Turgor\LMS\Admin\ImportPage::boot();

    // The course builder: which lessons a course contains, and in what order.
    // Writes turgee_course_structure rows - never post meta, which src/ cannot
    // touch and which is where LearnDash kept the whole tree as one blob.
    \Turgor\LMS\Admin\CourseBuilder::boot();
    \Turgor\LMS\Admin\QuickCreate::boot();

    // The quiz builder. Same form as the course builder, except the picker
    // searches: 26,937 questions do not fit in a <select>.
    \Turgor\LMS\Admin\QuizBuilder::boot();

    // The question bank (Turgor Exam Engine -> Questions) and Results: every
    // question, editable after it is written, and every attempt, with
    // re-marking and retake resets.
    \Turgor\LMS\Admin\QuestionBank::boot();
    \Turgor\LMS\Admin\Studio::boot();
    \Turgor\LMS\Admin\Results::boot();
    \Turgor\LMS\Admin\AssignmentsPage::boot();
    \Turgor\LMS\Admin\ResultsExport::boot();

    // Tools > Export / Erase Personal Data, and the suggested privacy text.
    \Turgor\LMS\Privacy\Privacy::boot();

    // "Lesson video" on the lesson and topic editor - turgee_lesson_videos.
    \Turgor\LMS\Admin\LessonVideoBox::boot();
    \Turgor\LMS\Admin\DripBox::boot();
    \Turgor\LMS\Admin\Onboarding::boot();
    \Turgor\LMS\Admin\AssignmentBox::boot();
    \Turgor\LMS\Admin\LessonGlance::boot();

    // CONTENT CLONING AND BULK STUDENT IMPORT ARE TURGOR LMS PRO FEATURES.
    //
    // Both were built against Uncanny's module list, and both of theirs
    // sit in its PAID tier - their own docblocks said so, which is what
    // decided this: "Uncanny's Pro 'Content Cloning' module", "Uncanny's
    // Pro 'Bulk user import with course and group access'". Everything
    // here that answers one of Uncanny's FREE modules - front-end login,
    // breadcrumbs, the show/hide-content shortcodes - deliberately stays
    // in Free. Charging for what a competitor gives away is the wrong
    // fight; charging for what they already charge for is not.
    //
    // NEITHER LEAVES A SEAM BEHIND, unlike Products or the course
    // catalog. Those needed a filter and a graceful degradation because
    // Free's own code called into them. These two are self-contained
    // admin conveniences whose only callers were their own pages, so Free
    // simply stops registering them and Pro registers them itself, on
    // this same admin_menu hook. A Free-only install has no Clone row
    // action and no Bulk Import submenu, and nothing else notices.
}

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('tg-lms import', \Turgor\LMS\Cli\ImportCommand::class);
    WP_CLI::add_command('tg-lms verify', \Turgor\LMS\Cli\VerifyCommand::class);

    // `tg-lms link-play-product` (Play Console SKU <-> product row) moved to
    // Turgor Exam Engine Pro along with Play Billing and the Products entity it
    // resolves against.
}
