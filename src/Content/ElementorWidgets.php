<?php
declare(strict_types=1);

namespace Turgor\LMS\Content;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Render\CourseContent;
use Turgor\LMS\Render\CourseInfobar;
use Turgor\LMS\Render\Profile;

/**
 * Answering to LearnDash's Elementor widget names when LearnDash is gone.
 *
 * WHY THIS RATHER THAN EDITING THE TEMPLATES
 *
 * The content survey found four Elementor theme-builder templates carrying
 * LearnDash widgets, bound by template type to sfwd-courses, sfwd-lessons,
 * sfwd-quiz and sfwd-topic. Between them they render 581 published posts.
 *
 * The templates store `"widgetType":"ld-course-content"`. Elementor resolves
 * that name at render time and SKIPS a widget it cannot resolve - no error, no
 * gap, no note in the markup. So the whole failure is a name that stops
 * resolving, and the cheapest honest fix is to make the name resolve again.
 *
 * Editing the templates would work too, and would mean four manual edits in a
 * page builder, no way to test them, and no way back. This way the content is
 * untouched, the rollback is deactivating this plugin, and the change is
 * covered by the same test suite as everything else.
 *
 * IT STANDS ASIDE WHILE LEARNDASH IS ACTIVE
 *
 * Same rule as Content\PostTypes, and the same reason: registering a widget
 * type Elementor already has would either collide or silently win, and which
 * one it is would depend on load order. `toRegister()` is given the types
 * already registered and returns only the ones nobody is answering to.
 *
 * `ld-course-certificate` AND `tg-course-grid` ARE NOT HERE
 *
 * Turgor Exam Engine Pro registers those two - see that plugin's own
 * Content\ElementorWidgets, which reuses courseIdFor() and SuppliedWidget
 * from here and runs its own toRegister() pass against whatever Elementor
 * (and this class) have already claimed by the time it fires. Free never
 * checks whether Pro is installed; it simply never claims those two names.
 */
final class ElementorWidgets
{
    /**
     * Human labels, for the one place a person ever sees these: Elementor's
     * own widget panel, where somebody editing a template needs to be able to
     * tell what they are looking at.
     */
    private const LABELS = [
        'turgee-course-content' => 'Course Content (Turgor)',
        'turgee-course-infobar' => 'Course Progress Bar (Turgor)',
        'turgee-profile'        => 'Student Profile (Turgor)',
        'ld-course-content'     => 'Course Content (Turgor, for LearnDash templates)',
        'ld-course-infobar'     => 'Course Progress Bar (Turgor, for LearnDash templates)',
        'ld-profile'            => 'Student Profile (Turgor, for LearnDash templates)',
    ];

    public static function boot(): void
    {
        // Elementor renamed this hook; both are registered because the site's
        // Elementor version is not this plugin's business, and an unfired hook
        // costs nothing.
        add_action('elementor/widgets/register', [self::class, 'registerWith']);
        add_action('elementor/widgets/widgets_registered', [self::class, 'registerWith']);
    }

    /**
     * @param mixed $manager Elementor's widgets manager.
     */
    public static function registerWith($manager): void
    {
        if (! is_object($manager) || ! method_exists($manager, 'get_widget_types')) {
            return;
        }

        $existing = $manager->get_widget_types();
        $existing = is_array($existing) ? array_keys($existing) : [];

        foreach (self::toRegister($existing) as $type => $renderer) {
            $widget = new \Turgor\LMS\Elementor\SuppliedWidget(
                $type,
                $renderer,
                self::LABELS[$type] ?? $type
            );

            if (method_exists($manager, 'register')) {
                $manager->register($widget);
                self::$registeredByUs[] = $type;
                continue;
            }

            if (method_exists($manager, 'register_widget_type')) {
                $manager->register_widget_type($widget);
                self::$registeredByUs[] = $type;
            }
        }
    }

