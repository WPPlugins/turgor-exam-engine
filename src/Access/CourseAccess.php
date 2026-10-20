<?php
declare(strict_types=1);

namespace Turgor\LMS\Access;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Read\LessonSampleReader;
use Turgor\LMS\Schema\Tables;

/**
 * "May this student open this course?" - asked in exactly one place.
 *
 * WHY ONE PLACE
 *
 * The Android app carries this, in CourseListViewModel:
 *
 *     val isActuallyUnlocked = course.isEnrolled || (enrollment?.enrolled == true)
 *
 * and a matching precedence chain over three different sources for "where is
 * this student up to". Those chains exist because separate endpoints derived
 * the same answer separately and drifted. Every endpoint in the lb/v1 rewrite
 * calls this function instead, so they cannot.
 *
 * WHAT COUNTS AS ACCESS
 *
 *   1. The course is open        - turgee_course_access.access_mode
 *   2. An unexpired enrollment   - turgee_enrollment, ANY source
 *   3. The auto-enrol capability - checked live, never projected
 *   4. Restricted + Free while logged in, when the site has switched on
 *      FreeCourseAccess (off by default) - see that class
 *
 * Source is deliberately ignored in (2). A direct LearnDash enrollment, a
 * group grant, a Play purchase and a manual admin grant all mean the same
 * thing to a student looking at a lock icon.
 *
 * A FOURTH PATH, BUT ONLY FOR ONE STEP AT A TIME: userCanReadStep() also
 * grants a lesson (and its own topics/quizzes) marked a free sample in
 * turgee_lesson_samples - see sampleGrants(). This is deliberately NOT part of
 * forUser()/userHasAccess(): a sample lesson does not make the COURSE open,
 * only that one lesson readable, so the course page's lock icons and buy CTA
 * are unaffected by it.
 *
 * Capability is (3) rather than a column because roles change without the
 * course changing, so a stored answer would go stale with nothing to
 * invalidate it.
 *
 * Entitlements (sub-project #7) arrive through the filter, not through a
 * fourth branch here.
 */
final class CourseAccess
{
    public static function userHasAccess(int $userId, int $courseId): bool
    {
        return self::forUser($userId, [$courseId])[$courseId] ?? false;
    }

    /**
     * The batch form. GET /courses renders the whole catalogue, so asking per
     * course would be the N+1 this rewrite exists to remove.
     *
     * userHasAccess() delegates here rather than the other way round: one
     * implementation means the catalogue and the course screen cannot give
     * different answers, which is the failure this class was created to
     * prevent. A test asserts the two agree course by course.
     *
     * @param int[] $courseIds
     * @return array<int, bool> keyed by course ID, in the order asked
     */
    public static function forUser(int $userId, array $courseIds): array
    {
        $courseIds = array_values(array_unique(array_map('intval', $courseIds)));

        if ($courseIds === []) {
            return [];
        }

        $open     = self::openCourseIds($courseIds);
        $enrolled = $userId > 0 ? self::enrolledCourseIds($userId, $courseIds) : [];

        // Restricted + Free, for a logged-in student, when the site has
        // turned on FreeCourseAccess - see that class for why this is a
        // grant here and the enrolment row is written only on opening.
        $free = FreeCourseAccess::grantedCourseIds($userId, $courseIds);

        // Resolved once for the whole batch: it does not vary by course, and
        // it is the only branch that can touch the users table.
        $canAutoEnroll = self::canAutoEnroll($userId);

        $access = [];

        foreach ($courseIds as $courseId) {
            $hasAccess = $canAutoEnroll
                || isset($open[$courseId])
                || isset($enrolled[$courseId])
                || isset($free[$courseId]);

            /**
             * Filters whether a user may open a course.
             *
             * This is the seam sub-project #7 lands entitlements on. It can
             * grant and revoke - a licence check that has to be able to say no
             * is worth as much as one that can say yes.
             *
             * @param bool $hasAccess Whether access is granted.
             * @param int  $userId    User ID. 0 when logged out.
             * @param int  $courseId  Course ID.
             */
            $access[$courseId] = (bool) apply_filters(
                'turgee_user_has_course_access',
                $hasAccess,
                $userId,
                $courseId
            );
        }

        return $access;
    }

