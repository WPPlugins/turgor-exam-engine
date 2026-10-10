<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * The syllabus of a course, in display order, from tg_* tables.
 *
 * WHAT THIS REPLACES
 *
 * lb_get_lessons() rebuilds the syllabus on every request by unserializing
 * `ld_course_steps`, unserializing `course_sections`, and walking both
 * together with a hand-maintained "absolute unified counter" - because
 * LearnDash sections are positional markers spliced into a lesson list, not
 * containers. The import turned that reconstruction into real containment, so
 * a section title is now a JOIN.
 *
 * ORDERING IS THE WHOLE PROBLEM
 *
 * `position` is NOT a single sequence. SectionResolver assigns:
 *
 *   - section rows and loose lessons a shared top-level counter, and
 *   - lessons inside a section their own counter, restarting at 0.
 *
 * So `ORDER BY position` is silently wrong on every course that has sections -
 * it interleaves each section's lessons back into the top level. It produced a
 * false verifier failure on 6 of 7 live courses before anyone noticed, because
 * the row COUNT is identical either way and only the order is wrong.
 *
 * The fix is to sort a lesson by its SECTION's top-level position, then by its
 * own position within that section. That is what the self-join to the section
 * row is for: on a section row, `item_id` is the turgee_sections primary key, which
 * is exactly what that section's lessons carry as `section_id`.
 *
 * ImportVerifier::importedLessonOrder() does the same thing with one query per
 * section. This does it in one query total, and a test asserts the two agree -
 * the verifier stays the readable reference, this stays the fast one.
 */
