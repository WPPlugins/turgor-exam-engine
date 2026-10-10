<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Rebuilds turgee_sections and turgee_course_structure for a single course from
 * LearnDash's ld_course_steps and course_sections meta.
 *
 * Both tables are derived data, so import is destructive-then-rebuild for the
 * course being imported. Nothing outside that course is touched.
 *
 * A LESSON MAY BE IN MORE THAN ONE COURSE
 *
 * This class used to abort the whole import when it found one, on the stated
 * grounds that "a lesson belongs to exactly one course". That is true of THIS
 * site and is not true of LearnDash: Shared Course Steps is a setting, it ships
 * off but plenty of installs turn it on, and a course library built around
 * reusable lessons is the main reason anybody does.
 *
 * The refusal also contradicted the rest of the plugin. turgee_course_structure is
 * UNIQUE on (course_id, item_type, item_id), so the same lesson in two courses
 * is two perfectly legal rows; CourseAccess::courseIdsForStep was explicitly
 * rewritten to answer for a lesson in several courses; and the course builder
 * puts a warning on the row saying which other course shares it. The importer
 * was the only thing left insisting it could not happen - and it expressed
 * that by refusing to migrate the site at all.
 *
 * WHAT IS GENUINELY SHARED, AND IS WORTH SAYING OUT LOUD
 *
 * turgee_lesson_structure is keyed on lesson_id with no course column, so a shared
 * lesson has ONE set of topics wherever it appears. LearnDash keeps a copy per
 * course in ld_course_steps, and those copies can differ. When they do, the
 * course imported last wins.
 *
 * That is a real limitation of the schema and not a reason to abandon the
 * migration, so it is recorded in notes() and reported rather than thrown.
 */
final class CourseStructureImporter
{
    /** @var list<string> */
    private static array $notes = [];

    /**
     * What the last importCourse() wants somebody to know.
     *
     * Not exceptions, because none of it stops the import; not silence,
     * because a lesson whose topics came from a different course is exactly
     * the kind of thing that is impossible to work out afterwards.
     *
     * @return list<string>
     */
    public static function notes(): array
    {
        return self::$notes;
    }

    public static function importCourse(int $courseId): int
    {
        self::$notes = [];

        // Rebuilds turgee_course_structure and turgee_sections from `ld_course_steps`.
        // After cutover that is not a refresh of the course tree - it is a
        // replacement of whatever the course builder was used to arrange.
        Cutover::guard('the structure of course ' . $courseId);

        global $wpdb;

        $steps    = get_post_meta($courseId, 'ld_course_steps', true);
        $hierarchy = is_array($steps) && isset($steps['steps']['h']) && is_array($steps['steps']['h'])
            ? $steps['steps']['h']
            : [];

        $lessonIds = isset($hierarchy['sfwd-lessons']) && is_array($hierarchy['sfwd-lessons'])
            ? array_map('intval', array_keys($hierarchy['sfwd-lessons']))
            : [];

        $courseQuizIds = isset($hierarchy['sfwd-quiz']) && is_array($hierarchy['sfwd-quiz'])
            ? array_map('intval', array_keys($hierarchy['sfwd-quiz']))
            : [];

        $sectionsJson = (string) get_post_meta($courseId, 'course_sections', true);
        $resolved     = SectionResolver::resolve($lessonIds, $sectionsJson);

        if ($lessonIds === [] && $courseQuizIds === []) {
            $existing = (int) $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE course_id = %d',
                Tables::courseStructure(),
                $courseId
            ));

