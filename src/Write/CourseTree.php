<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;
use RuntimeException;
use Throwable;

/**
 * The whole shape of a course: sections, lessons, topics and quizzes.
 *
 * WHY A FLAT LIST WITH DEPTHS
 *
 * The builder shows one list. A section heading sits at the left margin, a
 * lesson under it is indented once, its topics twice, a quiz under a topic
 * three times. That is what the editor sees, so that is what the form posts:
 * an ordered list of nodes, each carrying its own depth. Containment is
 * reconstructed here by walking the list.
 *
 * It is worth being clear that this is a TRANSPORT format and not a storage
 * one. LearnDash stores positional headings - `course_sections` is a list of
 * splice indices into a flat lesson array - and every reader then has to
 * replay the splices to find out what contains what. We store real
 * containment: a lesson row carries the section it is in, a topic row carries
 * the lesson it hangs from. The flat list exists for the moment between the
 * form and this class, and nowhere else.
 *
 * THREE TABLES, ONE TRANSACTION
 *
 * A course tree spans turgee_sections (the headings), turgee_course_structure
 * (sections and lessons) and turgee_lesson_structure (topics and quizzes). Writing
 * them in three transactions would let a failure land a course with sections
 * no lesson points at, or lessons whose topics belong to the shape the editor
 * had before. One transaction, or nothing.
 *
 * WHAT IT DELIBERATELY DOES NOT TOUCH
 *
 *   - Posts. src/ never calls wp_insert_post - a static test enforces it -
 *     because the Android app caches step IDs and a mutated post invalidates
 *     every offline download. This arranges content; the post editor creates
 *     it.
 *
 *   - turgee_lesson_structure for a lesson NOT in the posted tree. Taking a lesson
 *     out of a course must not destroy the lesson's own topics: it is still a
 *     lesson, it may be in another course, and it can be put back.
 *
 * QUIZZES DIRECTLY IN THE COURSE
 *
 * A quiz at depth 0 (or 1, inside a section) is the course's own - a test
 * between lessons or a final exam - and is a turgee_course_structure row
 * beside the lessons, sharing their position sequence exactly as the
 * LearnDash import writes one. CourseOutline walks them in that place.
 *
 * A LESSON'S CHILDREN ARE THE LESSON'S, NOT THE COURSE'S
 *
 * turgee_lesson_structure is keyed on lesson_id with no course column, which is
 * the schema saying that a lesson has one set of topics wherever it appears.
 * Two courses sharing a lesson share its topics, and editing them here changes
 * both. That is inherent; the builder says so on the row rather than pretending
 * otherwise.
 */
final class CourseTree
{
    /**
     * Node types the builder understands. 'group' is what the builder calls a
     * Topic - a heading that groups lessons inside a section - and 'topic' is
     * the post type shown as a Sub-lesson, a page inside a lesson.
     */
    public const TYPES = ['section', 'group', 'lesson', 'topic', 'quiz'];

    /**
     * What each node may sit DIRECTLY inside; 'root' is the course itself.
     * The builder's script applies the same table, so the screen and the save
     * always agree about where a row ends up.
     *
     *   Section  → the course
     *   Topic    → the course, or a section
     *   Lesson   → the course, a section, or a topic
     *   Sub-lesson → a lesson
     *   Quiz     → the course, a section, a topic, a lesson or a sub-lesson
     */
    public const PARENTS = [
        'section' => ['root'],
        'group'   => ['root', 'section'],
        'lesson'  => ['root', 'section', 'group'],
        'topic'   => ['lesson'],
        'quiz'    => ['root', 'section', 'group', 'lesson', 'topic'],
    ];

    /** Deepest a node can be: section, topic, lesson, sub-lesson, quiz. */
    public const MAX_DEPTH = 4;

    /** turgee_sections.title is varchar(255). */
    public const MAX_TITLE = 255;

