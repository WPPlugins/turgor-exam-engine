<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use InvalidArgumentException;
use Turgor\LMS\Read\AttemptPaper;
use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Score\QuestionTypes;

/**
 * Question pools: a section that, instead of fixed questions, draws N at random
 * from one category of the question bank - a different paper for every attempt.
 *
 * THE FREE RULE IS DELIBERATELY SMALL. One pool per section, one category per
 * pool, a plain random draw. Narrowing a pool (by difficulty, across several
 * categories, avoiding questions a student has seen) is what the
 * `turgee_pool_candidates` filter is for: an add-on narrows the eligible list
 * and this class does the drawing.
 *
 * A DRAWN SECTION REPLACES ITS PLACED QUESTIONS. A section with a pool puts N
 * drawn questions on the paper; any question also placed in that section by hand
 * is not on it. Sections without a pool are exactly as they were.
 *
 * THE DRAW IS STORED, NOT RECOMPUTED. draw() runs once, when an attempt starts,
 * inside start()'s lock, and the result is written to the attempt
 * (turgee_attempts.question_snapshot, read only through Read\AttemptPaper). A
 * resumed attempt keeps its questions; the grader marks exactly those.
 *
 * A POOL SMALLER THAN ITS COUNT gives everything it has. The builder shows the
 * shortfall so the author sees it before students do.
 */