    /**
     * Whether a user may READ one step - a lesson, topic or quiz.
     *
     * The live GET /lb/v1/lessons/{id} checks only that the caller is logged
     * in, so any account can read any paid lesson's rendered content by ID.
     * The app never asks for a locked one, which is why nothing looks wrong
     * from a phone; the endpoint does not require the app. This is the guard
     * that closes it, and it is cheaper than the check that is missing:
     * two indexed reads of our own tables rather than sfwd_lms_has_access()
     * walking LearnDash settings, group tables and usermeta per request.
     *
     * A step belonging to no course is REFUSED for ordinary users. An orphan -
     * a lesson pulled out of its course, or an ID that was never in one - must
     * not become readable simply because nothing claims it. Staff keep access
     * so content mid-edit can still be opened.
     */
    public static function userCanReadStep(int $userId, int $stepId): bool
    {
        $courseIds = self::courseIdsForStep($stepId);

        if ($courseIds === []) {
            return self::canAutoEnroll($userId) || self::isOpenQuiz($userId, $stepId);
        }

        foreach (self::forUser($userId, $courseIds) as $courseId => $granted) {
            // Access to the course is not enough while the step is still held
            // back by a drip schedule (Access\Drip).
            if ($granted && ! Drip::isHeld($userId, $stepId, (int) $courseId)) {
                return true;
            }
        }

        return self::sampleGrants($userId, $stepId, $courseIds) || self::isOpenQuiz($userId, $stepId);
    }

