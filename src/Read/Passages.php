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