            if ($existing > 0) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
                throw new \RuntimeException(sprintf(
                    'Refusing to import course %d: ld_course_steps resolved to no lessons or '
                        . 'course-level quizzes, which would destroy %d existing course_structure row(s). '
                        . 'This usually means the meta is missing, malformed, or stale rather than the '
                        . 'course genuinely being empty.',
                    $courseId,
                    $existing
                ));
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }
        }

        $wpdb->query('START TRANSACTION');

        $written  = 0;
        $sectionMap = [];

        try {
            $wpdb->delete(Tables::courseStructure(), ['course_id' => $courseId], ['%d']);
            $wpdb->delete(Tables::sections(), ['course_id' => $courseId], ['%d']);

            foreach ($resolved['sections'] as $section) {
                Writer::insert(
                    Tables::sections(),
                    [
                        'course_id'     => $courseId,
                        'ld_section_id' => $section['ld_id'],
                        'title'         => $section['title'],
                        'description'   => null,
                    ],
                    ['%d', '%d', '%s', '%s'],
                    sprintf('course section (course %d, ld_section %d)', $courseId, $section['ld_id'])
                );
                $sectionMap[$section['ld_id']] = (int) $wpdb->insert_id;

                Writer::insert(
                    Tables::courseStructure(),
                    [
                        'course_id'  => $courseId,
                        'section_id' => null,
                        'item_type'  => 'section',
                        'item_id'    => $sectionMap[$section['ld_id']],
                        'position'   => $section['position'],
                    ],
                    ['%d', '%d', '%s', '%d', '%d'],
                    sprintf('course structure row (course %d, section %d)', $courseId, $sectionMap[$section['ld_id']])
                );
                $written++;
            }

            foreach ($resolved['placements'] as $placement) {
                $sectionId = $placement['section_ld_id'] === null
                    ? null
                    : ($sectionMap[$placement['section_ld_id']] ?? null);

                // A lesson belongs to exactly one course. The DELETE above already
                // cleared this course's own rows, so any surviving 'lesson' row for
                // this item_id necessarily belongs to a DIFFERENT course. Re-importing
                // the same course is therefore safe (its rows are already gone); only
                // a genuine cross-course claim reaches this branch.
                $conflictingCourseId = $wpdb->get_var($wpdb->prepare(
                    'SELECT course_id FROM %i WHERE item_type = %s AND item_id = %d AND course_id != %d LIMIT 1',
                    Tables::courseStructure(),
                    'lesson',
                    $placement['item_id'],
                    $courseId
                ));

                // get_var() returns null both for "no rows" and for "query failed".
                // Conflating them would turn a broken guard into a silently passing
                // one, which is the exact failure this guard exists to prevent.
                if ($wpdb->last_error !== '') {
                    throw new \RuntimeException(sprintf(
                        'Cross-course lesson check failed for lesson %d in course %d: %s',
                        $placement['item_id'],
                        $courseId,
                        $wpdb->last_error
                    ));
                }

                if ($conflictingCourseId !== null) {
                    self::$notes[] = sprintf(
                        'Lesson %d is shared with course %d. Both courses will list it, which is '
                            . 'supported - but a lesson has one set of topics and quizzes wherever '
                            . 'it appears, and those came from whichever course was imported last.',
                        $placement['item_id'],
                        (int) $conflictingCourseId
                    );
                }

                Writer::insert(
                    Tables::courseStructure(),
                    [
                        'course_id'  => $courseId,
                        'section_id' => $sectionId,
                        'item_type'  => 'lesson',
                        'item_id'    => $placement['item_id'],
                        'position'   => $placement['position'],
                    ],
                    ['%d', '%d', '%s', '%d', '%d'],
                    sprintf('course structure row (course %d, lesson %d)', $courseId, $placement['item_id'])
                );
                $written++;
            }

            $quizPosition = count($resolved['sections']) + count($resolved['placements']);
            foreach ($courseQuizIds as $quizId) {
                Writer::insert(
                    Tables::courseStructure(),
                    [
                        'course_id'  => $courseId,
                        'section_id' => null,
                        'item_type'  => 'quiz',
                        'item_id'    => $quizId,
                        'position'   => $quizPosition++,
                    ],
                    ['%d', '%d', '%s', '%d', '%d'],
                    sprintf('course structure row (course %d, quiz %d)', $courseId, $quizId)
                );
                $written++;
            }
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }

        $wpdb->query('COMMIT');

        return $written;
    }

    /** @return array<int,int> LearnDash section ID => turgee_sections.id */
    public static function sectionIdMap(int $courseId): array
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT ld_section_id, id FROM %i WHERE course_id = %d AND ld_section_id IS NOT NULL',
                Tables::sections(),
                $courseId
            )
        );

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->ld_section_id] = (int) $row->id;
        }

        return $map;
    }
}
