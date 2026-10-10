<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Import\LearnDashTables;
use Turgor\LMS\Read\QuestionCategories;
use Turgor\LMS\Schema\Tables;

/**
 * Did the question bank arrive intact, or merely arrive?
 *
 * WHY THIS EXISTS
 *
 * 27,035 questions were imported and verified BY COUNT: the count matched its
 * source, so the import reported success. Nothing has ever compared an imported
 * question's TEXT, its OPTIONS, or which option is CORRECT against the
 * original. If some answer type serialised in a shape the reader mishandled,
 * every count would still balance perfectly and the questions would be quietly
 * wrong.
 *
 * That is the only remaining unknown in the migration, and it has a deadline
 * nobody can see: once LearnDash is switched off, its `answer_data` blobs are
 * the only place the truth lives, and this comparison can never be run again.
 *
 * WHAT A MISMATCH MEANS, RANKED
 *
 * Not all fields are equal, so they are counted separately rather than summed
 * into one "N questions differ":
 *
 *   correctness  a question whose correct option moved marks students WRONG
 *                for right answers. Silent, and it corrupts every score
 *                derived from it. This is the one that matters.
 *   options      a missing or altered option changes what the student is
 *                choosing between.
 *   text         a mangled question is visible, reported by students, and
 *                fixable from the original.
 *   points       a scoring difference, visible in aggregate.
 *   metadata     title, hint, explanation, category - cosmetic.
 *
 * A single "1,204 differ" would hide four correctness failures inside twelve
 * hundred cosmetic ones.
 *
 * HOW IT AVOIDS AGREEING WITH ITSELF
 *
 * The comparison re-derives the expected value from `answer_data` using the
 * same reader the importer used, which is a real limitation and is stated
 * rather than hidden: a bug in THAT reader would be invisible here, because
 * both sides would make it identically.
 *
 * What it does catch is everything after the read - truncation by column width,
 * character-set mangling, ordering loss, the ON DUPLICATE KEY UPDATE writing
 * one question's answers over another's, and any answer row that failed to
 * write at all. Those are the failures that a count cannot see, and they are
 * the majority of what could have gone wrong.
 *
 * READ-ONLY. It writes nothing.
 */
final class QuestionFidelity
{
    /**
     * The buckets that accumulate when batches are run back to back.
     *
     * Named explicitly rather than derived from the result array, because
     * `done`, `next_offset` and `source_total` must NOT be summed - and a
     * loop over array_keys() would have summed them.
     */
    private const COUNTERS = [
        'checked',
        'intact',
        'correctness',
        'options',
        'text',
        'points',
        'metadata',
        'missing',
        'unreadable',
    ];

