<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Do the course builder and the `lesson_id` postmeta name the same quizzes?
 *
 * WHY THIS EXISTS BEFORE THE ROUTE IS CLAIMED
 *
 * GET /quizzes?lesson= is served today by get_posts() on postmeta `lesson_id`.
 * The replacement reads turgee_lesson_structure, built from `ld_course_steps`.
 * Those answer different questions and can disagree, and a disagreement here
 * is a quiz that appears or vanishes from a student's lesson.
 *
 * COUNTS ARE TOTALS; SAMPLES ARE LABELLED AS SAMPLES
 *
 * The first version of this class computed its headline from the TRUNCATED
 * sample arrays, so a run with 175 meta-only quizzes reported "29
 * disagreement(s)" and read as reassuring. That is the exact failure this
 * whole file exists to catch, committed by the file itself.
 *
 * Every `*_count` below is therefore derived before any slicing, and the
 * sample arrays carry the total they were sliced from so a reader cannot
 * mistake one for the other.
 *
 * A DISAGREEMENT IS NOT AUTOMATICALLY A DEFECT
 *
 * turgee_lesson_structure only holds courses the importer ran over - published
 * ones. A quiz on a lesson in a draft course is therefore "meta only" without
 * anything being wrong. So each disagreement is reported WITH the course its
 * lesson belongs to and whether that course was imported, because "175 quizzes
 * would disappear" and "175 quizzes sit in two draft courses nobody can reach"
 * are different facts and the bare number cannot tell them apart.
 *
 * READ-ONLY AND COUNTS-ONLY. It writes nothing.
 */
final class QuizSourceComparison
{
    /**
     * @return array{
     *   builder_total:int, meta_total:int, agree:int,
     *   builder_only_count:int, meta_only_count:int, reassigned_count:int,
     *   disagreements:int,
     *   builder_only:array<int, array{quiz_id:int, quiz_title:string, lesson_id:int}>,
     *   meta_only:array<int, array{quiz_id:int, quiz_title:string, lesson_id:int}>,
     *   reassigned:array<int, array{quiz_id:int, quiz_title:string, builder_lesson_id:int, meta_lesson_id:int, builder_course:array<string,mixed>, meta_course:array<string,mixed>}>,
     *   meta_only_by_course:array<int, array{course_id:int, course_title:string, course_status:string, imported:bool, lessons:int, quizzes:int}>
     * }
     */
    public static function compare(int $sampleLimit = 25): array
    {
        $builder = self::fromBuilder();
        $meta    = self::fromMeta();

        $builderOnly = [];
        $metaOnly    = [];
        $reassigned  = [];
        $agree       = 0;

        foreach ($builder as $quizId => $lessonId) {
            if (! isset($meta[$quizId])) {
                $builderOnly[] = $quizId;
                continue;
            }

            if ($meta[$quizId] === $lessonId) {
                $agree++;
                continue;
            }

            // Present in both, under different lessons. The most dangerous
            // shape of all: neither source looks empty, so nothing reads as
            // missing - the quiz simply shows up on the wrong lesson.
            $reassigned[] = $quizId;
        }

        foreach ($meta as $quizId => $lessonId) {
            if (! isset($builder[$quizId])) {
                $metaOnly[] = $quizId;
            }
        }

        // Totals first, from the full arrays, before anything is sliced.
        $builderOnlyCount = count($builderOnly);
        $metaOnlyCount    = count($metaOnly);
        $reassignedCount  = count($reassigned);

        $context = self::lessonContext(array_merge(
            array_map(static fn (int $q): int => $meta[$q], $metaOnly),
            array_map(static fn (int $q): int => $meta[$q], $reassigned),
            array_map(static fn (int $q): int => $builder[$q], $reassigned)
        ));

        return [
            'builder_total'      => count($builder),
            'meta_total'         => count($meta),
            'agree'              => $agree,
            'builder_only_count' => $builderOnlyCount,
            'meta_only_count'    => $metaOnlyCount,
            'reassigned_count'   => $reassignedCount,
            'disagreements'      => $builderOnlyCount + $metaOnlyCount + $reassignedCount,

            'builder_only' => self::describe(array_slice($builderOnly, 0, $sampleLimit), $builder),
            'meta_only'    => self::describe(array_slice($metaOnly, 0, $sampleLimit), $meta),
            'reassigned'   => self::describeReassigned(
                array_slice($reassigned, 0, $sampleLimit),
                $builder,
                $meta,
                $context
            ),

            // NOT sampled. This is the number the decision actually turns on,
            // so truncating it would repeat the mistake this class just made.
            'meta_only_by_course' => self::groupByCourse($metaOnly, $meta, $context),
        ];
    }

