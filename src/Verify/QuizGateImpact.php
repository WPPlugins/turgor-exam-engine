<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Write\CompletionRules;

/**
 * Who would this rule have stopped?
 *
 * WHY A SWITCH LIKE THIS NEEDS A PREVIEW
 *
 * Quiz gating changes who may complete a lesson on a site with live students.
 * Switching it on is one checkbox and its effect is invisible until a student
 * taps Mark Complete and is refused - at which point the person who threw the
 * switch is not in the room.
 *
 * So the number that matters is not "how many quizzes are there". It is how
 * many lessons a student can currently finish and would not be able to finish
 * a minute later. That is a real answer, it is cheap to compute, and it turns
 * a checkbox into a decision.
 *
 * WHAT IT DOES NOT DO
 *
 * Nothing retroactive. Completions already recorded stay recorded - the rule
 * is checked when a completion is ATTEMPTED, not re-checked afterwards. So a
 * student who finished a lesson without passing its quiz keeps that lesson,
 * and `already_completed_without_passing` is reported precisely because it says
 * how far the new rule is from the site's own history rather than how much
 * would break.
 *
 * READ-ONLY.
 */
final class QuizGateImpact
{
    /**
     * @return array{
     *   enabled:bool, lessons_with_quizzes:int, students:int,
     *   would_now_be_blocked:int, already_completed_without_passing:int,
     *   samples:array<int, array{user_id:int, lesson:string, quiz:string}>
     * }
     */
    public static function run(int $sampleLimit = 15): array
    {
        global $wpdb;

        $result = [
            'enabled'                           => CompletionRules::quizGateEnabled(),
            'lessons_with_quizzes'              => 0,
            'students'                          => 0,
            'would_now_be_blocked'              => 0,
            'already_completed_without_passing' => 0,
            'samples'                           => [],
        ];

        $result['lessons_with_quizzes'] = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT ls.lesson_id)
                   FROM %i ls
                   JOIN %i q ON q.quiz_post_id = ls.item_id
                  WHERE ls.item_type = 'quiz'",
                Tables::lessonStructure(),
                Tables::quizzes()
            )
        );

        $result['students'] = (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(DISTINCT user_id) FROM %i', Tables::progress())
        );

        // Every (student, lesson) pair where the lesson has a child quiz the
        // student has never passed. Split by whether the lesson is already
        // completed, because those two numbers answer different questions:
        // one is what the rule would prevent from here, the other is how far
        // the rule is from what this site has actually allowed.
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT p.user_id, ls.lesson_id, ls.item_id AS quiz_post_id, p.status
               FROM %i p
               JOIN %i ls
                 ON ls.lesson_id = p.step_id AND ls.item_type = 'quiz'
               JOIN %i q
                 ON q.quiz_post_id = ls.item_id
               LEFT JOIN %i a
                 ON a.quiz_id = q.id
                AND a.user_id = p.user_id
                AND a.submitted_at IS NOT NULL
                AND a.max_score > 0
                AND (a.score / a.max_score) * 100 >= COALESCE(q.passing_percent, 0)
              WHERE p.step_type = %s
                AND a.id IS NULL",
            Tables::progress(),
            Tables::lessonStructure(),
            Tables::quizzes(),
            Tables::attempts(),
            'lesson'
        ));

        foreach ($rows as $row) {
            if ((string) $row->status === 'completed') {
                $result['already_completed_without_passing']++;
            } else {
                $result['would_now_be_blocked']++;
            }

            if (count($result['samples']) < $sampleLimit) {
                $result['samples'][] = [
                    'user_id' => (int) $row->user_id,
                    'lesson'  => (string) get_the_title((int) $row->lesson_id),
                    'quiz'    => (string) get_the_title((int) $row->quiz_post_id),
                ];
            }
        }

        return $result;
    }
}
