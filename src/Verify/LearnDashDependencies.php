<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Api\Legacy;
use Turgor\LMS\Content\PostTypes;

/**
 * What breaks the day LearnDash is switched off?
 *
 * WHY THIS MATTERS MORE THAN THE BENCHMARK
 *
 * Timing the endpoints answered the question the plan asked, and the answer was
 * that speed is not what this rewrite delivers: two endpoints modestly faster,
 * one level, all four an order of magnitude inside their targets. Nine
 * milliseconds is not a reason to maintain a second source of truth.
 *
 * The reason that does hold is that the site keeps working when LearnDash is
 * removed. That claim has never been checked either - and unlike the speed
 * claim, it is the one the whole programme rests on.
 *
 * This lists every LearnDash function the SERVING code still calls, which
 * routes depend on it, and what actually happens when it is gone. Not the
 * importers: those run once, before the switch-off, and are allowed to need
 * LearnDash. Only the paths that answer a request from a phone.
 *
 * THE POST TYPES: A CONCLUSION RECORDED HERE THAT WAS HALF RIGHT
 *
 * This file used to say the LearnDash post types were not a dependency at all.
 * The evidence was real - nothing in the test suite registers them and every
 * read test passes - but it only covers QUERIES:
 *
 *     get_posts(['post_type' => 'sfwd-quiz'])   still returns its rows
 *     get_the_title($quizId)                    still returns the title
 *
 * Neither touches the part that breaks. Measured, by registering the type with
 * a rewrite slug, taking a permalink, then unregistering it:
 *
 *     with LearnDash      https://example.org/quiz/cell-biology/
 *     without             https://example.org/?p=4       <- and that 404s
 *
 * `get_permalink()` falls back to the ugly form, and WordPress will not serve
 * a single post whose type is not registered and publicly queryable. That URL
 * is QuizDto.url and the lesson URL, which the app opens in a WebView, so each
 * one becomes a blank screen. The old pretty URLs keep matching for a while
 * purely because rewrite rules are cached in an option, and they resolve to an
 * empty query rather than to the quiz even then.
 *
 * Content\PostTypes is the answer - it replays a captured registration for any
 * type nothing else has registered. The entry below reports whether that
 * capture has been taken, because until it has, this is still a blocker.
 *
 * READ-ONLY.
 */