    /**
     * @return array{
     *   checked:int, source_total:int, intact:int,
     *   correctness:int, options:int, text:int, points:int, metadata:int, missing:int,
     *   unreadable:int, done:bool, next_offset:int,
     *   samples:array<int, array{ld_question_id:int, field:string, ours:string, theirs:string}>
     * }
     */
    public static function compare(int $batchSize = 500, int $offset = 0, int $sampleLimit = 20): array
    {
        global $wpdb;

        $table = self::sourceTable();

        if (! self::sourceExists()) {
            return self::empty(true);
        }

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i ORDER BY id ASC LIMIT %d OFFSET %d",
            $table,
            $batchSize,
            $offset
        ));

        $result = self::empty(false);

        $result['source_total'] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i", $table));

        // Resolved once per batch, not once per row - a site's whole
        // category list on each side is a handful of rows, and a category
        // NAME is what the two systems can actually agree on. Comparing
        // the raw ids directly would report every categorised question as
        // a mismatch: turgee_questions.category_id is this plugin's own
        // numbering since schema 1.17.0, not LearnDash's - see
        // QuestionCategoryWriter's docblock.
        $theirCategoryNames = LearnDashTables::categoryNames();
        $ourCategoryNames   = QuestionCategories::all();

        foreach ($rows as $source) {
            $ldId = (int) $source->id;

            $ours = $wpdb->get_row($wpdb->prepare(
                'SELECT * FROM %i WHERE ld_question_id = %d',
                Tables::questions(),
                $ldId
            ));

            $result['checked']++;

            if ($ours === null) {
                $result['missing']++;
                self::sample($result, $sampleLimit, $ldId, 'missing', '(no row)', 'in LearnDash');
                continue;
            }

            $differences = self::differences($source, $ours, $theirCategoryNames, $ourCategoryNames);

            if ($differences === []) {
                $result['intact']++;
                continue;
            }

            foreach ($differences as $difference) {
                $result[$difference['bucket']]++;

                self::sample(
                    $result,
                    $sampleLimit,
                    $ldId,
                    $difference['field'],
                    $difference['ours'],
                    $difference['theirs']
                );
            }
        }

        $result['done']        = count($rows) < $batchSize;
        $result['next_offset'] = $result['done'] ? 0 : $offset + $batchSize;

        return $result;
    }

    /**
     * Runs batches back to back until a wall-clock budget is spent.
     *
     * The bank is 27,035 questions - 55 clicks at 500 a time. This exists so it
     * can be finished in a handful of clicks instead of an evening of them.
     *
     * The budget is WALL CLOCK rather than a batch count on purpose: a batch's
     * cost depends on how many options its questions carry and on whatever else
     * the server is doing, so a fixed count would time out on a slow host and
     * sit idle on a fast one.
     *
     * If PHP is killed mid-loop the offset is never advanced, so the next click
     * REPEATS work rather than skipping any. Repeating is free - this reads, and
     * writes nothing - and skipping would have been a silent hole in the check.
     *
     * @return array<string, mixed> compare()'s shape, plus batches and elapsed.
     */
    public static function compareUntil(
        int $offset = 0,
        float $budgetSeconds = 15.0,
        int $batchSize = 500,
        int $sampleLimit = 20
    ): array {
        $started = microtime(true);

        $total                = self::empty(false);
        $total['batches']     = 0;
        $total['elapsed']     = 0.0;
        $total['from_offset'] = $offset;
        $total['next_offset'] = $offset;
        $total['done']        = false;

        do {
            $batch = self::compare($batchSize, $total['next_offset'], $sampleLimit);

            foreach (self::COUNTERS as $key) {
                $total[$key] += $batch[$key];
            }

            // Not summed: the last batch's values are the true ones.
            $total['source_total'] = $batch['source_total'];
            $total['done']         = $batch['done'];
            $total['next_offset']  = $batch['next_offset'];

            $total['batches']++;

            foreach ($batch['samples'] as $sample) {
                if (count($total['samples']) < $sampleLimit) {
                    $total['samples'][] = $sample;
                }
            }

            $total['elapsed'] = microtime(true) - $started;
        } while (! $total['done'] && $total['elapsed'] < $budgetSeconds);

        return $total;
    }

    /**
     * A budget that leaves room for the page to actually render.
     *
     * Half of `max_execution_time`, because being killed mid-loop costs the
     * whole batch AND the report describing it. A host reporting 0 has no limit
     * (CLI, or one that removed it), which is not licence to run forever.
     */
    public static function safeBudget(float $preferred = 15.0): float
    {
        $limit = (float) ini_get('max_execution_time');

        if ($limit <= 0.0) {
            return $preferred;
        }

        return max(3.0, min($preferred, $limit / 2));
    }

    /**
     * @param object $source A row from learndash_pro_quiz_question.
     * @param object $ours   A row from turgee_questions.
     * @param array<int, string> $theirCategoryNames LearnDash category_id => name
     * @param array<int, string> $ourCategoryNames   turgee_question_categories.id => name
     * @return array<int, array{bucket:string, field:string, ours:string, theirs:string}>
     */
    private static function differences(
        object $source,
        object $ours,
        array $theirCategoryNames = [],
        array $ourCategoryNames = []
    ): array {
        $found = [];

        // Scalars first, cheapest and least alarming.
        foreach ([
            ['text', 'text', (string) $source->question, (string) $ours->text],
            ['metadata', 'title', (string) $source->title, (string) $ours->title],
            ['metadata', 'hint', (string) $source->tip_msg, (string) $ours->hint],
            ['metadata', 'explanation', (string) $source->correct_msg, (string) $ours->explanation],
            ['metadata', 'type', (string) $source->answer_type, (string) $ours->type],
        ] as [$bucket, $field, $theirs, $mine]) {
            if ($theirs !== $mine) {
                $found[] = [
                    'bucket' => $bucket,
                    'field'  => $field,
                    'ours'   => self::excerpt($mine),
                    'theirs' => self::excerpt($theirs),
                ];
            }
        }

        if (abs((float) $source->points - (float) $ours->points) > 0.001) {
            $found[] = [
                'bucket' => 'points',
                'field'  => 'points',
                'ours'   => (string) (float) $ours->points,
                'theirs' => (string) (float) $source->points,
            ];
        }

        $theirCategory = $theirCategoryNames[(int) $source->category_id] ?? '';
        $ourCategory   = $ourCategoryNames[(int) $ours->category_id] ?? '';

        if ($theirCategory !== $ourCategory) {
            $found[] = [
                'bucket' => 'metadata',
                'field'  => 'category',
                'ours'   => $ourCategory === '' ? '(none)' : $ourCategory,
                'theirs' => $theirCategory === '' ? '(none)' : $theirCategory,
            ];
        }

        return array_merge($found, self::answerDifferences($source, (int) $ours->id));
    }

    /**
     * @return array<int, array{bucket:string, field:string, ours:string, theirs:string}>
     */
    private static function answerDifferences(object $source, int $questionId): array
    {
        global $wpdb;

        $expected = self::expectedAnswers((string) ($source->answer_data ?? ''));

        if ($expected === null) {
            return [[
                'bucket' => 'unreadable',
                'field'  => 'answer_data',
                'ours'   => '(cannot re-read)',
                'theirs' => '(cannot re-read)',
            ]];
        }

        $stored = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT text, is_correct, position FROM %i
              WHERE question_id = %d
              ORDER BY position ASC, id ASC',
            Tables::questionAnswers(),
            $questionId
        ));

        if (count($stored) !== count($expected)) {
            return [[
                'bucket' => 'options',
                'field'  => 'option count',
                'ours'   => (string) count($stored),
                'theirs' => (string) count($expected),
            ]];
        }

        $found = [];

        foreach ($expected as $index => $answer) {
            $row = $stored[$index];

            if ((string) $row->text !== $answer['text']) {
                $found[] = [
                    'bucket' => 'options',
                    'field'  => 'option ' . $index,
                    'ours'   => self::excerpt((string) $row->text),
                    'theirs' => self::excerpt($answer['text']),
                ];
            }

            // Ranked worst deliberately. A question whose correct option moved
            // marks students wrong for right answers, silently, and corrupts
            // every score derived from it.
            if (((int) $row->is_correct === 1) !== $answer['correct']) {
                $found[] = [
                    'bucket' => 'correctness',
                    'field'  => 'option ' . $index . ' correct',
                    'ours'   => (int) $row->is_correct === 1 ? 'correct' : 'wrong',
                    'theirs' => $answer['correct'] ? 'correct' : 'wrong',
                ];
            }
        }

        return $found;
    }

    /**
     * Re-reads `answer_data` the way the importer did.
     *
     * The acknowledged limitation: a bug in this reader is invisible to this
     * comparison, because both sides would make it identically. What it does
     * catch is everything that happens after the read.
     *
     * @return array<int, array{text:string, correct:bool}>|null
     */
    private static function expectedAnswers(string $blob): ?array
    {
        if (trim($blob) === '') {
            return [];
        }

        $data = \Turgor\LMS\Import\SerializedData::parse($blob);

        if ($data === false || ! is_array($data)) {
            return null;
        }

        $answers = [];

        foreach ($data as $entry) {
            $fields = self::readObject($entry);

            if ($fields === null || ! isset($fields['_answer'])) {
                continue;
            }

            $answers[] = [
                'text'    => (string) $fields['_answer'],
                'correct' => ! empty($fields['_correct']),
            ];
        }

        return $answers;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function readObject(mixed $entry): ?array
    {
        if (is_array($entry)) {
            return $entry;
        }

        if (! is_object($entry)) {
            return null;
        }

        $fields = [];

        foreach ((array) $entry as $key => $value) {
            // "\0Foo\0_answer" for a private property, "\0*\0_answer" for a
            // protected one. Both survive the cast with the mangling intact.
            $clean = $key;

            if (str_starts_with($key, "\0")) {
                $parts = explode("\0", $key);
                $clean = end($parts);
            }

            $fields[$clean] = $value;
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $result
     */
    private static function sample(
        array &$result,
        int $limit,
        int $ldId,
        string $field,
        string $ours,
        string $theirs
    ): void {
        if (count($result['samples']) >= $limit) {
            return;
        }

        $result['samples'][] = [
            'ld_question_id' => $ldId,
            'field'          => $field,
            'ours'           => $ours,
            'theirs'         => $theirs,
        ];
    }

    private static function excerpt(string $value): string
    {
        $flat = trim(preg_replace('/\s+/', ' ', $value) ?? $value);

        return mb_strlen($flat) > 70 ? mb_substr($flat, 0, 67) . '...' : $flat;
    }

    /**
     * @return array<string, mixed>
     */
    private static function empty(bool $unavailable): array
    {
        return [
            'checked'      => 0,
            'source_total' => 0,
            'intact'       => 0,
            'correctness'  => 0,
            'options'      => 0,
            'text'         => 0,
            'points'       => 0,
            'metadata'     => 0,
            'missing'      => 0,
            'unreadable'   => 0,
            'done'         => true,
            'next_offset'  => 0,
            'unavailable'  => $unavailable,
            'samples'      => [],
        ];
    }

    public static function sourceExists(): bool
    {
        global $wpdb;

        $table = self::sourceTable();

        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== null;
    }

    private static function sourceTable(): string
    {
        global $wpdb;

        return LearnDashTables::question();
    }
}
