<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Read\CourseOutline;
use Turgor\LMS\Read\ProgressReader;
use Turgor\LMS\Write\CompletionRules;

/**
 * The bar under a lesson: where you are, mark it done, and what comes next.
 *
 * THE LAST THING LEARNDASH STILL DOES THAT NOTHING ELSE COULD
 *
 * Everything else on a lesson page survives LearnDash being removed. The body
 * is the post's own content; the syllabus and the progress bar already have
 * replacements. What does not survive is the two controls that make a course a
 * course - the button that records a step as done, and the link to the next
 * one. Without them a student can read a lesson and has no way to finish it or
 * to move on, so progress stops for everybody on the site at once.
 *
 * A FORM, NOT A FETCH
 *
 * The quiz player is JavaScript because a paper must not be baked into a
 * cacheable page. None of that applies here: this is a button that records one
 * fact. A plain POST to admin-post.php works with JavaScript off, survives a
 * double-click through the redirect, and needs no nonce plumbed into a page
 * that would then have to be uncacheable.
 *
 * IT REFUSES OUT LOUD
 *
 * CompletionRules::blockers() returns WHICH topics and quizzes are outstanding
 * rather than a bare false, and that was built so the app could say so. The
 * website gets the same courtesy: a disabled button with no explanation is the
 * commonest support ticket a course site generates.
 */
final class StepChrome
{
    /** admin-post.php action, for both logged-in and (rejected) logged-out posts. */
    public const ACTION = 'turgee_complete_step';

    public const NONCE = 'turgee_complete_step';

    /**
     * @param int $userId 0 for a signed-out visitor, who gets navigation and
     *                    no completion controls.
     */
    public static function html(int $courseId, int $stepId, int $userId): string
    {
        if ($courseId <= 0 || $stepId <= 0) {
            return '';
        }

        $around = CourseOutline::around($courseId, $stepId);

        // Not in this course's outline. Rendering navigation from a course a
        // step does not belong to would offer links to somewhere the student
        // was not, so the bar simply does not appear.
        if ($around['position'] === 0) {
            return '';
        }

        $html = '<div class="tg-step-chrome">';

        // What this page IS, before where it sits. A student landing from a
        // link has no other way to tell a lesson from a quiz on this site,
        // where both are named after the same material.
        $html .= sprintf(
            '<p class="tg-step-chrome__position">'
            . '<span class="tg-step-chrome__kind">%s</span>'
            . '<span class="tg-step-chrome__count">%s</span></p>',
            esc_html(self::kindLabel($stepId)),
            esc_html(sprintf(
                /* translators: 1: this step's number, 2: total steps in the course */
                __('Step %1$d of %2$d', 'turgor-exam-engine'),
                $around['position'],
                $around['total']
            ))
        );

        $html .= self::completion($courseId, $stepId, $userId);
        $html .= self::navigation($around);

        return $html . '</div>';
    }