    /**
     * Turns the posted list into the rows three tables need.
     *
     * PURE - no database, no WordPress state. Every rule about what may
     * contain what lives here and is tested directly, rather than being
     * inferred from what came out of the far end of a save.
     *
     * @param list<array{type:string,id:int,title?:string,depth:int}> $nodes
     * @return array{
     *   sections: list<array{index:int,id:int,title:string,position:int}>,
     *   groups:   list<array{index:int,id:int,title:string,section:int|null,position:int}>,
     *   lessons:  list<array{id:int,section:int|null,group:int|null,position:int}>,
     *   quizzes:  list<array{id:int,section:int|null,group:int|null,position:int}>,
     *   children: array<int, list<array{type:string,id:int,parent:int,position:int}>>,
     *   dropped:  list<string>
     * }
     */
    public static function plan(array $nodes): array
    {
        $sections = [];
        $groups   = [];
        $lessons  = [];
        $quizzes  = [];
        $children = [];
        $dropped  = [];

        // The two counters SectionResolver assigns on import, reproduced
        // exactly: section headings and everything outside a section share a
        // top-level sequence, and everything inside a section - its topics
        // and the lessons and quizzes in them - shares one sequence of its
        // own that restarts at 0. StructureReader sorts on that pair, so a
        // topic and its lessons stay together in every reader, the app's
        // included, without any of them knowing topics exist.
        $top   = 0;
        $inner = [];

        // The open ancestors, one per depth: $stack[0] is at depth 0, and a
        // node at depth d sits inside $stack[d - 1].
        $stack = [];

        // Membership is tracked per UNIQUE KEY, not per parent. In
        // turgee_lesson_structure that key is (lesson_id, item_type, item_id), so
        // the same quiz under a sub-lesson AND under that sub-lesson's lesson
        // is one key's worth of row, and the second insert would take the
        // whole save down with it.
        $seenLessons    = [];
        $seenInLesson   = [];
        $seenCourseQuiz = [];

        foreach ($nodes as $index => $node) {
            $type  = isset($node['type']) ? (string) $node['type'] : '';
            $id    = isset($node['id']) ? (int) $node['id'] : 0;
            $depth = isset($node['depth']) ? (int) $node['depth'] : 0;

            if (! in_array($type, self::TYPES, true)) {
                $dropped[] = sprintf('Unknown item type "%s".', $type);
                continue;
            }

            $isHeading = $type === 'section' || $type === 'group';

            if (! $isHeading && $id <= 0) {
                $dropped[] = sprintf('A %s with no ID.', $type);
                continue;
            }

            // The deepest place at or above the requested depth that this
            // type may sit in. Clamping rather than refusing, as the screen
            // does: a lesson dragged under a sub-lesson becomes a lesson
            // beside the lesson that holds it, not a failed save.
            $placed = -1;

            for ($d = max(0, min($depth, count($stack))); $d >= 0; $d--) {
                $parentType = $d === 0 ? 'root' : $stack[$d - 1]['type'];

                if (in_array($parentType, self::PARENTS[$type], true)) {
                    $placed = $d;
                    break;
                }
            }

            if ($placed < 0) {
                // Only a sub-lesson can get here - it needs a lesson and there
                // is none above it. The builder will not let an editor make
                // this; reaching it means a hand-made POST or a bug, and the
                // save reports it rather than quietly shedding a step.
                $dropped[] = sprintf('%s %d is not under a lesson.', ucfirst($type), $id);
                continue;
            }

            $ancestors = array_slice($stack, 0, $placed);
            $parent    = $placed > 0 ? $ancestors[$placed - 1] : null;
            $section   = null;
            $group     = null;
            $lesson    = null;

            foreach ($ancestors as $ancestor) {
                if ($ancestor['type'] === 'section') {
                    $section = $ancestor['index'];
                } elseif ($ancestor['type'] === 'group') {
                    $group = $ancestor['index'];
                } elseif ($ancestor['type'] === 'lesson') {
                    $lesson = $ancestor['id'];
                }
            }

            $nextPosition = static function () use (&$top, &$inner, $section): int {
                return $section === null ? $top++ : $inner[$section]++;
            };

            if ($type === 'section') {
                $sections[] = [
                    'index'    => $index,
                    'id'       => max(0, $id),
                    'title'    => self::title(isset($node['title']) ? (string) $node['title'] : ''),
                    'position' => $top++,
                ];

                $inner[$index] = 0;
            } elseif ($type === 'group') {
                $groups[] = [
                    'index'    => $index,
                    'id'       => max(0, $id),
                    'title'    => self::title(isset($node['title']) ? (string) $node['title'] : ''),
                    'section'  => $section,
                    'position' => $nextPosition(),
                ];
            } elseif ($type === 'lesson') {
                if (isset($seenLessons[$id])) {
                    // Not merely odd: turgee_course_structure is UNIQUE on
                    // (course_id, item_type, item_id), so the second row fails
                    // and takes an editor's whole reordering with it because
                    // they double-clicked Add.
                    $dropped[] = sprintf('Lesson %d is in the course twice; keeping the first.', $id);
                    continue;
                }

                $seenLessons[$id] = true;

                $lessons[] = [
                    'id'       => $id,
                    'section'  => $section,
                    'group'    => $group,
                    'position' => $nextPosition(),
                ];
            } elseif ($type === 'quiz' && $lesson === null) {
                // In the course, a section or a topic: the course's own quiz,
                // a turgee_course_structure row placed like a lesson.
                if (isset($seenCourseQuiz[$id])) {
                    $dropped[] = sprintf('Quiz %d is in the course twice; keeping the first.', $id);
                    continue;
                }

                $seenCourseQuiz[$id] = true;

                $quizzes[] = [
                    'id'       => $id,
                    'section'  => $section,
                    'group'    => $group,
                    'position' => $nextPosition(),
                ];
            } else {
                // A sub-lesson, or a quiz inside a lesson or a sub-lesson.
                $key = $type . ':' . $id;

                if (isset($seenInLesson[$lesson][$key])) {
                    $dropped[] = sprintf(
                        '%s %d is already in lesson %d; keeping the first.',
                        ucfirst($type),
                        $id,
                        $lesson
                    );
                    continue;
                }

                $seenInLesson[$lesson][$key] = true;

                if (! isset($children[$lesson])) {
                    $children[$lesson] = [];
                }

                $children[$lesson][] = [
                    'type'     => $type,
                    'id'       => $id,
                    // A quiz inside a sub-lesson hangs from that sub-lesson;
                    // everything else here hangs from the lesson.
                    'parent'   => $parent !== null && $parent['type'] === 'topic' ? $parent['id'] : $lesson,
                    'position' => count($children[$lesson]),
                ];
            }

            $stack   = $ancestors;
            $stack[] = ['type' => $type, 'index' => $index, 'id' => $id];
        }

        return [
            'sections' => $sections,
            'groups'   => $groups,
            'lessons'  => $lessons,
            'quizzes'  => $quizzes,
            'children' => $children,
            'dropped'  => $dropped,
        ];
    }

