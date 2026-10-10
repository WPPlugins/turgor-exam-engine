<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Wraps $wpdb write calls and turns a silent `false` return into a thrown
 * exception.
 *
 * WHY THIS EXISTS (do not "simplify" this back to bare $wpdb calls):
 *
 * $wpdb->insert() and $wpdb->query() both return `false` on failure - a
 * duplicate hitting a UNIQUE key, a malformed payload, a truncated column -
 * and neither one throws. Every importer in this namespace runs a
 * delete-then-rebuild sequence, often inside an explicit transaction. If a
 * write silently fails, the row counter still increments and the
 * transaction still COMMITs, so a partial import reports success. For a
 * migration tool this is the worst failure mode: nothing surfaces at import
 * time, and the wrong data is only discovered later, from the data itself.
 *
 * This class converts that silent `false` into a \RuntimeException carrying
 * enough context ($context, the table where known, and $wpdb->last_error)
 * to locate the offending record without a debugger.
 *
 * It deliberately does NOT issue ROLLBACK. The caller owns transaction
 * scope - it knows whether it opened one and where it starts - so it must
 * wrap its writes in try { ... } catch (\Throwable $e) { $wpdb->query('ROLLBACK'); throw $e; }
 * (see CourseStructureImporter::importCourse() and
 * LessonStructureImporter::importFromCourse() for the pattern). Rolling
 * back here would be wrong for callers with no open transaction, such as
 * EnrollmentImporter.
 */
final class Writer
{
    /**
     * @param array<string,mixed> $data
     * @param string[]            $format
     */
    public static function insert(string $table, array $data, array $format, string $context): void
    {
        global $wpdb;

        $result = $wpdb->insert($table, $data, $format);

        if ($result === false) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new \RuntimeException(sprintf(
                'Failed to insert %s into %s: %s',
                $context,
                $table,
                (string) $wpdb->last_error
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
    }

    /**
     * @param string $sql An already-prepared statement (via $wpdb->prepare()).
     */
    public static function query(string $sql, string $context): void
    {
        global $wpdb;

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $sql is built with $wpdb->prepare() above
        $result = $wpdb->query($sql);
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        if ($result === false) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new \RuntimeException(sprintf(
                'Failed to execute query for %s: %s',
                $context,
                (string) $wpdb->last_error
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
    }
}
