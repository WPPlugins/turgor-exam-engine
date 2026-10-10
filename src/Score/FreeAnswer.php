<?php
declare(strict_types=1);

namespace Turgor\LMS\Score;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Free-answer (short typed text) questions: what counts as matching.
 *
 * STORED THE SAME SHAPE SINGLE/MULTIPLE USE - one row per accepted spelling
 * in turgee_question_answers, each flagged is_correct = 1. That is not a design
 * choice made here; it is what the WPProQuiz importer already writes for
 * this type, so a free-answer question already in the bank needed no
 * migration to become gradable - only this class needed to exist.
 *
 * THE COMPARISON IS ClozeTemplate's, SHARED THROUGH TextNormalizer - decode
 * entities, trim, strip a stray NBSP, then an EXACT match, lowercased unless
 * the same LearnDash-compatible filter says not to. No partial credit, no
 * fuzzy matching: a policy decision this class is not making, same
 * reasoning ClozeTemplate's own docblock gives for gaps.
 *
 * ONE EXCEPTION, NUMERIC RANGES. An accepted answer written "lo..hi"
 * (e.g. "6300..6400", "0.50..0.55", "-2..-1.5") accepts any typed NUMBER
 * from lo to hi inclusive. Numerical-answer papers (IIT JAM, GATE) publish
 * their keys as ranges, and a student who types 6387.1 against a key of
 * "6300 to 6400" is right; no finite list of exact spellings covers that.
 * Only a typed value that is a plain number is compared this way - "6350
 * nm" or "6,350" still has to match some accepted spelling exactly.
 */
final class FreeAnswer
{
    /** A number as typed: optional sign, digits with an optional decimal part (or ".5"). */
    private const NUMBER = '[+-]?(?:\d+(?:\.\d*)?|\.\d+)';

    /** @var string[] Normalised accepted answers. */
    private array $accepted;

    /** @var array<int, array{0: float, 1: float}> Numeric ranges among them, [lo, hi]. */
    private array $ranges = [];

    private function __construct(array $accepted)
    {
        $this->accepted = $accepted;

        foreach ($accepted as $answer) {
            $range = self::parseRange($answer);

            if ($range !== null) {
                $this->ranges[] = $range;
            }
        }
    }

    /**
     * [lo, hi] for an accepted answer written "lo..hi", or null. A reversed
     * pair is put in order rather than accepting nothing.
     *
     * @return array{0: float, 1: float}|null
     */
    private static function parseRange(string $answer): ?array
    {
        if (! preg_match('/^(' . self::NUMBER . ')\s*\.\.\s*(' . self::NUMBER . ')$/', $answer, $m)) {
            return null;
        }

        $lo = (float) $m[1];
        $hi = (float) $m[2];

        return $lo <= $hi ? [$lo, $hi] : [$hi, $lo];
    }

    /**
     * The accepted-answer set for one question, or null when it has none.
     */
    public static function forQuestion(int $questionId): ?self
    {
        return self::forQuestions([$questionId])[$questionId] ?? null;
    }

    /**
     * forQuestion() for every free-answer question on a paper, in ONE query -
     * matching ClozeTemplate::forQuestions()'s own "not 50 round trips" rule.
     *
     * @param  int[] $questionIds
     * @return array<int, self>
     */
    public static function forQuestions(array $questionIds): array
    {
        global $wpdb;

        $questionIds = array_values(array_unique(array_map('intval', $questionIds)));

        if ($questionIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($questionIds), '%d'));

        // ONLY is_correct = 1 rows are accepted answers. A row stored
        // incorrect (a distractor kept by mistake, or legacy data) must
        // never be something a student is marked right for typing.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT question_id, text FROM %i
              WHERE question_id IN ('
            . $placeholders
            . ') AND is_correct = 1
              ORDER BY question_id ASC, position ASC',
            Tables::questionAnswers(),
            ...$questionIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $grouped = [];

        foreach ($rows as $row) {
            $grouped[(int) $row->question_id][] = TextNormalizer::normalise((string) $row->text);
        }

        $result = [];

        foreach ($grouped as $questionId => $accepted) {
            $result[$questionId] = new self(array_values(array_unique(array_filter(
                $accepted,
                static fn (string $v): bool => $v !== ''
            ))));
        }

        return $result;
    }

    /**
     * Whether a typed answer matches any accepted spelling.
     *
     * An empty typed string is never correct, even against a malformed
     * accepted set that is itself empty - the same rule ClozeTemplate
     * applies to a blank gap.
     */
    public function isCorrect(string $typed): bool
    {
        $normalised = TextNormalizer::normalise($typed);

        if ($normalised === '') {
            return false;
        }

        if (in_array($normalised, $this->accepted, true)) {
            return true;
        }

        if ($this->ranges !== [] && preg_match('/^' . self::NUMBER . '$/', $normalised)) {
            $value = (float) $normalised;

            // A hair of tolerance so a boundary typed with more digits than
            // the key ("0.550" against "0.50..0.55") is not lost to float
            // representation.
            foreach ($this->ranges as [$lo, $hi]) {
                if ($value >= $lo - 1e-9 && $value <= $hi + 1e-9) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The accepted spellings, FOR THE REVIEW SCREEN ONLY - same withholding
     * discipline ClozeTemplate::acceptedFor() already follows. Never
     * reachable from anything that builds a paper before it is graded.
     *
     * @return string[]
     */
    public function acceptedAnswers(): array
    {
        // A range reads "6300 to 6400" on the review screen, not "6300..6400";
        // a one-value range ("2..2") reads just "2", once, even when the plain
        // spelling "2" is stored beside it.
        return array_values(array_unique(array_map(
            static function (string $answer): string {
                if (self::parseRange($answer) === null) {
                    return $answer;
                }

                [$lo, $hi] = array_map('trim', explode('..', $answer, 2));

                return $lo === $hi ? $lo : $lo . ' to ' . $hi;
            },
            $this->accepted
        )));
    }
}
