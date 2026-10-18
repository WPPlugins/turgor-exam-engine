<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Write\QuizSettings;

/**
 * A student's own finished attempts, newest first, for their profile.
 *
 * ONE STUDENT, THEIR OWN ROWS. The only filter that matters here is
 * `user_id = %d`; nothing about anyone else is read, and nothing about the
 * paper (questions, answers, the key) is selected - only the score the
 * student was already shown on the result screen.
 *
 * AN ATTEMPT STILL OPEN IS NOT HISTORY, so `in_progress` is excluded: it has
 * no score yet, and listing it beside finished ones would read as a zero.
 */
final class AttemptHistoryReader
{
    /**
     * @return list<array{
     *     quiz_post_id: int, title: string, url: string, score: float,
     *     max: float, percent: float, passed: bool|null, date: string
     * }>
     */
    public static function recent(int $userId, int $limit = 8): array
    {
        if ($userId <= 0) {
            return [];
        }

        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT a.id, a.quiz_id, a.score, a.max_score, a.submitted_at, a.started_at, q.quiz_post_id
               FROM %i a
               INNER JOIN %i q ON q.id = a.quiz_id
              WHERE a.user_id = %d
                AND a.status <> 'in_progress'
                AND a.score IS NOT NULL
                AND q.quiz_post_id IS NOT NULL
              ORDER BY COALESCE(a.submitted_at, a.started_at) DESC, a.id DESC
              LIMIT %d",
            Tables::attempts(),
            Tables::quizzes(),
            $userId,
            max(1, min(50, $limit))
        ));

        $history = [];

        foreach ($rows as $row) {
            $postId = (int) $row->quiz_post_id;
            $title  = (string) get_the_title($postId);

            // A quiz that has since been deleted or unpublished has no page to
            // point at and no name to show.
            if ($title === '' || get_post_status($postId) !== 'publish') {
                continue;
            }

            $score = (float) $row->score;
            $max   = $row->max_score === null ? 0.0 : (float) $row->max_score;
            $pct   = $max > 0 ? round($score / $max * 100, 1) : 0.0;

            $pass = QuizSettings::effective((int) $row->quiz_id, 'passing_percent');

            $when = (string) ($row->submitted_at ?? $row->started_at);

            $history[] = [
                'quiz_post_id' => $postId,
                'title'        => $title,
                'url'          => (string) get_permalink($postId),
                'score'        => $score,
                'max'          => $max,
                'percent'      => $pct,

                // Null where the quiz has no pass mark, so the profile shows a
                // score and no verdict rather than inventing one.
                'passed'       => $pass === null || $pass === '' ? null : $pct >= (float) $pass,

                // Stored in UTC; shown in the site's own time zone and format.
                'date'         => wp_date((string) get_option('date_format'), (int) strtotime($when . ' UTC')),
            ];
        }

        return $history;
    }
}
