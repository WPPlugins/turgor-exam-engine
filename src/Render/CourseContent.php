<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Assets;
use Turgor\LMS\Read\LessonSampleReader;
use Turgor\LMS\Read\ProgressReader;
use Turgor\LMS\Read\QuizReader;
use Turgor\LMS\Read\StructureReader;
use Turgor\LMS\Read\SyllabusTree;
use Turgor\LMS\Write\CompletionRules;

/**
 * The course syllabus: sections, lessons, topics and quizzes, with ticks.
 *
 * WHY THIS EXISTS, AND WHY IT IS NOT A NEW DESIGN
 *
 * The content survey found four Elementor theme-builder templates carrying
 * LearnDash widgets, bound to sfwd-courses, sfwd-lessons, sfwd-quiz and
 * sfwd-topic. Those four render 581 published posts. Deactivate LearnDash and
 * every one of them loses a section in silence - Elementor skips a widget
 * whose type is not registered, so nothing appears where something used to be
 * and no text on the page says why.
 *
 * `ld-course-content` is the worst of them: it is the lesson list. Without it
 * a student on a course page has no way to reach the course.
 *
 * The templates ask for a widget called `ld-course-content`. So the fix is not
 * to edit 581 pages, nor even the four templates - it is to answer to that
 * name when nobody else does. Same shape as Content\PostTypes: stand aside
 * entirely while LearnDash is active, take over the moment it is gone, and the
 * content that referred to it never knows the difference.
 *
 * THE RENDERING IS SEPARATE FROM THE WIDGET ON PURPOSE
 *
 * An Elementor widget has to extend \Elementor\Widget_Base, which cannot be
 * loaded without Elementor and therefore cannot be exercised by this test
 * suite at all. Keeping the HTML here, behind a plain static call, means the
 * part that can be wrong - the structure, the ordering, the completion marks,
 * the escaping - is tested, and the widget is a dozen lines of adapter with
 * nothing in it to get wrong.
 *
 * It also means the same markup answers the shortcode, which is the other way
 * this content gets embedded.
 *
 * THE LOCK ICON IS COSMETIC. CourseAccess::userCanReadStep() IS THE GATE.
 *
 * Every step here still links to its own permalink regardless of whether the
 * viewer can open it - clicking a locked one lands on LessonPage's own lock
 * message, which is the actual enforcement. The icon added here is a second,
 * ADVANCE warning so a visitor is not surprised at the click; removing it
 * would not open anything, and getting it wrong (showing "unlocked" for a
 * step CourseAccess would refuse) cannot leak content for the same reason.
 * Locking is course-wide by default, because access itself is - EXCEPT for a
 * lesson (and its own topics/quizzes) marked a free sample, which reads as
 * "Free preview" rather than locked. That exception is computed the same way
 * CourseAccess::sampleGrants() computes it, from the same turgee_lesson_samples
 * rows, so the badge here and the gate there cannot disagree.
 */
final class CourseContent
{
    /** The student the syllabus being built is for (0 for a visitor). */
    private static int $viewer = 0;

    /** The step whose own page this syllabus is on, or 0 (a course page, a shortcode). */
    private static int $current = 0;

    /** The first lesson the viewer has not finished, or 0. */
    private static int $nextUp = 0;

    /** @var array<int, bool> Courses whose syllabus has been built this request. */
    private static array $renderedFor = [];

    /**
     * Whether this course's syllabus has already been put on the page.
     *
     * WHY A FLAG AND NOT AN ASSUMPTION ABOUT ORDER
     *
     * Four Elementor theme-builder templates on this site carry the
     * `ld-course-content` widget, and this plugin now answers to that name. So
     * on a templated course page the syllabus arrives through the widget. On a
     * course page with no template it does not arrive at all, which is what
     * CoursePage exists to fix.
     *
     * Whether the widget renders before or after `the_content` depends on
     * where somebody dragged it in the template, and that is not knowable from
     * here. Guessing produces the one outcome nobody wants: two syllabi on one
     * page, 61 links printed twice.
     *
     * So whichever renders first wins and the other stands down. Placement can
     * be wrong; duplication cannot.
     */
    public static function renderedFor(int $courseId): bool
    {
        return isset(self::$renderedFor[$courseId]);
    }

    /**
     * For tests, which run many renders in one process.
     */
    public static function forgetRendered(): void
    {
        self::$renderedFor = [];
    }

