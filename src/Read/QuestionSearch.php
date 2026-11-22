<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Score\QuestionTypes;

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
     * One page of the question bank, filtered - for the Questions screen.
     *
     * Every filter is optional and they combine. `markable` is 'yes' for the
     * types this engine can mark, 'no' for everything else (sort, matrix and
     * the corrupted type values), '' for both - the "no" view is the repair
     * list for questions that stop a quiz opening.
     *
     * @param array{search?:string, category?:int, difficulty?:string, type?:string, markable?:string,
     *               missing_alt?:bool} $filters
     * @return array{total:int, rows:list<array{id:int, title:string, type:string, snippet:string,
     *               points:float, category:string, difficulty:string, quizzes:int, imported:bool,
     *               missing_alt:bool, passage_id:int|null, passage_title:string}>}
     */
    public static function browse(array $filters, int $page = 1, int $perPage = 30): array
    {
        global $wpdb;

        $where = ['1=1'];
        $args  = [];

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            if (ctype_digit($search)) {
                $where[] = '(q.id = %d OR q.title LIKE %s OR q.text LIKE %s)';
                $args[]  = (int) $search;
            } else {
                $where[] = '(q.title LIKE %s OR q.text LIKE %s)';
            }

            $like   = '%' . $wpdb->esc_like($search) . '%';
            $args[] = $like;
            $args[] = $like;
        }

        $category = (int) ($filters['category'] ?? 0);

        if ($category > 0) {
            $where[] = 'q.category_id = %d';
            $args[]  = $category;
        } elseif ($category === -1) {
            $where[] = 'q.category_id IS NULL';
        }

        $difficulty = (string) ($filters['difficulty'] ?? '');

        if ($difficulty === 'none') {
            $where[] = "(q.difficulty IS NULL OR q.difficulty = '')";
        } elseif ($difficulty !== '') {
            $where[] = 'q.difficulty = %s';
            $args[]  = $difficulty;
        }

        $type = (string) ($filters['type'] ?? '');

        if ($type !== '') {
            $where[] = 'q.type = %s';
            $args[]  = $type;
        }

        if (! empty($filters['missing_alt'])) {
            $where[] = "(q.text_alt IS NULL OR q.text_alt = '')";
        }

        $markable = (string) ($filters['markable'] ?? '');

        if ($markable === 'yes' || $markable === 'no') {
            $where[] = 'q.type ' . ($markable === 'no' ? 'NOT ' : '') . 'IN ('
                . implode(',', array_fill(0, count(QuestionTypes::AUTO_GRADED), '%s')) . ')';
            $args    = array_merge($args, QuestionTypes::AUTO_GRADED);
        }

        $whereSql = implode(' AND ', $where);
        $perPage  = max(1, min($perPage, 100));
        $offset   = max(0, ($page - 1) * $perPage);

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $whereSql only holds fixed SQL and placeholders; every value goes through prepare()
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i q WHERE {$whereSql}",
            Tables::questions(),
            ...$args
        ));

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT q.id, q.title, q.type, q.text, q.text_alt, q.points, q.difficulty, q.ld_question_id,
                    c.name AS category,
                    q.passage_id, p.title AS passage_title,
                    (SELECT COUNT(DISTINCT qq.quiz_id) FROM %i qq WHERE qq.question_id = q.id) AS quizzes
               FROM %i q
          LEFT JOIN %i c ON c.id = q.category_id
          LEFT JOIN %i p ON p.id = q.passage_id
              WHERE {$whereSql}
              ORDER BY q.id DESC
              LIMIT %d OFFSET %d",
            Tables::quizQuestions(),
            Tables::questions(),
            Tables::questionCategories(),
            Tables::passages(),
            ...array_merge($args, [$perPage, $offset])
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $found = [];

        foreach ($rows as $row) {
            $found[] = [
                'id'            => (int) $row->id,
                'title'         => self::label((int) $row->id, (string) $row->title),
                'type'          => (string) $row->type,
                'snippet'       => self::snippet((string) $row->text),
                'points'        => (float) $row->points,
                'category'      => (string) ($row->category ?? ''),
                'difficulty'    => (string) ($row->difficulty ?? ''),
                'quizzes'       => (int) $row->quizzes,
                'imported'      => $row->ld_question_id !== null,
                'missing_alt'   => trim((string) ($row->text_alt ?? '')) === '',
                'passage_id'    => $row->passage_id === null ? null : (int) $row->passage_id,
                'passage_title' => html_entity_decode((string) ($row->passage_title ?? ''), ENT_QUOTES, 'UTF-8'),
            ];
        }

        return ['total' => $total, 'rows' => $found];
    }

    /**
     * Whether any question in the bank has its second language written: the
     * sign the site teaches in two, so a question without one is worth
     * pointing out.
     */
    public static function anyTranslated(): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM %i WHERE text_alt IS NOT NULL AND text_alt <> '' LIMIT 1",
            Tables::questions()
        )) !== null;
    }

    /**
     * Every type value in the bank with how many questions carry it, for the
     * Questions screen's type filter - including the ones nobody should have,
     * because those are what an editor is filtering for.
     *
     * @return array<string, int>
     */
    public static function typeCounts(): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT type, COUNT(*) AS n FROM %i GROUP BY type ORDER BY n DESC',
            Tables::questions()
        ));

        $counts = [];

        foreach ($rows as $row) {
            $counts[(string) $row->type] = (int) $row->n;
        }

        return $counts;
    }

    /**
     * Topics and subtopics already in use, for the editor's suggestions.
     *
     * @return array{topics: list<string>, subtopics: list<string>}
     */
    public static function topics(int $limit = 500): array
    {
        global $wpdb;

        $read = static fn (string $column): array => array_map('strval', (array) $wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT %i FROM %i WHERE %i IS NOT NULL AND %i <> %s ORDER BY %i ASC LIMIT %d',
            $column,
            Tables::questions(),
            $column,
            $column,
            '',
            $column,
            $limit
        )));

        return ['topics' => $read('topic'), 'subtopics' => $read('subtopic')];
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
