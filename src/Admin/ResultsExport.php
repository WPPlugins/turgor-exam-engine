<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Write\QuizAttempt;

/**
 * The Results screen as a CSV file, for the filters currently on screen.
 *
 * WHY admin-post.php AND NOT THE SCREEN ITSELF: a download must send headers
 * before any admin markup, and a link on the Results page cannot do that.
 *
 * WHY KEYSET BATCHES: a busy site has hundreds of thousands of attempts. The
 * list pages with LIMIT/OFFSET, which gets slower the further in it reads;
 * this walks `a.id > last` in batches so memory stays flat and every batch
 * costs the same.
 *
 * SPREADSHEET SAFETY: a student chooses their own display name. A name that
 * starts with `=`, `+`, `-` or `@` runs as a formula when the file is opened
 * in Excel or Sheets, so text cells get a leading apostrophe. Numbers are
 * written as numbers (a negative score is a number, not a formula).
 */
final class ResultsExport
{
    public const ACTION = 'turgee_results_export';

    private const NONCE = 'turgee_results_export';

    private const BATCH = 500;

    public static function boot(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'handle']);
    }

    /**
     * @param array{quiz?:int, student?:string, status?:string} $filters
     */
    public static function url(array $filters): string
    {
        $args = ['action' => self::ACTION];

        foreach (['quiz', 'student', 'status'] as $key) {
            if (! empty($filters[$key])) {
                $args[$key] = $filters[$key];
            }
        }

        return wp_nonce_url(add_query_arg($args, admin_url('admin-post.php')), self::NONCE);
    }

    public static function allowed(string $nonce): bool
    {
        return current_user_can(Results::CAPABILITY)
            && wp_verify_nonce($nonce, self::NONCE) !== false;
    }

    /** The admin-post handler: check, send headers, stream, stop. */
    public static function handle(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce is verified by allowed() just below; the rest are read-only filters
        $nonce = isset($_GET['_wpnonce']) ? sanitize_key(wp_unslash($_GET['_wpnonce'])) : '';

        if (! self::allowed($nonce)) {
            wp_die(esc_html__('You do not have permission to export results.', 'turgor-exam-engine'), '', ['response' => 403]);
        }

        $filters = [
            'quiz'    => isset($_GET['quiz']) ? absint(wp_unslash($_GET['quiz'])) : 0,
            'student' => isset($_GET['student']) ? sanitize_text_field(wp_unslash($_GET['student'])) : '',
            'status'  => isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : '',
        ];
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="turgor-results-' . gmdate('Y-m-d') . '.csv"');

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a download to the output buffer, not touching the filesystem
        $out = fopen('php://output', 'w');
        self::stream($out, $filters);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- as above
        fclose($out);

        exit;
    }

    /**
     * Column keys and their headings, in file order. Add-ons may append.
     *
     * @return array<string, string>
     */
    public static function columns(): array
    {
        $columns = [
            'id'        => __('Attempt ID', 'turgor-exam-engine'),
            'student'   => __('Student', 'turgor-exam-engine'),
            'email'     => __('Email', 'turgor-exam-engine'),
            'quiz'      => __('Quiz', 'turgor-exam-engine'),
            'started'   => __('Started', 'turgor-exam-engine'),
            'submitted' => __('Submitted', 'turgor-exam-engine'),
            'status'    => __('Status', 'turgor-exam-engine'),
            'points'    => __('Points', 'turgor-exam-engine'),
            'max'       => __('Maximum points', 'turgor-exam-engine'),
            'percent'   => __('Percent', 'turgor-exam-engine'),
            'result'    => __('Result', 'turgor-exam-engine'),
            'waiting'   => __('Waiting for marking', 'turgor-exam-engine'),
        ];

        $filtered = apply_filters('turgee_results_export_columns', $columns);

        return is_array($filtered) ? $filtered : $columns;
    }

    /**
     * Write the whole file to $handle: byte-order mark, header, then rows.
     *
     * @param resource $handle
     * @param array{quiz:int, student:string, status:string} $filters
     */
    public static function stream($handle, array $filters, int $batch = self::BATCH): void
    {
        global $wpdb;

        $batch = max(1, $batch);

        // So Excel reads the file as UTF-8 and not as a Windows code page.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- writing to the download stream
        fwrite($handle, "\xEF\xBB\xBF");

        $columns = self::columns();
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv -- writing to the download stream
        fputcsv($handle, array_map([self::class, 'cell'], array_values($columns)), ',', '"', '');

        [$whereSql, $args] = Results::where($filters);
        $lastId            = 0;
        $titles            = [];

        do {
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $whereSql only holds fixed SQL and placeholders; every value goes through prepare()
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                "SELECT a.*, u.display_name, u.user_email, z.quiz_post_id
                   FROM %i a
              LEFT JOIN %i u ON u.ID = a.user_id
              LEFT JOIN %i z ON z.id = a.quiz_id
                  WHERE {$whereSql} AND a.id > %d
                  ORDER BY a.id ASC
                  LIMIT %d",
                Tables::attempts(),
                $wpdb->users,
                Tables::quizzes(),
                ...array_merge($args, [$lastId, $batch])
            ));
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

            foreach ($rows as $row) {
                $lastId = (int) $row->id;
                $quizId = (int) $row->quiz_id;

                if (! isset($titles[$quizId])) {
                    $titles[$quizId] = Results::quizTitle($quizId, $row->quiz_post_id === null ? null : (int) $row->quiz_post_id);
                }

                $data  = self::row($row, $titles[$quizId]);
                $cells = [];

                foreach (array_keys($columns) as $key) {
                    $cells[] = self::cell($data[$key] ?? '');
                }

                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv -- writing to the download stream
                fputcsv($handle, $cells, ',', '"', '');
            }
        } while (count($rows) === $batch);
    }

    /**
     * One attempt as column key => value. Public so the tests and an add-on's
     * row filter see exactly what is written.
     *
     * @return array<string, int|float|string>
     */
    public static function row(object $row, string $quizTitle): array
    {
        $finished = (string) $row->status !== 'in_progress';
        $max      = $row->max_score === null ? 0.0 : (float) $row->max_score;
        $score    = $row->score === null ? null : (float) $row->score;

        $result = '';
        if ($finished && $max > 0.0) {
            $result = QuizAttempt::rowPassed($row)
                ? __('Passed', 'turgor-exam-engine')
                : __('Not passed', 'turgor-exam-engine');
        }

        $name = $row->display_name === null
            ? sprintf(
                /* translators: %d: user ID */
                __('(deleted user #%d)', 'turgor-exam-engine'),
                (int) $row->user_id
            )
            : (string) $row->display_name;

        $data = [
            'id'        => (int) $row->id,
            'student'   => $name,
            'email'     => (string) ($row->user_email ?? ''),
            'quiz'      => $quizTitle,
            'started'   => get_date_from_gmt((string) $row->started_at, 'Y-m-d H:i:s'),
            'submitted' => $finished && $row->submitted_at !== null ? get_date_from_gmt((string) $row->submitted_at, 'Y-m-d H:i:s') : '',
            'status'    => (string) $row->status,
            'points'    => $finished && $score !== null ? $score : '',
            'max'       => $finished && $row->max_score !== null ? $max : '',
            'percent'   => $finished && $max > 0.0 && $score !== null ? round(($score / $max) * 100, 2) : '',
            'result'    => $result,
            'waiting'   => $finished ? (int) $row->not_evaluated_count : 0,
        ];

        $filtered = apply_filters('turgee_results_export_row', $data, $row);

        return is_array($filtered) ? $filtered : $data;
    }

    /**
     * A cell as text. A string that a spreadsheet would run as a formula gets
     * a leading apostrophe; a number is written as a number.
     *
     * @param int|float|string $value
     */
    public static function cell($value): string
    {
        if (is_int($value) || is_float($value)) {
            // Locale-proof: 7.5 is "7.5" even where the decimal mark is a comma.
            $text = number_format((float) $value, 2, '.', '');

            return strpos($text, '.') === false ? $text : rtrim(rtrim($text, '0'), '.');
        }

        $text = (string) $value;

        if ($text !== '' && strpos("=+-@\t\r", $text[0]) !== false) {
            return "'" . $text;
        }

        return $text;
    }
}