    /**
     * Writes the tree.
     *
     * WHOLE TREE, NOT A DIFF - the form posts the shape it is showing, so a
     * step absent from that list is one the editor removed. Applying adds and
     * removes separately needs both ends to agree about what was there to
     * begin with, and they cannot when two people have the course open.
     *
     * @param list<array{type:string,id:int,title?:string,depth:int}> $nodes
     * @return list<string> What was dropped, for showing to the editor.
     * @throws RuntimeException if the write fails; nothing is committed.
     */
    public static function set(int $courseId, array $nodes): array
    {
        global $wpdb;

        if ($courseId <= 0) {
            throw new RuntimeException('A course ID is required.');
        }

        $plan = self::plan($nodes);

        // This course's existing headings, so a posted section ID belonging to
        // some other course cannot be retitled or adopted through this form.
        // Anybody can POST to post.php, and the row an ID names is not
        // evidence that the person naming it may edit it.
        $ours = self::sectionIdsFor($courseId);

        $wpdb->query('START TRANSACTION');

        try {
            // Sections and topics are both headings with a title, so both
            // are turgee_sections rows; turgee_course_structure says which.
            $sectionIds = self::writeSections($courseId, array_merge($plan['sections'], $plan['groups']), $ours);

            self::writeCourseRows($courseId, $plan, $sectionIds);

            foreach ($plan['children'] as $lessonId => $rows) {
                self::writeLessonRows((int) $lessonId, $rows);
            }

            // A lesson in the tree with nothing under it still needs its old
            // children cleared - otherwise removing a lesson's last topic
            // would look like it worked and come back on reload.
            foreach ($plan['lessons'] as $lesson) {
                if (! isset($plan['children'][$lesson['id']])) {
                    self::writeLessonRows($lesson['id'], []);
                }
            }

            $wpdb->query('COMMIT');
        } catch (Throwable $e) {
            // A half-written course is worse than an unchanged one: the
            // syllabus, the outline, every Next link and the app's offline
            // download all read these tables.
            $wpdb->query('ROLLBACK');

            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new RuntimeException($e->getMessage(), 0, $e);
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return $plan['dropped'];
    }

    /**
     * The course as the form wants it: one flat list, in display order.
     *
     * SYMMETRIC WITH set(). Read it, render it, post it, write it - the same
     * shape all the way round. When the two ends drift apart the failure is a
     * course that reorders itself on a save nobody made, which is the kind of
     * bug that gets blamed on the database.
     *
     * Raw membership, deliberately: a step whose post has been trashed is
     * listed, because hiding it would make it impossible to remove.
     *
     * @return list<array{type:string,id:int,title:string,depth:int}>
     */
    public static function read(int $courseId): array
    {
        global $wpdb;

        if ($courseId <= 0) {
            return [];
        }

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT cs.item_type, cs.item_id, cs.section_id, cs.group_id, cs.position, cs.id AS row_id,
                    s.title AS section_title
               FROM %i cs
               LEFT JOIN %i s
                      ON s.id = cs.item_id AND cs.item_type IN (%s, %s)
              WHERE cs.course_id = %d
                AND cs.item_type IN (%s, %s, %s, %s)',
            Tables::courseStructure(),
            Tables::sections(),
            'section',
            'group',
            $courseId,
            'section',
            'group',
            'lesson',
            'quiz'
        ));