final class LearnDashDependencies
{
    /**
     * @return array<int, array{
     *   name:string, kind:string, present:bool, routes:string,
     *   consequence:string, severity:string
     * }>
     */
    public static function all(): array
    {
        $rows = [
            [
                'name'        => 'learndash_can_user_autoenroll_courses',
                'kind'        => 'function',
                'present'     => function_exists('learndash_can_user_autoenroll_courses'),
                'routes'      => 'lesson_detail, complete_lesson (permission check)',
                'consequence' => 'Falls back to manage_options. Administrators keep access; '
                    . 'GROUP LEADERS LOSE IT, because LearnDash\'s rule is wider than ours. '
                    . 'A staff member sees a lock, which is the safe direction - no student '
                    . 'gains access they did not have.',
                'severity'    => 'handled',
            ],
            [
                'name'        => 'learndash_group_users_<id> (usermeta)',
                'kind'        => 'data in wp_usermeta, NOT a LearnDash function',
                'present'     => true,
                'routes'      => 'courses (storefront tiles)',
                'consequence' => 'Nothing. This WAS learndash_is_user_in_group(), and was the '
                    . 'last LearnDash function in any read path. Membership is an ordinary '
                    . 'meta row that LearnDash happens to create, so StorefrontReader reads it '
                    . 'directly and it survives LearnDash being deactivated, uninstalled or '
                    . 'deleted. Group HIERARCHY is not expanded: a member of a parent group '
                    . 'would still be shown a child group\'s upsell tile, which is an offer '
                    . 'for something they can already reach, not a loss of access.',
                'severity'    => 'handled',
            ],
            [
                'name'        => 'learndash_process_mark_complete',
                'kind'        => 'function',
                'present'     => function_exists('learndash_process_mark_complete'),
                'routes'      => 'complete_lesson (mirror only)',
                'consequence' => 'Completions are still recorded in turgee_progress and the student '
                    . 'is unaffected. Only the mirror into LearnDash stops, and absence is '
                    . 'deliberately not logged as a failure - otherwise every completion '
                    . 'would file one.',
                'severity'    => 'handled',
            ],
            [
                'name'        => 'groups (post type)',
                'kind'        => 'post type',
                'present'     => post_type_exists('groups'),
                'routes'      => 'courses (storefront tiles)',
                'consequence' => 'Same tiles as above. An unregistered post type still returns '
                    . 'rows from get_posts(), so the TILES survive - this one is about '
                    . 'LearnDash\'s data being gone, not its registration. Groups have no '
                    . 'public URL, so the permalink problem below does not apply to them.',
                'severity'    => 'degrades',
            ],
            [
                'name'        => 'sfwd-* post type REGISTRATION (URLs, not queries)',
                'kind'        => 'post type',
                'present'     => post_type_exists('sfwd-quiz'),
                'routes'      => 'quizzes, lesson_detail, courses - every `url` field the app '
                    . 'opens in a WebView',
                'consequence' => self::postTypeConsequence(),
                'severity'    => PostTypes::status()['ready'] ? 'handled' : 'blocks',
            ],
        ];

        // Two files that only ever existed on the site this plugin was first
        // built for (lb-app-api.php, class-lb-rest.php). Listed only where
        // they are actually loaded; on any other site there is nothing to say.
        if (Legacy::has(Legacy::LESSON_DETAIL)) {
            $rows[] = [
                'name'        => Legacy::LESSON_DETAIL . '()',
                'kind'        => 'legacy function (lb-app-api.php, NOT LearnDash)',
                'present'     => Legacy::has(Legacy::LESSON_DETAIL),
                'routes'      => 'lesson_detail (no longer called)',
                'consequence' => 'Nothing. This was the last blocking dependency and it is '
                    . 'resolved: LessonHtml and LessonReader carry the pipeline - document '
                    . 'wrapper stripping, chapter CSS scoping, SVG-safe wpautop, the heading '
                    . 'sorter and the app stylesheet. Elementor is still called for the '
                    . 'lessons built with it, which is not a dependency worth avoiding since '
                    . 'Elementor is not being removed. The function may still exist on the '
                    . 'site; nothing calls it.',
                'severity'    => 'handled',
            ];
        }

        if (Legacy::has(Legacy::DASHBOARD_DATA)) {
            $rows[] = [
                'name'        => Legacy::DASHBOARD_DATA . '::get_user_summary()',
                'kind'        => 'legacy class (class-lb-rest.php, NOT LearnDash)',
                'present'     => Legacy::has(Legacy::DASHBOARD_DATA),
                'routes'      => 'dashboard_summary (no longer called)',
                'consequence' => 'Nothing. This was the last blocking dependency and it is '
                    . 'resolved: DashboardReader builds the whole payload from turgee_attempts, '
                    . 'turgee_attempt_answers, turgee_quiz_sections and turgee_course_progress_cache. The class may still exist on the site; nothing '
                    . 'calls it.',
                'severity'    => 'handled',
            ];
        }

        return $rows;
    }

    /**
     * Says which of the two states this site is in, because they need
     * different actions and only one of them is safe to leave alone.
     */
    private static function postTypeConsequence(): string
    {
        $status = PostTypes::status();

        if ($status['ready']) {
            return sprintf(
                'Handled. The registration of %d post types has been captured, so if LearnDash '
                . 'is deactivated this plugin re-registers them from that snapshot and every '
                . 'course, lesson and quiz URL keeps resolving. Currently standing aside for %d '
                . 'type(s) LearnDash still owns and serving %d itself. Re-capture after any '
                . 'LearnDash upgrade that changes a permalink slug.',
                $status['captured'],
                count($status['held_by_others']),
                count($status['registered_by_us'])
            );
        }

        if ($status['captured'] === 0) {
            return 'BLOCKS. No registration has been captured, so there is nothing to '
                . 're-register from. Deactivating LearnDash would leave every course, lesson '
                . 'and quiz post in the database, readable by every query and reachable by no '
                . 'URL: get_permalink() degrades to ?p=ID and WordPress refuses to serve a '
                . 'single post whose type is not registered. Capture it WHILE LEARNDASH IS '
                . 'STILL ACTIVE - once it is gone the slugs cannot be read back.';
        }

        return sprintf(
            'BLOCKS. A snapshot exists but does not cover %s, which %s registered on this site '
            . 'right now. Those URLs would break. Re-capture while LearnDash is active.',
            implode(', ', $status['missing']),
            count($status['missing']) === 1 ? 'is' : 'are'
        );
    }

    /**
     * @return array{present:int, missing:int, blocking:int, degrading:int}
     */
    public static function summary(): array
    {
        $present   = 0;
        $missing   = 0;
        $blocking  = 0;
        $degrading = 0;

        foreach (self::all() as $dependency) {
            if ($dependency['present']) {
                $present++;
                continue;
            }

            $missing++;

            if ($dependency['severity'] === 'blocks') {
                $blocking++;
            } elseif ($dependency['severity'] === 'degrades') {
                $degrading++;
            }
        }

        return [
            'present'   => $present,
            'missing'   => $missing,
            'blocking'  => $blocking,
            'degrading' => $degrading,
        ];
    }
}