    /**
     * A quiz its admin opened to every signed-in student (Quiz settings >
     * "Open to every signed-in student") - a standalone mock test, in no
     * course or in one the student is not enrolled on.
     *
     * Opt-in per quiz, never implied by the quiz being in no course: on a
     * site that came from LearnDash, a quiz taken out of a paid course must
     * not become free by that alone. Signed-in only, because an attempt
     * belongs to a user.
     */
    private static function isOpenQuiz(int $userId, int $stepId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT open_to_all FROM %i WHERE quiz_post_id = %d',
            Tables::quizzes(),
            $stepId
        )) === 1;
    }

    /**
     * The free-preview exception: a lesson marked as a sample in at least one
     * of $courseIds makes IT AND ITS OWN TOPICS AND QUIZZES readable, without
     * the ordinary course-access checks above - subject to the lesson's own
     * requires_login rule.
     *
     * A TOPIC OR QUIZ INHERITS ITS LESSON'S SAMPLE STATUS. turgee_lesson_samples
     * is keyed on lessons only (see its schema docblock) - marking a lesson a
     * sample and then finding its own quiz still locked would be a visible
     * inconsistency CourseContent's syllabus badge cannot paper over, since
     * that badge and this gate are required to agree. lessonIdForStep()
     * resolves $stepId to the lesson it belongs to (itself, if $stepId
     * already is one) before asking whether THAT lesson is a sample.
     *
     * @param int[] $courseIds
     */
    private static function sampleGrants(int $userId, int $stepId, array $courseIds): bool
    {
        $lessonId = self::lessonIdForStep($stepId);

        if ($lessonId === null) {
            return false;
        }

        $requiresLogin = LessonSampleReader::requiresLoginFor($lessonId, $courseIds);

        if ($requiresLogin === null) {
            return false;
        }

        return ! $requiresLogin || $userId > 0;
    }

    /**
     * The lesson $stepId belongs to - itself, if it already is one; the
     * lesson it hangs off, if it is a topic or a quiz. Null for a
     * course-level quiz, which has no lesson to inherit a sample flag from.
     */
    private static function lessonIdForStep(int $stepId): ?int
    {
        global $wpdb;

        $isLesson = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i
              WHERE item_id = %d AND item_type = 'lesson'",
            Tables::courseStructure(),
            $stepId
        ));

        if ($isLesson > 0) {
            return $stepId;
        }

        $lessonId = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT lesson_id FROM %i WHERE item_id = %d LIMIT 1',
            Tables::lessonStructure(),
            $stepId
        ));

        return $lessonId > 0 ? $lessonId : null;
    }

    /**
     * EVERY course a step belongs to, not one of them.
     *
     * A STEP CAN BE IN MORE THAN ONE COURSE, AND ASKING FOR "THE" COURSE
     * LOCKED STUDENTS OUT OF LESSONS THEY HAD PAID FOR.
     *
     * turgee_course_structure is UNIQUE on (course_id, item_type, item_id), so the
     * same lesson may legitimately appear under several courses - a basic and
     * an advanced course sharing a foundation lesson, a bundle re-listing a
     * component. turgee_lesson_structure is UNIQUE on (lesson_id, item_type,
     * item_id) and lets a topic hang off more than one lesson the same way.
     *
     * courseIdForStep() took the first row with LIMIT 1 and no ORDER BY, which
     * is not merely arbitrary but unstable, and userCanReadStep() then asked
     * about whatever came back. A student enrolled on course A opening a
     * lesson shared with course B was told they were not enrolled - true of B,
     * and no answer at all to the question they asked.
     *
     * REPORTED FROM THE SITE as Next and Previous refusing lessons inside a
     * course the student was reading. The lesson they opened resolved to their
     * course; its neighbours resolved to the other one. Nothing about it looks
     * like a shared-content problem from the outside, which is why the check
     * now takes the whole set and grants on ANY of them.
     *
     * @return int[]
     */
    public static function courseIdsForStep(int $stepId): array
    {
        global $wpdb;

        if ($stepId <= 0) {
            return [];
        }

        // Lessons and course-level quizzes only. A section or topic row's
        // item_id is a turgee_sections id, not a post ID, and matching it
        // would tie post 42 to whichever course has section 42.
        $direct = $wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT course_id FROM %i WHERE item_id = %d AND item_type IN (%s, %s)',
            Tables::courseStructure(),
            $stepId,
            'lesson',
            'quiz'
        ));

        $viaLesson = $wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT cs.course_id
               FROM %i ls
               JOIN %i cs ON cs.item_id = ls.lesson_id
              WHERE ls.item_id = %d
                AND cs.item_type = %s',
            Tables::lessonStructure(),
            Tables::courseStructure(),
            $stepId,
            'lesson'
        ));

        $ids = array_map('intval', array_merge((array) $direct, (array) $viaLesson));
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));

        // Deterministic, so two calls in one request cannot disagree about
        // which course a step is in - the instability that made the original
        // bug intermittent rather than obvious.
        sort($ids);

        return $ids;
    }

    /**
     * One course a step belongs to, for callers that can only hold one.
     *
     * PREFER courseIdForUserStep() WHERE A USER IS IN HAND. This answers with
     * the lowest course ID when a step is shared, which is deterministic and
     * still not necessarily the course the student is reading in.
     *
     * This replaces learndash_get_course_id(), which resolves the same
     * question through post meta.
     */
    public static function courseIdForStep(int $stepId): ?int
    {
        return self::courseIdsForStep($stepId)[0] ?? null;
    }

    /**
     * The course to show a given user for a given step.
     *
     * The one they can actually reach, because that is the course whose
     * syllabus, position and Next link mean anything to them. A step shared
     * between a course they own and one they do not must resolve to theirs -
     * otherwise the bar reads "Step 4 of 30" from a course they have never
     * seen and Next points somewhere they will be refused.
     */
    public static function courseIdForUserStep(int $userId, int $stepId): ?int
    {
        $courseIds = self::courseIdsForStep($stepId);

        if ($courseIds === []) {
            return null;
        }

        foreach (self::forUser($userId, $courseIds) as $courseId => $granted) {
            if ($granted) {
                return (int) $courseId;
            }
        }

        return $courseIds[0];
    }

    /**
     * @param int[] $courseIds
     * @return array<int, true>
     */
    private static function openCourseIds(array $courseIds): array
    {
        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($courseIds), '%d'));

        // A course with no row is absent from this result, and therefore
        // restricted. That is the same fail-safe direction as the column
        // default: a course the importer never reached must not read as free.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT course_id FROM %i
             WHERE access_mode = %s AND course_id IN ({$placeholders})",
            Tables::courseAccess(),
            'open',
            ...$courseIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        return array_fill_keys(array_map('intval', $rows), true);
    }

    /**
     * @param int[] $courseIds
     * @return array<int, true>
     */
    private static function enrolledCourseIds(int $userId, array $courseIds): array
    {
        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($courseIds), '%d'));

        // expires_at is stored in UTC by every writer (gmdate), so it is
        // compared against UTC_TIMESTAMP() and not NOW(), which follows the
        // MySQL session timezone. On a server running local time those two
        // differ by hours, which would revoke or extend access near midnight.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT course_id FROM %i
             WHERE user_id = %d
               AND course_id IN ({$placeholders})
               AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())",
            Tables::enrollment(),
            $userId,
            ...$courseIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        return array_fill_keys(array_map('intval', $rows), true);
    }

    /**
     * Whether this user reaches any course through a capability.
     *
     * LearnDash's own test is used when LearnDash is loaded, so this does not
     * reimplement its notion of administrators and group leaders. The
     * `manage_options` fallback is for after LearnDash is gone; it is
     * narrower than LearnDash's rule, which errs toward showing a lock to a
     * staff member rather than opening a course to a student.
     */
    private static function canAutoEnroll(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        if (function_exists('learndash_can_user_autoenroll_courses')) {
            return (bool) learndash_can_user_autoenroll_courses($userId);
        }

        return user_can($userId, 'manage_options');
    }
}
