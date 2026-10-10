<?php
declare(strict_types=1);

namespace Turgor\LMS\Api\Handlers;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Read\CourseReader;
use WP_REST_Request;
use WP_REST_Response;

/**
 * GET turgee/v1/courses - the catalogue, and the storefront.
 *
 * WHAT CHANGES, AND WHAT DELIBERATELY DOES NOT
 *
 * `progress` and `completed_lessons` come from turgee_course_progress_cache instead
 * of the legacy's mixed-unit arithmetic - see CourseReader for the defect. On
 * live data that moves four numbers, one of which is an impossible 113%.
 *
 * `last_lesson` keeps its inherited meaning exactly: the first INCOMPLETE
 * lesson, not the last completed one. It is misnamed, and renaming it is not
 * this route's business.
 *
 * `last_lesson_id` is NEW. CourseDto has always declared it and the legacy has
 * never sent it, so the app has only ever seen null there. Additive, and paired
 * with last_lesson so the id names the lesson in the title.
 *
 * THE GROUPS ARE THE STOREFRONT
 *
 * After the course loop the legacy appends every published `groups` post the
 * user is NOT a member of, shaped as a pseudo-course with `is_bundle: true` and
 * its own ACF price fields. That is not a LearnDash artefact to be cleaned up -
 * it is how every bundle purchase card reaches the app. Serving only
 * sfwd-courses would make them all disappear.
 *
 * They belong to turgee_products, via Read\StorefrontReader - which moved to
 * Turgor Exam Engine Pro along with Products. This route stays claimed and keeps
 * serving real courses either way; 'turgee_lms_storefront_groups_for_user' is
 * what Pro answers with the group cards when it is active, and a Free-only
 * install simply appends none.
 */