final class StructureReader
{
    /**
     * Lessons of a course in display order.
     *
     * A lesson whose post no longer exists is dropped, matching the legacy,
     * which skips on `! get_post( $lesson_id )`. Post STATUS is deliberately
     * not filtered: the legacy does not filter it either, so a draft lesson in
     * a published course is listed today and would silently vanish from the
     * app if this added a `publish` check.
     *
     * @return array<int, array{id:int, title:string, section_name:string}>
     */
    public static function lessons(int $courseId): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT cs.item_id AS id, p.post_title AS title, s.title AS section_title, g.title AS group_title
               FROM %i cs
               INNER JOIN %i p
                       ON p.ID = cs.item_id
               LEFT JOIN %i sec
                      ON sec.course_id = cs.course_id
                     AND sec.item_type = %s
                     AND sec.item_id = cs.section_id
               LEFT JOIN %i s
                      ON s.id = cs.section_id
               LEFT JOIN %i g
                      ON g.id = cs.group_id
              WHERE cs.course_id = %d
                AND cs.item_type = %s
              ORDER BY COALESCE(sec.position, cs.position) ASC, cs.position ASC, cs.id ASC',
            Tables::courseStructure(),
            $wpdb->posts,
            Tables::courseStructure(),
            'section',
            Tables::sections(),
            Tables::sections(),
            $courseId,
            'lesson'
        ));

        $lessons = [];

        foreach ($rows as $row) {
            $lessons[] = [
                'id'           => (int) $row->id,
                'title'        => self::title((int) $row->id, (string) $row->title),
                'section_name' => self::sectionName($row->section_title, $row->group_title),
            ];
        }

        return $lessons;
    }

    /**
     * Lessons AND quizzes placed directly in the course, in the order a
     * student walks them.
     *
     * A course-level quiz is a row in turgee_course_structure beside the
     * lessons, sharing their position sequence - a mid-course test between
     * two lessons, or a final exam at the end. Same ordering as lessons(),
     * which stays lessons-only because the app's LessonDto list cannot hold
     * anything else.
     *
     * @return array<int, array{type:string, id:int, title:string, section_name:string, section:string, topic:string}>
     */
    public static function courseItems(int $courseId): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT cs.item_type, cs.item_id AS id, p.post_title AS title, s.title AS section_title, g.title AS group_title
               FROM %i cs
               INNER JOIN %i p
                       ON p.ID = cs.item_id
               LEFT JOIN %i sec
                      ON sec.course_id = cs.course_id
                     AND sec.item_type = %s
                     AND sec.item_id = cs.section_id
               LEFT JOIN %i s
                      ON s.id = cs.section_id
               LEFT JOIN %i g
                      ON g.id = cs.group_id
              WHERE cs.course_id = %d
                AND cs.item_type IN (%s, %s)
              ORDER BY COALESCE(sec.position, cs.position) ASC, cs.position ASC, cs.id ASC',
            Tables::courseStructure(),
            $wpdb->posts,
            Tables::courseStructure(),
            'section',
            Tables::sections(),
            Tables::sections(),
            $courseId,
            'lesson',
            'quiz'
        ));

        $items = [];

        foreach ($rows as $row) {
            $items[] = [
                'type'         => (string) $row->item_type,
                'id'           => (int) $row->id,
                'title'        => self::title((int) $row->id, (string) $row->title),
                'section_name' => self::sectionName($row->section_title, $row->group_title),
                // The two levels apart, '' when there is none, for the course
                // page's nested outline.
                'section'      => is_string($row->section_title) ? trim($row->section_title) : '',
                'topic'        => is_string($row->group_title) ? trim($row->group_title) : '',
            ];
        }

        return $items;
    }

    /**
     * Topics of each lesson, in builder order, keyed by lesson ID.
     *
     * One query for the whole course rather than one per lesson: the catalogue
     * screen renders every lesson of a course at once, and per-lesson lookups
     * are the N+1 this rewrite exists to remove.
     *
     * @param int[] $lessonIds
     * @return array<int, array<int, array{id:int, title:string}>>
     */
    public static function topics(array $lessonIds): array
    {
        global $wpdb;

        $lessonIds = array_values(array_unique(array_map('intval', $lessonIds)));

        if ($lessonIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($lessonIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT ls.lesson_id, ls.item_id AS id, p.post_title AS title
               FROM %i ls
               INNER JOIN %i p
                       ON p.ID = ls.item_id
              WHERE ls.item_type = %s
                AND ls.lesson_id IN ('
            . $placeholders
            . ')
              ORDER BY ls.lesson_id ASC, ls.position ASC, ls.id ASC',
            Tables::lessonStructure(),
            $wpdb->posts,
            'topic',
            ...$lessonIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $topics = [];

        foreach ($rows as $row) {
            $topics[(int) $row->lesson_id][] = [
                'id'    => (int) $row->id,
                'title' => self::title((int) $row->id, (string) $row->title),
            ];
        }

        return $topics;
    }

    /**
     * The literal the app itself defaults to, so a lesson outside any section
     * reads the same as it does today.
     */
    /**
     * The heading a lesson is listed under: its section, and the topic inside
     * that section when it is in one ("Part one › Cell biology"). Folding the
     * topic into the one name every reader already groups by - the app's
     * syllabus included - shows the grouping everywhere without any reader
     * having to learn a new field.
     */
    private static function sectionName(mixed $sectionTitle, mixed $groupTitle = null): string
    {
        $parts = array_filter(
            [is_string($sectionTitle) ? trim($sectionTitle) : '', is_string($groupTitle) ? trim($groupTitle) : ''],
            static fn (string $part): bool => $part !== ''
        );

        return $parts === [] ? 'Course Content' : implode(' › ', $parts);
    }

    /**
     * The legacy calls get_the_title(), which applies the `the_title` filter -
     * so a plugin that rewrites titles keeps working here.
     *
     * It also prefixes "Private: " / "Protected: " on those post statuses, and
     * this does not. A private lesson inside a published course is a state
     * that should not exist, and carrying the prefix into a mobile app's
     * syllabus would be worse than dropping it.
     *
     * DECODES HTML ENTITIES. A title pasted from Word/Docs can store an en
     * dash as the literal text "&#8211;" rather than the real character -
     * `the_title`'s default filters (wptexturize, convert_chars) do not
     * touch it, so it survives as-is into this JSON field and the app has
     * no HTML parser to unescape it with, unlike a browser rendering the
     * same title in wp-admin. Decoding here, once, is the fix for every
     * reader of this method (lessons() and topics() both funnel through it).
     */
    private static function title(int $postId, string $raw): string
    {
        $title = (string) apply_filters('the_title', $raw, $postId); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's filter, so titles match get_the_title()

        return html_entity_decode($title, ENT_QUOTES, 'UTF-8');
    }
}