    /**
     * @param int $userId 0 for a logged-out visitor, who sees the syllabus
     *                    without any completion marks.
     */
    public static function html(int $courseId, int $userId): string
    {
        if ($courseId <= 0) {
            return '';
        }

        // Lessons and the quizzes placed directly in the course, in order.
        $lessons = StructureReader::courseItems($courseId);

        if ($lessons === []) {
            return '';
        }

        // Marked BEFORE building rather than after: a course with no lessons
        // returns '' above and must NOT count as rendered, or CoursePage would
        // stand down for a page that got nothing.
        self::$renderedFor[$courseId] = true;

        $lessonIds = [];

        foreach ($lessons as $item) {
            if ($item['type'] === 'lesson') {
                $lessonIds[] = $item['id'];
            }
        }

        self::$viewer = $userId;
        self::$current = self::currentStep();
        self::$nextUp  = 0;

        $topics    = StructureReader::topics($lessonIds);
        $completed = ProgressReader::completedSteps($userId, $courseId);
        $hasAccess = CourseAccess::userHasAccess($userId, $courseId);

        // "Up next" is the same lesson the progress card's Continue button
        // opens: the first one not yet finished. Only for somebody who can
        // open it - a visitor or a locked student has no next step to be
        // pointed at.
        if ($userId > 0 && $hasAccess) {
            foreach ($lessons as $item) {
                if ($item['type'] === 'lesson' && ! isset($completed[(int) $item['id']])) {
                    self::$nextUp = (int) $item['id'];
                    break;
                }
            }
        }

        // No point asking which lessons are samples when the whole course is
        // already open - nothing would be locked either way.
        $samples = $hasAccess ? [] : LessonSampleReader::forCourse($courseId);

        $context = [
            'completed' => $completed,
            'hasAccess' => $hasAccess,
            'samples'   => $samples,
            'topics'    => $topics,
            'userId'    => $userId,
        ];

        self::enqueueScript();

        return '<div class="tg-course-content" data-layout="' . esc_attr(self::layout()) . '">'
            . self::renderNodes(SyllabusTree::nest($lessons), $context)
            . '</div>';
    }

    /**
     * How the syllabus is laid out: `tiles` (a card per lesson, with its
     * topics and quizzes attached inside it) or `list` (the plain rows this
     * page had before). Tiles is the default; the markup is the same either
     * way, so the choice is only a stylesheet switch.
     *
     * An add-on can choose by filtering `turgee_lms_syllabus_layout`.
     */
    public static function layout(): string
    {
        /**
         * Filters the syllabus layout.
         *
         * @param string $layout 'tiles' or 'list'.
         */
        $layout = apply_filters('turgee_lms_syllabus_layout', 'tiles');

        return $layout === 'list' ? 'list' : 'tiles';
    }

    /**
     * One lesson, topic or quiz as a tile: the step itself and whatever hangs
     * off it, in a box of their own. In the list layout the box has no
     * styling, so this wrapper changes nothing there.
     */
    public static function tile(string $stepsHtml): string
    {
        return '<li class="tg-course-content__tile"><ul class="tg-course-content__unit">' . $stepsHtml . '</ul></li>';
    }

    /**
     * The "Collapse all / Expand all" button's script. Added by script, so the
     * syllabus is whole without it.
     */
    private static function enqueueScript(): void
    {
        wp_enqueue_script(
            'turgee-syllabus',
            Assets::url() . 'syllabus.js',
            [],
            Assets::version('syllabus.js'),
            ['in_footer' => true, 'strategy' => 'defer']
        );

        wp_localize_script('turgee-syllabus', 'turgeeSyllabus', [
            'collapse' => __('Collapse all', 'turgor-exam-engine'),
            'expand'   => __('Expand all', 'turgor-exam-engine'),
        ]);
    }

    /**
     * Headings as collapsible <details>, open by default; runs of lessons
     * and quizzes as one list each.
     *
     * @param list<array<string, mixed>> $nodes
     * @param array<string, mixed>       $context
     */
    private static function renderNodes(array $nodes, array $context): string
    {
        $html = '';
        $list = '';

        foreach ($nodes as $node) {
            if ($node['kind'] === 'item') {
                $list .= self::item($node, $context);
                continue;
            }

            if ($list !== '') {
                $html .= '<ul class="tg-course-content__lessons">' . $list . '</ul>';
                $list  = '';
            }

            $html .= sprintf(
                '<details class="tg-course-content__%1$s" open><summary>%2$s'
                . '<span class="tg-course-content__heading">%3$s</span>%4$s</summary>%5$s</details>',
                $node['kind'],
                $node['kind'] === 'topic'
                    ? '<span class="tg-course-content__kind">' . esc_html__('Sub-lesson', 'turgor-exam-engine') . '</span>'
                    : '',
                esc_html((string) $node['title']),
                self::count($node['items'], $context),
                self::renderNodes($node['items'], $context)
            );
        }

        if ($list !== '') {
            $html .= '<ul class="tg-course-content__lessons">' . $list . '</ul>';
        }

        return $html;
    }

