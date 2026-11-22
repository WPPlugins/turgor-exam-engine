<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Reading passages: the shared text some questions sit under.
 */
final class Passages
{
    /**
     * @param int[] $ids
     * @return array<int, array{id:int, title:string, text:string}> Keyed by passage id.
     */
    public static function forIds(array $ids): array
    {
        global $wpdb;

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT id, title, body FROM %i WHERE id IN ({$placeholders})",
            Tables::passages(),
            ...$ids
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $found = [];

        foreach ($rows as $row) {
            $found[(int) $row->id] = [
                'id'    => (int) $row->id,
                'title' => (string) $row->title,
                'text'  => (string) $row->body,
            ];
        }

        return $found;
    }

    /**
     * The questions under one passage, in id order: the order they were
     * written in. Their order on a paper is the quiz builder's.
     *
     * @return list<array{id:int, title:string}>
     */
    public static function questionsOf(int $passageId): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT id, title, text FROM %i WHERE passage_id = %d ORDER BY id ASC',
            Tables::questions(),
            $passageId
        ));

        return array_map(
            static fn (object $row): array => [
                'id'    => (int) $row->id,
                'title' => trim((string) $row->title) !== ''
                    ? QuestionSearch::label((int) $row->id, (string) $row->title)
                    : QuestionSearch::snippet((string) $row->text, 80),
            ],
            $rows
        );
    }

    /**
     * Passages whose title holds the words typed, A to Z, for attaching a
     * question to one.
     *
     * @return list<array{id:int, title:string}>
     */
    public static function search(string $search, int $limit = 20): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT id, title FROM %i WHERE title LIKE %s ORDER BY title ASC LIMIT %d',
            Tables::passages(),
            '%' . $wpdb->esc_like(trim($search)) . '%',
            max(1, min($limit, 100))
        ));

        return array_map(
            static fn (object $row): array => ['id' => (int) $row->id, 'title' => html_entity_decode((string) $row->title, ENT_QUOTES, 'UTF-8')],
            $rows
        );
    }

    /**
     * Every passage title, for the question form's suggestions.
     *
     * @return string[]
     */
    public static function titles(): array
    {
        global $wpdb;

        return array_map('strval', (array) $wpdb->get_col($wpdb->prepare(
            'SELECT title FROM %i ORDER BY title ASC',
            Tables::passages()
        )));
    }
}