        $nodes = [];

        // Depth of each topic, by its turgee_sections id, so a lesson inside
        // it is drawn one level further in.
        $groupDepth = [];

        foreach (self::inDisplayOrder($rows) as $row) {
            if ($row->item_type === 'section' || $row->item_type === 'group') {
                $depth = $row->item_type === 'group' && $row->section_id !== null ? 1 : 0;

                if ($row->item_type === 'group') {
                    $groupDepth[(int) $row->item_id] = $depth;
                }

                $nodes[] = [
                    'type'  => (string) $row->item_type,
                    'id'    => (int) $row->item_id,
                    'title' => (string) ($row->section_title ?? ''),
                    'depth' => $depth,
                ];

                continue;
            }

            $groupId = $row->group_id === null ? 0 : (int) $row->group_id;

            if ($groupId > 0 && isset($groupDepth[$groupId])) {
                $depth = $groupDepth[$groupId] + 1;
            } else {
                $depth = $row->section_id === null ? 0 : 1;
            }

            $nodes[] = [
                'type'  => $row->item_type === 'quiz' ? 'quiz' : 'lesson',
                'id'    => (int) $row->item_id,
                'title' => '',
                'depth' => $depth,
            ];
        }

        return self::withChildren($nodes);
    }

    /**
     * Section headings and lessons in the order a student walks them.
     *
     * Sorted in PHP rather than SQL. The key is "the section's top-level
     * position, then the lesson's position inside it", and a section row has
     * to sort as itself while its lessons sort under it - which is a self-join
     * in SQL (StructureReader does exactly that, for one query) and a few
     * lines here once the rows are already in memory.
     *
     * @param list<object> $rows
     * @return list<object>
     */
    private static function inDisplayOrder(array $rows): array
    {
        $topOf = [];

        foreach ($rows as $row) {
            if ($row->item_type === 'section') {
                $topOf[(int) $row->item_id] = (int) $row->position;
            }
        }

        usort($rows, static function ($a, $b) use ($topOf): int {
            $aTop = $a->item_type === 'section'
                ? (int) $a->position
                : ($topOf[(int) $a->section_id] ?? (int) $a->position);
            $bTop = $b->item_type === 'section'
                ? (int) $b->position
                : ($topOf[(int) $b->section_id] ?? (int) $b->position);

            if ($aTop !== $bTop) {
                return $aTop <=> $bTop;
            }

            // Same top-level slot: the heading first, then its lessons. A
            // section row is given -1 so it can never sort after a lesson that
            // legitimately holds position 0 inside it.
            $aInner = $a->item_type === 'section' ? -1 : (int) $a->position;
            $bInner = $b->item_type === 'section' ? -1 : (int) $b->position;

            return $aInner === $bInner
                ? ((int) $a->row_id <=> (int) $b->row_id)
                : ($aInner <=> $bInner);
        });

        return $rows;
    }

    /**
     * Splices each lesson's topics and quizzes in after it.
     *
     * @param list<array{type:string,id:int,title:string,depth:int}> $nodes
     * @return list<array{type:string,id:int,title:string,depth:int}>
     */
    private static function withChildren(array $nodes): array
    {
        $lessonIds = [];

        foreach ($nodes as $node) {
            if ($node['type'] === 'lesson') {
                $lessonIds[] = $node['id'];
            }
        }

        $children = self::childrenOf($lessonIds);

        if ($children === []) {
            return $nodes;
        }

        $out = [];

        foreach ($nodes as $node) {
            $out[] = $node;

            if ($node['type'] !== 'lesson') {
                continue;
            }

            foreach ($children[$node['id']] ?? [] as $child) {
                $out[] = [
                    'type'  => $child['type'],
                    'id'    => $child['id'],
                    'title' => '',
                    'depth' => $node['depth'] + ($child['parent'] === $node['id'] ? 1 : 2),
                ];
            }
        }

        return $out;
    }

    /**
     * Topics and quizzes of each lesson, in stored order, keyed by lesson.
     *
     * ORDERED SO A QUIZ FOLLOWS ITS TOPIC. The importer writes one position
     * counter across the whole branch - a topic, that topic's quizzes, the
     * next topic, then the lesson's own quizzes - so plain `ORDER BY position`
     * is already display order, and re-deriving it from parent_id would be a
     * second answer that can disagree with the first.
     *
     * @param int[] $lessonIds
     * @return array<int, list<array{type:string,id:int,parent:int}>>
     */
    private static function childrenOf(array $lessonIds): array
    {
        global $wpdb;

        $lessonIds = array_values(array_unique(array_filter(
            array_map('intval', $lessonIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($lessonIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($lessonIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT lesson_id, parent_id, item_type, item_id
               FROM %i
              WHERE lesson_id IN ('
            . $placeholders
            . ')
              ORDER BY lesson_id ASC, position ASC, id ASC',
            Tables::lessonStructure(),
            ...$lessonIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $children = [];

        foreach ($rows as $row) {
            $lessonId = (int) $row->lesson_id;
            $parent   = (int) $row->parent_id;

            $children[$lessonId][] = [
                'type'   => (string) $row->item_type,
                'id'     => (int) $row->item_id,
                // parent_id is 0 on rows written before that column existed.
                // Reading it as "hangs off the lesson" is what the coverage
                // report already assumes, and it is the only answer that
                // renders at all.
                'parent' => $parent > 0 ? $parent : $lessonId,
            ];
        }

        return $children;
    }

    /**
     * Creates, retitles and removes the course's headings.
     *
     * @param list<array{index:int,id:int,title:string,position:int}> $sections
     * @param int[] $ours Section IDs that already belong to this course.
     * @return array<int, int> node index => turgee_sections.id
     */
    private static function writeSections(int $courseId, array $sections, array $ours): array
    {
        global $wpdb;

        $table = Tables::sections();
        $ids   = [];
        $kept  = [];

        foreach ($sections as $section) {
            $id = $section['id'];

            // An ID we do not recognise becomes a NEW section rather than an
            // error. It is what the editor sees either way, and the
            // alternative is a save that fails over a row they never
            // knowingly touched.
            if ($id > 0 && in_array($id, $ours, true)) {
                $updated = $wpdb->update(
                    $table,
                    ['title' => $section['title']],
                    ['id' => $id, 'course_id' => $courseId],
                    ['%s'],
                    ['%d', '%d']
                );

                if ($updated === false) {
                    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
                    throw new RuntimeException('Could not rename section ' . $id . '.');
                    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
                }
            } else {
                $inserted = $wpdb->insert(
                    $table,
                    [
                        'course_id'     => $courseId,
                        // NULL, not 0: this heading has no LearnDash original,
                        // and the importer matches on (course_id,
                        // ld_section_id). A zero there would make every native
                        // section collide with every other one on re-import.
                        'ld_section_id' => null,
                        'title'         => $section['title'],
                    ],
                    ['%d', '%d', '%s']
                );

                if ($inserted === false) {
                    throw new RuntimeException('Could not create a section.');
                }

                $id = (int) $wpdb->insert_id;
            }

            $ids[$section['index']] = $id;
            $kept[]                 = $id;
        }

        $gone = array_values(array_diff($ours, $kept));

        if ($gone !== []) {
            // Scoped to the course as well as to the IDs. The cost of that
            // clause being unnecessary is one index lookup; the cost of it
            // being missing is another course losing its headings.
            $placeholders = implode(',', array_fill(0, count($gone), '%d'));

            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
            $deleted = $wpdb->query($wpdb->prepare(
                'DELETE FROM %i WHERE course_id = %d AND id IN (' . $placeholders . ')',
                $table,
                $courseId,
                ...$gone
            ));
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

            if ($deleted === false) {
                throw new RuntimeException('Could not remove the sections that were taken out.');
            }
        }

        return $ids;
    }

    /**
     * Rewrites the course's section and lesson rows.
     *
     * @param array{sections:list<array<string,mixed>>,lessons:list<array<string,mixed>>} $plan
     * @param array<int,int> $sectionIds
     */
    private static function writeCourseRows(int $courseId, array $plan, array $sectionIds): void
    {
        global $wpdb;

        $table = Tables::courseStructure();

        // Every row type the builder shows and posts - sections, lessons and
        // the course's own quizzes. Named rather than "everything", so a row
        // type added later is not wiped by a form that does not know it.
        $deleted = $wpdb->query($wpdb->prepare(
            'DELETE FROM %i WHERE course_id = %d AND item_type IN (%s, %s, %s, %s)',
            $table,
            $courseId,
            'section',
            'group',
            'lesson',
            'quiz'
        ));

        if ($deleted === false) {
            throw new RuntimeException('Could not clear the existing course structure.');
        }

        foreach ($plan['sections'] as $section) {
            $inserted = $wpdb->insert($table, [
                'course_id'  => $courseId,
                'section_id' => null,
                'item_type'  => 'section',
                'item_id'    => $sectionIds[$section['index']] ?? 0,
                'position'   => $section['position'],
            ]);

            if ($inserted === false) {
                throw new RuntimeException('Could not place a section.');
            }
        }

        foreach ($plan['groups'] ?? [] as $group) {
            $inserted = $wpdb->insert($table, [
                'course_id'  => $courseId,
                'section_id' => $group['section'] === null ? null : ($sectionIds[$group['section']] ?? null),
                'item_type'  => 'group',
                'item_id'    => $sectionIds[$group['index']] ?? 0,
                'position'   => $group['position'],
            ]);

            if ($inserted === false) {
                throw new RuntimeException('Could not place a topic.');
            }
        }

        foreach ($plan['lessons'] as $lesson) {
            $inserted = $wpdb->insert($table, [
                'course_id'  => $courseId,
                'section_id' => $lesson['section'] === null
                    ? null
                    : ($sectionIds[$lesson['section']] ?? null),
                'group_id'   => ($lesson['group'] ?? null) === null ? null : ($sectionIds[$lesson['group']] ?? null),
                'item_type'  => 'lesson',
                'item_id'    => $lesson['id'],
                'position'   => $lesson['position'],
            ]);

            if ($inserted === false) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
                throw new RuntimeException('Could not add lesson ' . $lesson['id'] . '.');
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }
        }

        foreach ($plan['quizzes'] ?? [] as $quiz) {
            $inserted = $wpdb->insert($table, [
                'course_id'  => $courseId,
                'section_id' => $quiz['section'] === null
                    ? null
                    : ($sectionIds[$quiz['section']] ?? null),
                'group_id'   => ($quiz['group'] ?? null) === null ? null : ($sectionIds[$quiz['group']] ?? null),
                'item_type'  => 'quiz',
                'item_id'    => $quiz['id'],
                'position'   => $quiz['position'],
            ]);

            if ($inserted === false) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
                throw new RuntimeException('Could not add quiz ' . $quiz['id'] . ' to the course.');
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }
        }
    }

    /**
     * Rewrites one lesson's topics and quizzes.
     *
     * @param list<array{type:string,id:int,parent:int,position:int}> $rows
     */
    private static function writeLessonRows(int $lessonId, array $rows): void
    {
        global $wpdb;

        $table = Tables::lessonStructure();

        $deleted = $wpdb->query($wpdb->prepare(
            'DELETE FROM %i WHERE lesson_id = %d',
            $table,
            $lessonId
        ));

        if ($deleted === false) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new RuntimeException('Could not clear lesson ' . $lessonId . '.');
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        foreach ($rows as $row) {
            $inserted = $wpdb->insert($table, [
                'lesson_id' => $lessonId,
                'parent_id' => $row['parent'],
                'item_type' => $row['type'],
                'item_id'   => $row['id'],
                'position'  => $row['position'],
            ]);

            if ($inserted === false) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
                throw new RuntimeException('Could not add ' . $row['type'] . ' ' . $row['id'] . '.');
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }
        }
    }

    /**
     * @return int[]
     */
    private static function sectionIdsFor(int $courseId): array
    {
        global $wpdb;

        $ids = (array) $wpdb->get_col($wpdb->prepare(
            'SELECT id FROM %i WHERE course_id = %d',
            Tables::sections(),
            $courseId
        ));

        return array_map('intval', $ids);
    }

    /**
     * A heading that fits the column.
     *
     * Truncated rather than rejected: MySQL outside strict mode truncates
     * silently anyway, and refusing a save over a long heading would lose the
     * editor's whole reordering along with it.
     */
    private static function title(string $title): string
    {
        $title = trim(wp_strip_all_tags($title));

        return mb_strlen($title) > self::MAX_TITLE
            ? mb_substr($title, 0, self::MAX_TITLE)
            : $title;
    }
}
