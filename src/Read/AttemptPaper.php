<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The question list stored on one attempt, when it has its own.
 *
 * A quiz's paper is normally the same for everyone: the questions placed in it
 * (turgee_quiz_questions). A quiz with a drawn section gives each attempt its
 * own questions, chosen when the attempt starts and stored in
 * turgee_attempts.question_snapshot. This class is the ONE place that reads
 * that column, so the paper, the answer check, the grader and the review cannot
 * disagree about which questions an attempt has.
 *
 * The stored list is the FINAL paper: it already leaves out questions nobody
 * can answer and already includes the quiz's fixed questions, so a reader uses
 * it as it is and applies no further filtering.
 *
 * No stored list (NULL, empty, or not valid JSON) means "use the quiz's fixed
 * list", which is what every attempt made before this existed has. A damaged
 * value is treated the same way rather than as an empty paper: an attempt with
 * no questions would score a student zero out of zero.
 */
final class AttemptPaper
{
    /**
     * @param list<array{id:int, section:int, pos:int}> $rows
     */
    public static function encode(array $rows): string
    {
        return (string) wp_json_encode(['v' => 1, 'questions' => array_values($rows)]);
    }

    /**
     * @return list<array{id:int, section:int, pos:int}>|null Null when this attempt has no stored paper.
     */
    public static function rows(object $attempt): ?array
    {
        $raw = $attempt->question_snapshot ?? null;

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded) || ! isset($decoded['questions']) || ! is_array($decoded['questions']) || $decoded['questions'] === []) {
            return null;
        }

        $rows = [];

        foreach ($decoded['questions'] as $row) {
            if (! is_array($row) || ! isset($row['id'])) {
                return null;
            }

            $rows[] = [
                'id'      => (int) $row['id'],
                'section' => (int) ($row['section'] ?? 0),
                'pos'     => (int) ($row['pos'] ?? count($rows)),
            ];
        }

        return $rows;
    }

    public static function has(object $attempt): bool
    {
        return self::rows($attempt) !== null;
    }

    /**
     * @return int[]|null Question IDs in paper order, or null with no stored paper.
     */
    public static function ids(object $attempt): ?array
    {
        $rows = self::rows($attempt);

        return $rows === null ? null : array_map(static fn (array $row): int => $row['id'], $rows);
    }

    /**
     * The section a question sits in on the stored paper, or null when it is not
     * on it. Only meaningful when has() is true.
     */
    public static function sectionOf(object $attempt, int $questionId): ?int
    {
        foreach (self::rows($attempt) ?? [] as $row) {
            if ($row['id'] === $questionId) {
                return $row['section'];
            }
        }

        return null;
    }
}
