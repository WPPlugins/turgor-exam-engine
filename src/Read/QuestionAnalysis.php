<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * How each question on a quiz went: how many students had it, how many got it
 * right, wrong, or left it blank, and how long they spent.
 *
 * SUBMITTED ATTEMPTS ONLY. An attempt still in progress would count its
 * unanswered questions as skipped.
 *
 * WHO "HAD" A QUESTION. On a quiz with one fixed paper, every submitted attempt
 * had every placed question. On a quiz with a question pool, an attempt had only
 * the questions drawn for it (Read\AttemptPaper), so those are counted from the
 * stored papers. Both kinds of attempt can exist on one quiz: an attempt made
 * before a pool was added has no stored paper and had the fixed list.
 *
 * NOT ANSWERED is the students who had the question and gave no answer, so the
 * four figures always add up: right + wrong + not answered + waiting = had. A
 * written answer still waiting for a teacher is neither right nor wrong yet.
 *
 * This is the plain table. Deeper statistics (which students did best on which
 * questions, the most-picked wrong option, comparisons across quizzes) are an
 * add-on's, through `turgee_question_analysis_columns` and
 * `turgee_question_analysis_row`.
 */
final class QuestionAnalysis
{
    /** Stored papers are read this many at a time, so memory stays flat. */
    private const BATCH = 1000;

    /**
     * Column keys and headings, in order. Add-ons may append.
     *
     * @return array<string, string>
     */
    public static function columns(): array
    {
        $columns = [
            'question'    => __('Question', 'turgor-exam-engine'),
            'had'         => __('Students', 'turgor-exam-engine'),
            'correct'     => __('Right', 'turgor-exam-engine'),
            'wrong'       => __('Wrong', 'turgor-exam-engine'),
            'unanswered'  => __('Not answered', 'turgor-exam-engine'),
            'avg_seconds' => __('Average time (seconds)', 'turgor-exam-engine'),
        ];

        $filtered = apply_filters('turgee_question_analysis_columns', $columns);

        return is_array($filtered) ? $filtered : $columns;
    }

    /**
     * @return list<array<string, mixed>> One row per question, hardest first.
     *         Keys: question_id, question, type, had, correct, wrong, waiting,
     *         unanswered, pct_correct, pct_wrong, pct_unanswered, avg_seconds.
     */
    public static function forQuiz(int $quizId): array
    {
        global $wpdb;

        $had = self::studentsPerQuestion($quizId);

        if ($had === []) {
            return [];
        }

        $stats = [];

        foreach ((array) $wpdb->get_results($wpdb->prepare(
            "SELECT aa.question_id,
                    SUM(aa.status = 'answered') AS answered,
                    SUM(aa.status = 'answered' AND aa.is_correct = 1) AS correct,
                    SUM(aa.status = 'answered' AND aa.is_correct = 0) AS wrong,
                    AVG(NULLIF(aa.time_spent_seconds, 0)) AS avg_seconds
               FROM %i aa
               JOIN %i a ON a.id = aa.attempt_id
              WHERE a.quiz_id = %d AND a.status <> 'in_progress'
              GROUP BY aa.question_id",
            Tables::attemptAnswers(),
            Tables::attempts(),
            $quizId
        )) as $row) {
            $stats[(int) $row->question_id] = $row;
        }

        $titles = self::questionTitles(array_keys($had));
        $rows   = [];

        foreach ($had as $questionId => $count) {
            $stat     = $stats[$questionId] ?? null;
            $answered = $stat === null ? 0 : (int) $stat->answered;
            $correct  = $stat === null ? 0 : (int) $stat->correct;
            $wrong    = $stat === null ? 0 : (int) $stat->wrong;
            $waiting  = max(0, $answered - $correct - $wrong);
            $blank    = max(0, $count - $answered);

            $row = [
                'question_id'    => $questionId,
                'question'       => $titles[$questionId]['title'] ?? ('#' . $questionId),
                'type'           => $titles[$questionId]['type'] ?? '',
                'had'            => $count,
                'correct'        => $correct,
                'wrong'          => $wrong,
                'waiting'        => $waiting,
                'unanswered'     => $blank,
                'pct_correct'    => $count > 0 ? round($correct / $count * 100, 1) : null,
                'pct_wrong'      => $count > 0 ? round($wrong / $count * 100, 1) : null,
                'pct_unanswered' => $count > 0 ? round($blank / $count * 100, 1) : null,
                'avg_seconds'    => $stat === null || $stat->avg_seconds === null ? null : (int) round((float) $stat->avg_seconds),
            ];

            $filtered = apply_filters('turgee_question_analysis_row', $row, $quizId);
            $rows[]   = is_array($filtered) ? $filtered : $row;
        }

        // Hardest first: the questions most worth a second look. A question
        // nobody had (null) sorts last.
        usort($rows, static function (array $a, array $b): int {
            $left  = $a['pct_correct'] ?? 101.0;
            $right = $b['pct_correct'] ?? 101.0;

            return [$left, $a['question_id']] <=> [$right, $b['question_id']];
        });

        return $rows;
    }

    /**
     * Question ID => how many submitted attempts had it on their paper.
     *
     * @return array<int, int>
     */
    private static function studentsPerQuestion(int $quizId): array
    {
        global $wpdb;

        $placed = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            'SELECT question_id FROM %i WHERE quiz_id = %d',
            Tables::quizQuestions(),
            $quizId
        )));

        // Attempts on the quiz's fixed list: every one had every placed question.
        $fixedAttempts = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE quiz_id = %d AND status <> 'in_progress' AND (question_snapshot IS NULL OR question_snapshot = '')",
            Tables::attempts(),
            $quizId
        ));

        $had = [];

        if ($fixedAttempts > 0) {
            foreach ($placed as $questionId) {
                $had[$questionId] = $fixedAttempts;
            }
        }

        // Attempts with their own stored paper: count the questions on each.
        $lastId = 0;

        do {
            $batch = (array) $wpdb->get_results($wpdb->prepare(
                "SELECT id, question_snapshot FROM %i
                  WHERE quiz_id = %d AND status <> 'in_progress' AND question_snapshot IS NOT NULL AND question_snapshot <> '' AND id > %d
                  ORDER BY id ASC LIMIT %d",
                Tables::attempts(),
                $quizId,
                $lastId,
                self::BATCH
            ));

            foreach ($batch as $attempt) {
                $lastId = (int) $attempt->id;

                // A stored paper that cannot be read is skipped, not guessed at.
                foreach (AttemptPaper::ids($attempt) ?? [] as $questionId) {
                    $had[$questionId] = ($had[$questionId] ?? 0) + 1;
                }
            }
        } while (count($batch) === self::BATCH);

        return $had;
    }

    /**
     * @param int[] $ids
     * @return array<int, array{title:string, type:string}>
     */
    private static function questionTitles(array $ids): array
    {
        global $wpdb;

        $titles = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));

            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d placeholders, one per value passed to prepare()
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                "SELECT id, title, text, type FROM %i WHERE id IN ({$placeholders})",
                Tables::questions(),
                ...$chunk
            ));
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

            foreach ($rows as $row) {
                $label = (string) ($row->title !== '' ? $row->title : wp_strip_all_tags((string) $row->text));

                $titles[(int) $row->id] = [
                    'title' => mb_strlen($label) > 90 ? mb_substr($label, 0, 87) . '...' : $label,
                    'type'  => (string) $row->type,
                ];
            }
        }

        return $titles;
    }
}
