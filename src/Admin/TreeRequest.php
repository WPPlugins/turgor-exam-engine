<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Content\Types;
use Turgor\LMS\Write\CourseTree;

/**
 * Reading a posted course tree out of $_POST.
 *
 * THE WIRE FORMAT, AND WHY IT IS NOT A LIST OF INDICES
 *
 * The obvious shape is turgee_tree[0][type], turgee_tree[1][type] and so on, with the
 * index carrying the order. It does not survive drag-and-drop: every reorder
 * would have to renumber every row afterwards, and a renumbering that runs one
 * beat late posts a tree in the order the editor had a moment ago.
 *
 * So each row carries a key that never changes, its fields hang off that key,
 * and one input per row joins an ordered list:
 *
 *   turgee_tree_order[]        the keys, in the order the rows appear
 *   turgee_tree[key][type]     section | lesson | topic | quiz
 *   turgee_tree[key][id]       post ID, or turgee_sections.id, or 0 for a new section
 *   turgee_tree[key][depth]    how far the row is indented
 *   turgee_tree[key][title]    a section heading, and nothing else
 *
 * A browser submits inputs in document order, so turgee_tree_order[] arrives in
 * screen order for free and dragging a row is a DOM move with nothing to
 * renumber.
 *
 * IDS ARE CHECKED AGAINST THE POST TYPE THEY CLAIM
 *
 * A row saying "lesson 41" is a claim, not a fact - anybody can POST to
 * post.php. Writing an arbitrary post ID into turgee_course_structure as a lesson
 * puts a page in the syllabus, hands it to the app as a step, and makes it
 * count towards a student's progress. One query resolves every posted ID and
 * anything that is not the type it claims is dropped.
 *
 * CourseTree itself trusts its caller: it is a writer, its argument is "these
 * IDs in this shape", and asking it to re-check would put the same question in
 * two places where the answers can differ. This is the edge, and the check
 * belongs at the edge.
 */
final class TreeRequest
{
    public const FIELD = 'turgee_tree';

    public const ORDER = 'turgee_tree_order';

    /** Node types that are posts; each must be this site's post type of that kind (Content\Types). */
    private const POST_NODES = ['lesson', 'topic', 'quiz'];

    /**
     * Whether the form was on the screen that posted this.
     *
     * ABSENT IS NOT EMPTY, and this is the method that says so. A course saved
     * from a screen that never drew the builder - Quick Edit, a bulk status
     * change, a REST update - posts no order array at all, and reading that as
     * "the editor removed every lesson" would empty a course by publishing it.
     *
     * @param array<string, mixed> $post
     */
    public static function present(array $post): bool
    {
        return isset($post[self::ORDER]) && is_array($post[self::ORDER]);
    }