final class QuizPool
{
    /**
     * @return list<array{section_id:int, category_id:int, pick_count:int}> In section order.
     */
    public static function forQuiz(int $quizId): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT section_id, category_id, pick_count FROM %i WHERE quiz_id = %d ORDER BY section_id ASC',
            Tables::quizPools(),
            $quizId
        ));

        return array_map(static fn (object $row): array => [
            'section_id'  => (int) $row->section_id,
            'category_id' => (int) $row->category_id,
            'pick_count'  => (int) $row->pick_count,
        ], $rows);
    }

    public static function has(int $quizId): bool
    {
        return self::forQuiz($quizId) !== [];
    }

    /**
     * Replace a quiz's pools. A row with no category or no count is dropped, so
     * clearing the fields in the builder removes the pool.
     *
     * @param list<array{section_id:int, category_id:int, pick_count:int}> $pools
     * @throws InvalidArgumentException for a section used twice, a section that is not this quiz's, a category that does not exist, or a count above the limit.
     */
    public static function save(int $quizId, array $pools): void
    {
        global $wpdb;

        $sections = array_column(QuizStructure::sections($quizId), 'id');
        $clean    = [];

        foreach ($pools as $pool) {
            $sectionId  = (int) $pool['section_id'];
            $categoryId = (int) $pool['category_id'];
            $count      = (int) $pool['pick_count'];

            if ($categoryId <= 0 || $count <= 0) {
                continue;
            }

            if ($sectionId !== 0 && ! in_array($sectionId, $sections, true)) {
                throw new InvalidArgumentException('That section is not part of this quiz.');
            }

            if (isset($clean[$sectionId])) {
                throw new InvalidArgumentException('A section can draw from one category.');
            }

            if ($count > 500) {
                throw new InvalidArgumentException('A pool can draw at most 500 questions.');
            }

            if ((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE id = %d', Tables::questionCategories(), $categoryId)) === 0) {
                throw new InvalidArgumentException('That category does not exist.');
            }

            $clean[$sectionId] = ['section_id' => $sectionId, 'category_id' => $categoryId, 'pick_count' => $count];
        }

        $wpdb->delete(Tables::quizPools(), ['quiz_id' => $quizId], ['%d']);

        foreach ($clean as $pool) {
            $wpdb->insert(Tables::quizPools(), ['quiz_id' => $quizId] + $pool, ['%d', '%d', '%d', '%d']);
        }
    }

    /**
     * How many questions in the bank a pool could draw from: its category's
     * answerable questions, less any already placed on the quiz by hand.
     */
    public static function available(int $quizId, int $categoryId): int
    {
        return count(self::candidates($quizId, $categoryId, 0));
    }

    /**
     * The questions an attempt at this quiz will have, or null when the quiz has
     * no pool (it then uses the fixed list). Does not write anything.
     *
     * @return list<array{id:int, section:int, pos:int}>|null
     */
    public static function draw(int $quizId): ?array
    {
        $pools = self::forQuiz($quizId);

        if ($pools === []) {
            return null;
        }

        $placed   = self::placed($quizId);
        $poolBy   = [];
        foreach ($pools as $pool) {
            $poolBy[$pool['section_id']] = $pool;
        }

        // Sections in their paper order; 0 (no section) first.
        $order    = [0 => -1];
        foreach (QuizStructure::sections($quizId) as $section) {
            $order[(int) $section['id']] = (int) $section['position'];
        }

        $bySection = [];
        $taken     = [];

        // Fixed questions, in sections that have no pool.
        $answerable = array_flip(array_diff(
            array_column($placed, 'question_id'),
            QuestionTypes::unanswerableAmong(array_column($placed, 'question_id'))
        ));
        foreach ($placed as $row) {
            if (isset($poolBy[$row['section_id']]) || ! isset($answerable[$row['question_id']])) {
                continue;
            }
            $bySection[$row['section_id']][] = $row['question_id'];
            $taken[$row['question_id']]      = true;
        }

        // Drawn questions. A question drawn for one section is not drawn again for another.
        foreach ($pools as $pool) {
            $candidates = array_values(array_diff(self::candidates($quizId, $pool['category_id'], $pool['section_id']), array_keys($taken)));
            shuffle($candidates);

            foreach (array_slice($candidates, 0, $pool['pick_count']) as $id) {
                $bySection[$pool['section_id']][] = $id;
                $taken[$id]                       = true;
            }
        }

        uksort($bySection, static fn (int $a, int $b): int => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));

        $rows = [];
        foreach ($bySection as $sectionId => $ids) {
            foreach ($ids as $id) {
                $rows[] = ['id' => $id, 'section' => $sectionId, 'pos' => count($rows)];
            }
        }

        return $rows;
    }

    /**
     * Draw for a new attempt and store the result on it. A no-op for a quiz
     * without a pool.
     */
    public static function assign(int $attemptId, int $quizId): void
    {
        global $wpdb;

        $rows = self::draw($quizId);

        if ($rows === null) {
            return;
        }

        $wpdb->update(Tables::attempts(), ['question_snapshot' => AttemptPaper::encode($rows)], ['id' => $attemptId], ['%s'], ['%d']);
    }

    /**
     * How many questions a quiz asks, for the intro and the quiz list: the
     * placed questions in sections without a pool, plus what each pool can
     * give up to its count.
     */
    public static function questionCount(int $quizId): int
    {
        $pools = self::forQuiz($quizId);

        if ($pools === []) {
            return count(self::placed($quizId));
        }

        $poolBy = [];
        foreach ($pools as $pool) {
            $poolBy[$pool['section_id']] = $pool;
        }

        $count = 0;
        foreach (self::placed($quizId) as $row) {
            if (! isset($poolBy[$row['section_id']])) {
                $count++;
            }
        }

        foreach ($pools as $pool) {
            $count += min($pool['pick_count'], self::available($quizId, $pool['category_id']));
        }

        return $count;
    }

    /**
     * Question IDs a pool may draw from: the category's, less those already
     * placed by hand on the quiz, less any nobody can answer. Add-ons narrow
     * this with `turgee_pool_candidates`.
     *
     * @return int[]
     */
    private static function candidates(int $quizId, int $categoryId, int $sectionId): array
    {
        global $wpdb;

        $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            'SELECT id FROM %i WHERE category_id = %d ORDER BY id ASC',
            Tables::questions(),
            $categoryId
        )));

        $ids = array_values(array_diff($ids, array_column(self::placed($quizId), 'question_id')));
        $ids = array_values(array_diff($ids, QuestionTypes::unanswerableAmong($ids)));

        $filtered = apply_filters('turgee_pool_candidates', $ids, $quizId, $sectionId, $categoryId);

        return is_array($filtered) ? array_values(array_map('intval', $filtered)) : $ids;
    }

    /**
     * The questions placed on the quiz by hand.
     *
     * @return list<array{question_id:int, section_id:int}>
     */
    private static function placed(int $quizId): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT question_id, section_id FROM %i WHERE quiz_id = %d ORDER BY position ASC, id ASC',
            Tables::quizQuestions(),
            $quizId
        ));

        return array_map(static fn (object $row): array => [
            'question_id' => (int) $row->question_id,
            'section_id'  => (int) $row->section_id,
        ], $rows);
    }
}
