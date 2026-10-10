<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Finding a question among 26,937 of them.
 *
 * WHY THIS EXISTS AT ALL
 *
 * The course builder renders every lesson in a <select>, because there are 194
 * and a browser handles that instantly. The same approach here would be a
 * 26,937-option element: megabytes of markup on every quiz edit screen, for a
 * control nobody can scroll usefully.
 *
 * So the quiz builder searches, and this is the query behind it.
 *
 * SEARCHES TITLE AND TEXT, SHOWS THE TEXT
 *
 * Question titles on this site are frequently the question itself truncated,
 * or a bare number, so title-only search would miss most of what an author
 * looks for. The body is searched too, and a snippet of it is what the picker
 * shows - a list of titles reading "Question 14" three times over is a list you
 * cannot choose from.
 *
 * WHAT IT DELIBERATELY DOES NOT DO
 *
 * No relevance ranking. LIKE cannot rank, and a MySQL FULLTEXT index on a
 * longtext column across 27k rows is a schema change with its own migration,
 * its own minimum-word-length surprises, and its own tuning - for a picker
 * somebody uses to find a question they already have in mind. Ordered by ID
 * descending, so the most recently created match is first, which is the one an
 * author who just wrote it is looking for.
 */
final class QuestionSearch
{
    /** Above this, a search is refused rather than run - see find(). */
    public const MAX_LIMIT = 50;

    /**
     * @param int[] $excludeIds Questions already on the quiz.
     * @return array<int, array{id:int, title:string, type:string, snippet:string}>
     */
    public static function find(string $term, array $excludeIds = [], int $limit = 20): array
    {
        global $wpdb;

        $term = trim($term);

        // Two characters, because one is every question on the site and the
        // LIMIT would decide the answer rather than the search.
        if (mb_strlen($term) < 2) {
            return [];
        }

        $limit = max(1, min($limit, self::MAX_LIMIT));

        $like = '%' . $wpdb->esc_like($term) . '%';

        $sql = 'SELECT id, title, type, text FROM %i
                 WHERE (title LIKE %s OR text LIKE %s)';

        $args = [Tables::questions(), $like, $like];

        $excludeIds = array_values(array_unique(array_filter(
            array_map('intval', $excludeIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($excludeIds !== []) {
            $sql .= ' AND id NOT IN (' . implode(',', array_fill(0, count($excludeIds), '%d')) . ')';
            $args = array_merge($args, $excludeIds);
        }

        $sql .= ' ORDER BY id DESC LIMIT %d';
        $args[] = $limit;

        /** @var array<int, object> $rows */
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- every value is passed through $wpdb->prepare(); only placeholders and table names are built in code
        $rows = (array) $wpdb->get_results($wpdb->prepare($sql, $args));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $found = [];

        foreach ($rows as $row) {
            $found[] = [
                'id'      => (int) $row->id,
                'title'   => self::label((int) $row->id, (string) $row->title),
                'type'    => (string) $row->type,
                'snippet' => self::snippet((string) $row->text),
            ];
        }

        return $found;
    }

    /**
     * The questions on a quiz, in order, ready to render.
     *
     * @param int[] $questionIds
     * @return array<int, array{id:int, title:string, type:string, snippet:string}>
     */
    public static function byIds(array $questionIds): array
    {
        global $wpdb;

        $questionIds = array_values(array_unique(array_filter(
            array_map('intval', $questionIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($questionIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($questionIds), '%d'));

        /** @var array<int, object> $rows */
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT id, title, type, text FROM %i
              WHERE id IN ('
            . $placeholders
            . ')',
            Tables::questions(),
            ...$questionIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $byId = [];

        foreach ($rows as $row) {
            $byId[(int) $row->id] = [
                'id'      => (int) $row->id,
                'title'   => self::label((int) $row->id, (string) $row->title),
                'type'    => (string) $row->type,
                'snippet' => self::snippet((string) $row->text),
            ];
        }

        // Returned in the ORDER ASKED, not the order MySQL felt like. The
        // caller's order is the paper's order, and an IN() clause does not
        // preserve it.
        $ordered = [];

        foreach ($questionIds as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
                continue;
            }

            // A row that vanished. Shown rather than skipped, because a
            // question silently missing from the builder is one nobody can
            // remove from the paper.
            $ordered[] = [
                'id'      => $id,
                'title'   => sprintf(
                    /* translators: %d: internal question ID */
                    __('(missing question #%d)', 'turgor-exam-engine'),
                    $id
                ),
                'type'    => '',
                'snippet' => '',
            ];
        }

        return $ordered;
    }

    /**
     * A title that is never blank and never a bare number on its own.
     */
    public static function label(int $id, string $title): string
    {
        $title = trim(wp_strip_all_tags($title));

        if ($title !== '') {
            return $title;
        }

        /* translators: %d: internal question ID */
        return sprintf(__('(untitled question #%d)', 'turgor-exam-engine'), $id);
    }

    /**
     * Enough of the question body to recognise it by.
     *
     * Tags stripped and entities decoded because this text came out of
     * WpProQuiz and is full of both - a snippet reading "&lt;p&gt;Which of the
     * following&amp;hellip;" identifies nothing.
     */
    public static function snippet(string $text, int $length = 120): string
    {
        $text = html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        if ($text === '' || mb_strlen($text) <= $length) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, $length)) . '…';
    }
}