    /**
     * Whether PHP dropped part of this form on the way in.
     *
     * max_input_vars TRUNCATES SILENTLY. PHP stops at the limit - 1000 by
     * default - and discards every variable after it without raising anything
     * a plugin can see. This form posts four inputs per row, so a long enough
     * course reaches that limit, and the shape of the failure is the worst
     * kind: the tail of the syllabus simply is not in $_POST, the save looks
     * ordinary, and the course silently loses its last lessons.
     *
     * It is detectable because of how the row is laid out. Each row emits its
     * order entry FIRST and its fields after, so a truncated post ends with an
     * ordered key whose fields never arrived. One key named with nothing
     * behind it is the signature.
     *
     * The old flat builder posted one input per lesson and could not hit this.
     * The tree can, so the check arrives with it.
     *
     * @param array<string, mixed> $post
     */
    public static function truncated(array $post): bool
    {
        if (! self::present($post)) {
            return false;
        }

        /** @var array<string, mixed> $fields */
        $fields = isset($post[self::FIELD]) && is_array($post[self::FIELD])
            ? $post[self::FIELD]
            : [];

        foreach ((array) $post[self::ORDER] as $rawKey) {
            $key = sanitize_key((string) $rawKey);

            if ($key !== '' && ! isset($fields[$key])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The posted rows, in posted order, with everything unrecognisable gone.
     *
     * @param array<string, mixed> $post
     * @return list<array{type:string,id:int,title:string,depth:int}>
     */
    public static function nodes(array $post): array
    {
        if (! self::present($post)) {
            return [];
        }

        /** @var array<string, mixed> $fields */
        $fields = isset($post[self::FIELD]) && is_array($post[self::FIELD])
            ? $post[self::FIELD]
            : [];

        $nodes = [];
        $seen  = [];

        foreach ((array) $post[self::ORDER] as $rawKey) {
            $key = sanitize_key((string) $rawKey);

            // A key twice over is one row that got posted twice, not two
            // rows: the fields live under the key, so both would read the
            // same values and the tree would grow a duplicate on every save.
            if ($key === '' || isset($seen[$key]) || ! isset($fields[$key]) || ! is_array($fields[$key])) {
                continue;
            }

            $seen[$key] = true;

            $node = self::node($fields[$key]);

            if ($node !== null) {
                $nodes[] = $node;
            }
        }

        return self::withRealPostsOnly($nodes);
    }

    /**
     * @param array<string, mixed> $raw
     * @return array{type:string,id:int,title:string,depth:int}|null
     */
    private static function node(array $raw): ?array
    {
        $type = isset($raw['type']) ? sanitize_key((string) $raw['type']) : '';

        if (! in_array($type, CourseTree::TYPES, true)) {
            return null;
        }

        // Depth is clamped rather than trusted. CourseTree::plan() places each
        // node by it, so a posted 900 means the same as the deepest real
        // level - but an unclamped value would reach the renderer, which
        // indents by it.
        $depth = isset($raw['depth']) ? (int) $raw['depth'] : 0;
        $depth = max(0, min($depth, CourseTree::MAX_DEPTH));

        return [
            'type'  => $type,
            'id'    => isset($raw['id']) ? max(0, (int) $raw['id']) : 0,
            // sanitize_text_field and not wp_kses: a section heading is a
            // heading. CourseTree strips tags again before it writes, because
            // this class is not the only way into that writer.
            'title' => isset($raw['title']) ? sanitize_text_field((string) $raw['title']) : '',
            'depth' => $depth,
        ];
    }

    /**
     * Drops every node whose post is not the type the node claims.
     *
     * One query for all of them. The alternative - get_post_type() per node -
     * is a query per row on a screen that exists to show a whole course, which
     * is the N+1 this plugin was built to remove.
     *
     * @param list<array{type:string,id:int,title:string,depth:int}> $nodes
     * @return list<array{type:string,id:int,title:string,depth:int}>
     */
    private static function withRealPostsOnly(array $nodes): array
    {
        global $wpdb;

        $ids = [];

        foreach ($nodes as $node) {
            if (! self::isHeading($node['type']) && $node['id'] > 0) {
                $ids[$node['id']] = true;
            }
        }

        if ($ids === []) {
            return $nodes;
        }

        $ids          = array_keys($ids);
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT ID, post_type FROM %i WHERE ID IN (' . $placeholders . ')',
            $wpdb->posts,
            ...$ids
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $types = [];

        foreach ($rows as $row) {
            $types[(int) $row->ID] = (string) $row->post_type;
        }

        $kept = [];

        foreach ($nodes as $node) {
            if (self::isHeading($node['type'])) {
                $kept[] = $node;
                continue;
            }

            $expected = in_array($node['type'], self::POST_NODES, true) ? Types::names()[$node['type']] : '';

            // A post that no longer exists is dropped too. It cannot be
            // rendered, a student cannot open it, and keeping the row would
            // mean a syllabus counting a step that is not there.
            if ($expected !== '' && ($types[$node['id']] ?? '') === $expected) {
                $kept[] = $node;
            }
        }

        return $kept;
    }

    /** Sections and topics are headings, not posts. */
    private static function isHeading(string $type): bool
    {
        return $type === 'section' || $type === 'group';
    }
}