    /**
     * "3 lessons · 1 quiz" for a heading, counting into its topics.
     *
     * @param list<array<string, mixed>> $nodes
     */
    private static function count(array $nodes, array $context = []): string
    {
        $lessons  = 0;
        $finished = 0;
        $quizzes  = 0;

        $completed = (array) ($context['completed'] ?? []);

        $walk = static function (array $nodes) use (&$walk, &$lessons, &$finished, &$quizzes, $completed): void {
            foreach ($nodes as $node) {
                if ($node['kind'] !== 'item') {
                    $walk($node['items']);
                } elseif ($node['type'] === 'quiz') {
                    $quizzes++;
                } else {
                    $lessons++;

                    if (isset($completed[(int) $node['id']])) {
                        $finished++;
                    }
                }
            }
        };

        $walk($nodes);

        $parts = [];

        if ($lessons > 0 && $finished > 0) {
            // How far through THIS section, once a student has started it. Only
            // then: "0 of 5 done" on every section of a course nobody has
            // opened is noise, and a visitor has no progress to show.
            $parts[] = sprintf(
                /* translators: 1: lessons finished in this section, 2: lessons in it */
                _n('%1$d of %2$d lesson done', '%1$d of %2$d lessons done', $lessons, 'turgor-exam-engine'),
                $finished,
                $lessons
            );
        } elseif ($lessons > 0) {
            /* translators: %d: number of lessons */
            $parts[] = sprintf(_n('%d lesson', '%d lessons', $lessons, 'turgor-exam-engine'), $lessons);
        }

        if ($quizzes > 0) {
            /* translators: %d: number of quizzes */
            $parts[] = sprintf(_n('%d quiz', '%d quizzes', $quizzes, 'turgor-exam-engine'), $quizzes);
        }

        return $parts === []
            ? ''
            : '<span class="tg-course-content__count">' . esc_html(implode(' · ', $parts)) . '</span>';
    }

    /**
     * One lesson (with its sub-lessons and quizzes) or one quiz placed in
     * the course, a section or a topic.
     *
     * @param array<string, mixed> $item
     * @param array<string, mixed> $context
     */
    private static function item(array $item, array $context): string
    {
        $id        = (int) $item['id'];
        $hasAccess = (bool) $context['hasAccess'];
        $userId    = (int) $context['userId'];

        // A course-level quiz: its own row, locked like the lessons around it
        // unless the student can open it anyway (it may be open to every
        // signed-in student).
        if ($item['type'] === 'quiz') {
            $isLocked = ! $hasAccess && ! CourseAccess::userCanReadStep($userId, $id);

            return self::tile(self::step($id, (string) $item['title'], 'quiz', $context['completed'], $isLocked, false));
        }

        $sample = $context['samples'][$id] ?? null;

        // A sample readable without logging in beats one that needs it; a
        // visitor already signed in can open either kind.
        $isPreview = ! $hasAccess && $sample !== null && (! $sample['requires_login'] || $userId > 0);
        $isLocked  = ! $hasAccess && ! $isPreview;

        $html = self::step($id, (string) $item['title'], 'lesson', $context['completed'], $isLocked, $isPreview);

        $children = self::children($id, $context['topics'][$id] ?? [], $context['completed'], $isLocked, $isPreview);

        if ($children !== '') {
            $html .= '<li class="tg-course-content__children"><ul>' . $children . '</ul></li>';
        }

        return self::tile($html);
    }