final class Courses
{
    public static function handle(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();

        // One query, and it primes the post and meta caches every field below
        // reads from - titles, excerpts, thumbnails, ACF, and ld_course_steps
        // for bundle detection.
        $courses = get_posts([
            'post_type'        => Types::course(),
            'post_status'      => 'publish',
            'posts_per_page'   => -1,
            'suppress_filters' => false,
        ]);

        $courseIds = array_map(static fn ($post): int => (int) $post->ID, $courses);

        $progress = CourseReader::progress($userId, $courseIds);
        $lessons  = CourseReader::lessonCounts($courseIds);
        $next     = CourseReader::nextLesson($userId, $courseIds);

        // Components are resolved before the access call so a bundle's parts
        // are answered in the same batch as the courses themselves, rather than
        // one sfwd_lms_has_access() per component per bundle.
        $components = [];

        foreach ($courseIds as $courseId) {
            $components[$courseId] = CourseReader::bundleComponents($courseId);
        }

        $access = CourseAccess::forUser(
            $userId,
            array_merge($courseIds, ...array_values($components))
        );

        $payload = [];

        foreach ($courses as $post) {
            $courseId = (int) $post->ID;
            $cached   = $progress[$courseId] ?? null;
            $bundle   = $components[$courseId];

            $payload[] = [
                'id'            => $courseId,
                // html_entity_decode: a title pasted from Word/Docs can store
                // an en dash etc. as literal "&#8211;" text rather than the
                // real character, which survives get_the_title() untouched -
                // this is JSON, not HTML, so nothing downstream unescapes it.
                'title'         => html_entity_decode((string) get_the_title($courseId), ENT_QUOTES, 'UTF-8'),
                'excerpt'       => (string) get_the_excerpt($courseId),
                'thumbnail_url' => get_the_post_thumbnail_url($courseId, 'large') ?: null,

                // A student with no cache row gets 0, not a missing key. Gson
                // would paper over the gap with its own default and the field
                // would go quietly wrong.
                'progress'          => $cached['percent'] ?? 0,
                // total_lessons is NOT a per-user fact - every student sees
                // the same course content, so it never belonged in a
                // per-user cache row to begin with. It used to prefer
                // $cached['total_lessons'], but `??` only falls through on
                // null, not on 0 - a cache row created before this course
                // had any lessons (or before content was added/changed
                // later) pins it at a stale 0 forever, even though
                // lessonCounts() below is always live and correct (the same
                // turgee_course_structure table StructureReader's own
                // /turgee/v1/lessons reads). Always uses the live count now.
                'total_lessons'     => $lessons[$courseId] ?? 0,
                'completed_lessons' => $cached['completed_lessons'] ?? 0,

                'last_lesson'    => $next[$courseId]['title'] ?? null,
                'last_lesson_id' => $next[$courseId]['id'] ?? null,

                'is_bundle'       => $bundle !== [],
                'bundle_owns_all' => self::ownsAll($userId, $bundle, $access),

                'enrolled' => $access[$courseId] ?? false,
                'acf'      => self::acf($courseId),

                /**
                 * Filters in this course's Google Play product id, so the
                 * app can offer it for purchase without needing its own
                 * app-side release for every new paid course - see
                 * Turgor Exam Engine Pro's CourseProductLookup::playProductIdFor()
                 * for the Products-table lookup that answers this, and
                 * that plugin's own bootstrap for the filter registration.
                 * Null on a Free-only install (nothing answers), same as
                 * every other Pro-only field this route already carries.
                 *
                 * @param string|null $default Always null - core has no
                 *                              Products entity of its own.
                 * @param int         $courseId
                 */
                'google_product_id' => apply_filters('turgee_lms_google_product_id_for_course', null, $courseId),

                /**
                 * Whether this course is a content-free "storefront
                 * wrapper" a Product built entirely from more than one
                 * course auto-creates for itself, purely so the app has
                 * something to show a purchase card for - see Turgor Exam Engine
                 * Pro's ProductBuilder::ensureBundleStorefrontCourse() for
                 * why one exists at all, and CourseProductLookup::
                 * isStorefrontWrapper() for what answers this. False on a
                 * Free-only install and for every ordinary course, same as
                 * every other Pro-only field this route already carries -
                 * the app hides a wrapper from its normal course list
                 * once enrolled, since it has no real lessons to show
                 * there.
                 *
                 * @param bool $default Always false - core has no Products
                 *                      entity of its own.
                 * @param int  $courseId
                 */
                'is_storefront_wrapper' => apply_filters('turgee_lms_course_is_storefront_wrapper', false, $courseId),
            ];
        }

        /**
         * Filters the group-derived storefront "pseudo-course" cards
         * appended after the real courses in this response.
         *
         * @param array<int, array<string, mixed>> $groups Empty by default -
         *                                                  nothing registers
         *                                                  this without
         *                                                  Turgor Exam Engine Pro
         *                                                  active.
         * @param int                               $userId
         */
        foreach (apply_filters('turgee_lms_storefront_groups_for_user', [], $userId) as $group) {
            $payload[] = $group;
        }

        return new WP_REST_Response($payload, 200);
    }

    /**
     * Whether the student already owns every course inside a bundle.
     *
     * null for a course that is not a bundle, and null when logged out - the
     * legacy leaves it null in both cases, and CourseDto types it as a nullable
     * Boolean precisely because "not applicable" is a real answer here.
     *
     * @param int[]            $components
     * @param array<int, bool> $access
     */
    private static function ownsAll(int $userId, array $components, array $access): ?bool
    {
        if ($components === [] || $userId <= 0) {
            return null;
        }

        foreach ($components as $componentId) {
            if (($access[$componentId] ?? false) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, string|null>
     */
    private static function acf(int $courseId): array
    {
        // ACF is not this plugin's dependency, and a site without it must still
        // return the keys - AcfFields is a declared Kotlin type, and dropping
        // the object entirely is a different shape from an object of nulls.
        $get = static function (string $field) use ($courseId): ?string {
            if (! function_exists('get_field')) {
                return null;
            }

            $value = get_field($field, $courseId);

            return is_scalar($value) ? (string) $value : null;
        };

        return [
            'marketing_offer'     => $get('marketing_offer'),
            'original_price_text' => $get('original_price'),
        ];
    }
}