    /**
     * Quiz ID => the STEP it hangs off, from turgee_lesson_structure.
     *
     * parent_id, not lesson_id. A quiz nested under a topic has the topic as
     * its parent and the lesson at the top of the branch as its lesson_id, and
     * reading the latter reported four quizzes as "on a different lesson" when
     * both sources in fact agreed - the comparison was comparing a parent
     * against a grandparent.
     *
     * parent_id = 0 means the row predates schema 1.7.0 and the structure
     * import has not been re-run. Excluded rather than read as lesson-level,
     * which would resurrect exactly the wrong answer.
     *
     * A quiz placed under two lessons keeps the first by lesson ID, so the
     * result is deterministic rather than dependent on row order. LearnDash
     * does not normally allow it; "does not normally" is not "cannot".
     *
     * @return array<int, int>
     */
    private static function fromBuilder(): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT item_id, MIN(parent_id) AS lesson_id
               FROM %i
              WHERE item_type = %s AND parent_id > 0
              GROUP BY item_id',
            Tables::lessonStructure(),
            'quiz'
        ));

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->item_id] = (int) $row->lesson_id;
        }

        return $map;
    }

    /**
     * Quiz ID => lesson ID, from the postmeta the legacy endpoint queries.
     *
     * Restricted to published sfwd-quiz posts, because that is what
     * lb_get_quizzes() restricts itself to - comparing against a wider set
     * would report differences the live endpoint could never show.
     *
     * @return array<int, int>
     */
    private static function fromMeta(): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT p.ID, m.meta_value
               FROM %i p
               INNER JOIN %i m
                       ON m.post_id = p.ID AND m.meta_key = %s
              WHERE p.post_type = %s
                AND p.post_status = %s',
            $wpdb->posts,
            $wpdb->postmeta,
            'lesson_id',
            'sfwd-quiz',
            'publish'
        ));

        $map = [];

        foreach ($rows as $row) {
            $lessonId = (int) $row->meta_value;

            // A quiz whose meta is 0 or absent is attached to no lesson, and
            // the legacy endpoint can never return it for any lesson param.
            // Counting it as "meta only" would invent a disagreement.
            if ($lessonId > 0) {
                $map[(int) $row->ID] = $lessonId;
            }
        }

        return $map;
    }

    /**
     * Which course each lesson belongs to, and whether we imported it.
     *
     * The course comes from LearnDash's own `course_id` postmeta on the lesson
     * rather than from turgee_course_structure - the whole point is to describe
     * lessons that may be ABSENT from our tables, so asking our tables first
     * would answer "unknown" for exactly the rows that matter.
     *
     * Three queries for any number of lessons.
     *
     * @param int[] $lessonIds
     * @return array<int, array{lesson_id:int, lesson_title:string, course_id:int, course_title:string, course_status:string, lesson_imported:bool}>
     */
    private static function lessonContext(array $lessonIds): array
    {
        global $wpdb;

        $lessonIds = array_values(array_unique(array_filter(array_map('intval', $lessonIds))));

        if ($lessonIds === []) {
            return [];
        }

        $in = implode(',', array_fill(0, count($lessonIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- every value is passed through $wpdb->prepare(); only placeholders and table names are built in code
        $lessons = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT p.ID, p.post_title, COALESCE(m.meta_value, 0) AS course_id
               FROM %i p
               LEFT JOIN %i m
                      ON m.post_id = p.ID AND m.meta_key = %s
              WHERE p.ID IN ('
            . $in
            . ')',
            $wpdb->posts,
            $wpdb->postmeta,
            'course_id',
            ...$lessonIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $courseIds = array_values(array_unique(array_filter(
            array_map(static fn ($r): int => (int) $r->course_id, $lessons)
        )));

        $courses = [];

        if ($courseIds !== []) {
            $courseIn = implode(',', array_fill(0, count($courseIds), '%d'));

            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $courseIn only holds %d/%s placeholders, one per value passed to prepare()
            foreach ((array) $wpdb->get_results($wpdb->prepare(
                'SELECT ID, post_title, post_status FROM %i
                  WHERE ID IN ('
                . $courseIn
                . ')',
                $wpdb->posts,
                ...$courseIds
            )) as $course) {
                $courses[(int) $course->ID] = [
                    'title'  => (string) $course->post_title,
                    'status' => (string) $course->post_status,
                ];
            }
        }

        // A step is imported if it is a LESSON in turgee_course_structure or a
        // TOPIC in turgee_lesson_structure. Checking only the former reported three
        // topics of a published, fully imported course as "imported NO" - a
        // topic is never in turgee_course_structure and never was going to be.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- every value is passed through $wpdb->prepare(); only placeholders and table names are built in code
        $imported = array_fill_keys(array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            'SELECT item_id FROM %i
              WHERE item_type = %s AND item_id IN (' . $in . ')
             UNION
             SELECT item_id FROM %i
              WHERE item_type = %s AND item_id IN (' . $in . ')',
            ...array_merge(
                [Tables::courseStructure(), 'lesson'],
                $lessonIds,
                [Tables::lessonStructure(), 'topic'],
                $lessonIds
            )
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        ))), true);
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $context = [];

        foreach ($lessons as $lesson) {
            $lessonId = (int) $lesson->ID;
            $courseId = (int) $lesson->course_id;

            $context[$lessonId] = [
                'lesson_id'       => $lessonId,
                'lesson_title'    => (string) $lesson->post_title,
                'course_id'       => $courseId,
                'course_title'    => $courses[$courseId]['title'] ?? '(no course)',
                'course_status'   => $courses[$courseId]['status'] ?? 'none',
                'lesson_imported' => isset($imported[$lessonId]),
            ];
        }

        return $context;
    }

    /**
     * Meta-only quizzes rolled up by the course their lesson sits in.
     *
     * This is the row that turns a raw disagreement count into a decision:
     * a draft course nobody can reach explains itself, and a published,
     * imported course does not.
     *
     * @param int[]                             $quizIds
     * @param array<int, int>                   $meta
     * @param array<int, array<string, mixed>>  $context
     * @return array<int, array{course_id:int, course_title:string, course_status:string, imported:bool, lessons:int, quizzes:int}>
     */
    private static function groupByCourse(array $quizIds, array $meta, array $context): array
    {
        $byCourse = [];

        foreach ($quizIds as $quizId) {
            $lessonId = $meta[$quizId] ?? 0;
            $lesson   = $context[$lessonId] ?? null;

            // A lesson_id pointing at a post that no longer exists. Grouped
            // under 0 rather than dropped: it is a broken reference, and the
            // live endpoint returns nothing for it either.
            $courseId = $lesson['course_id'] ?? 0;

            if (! isset($byCourse[$courseId])) {
                $byCourse[$courseId] = [
                    'course_id'     => $courseId,
                    'course_title'  => $lesson['course_title'] ?? '(lesson missing)',
                    'course_status' => $lesson['course_status'] ?? 'none',
                    'imported'      => true,
                    'lessons'       => [],
                    'quizzes'       => 0,
                ];
            }

            $byCourse[$courseId]['quizzes']++;
            $byCourse[$courseId]['lessons'][$lessonId] = true;

            // Imported means EVERY lesson in this group is in our structure.
            // One absent lesson is enough to explain the whole group, so the
            // flag stays honest by being the pessimistic one.
            if (! ($lesson['lesson_imported'] ?? false)) {
                $byCourse[$courseId]['imported'] = false;
            }
        }

        $out = [];

        foreach ($byCourse as $group) {
            $group['lessons'] = count($group['lessons']);
            $out[]            = $group;
        }

        usort($out, static fn (array $a, array $b): int => $b['quizzes'] <=> $a['quizzes']);

        return $out;
    }

    /**
     * @param int[]            $quizIds
     * @param array<int, int>  $lessonBy
     * @return array<int, array{quiz_id:int, quiz_title:string, lesson_id:int}>
     */
    private static function describe(array $quizIds, array $lessonBy): array
    {
        $out = [];

        foreach ($quizIds as $quizId) {
            $out[] = [
                'quiz_id'    => $quizId,
                'quiz_title' => (string) get_the_title($quizId),
                'lesson_id'  => $lessonBy[$quizId] ?? 0,
            ];
        }

        return $out;
    }

    /**
     * @param int[]                            $quizIds
     * @param array<int, int>                  $builder
     * @param array<int, int>                  $meta
     * @param array<int, array<string, mixed>> $context
     * @return array<int, array<string, mixed>>
     */
    private static function describeReassigned(
        array $quizIds,
        array $builder,
        array $meta,
        array $context
    ): array {
        $out = [];

        foreach ($quizIds as $quizId) {
            $builderLesson = $builder[$quizId] ?? 0;
            $metaLesson    = $meta[$quizId] ?? 0;

            $out[] = [
                'quiz_id'           => $quizId,
                'quiz_title'        => (string) get_the_title($quizId),
                'builder_lesson_id' => $builderLesson,
                'meta_lesson_id'    => $metaLesson,
                'builder_course'    => $context[$builderLesson] ?? [],
                'meta_course'       => $context[$metaLesson] ?? [],
            ];
        }

        return $out;
    }
}