    /**
     * A lesson's topics and its quizzes, in that order.
     *
     * Topics before quizzes, because that is the order a lesson presents them:
     * the quiz is what closes the lesson. Both come from the course builder
     * rather than from post meta - see QuizReader for why those two sources
     * can disagree and which one a student actually sees.
     *
     * @param array<int, array{id:int, title:string}> $topics
     * @param array<int, true>                        $completed
     */
    private static function children(
        int $lessonId,
        array $topics,
        array $completed,
        bool $isLocked,
        bool $isPreview
    ): string {
        $html = '';

        foreach ($topics as $topic) {
            $topicId = (int) $topic['id'];

            $html .= self::step($topicId, (string) $topic['title'], 'topic', $completed, $isLocked, $isPreview);

            // A quiz can hang off a topic rather than off the lesson. Querying
            // only the lesson answers that with silence, which is the same
            // defect QuizReader was built to fix for the app.
            //
            // NESTED, the same way a lesson's own children are - a topic's
            // quiz is subordinate to that topic, not a sibling of it, and the
            // flat list this used to produce put both at the same indent with
            // nothing to say a quiz belonged to the topic just above it
            // rather than to the lesson. StepContents::html() already gets
            // this right for the lesson page; the syllabus did not.
            $nested = QuizReader::forStep($topicId);

            if ($nested !== []) {
                $html .= '<li class="tg-course-content__children"><ul>';

                foreach ($nested as $quiz) {
                    $html .= self::step((int) $quiz['id'], (string) $quiz['title'], 'quiz', $completed, $isLocked, $isPreview);
                }

                $html .= '</ul></li>';
            }
        }

        foreach (QuizReader::forStep($lessonId) as $quiz) {
            $html .= self::step((int) $quiz['id'], (string) $quiz['title'], 'quiz', $completed, $isLocked, $isPreview);
        }

        return $html;
    }

    /**
     * @param array<int, true> $completed
     */
    private static function step(
        int $stepId,
        string $title,
        string $type,
        array $completed,
        bool $isLocked,
        bool $isPreview
    ): string {
        // A quiz is done when it has a passing attempt; quizzes do not write
        // turgee_progress, so without this a passed quiz never got its tick.
        $isComplete = isset($completed[$stepId])
            || ($type === 'quiz' && CompletionRules::hasPassedQuizPost(self::$viewer, $stepId));

        // WHERE THE STUDENT IS, in words and in aria-current - a long syllabus
        // beside a lesson is no use if you cannot find your own place in it.
        $isCurrent = self::$current > 0 && $stepId === self::$current;
        $isNext    = ! $isCurrent && ! $isComplete && self::$nextUp > 0 && $stepId === self::$nextUp;

        return sprintf(
            '<li class="tg-course-content__step tg-course-content__step--%s%s%s%s%s">'
            . '<a href="%s"%s>%s</a>%s%s</li>',
            esc_attr($type),
            $isComplete ? ' is-complete' : '',
            ! $isComplete && $isLocked ? ' is-locked' : '',
            $isCurrent ? ' is-current' : '',
            $isNext ? ' is-next' : '',
            esc_url((string) get_permalink($stepId)),
            $isCurrent ? ' aria-current="page"' : '',
            esc_html($title),
            $isCurrent
                ? '<span class="tg-course-content__here">' . esc_html__('You are here', 'turgor-exam-engine') . '</span>'
                : ($isNext ? '<span class="tg-course-content__next">' . esc_html__('Up next', 'turgor-exam-engine') . '</span>' : ''),

            // A marker with text in it, not a bare tick or a bare padlock. A
            // coloured dot - or an icon alone - is invisible to a screen
            // reader and to anyone who cannot see it, and this is the only
            // signal on the page that a step is finished, free to preview, or
            // out of reach. Completion takes priority: a step completed
            // before access was revoked stays marked as finished rather than
            // reading as locked.
            self::marker($isComplete, $isLocked, $isPreview)
        );
    }

    /**
     * The step whose own page is being rendered, if this syllabus is on one.
     */
    private static function currentStep(): int
    {
        if (! function_exists('is_singular') || ! is_singular()) {
            return 0;
        }

        return (int) get_queried_object_id();
    }

    private static function marker(bool $isComplete, bool $isLocked, bool $isPreview): string
    {
        if ($isComplete) {
            return '<span class="tg-course-content__done">'
                . esc_html__('Completed', 'turgor-exam-engine')
                . '</span>';
        }

        if ($isLocked) {
            return '<span class="tg-course-content__lock">'
                . '<span aria-hidden="true">&#128274;</span> '
                . esc_html__('Locked', 'turgor-exam-engine')
                . '</span>';
        }

        if ($isPreview) {
            return '<span class="tg-course-content__preview">'
                . esc_html__('Free preview', 'turgor-exam-engine')
                . '</span>';
        }

        return '';
    }
}