    /**
     * A slim bar fixed to the bottom of the viewport, always on screen while
     * reading - not just once a student scrolls past the lesson body to
     * reach the full chrome above.
     *
     * REPORTED DIRECTLY: a student reading a long lesson had no way to see
     * what came next - the quiz, the next lesson - without scrolling all
     * the way down first, and on a phone that is most of the page. This is
     * the same "what's next" html() already computes, just surfaced where a
     * student is actually looking rather than where the content happens to
     * end.
     *
     * ONE ACTION, NOT THE WHOLE BAR REPEATED. Mark Complete and the blocked-
     * requirements list stay exactly where html() already puts them - this
     * shows only the single most useful next step: the button if there is
     * one outstanding, otherwise the next link. Cramming everything html()
     * shows into a strip this short would make it as hard to scan as the
     * thing it replaces.
     */
    public static function stickyBar(int $courseId, int $stepId, int $userId): string
    {
        if ($courseId <= 0 || $stepId <= 0) {
            return '';
        }

        $around = CourseOutline::around($courseId, $stepId);

        if ($around['position'] === 0) {
            return '';
        }

        $isComplete = $userId > 0
            && isset(ProgressReader::completedSteps($userId, $courseId)[$stepId]);

        // Same priority every time: finish THIS step before being pointed at
        // the next one. A "Next" bar that ignores an outstanding Mark
        // Complete would make the sticky version teach a different order
        // than the full chrome does.
        if (
            $userId > 0
            && ! $isComplete
            && CompletionRules::blockers($userId, $stepId, $courseId) === []
        ) {
            return sprintf(
                '<div class="tg-step-sticky"><form class="tg-step-sticky__form" method="post" action="%s">'
                . '%s'
                . '<input type="hidden" name="action" value="%s">'
                . '<input type="hidden" name="turgee_step" value="%d">'
                . '<input type="hidden" name="turgee_course" value="%d">'
                . '<button type="submit" class="tg-step-sticky__button">%s</button>'
                . '</form></div>',
                esc_url(admin_url('admin-post.php')),
                wp_nonce_field(self::NONCE, '_wpnonce', true, false),
                esc_attr(self::ACTION),
                $stepId,
                $courseId,
                esc_html__('Mark complete', 'turgor-exam-engine')
            );
        }

        if ($around['next'] === null) {
            return '';
        }

        $step = $around['next'];
        $type = (string) ($step['type'] ?? 'lesson');

        return sprintf(
            '<div class="tg-step-sticky"><a class="tg-step-sticky__link tg-step-sticky__link--%1$s" href="%2$s">'
            . '<span class="tg-step-sticky__direction">%3$s</span>'
            . '<span class="tg-step-sticky__title">%4$s</span></a></div>',
            esc_attr($type),
            esc_url((string) get_permalink((int) $step['id'])),
            esc_html(self::directionLabel('next', $type)),
            esc_html((string) $step['title'])
        );
    }

    /**
     * The mark-complete control, or the reason there isn't one.
     */
    private static function completion(int $courseId, int $stepId, int $userId): string
    {
        if ($userId <= 0) {
            return '';
        }

        if (isset(ProgressReader::completedSteps($userId, $courseId)[$stepId])) {
            return sprintf(
                '<p class="tg-step-chrome__done">%s</p>',
                esc_html__('Completed', 'turgor-exam-engine')
            );
        }

        $blockers = CompletionRules::blockers($userId, $stepId, $courseId);

        if ($blockers !== []) {
            return self::blocked($blockers);
        }

        return sprintf(
            '<form class="tg-step-chrome__complete" method="post" action="%s">'
            . '%s'
            . '<input type="hidden" name="action" value="%s">'
            . '<input type="hidden" name="turgee_step" value="%d">'
            . '<input type="hidden" name="turgee_course" value="%d">'
            . '<button type="submit" class="tg-step-chrome__button">%s</button>'
            . '</form>',
            esc_url(admin_url('admin-post.php')),
            wp_nonce_field(self::NONCE, '_wpnonce', true, false),
            esc_attr(self::ACTION),
            $stepId,
            $courseId,
            esc_html__('Mark complete', 'turgor-exam-engine')
        );
    }

    /**
     * Names what is outstanding, and links to it.
     *
     * A disabled button that will not say why is the commonest support ticket
     * a course site generates. blockers() already knows which topic or quiz is
     * missing - refusing to pass that on would be throwing the answer away at
     * the last step.
     *
     * @param array<int, array{id:int, type:string, title:string}> $blockers
     */
    private static function blocked(array $blockers): string
    {
        $items = '';

        foreach ($blockers as $blocker) {
            $items .= sprintf(
                '<li><a href="%s">%s</a></li>',
                esc_url((string) get_permalink((int) $blocker['id'])),
                esc_html((string) $blocker['title'])
            );
        }

        return sprintf(
            '<div class="tg-step-chrome__blocked"><p>%s</p><ul>%s</ul></div>',
            esc_html(sprintf(
                /* translators: %d: how many steps are outstanding */
                _n(
                    'Finish this first, then you can mark the lesson complete:',
                    'Finish these first, then you can mark the lesson complete:',
                    count($blockers),
                    'turgor-exam-engine'
                ),
                count($blockers)
            )),
            $items
        );
    }