    /**
     * Which widget types THIS class put into Elementor on this request.
     *
     * WITHOUT THIS, "IS IT REGISTERED" CANNOT ANSWER "BY WHOM".
     *
     * The Tools page asks Elementor which widget types exist, and reported
     * every one it found as "currently provided by LearnDash - we stand
     * aside". That is sound for exactly as long as we have registered
     * nothing, and false the moment we have: with LearnDash deactivated we
     * register all three, Elementor duly reports all three, and the page
     * credits LearnDash for our own work.
     *
     * Same mistake QuizPage was fixed for - reading our own registration as
     * evidence somebody else is still serving - and worse here, because the
     * sentence it produced is one a person would act on, by going to look for
     * a LearnDash that is not running.
     *
     * @return string[]
     */
    public static function registeredByUs(): array
    {
        return self::$registeredByUs;
    }

    /** @var string[] */
    private static array $registeredByUs = [];

    /**
     * Widget type => the renderer that answers to it.
     *
     * A callable taking (int $postId) and returning HTML - SuppliedWidget's
     * own render() is what actually calls it, with get_the_ID().
     *
     * @return array<string, callable>
     */
    public static function supplies(): array
    {
        $widgets = [
            'turgee-course-content' => [self::class, 'renderCourseContent'],
            'turgee-course-infobar' => [self::class, 'renderCourseInfobar'],
            'turgee-profile'        => [self::class, 'renderProfile'],
        ];

        // LearnDash's own widget names, only on a site that came from
        // LearnDash: its saved Elementor templates name these, and answering
        // to them keeps those pages working once LearnDash is gone. A site
        // that never had LearnDash has no such templates and gets only this
        // plugin's turgee- names.
        if (Types::scheme() === Types::LEARNDASH) {
            $widgets += [
                'ld-course-content' => [self::class, 'renderCourseContent'],
                'ld-course-infobar' => [self::class, 'renderCourseInfobar'],
                'ld-profile'        => [self::class, 'renderProfile'],
            ];
        }

        return $widgets;
    }

    /**
     * Which of ours are actually needed, given what Elementor already has.
     *
     * Pure, and takes the existing types as an argument rather than asking
     * Elementor for them, because Elementor cannot be loaded in the test suite
     * at all - and this decision is the part with something to get wrong.
     *
     * @param string[] $existingTypes Widget types already registered.
     * @return array<string, callable>
     */
    public static function toRegister(array $existingTypes): array
    {
        return array_filter(
            self::supplies(),
            static fn (string $type): bool => ! in_array($type, $existingTypes, true),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * The course this widget is rendering for.
     *
     * On a course page it is the post itself. On a lesson, topic or quiz page -
     * and all three have templates carrying these widgets - it is the course
     * that step belongs to, which is a question turgee_course_structure answers
     * without touching LearnDash.
     *
     * THE READER DECIDES WHICH COURSE, when the step is in more than one. A
     * shared lesson resolved without a user shows the syllabus and progress
     * bar of whichever course sorted first - potentially one this reader has
     * never enrolled on, with a progress bar that will always read 0%.
     */
    public static function courseIdFor(int $postId, int $userId = 0): int
    {
        if ($postId <= 0) {
            return 0;
        }

        if (get_post_type($postId) === Types::course()) {
            return $postId;
        }

        return (int) \Turgor\LMS\Access\CourseAccess::courseIdForUserStep($userId, $postId);
    }

    public static function renderCourseContent(int $postId): string
    {
        return CourseContent::html(self::courseIdFor($postId, get_current_user_id()), get_current_user_id());
    }

    public static function renderCourseInfobar(int $postId): string
    {
        return CourseInfobar::html(self::courseIdFor($postId, get_current_user_id()), get_current_user_id());
    }

    /**
     * Takes no post ID: a profile is about the reader, not about the page they
     * are reading. That is why the same renderer answers the shortcode.
     */
    public static function renderProfile(int $postId): string
    {
        unset($postId);

        return Profile::html(get_current_user_id());
    }
}
