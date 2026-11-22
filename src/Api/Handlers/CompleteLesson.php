<?php
declare(strict_types=1);

namespace Turgor\LMS\Api\Handlers;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Write\CompleteLesson as Writer;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * POST turgee/v1/lessons/{id}/complete - the only write in the programme.
 *
 * The response shape is fixed by LessonCompleteResponseDto: lesson_id,
 * course_id and is_completed, all non-null in Kotlin. Installed APKs cannot be
 * fixed, so a key may be added but never renamed or removed.
 *
 * WHICH COURSE, AND WHY THERE IS NOTHING TO DECIDE
 *
 * The app sends a lesson ID and no course, so the course is resolved here. That
 * looks like it needs a tie-breaker - a lesson in two courses, a completion
 * landing on the one the student cannot open - and this handler was first
 * written with one: candidate courses, filtered by access, then by existing
 * progress.
 *
 * All of it was unreachable. CourseStructureImporter REFUSES to import a lesson
 * into a second course:
 *
 *   "Lesson 6 is already assigned to course 7 and cannot also be imported into
 *    course 8. A lesson belongs to exactly one course."
 *
 * So the ambiguity cannot exist in turgee_course_structure, and code written to
 * resolve it could never run. Dead code that appears to handle a case is worse
 * than no code, because the next reader believes the case is handled.
 *
 * What is left is the plain lookup, and a test pinning the invariant that makes
 * it safe - so that if the importer ever relaxes that rule, something fails
 * loudly here rather than silently recording a completion against whichever
 * course a LIMIT 1 happened to return.
 */
final class CompleteLesson
{
    /**
     * @return WP_REST_Response|WP_Error
     */
    public static function handle(WP_REST_Request $request)
    {
        $userId   = get_current_user_id();
        $lessonId = (int) $request['lesson_id'];

        $courseId = CourseAccess::courseIdForUserStep($userId, $lessonId);

        if ($courseId === null) {
            return new WP_Error(
                'tg_lesson_not_in_course',
                __('That lesson is not part of any course.', 'turgor-exam-engine'),
                ['status' => 404]
            );
        }

        try {
            $result = Writer::complete($userId, $lessonId, $courseId);
        } catch (Throwable $e) {
            // Nothing was recorded - the writer rolls back before it throws -
            // so the app is told plainly rather than shown a success it would
            // stop retrying against.
            return new WP_Error(
                'tg_complete_failed',
                __('The completion could not be recorded.', 'turgor-exam-engine'),
                ['status' => 500]
            );
        }

        // Matches the legacy's 409 and its code exactly - lb_mark_lesson_complete()
        // returned 'lb_cannot_complete' / "Lesson cannot be marked complete yet"
        // whenever LearnDash refused. The status and code are preserved because
        // an installed APK may branch on them; what has changed is only WHO
        // decided, and that the answer now says which steps are outstanding.
        if ($result['refused']) {
            return new WP_Error(
                'lb_cannot_complete',
                self::refusalMessage($result['blockers']),
                [
                    'status'   => 409,
                    'blockers' => $result['blockers'],
                ]
            );
        }

        return new WP_REST_Response([
            'lesson_id'    => $result['lesson_id'],
            'course_id'    => $result['course_id'],
            'is_completed' => $result['is_completed'],
        ]);
    }

    /**
     * Says what is actually outstanding.
     *
     * The legacy could only ever say "not yet", because LearnDash's `false`
     * carries no reason. Naming the steps is the practical gain from owning
     * the rule, so it should reach the student rather than stopping at a log.
     *
     * @param array<int, array{id:int, type:string, title:string}> $blockers
     */
    private static function refusalMessage(array $blockers): string
    {
        $titles = array_values(array_filter(array_column($blockers, 'title')));

        if ($titles === []) {
            return __('Lesson cannot be marked complete yet', 'turgor-exam-engine');
        }

        return sprintf(
            /* translators: %s: the titles of the steps still to finish, separated by commas */
            _n('Finish this first: %s', 'Finish these first: %s', count($titles), 'turgor-exam-engine'),
            implode(', ', array_slice($titles, 0, 5))
        );
    }
}