    /**
     * @param array{previous:array<string, mixed>|null, next:array<string, mixed>|null} $around
     */
    private static function navigation(array $around): string
    {
        $html = '<nav class="tg-step-chrome__nav">';

        foreach (['previous', 'next'] as $direction) {
            if ($around[$direction] === null) {
                continue;
            }

            $step = $around[$direction];
            $type = (string) ($step['type'] ?? 'lesson');

            $html .= sprintf(
                '<a class="tg-step-chrome__%1$s tg-step-chrome__link--%2$s" href="%3$s">'
                . '<span class="tg-step-chrome__direction">%4$s</span>'
                . '<span class="tg-step-chrome__title">%5$s</span></a>',
                esc_attr($direction === 'previous' ? 'prev' : 'next'),
                esc_attr($type),
                esc_url((string) get_permalink((int) $step['id'])),
                esc_html(self::directionLabel($direction, $type)),
                esc_html((string) $step['title'])
            );
        }

        return $html . '</nav>';
    }

    /**
     * What kind of step the reader is currently on.
     *
     * Read from the post type rather than from the outline, because it is a
     * fact about the page and must be right even where the outline is not -
     * a step the course does not list still knows what it is.
     */
    public static function kindLabel(int $stepId): string
    {
        switch (Types::kindOf((string) get_post_type($stepId))) {
            case 'topic':
                return __('Sub-lesson', 'turgor-exam-engine');
            case 'quiz':
                return __('Quiz', 'turgor-exam-engine');
            default:
                return __('Lesson', 'turgor-exam-engine');
        }
    }

    /**
     * "Next quiz" rather than "Next".
     *
     * REPORTED FROM THE SITE: "it is not evident whether its quiz or lesson".
     * The eyebrow said NEXT and the line under it was a title - and a title
     * here reads the same either way, because a lesson called "DNA
     * Replication: Elongation, Termination and Regulation" and the quiz on it
     * are named after the same material.
     *
     * That matters more than it looks. A student who thinks Next is the next
     * lesson clicks expecting to read and lands mid-assessment; one who thinks
     * it is a quiz puts it off and stops. Neither can tell before clicking,
     * and the outline knew the answer all along - CourseOutline::steps()
     * carries `type` on every step and nothing was using it.
     *
     * Whole strings per combination rather than "Next %s", because a
     * translator needs the sentence: languages that inflect the noun after a
     * word like "next" cannot assemble one from two fragments.
     */
    public static function directionLabel(string $direction, string $type): string
    {
        if ($direction === 'previous') {
            switch ($type) {
                case 'quiz':
                    return __('Previous quiz', 'turgor-exam-engine');
                case 'topic':
                    return __('Previous topic', 'turgor-exam-engine');
                default:
                    return __('Previous lesson', 'turgor-exam-engine');
            }
        }

        switch ($type) {
            case 'quiz':
                return __('Next quiz', 'turgor-exam-engine');
            case 'topic':
                return __('Next topic', 'turgor-exam-engine');
            default:
                return __('Next lesson', 'turgor-exam-engine');
        }
    }

    /**
     * The step a student is sent back to after marking one complete.
     *
     * The NEXT step when there is one, so finishing a lesson moves them
     * forward rather than leaving them re-reading what they just finished.
     * The step itself at the end of a course, because there is nowhere else
     * to go and a redirect to nothing is a blank page.
     */
    public static function afterCompleting(int $courseId, int $stepId): string
    {
        $around = CourseOutline::around($courseId, $stepId);

        $target = $around['next'] === null ? $stepId : (int) $around['next']['id'];

        return (string) get_permalink($target);
    }

    /**
     * May this user mark this step complete?
     *
     * Access is checked HERE as well as in the route that does the same job,
     * because a form post is a different door into the same write - and a
     * write that trusts the page it was posted from is not checked at all.
     */
    public static function mayComplete(int $userId, int $stepId): bool
    {
        return $userId > 0 && CourseAccess::userCanReadStep($userId, $stepId);
    }
}
