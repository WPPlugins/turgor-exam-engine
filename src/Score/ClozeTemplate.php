<?php
declare(strict_types=1);

namespace Turgor\LMS\Score;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Fill-in-the-blank questions: the gaps, and what counts as filling one.
 *
 * WHERE THE ANSWERS LIVE, AND WHY THAT IS DANGEROUS
 *
 * WpProQuiz stores a cloze question as ONE answer row whose text is the whole
 * sentence with the correct words written inline in braces:
 *
 *     The powerhouse of the cell is the {mitochondrion|2}.
 *     Photosynthesis happens in the {[chloroplast][chloroplasts]}.
 *
 * Our importer copied that faithfully into turgee_question_answers.text, which
 * means for these 15 questions THE ANSWER KEY IS THE OPTION TEXT. PaperReader
 * sends option text to the student. Nothing had gone wrong yet only because
 * Render\QuizPlayer refuses a paper it cannot mark, so no cloze question has
 * ever reached a browser.
 *
 * That is the same failure this codebase found in a competitor's plugin days
 * ago - answers filtered by a whitelist of TYPES rather than a whitelist of
 * FIELDS, so every type added later ships its key. Ours would have arrived by
 * a different road and landed in the same place, which is why prompt() exists
 * and why PaperReader asks for it instead of reaching for the raw text.
 *
 * THE SYNTAX, READ OUT OF LEARNDASH RATHER THAN GUESSED
 *
 * From learndash_question_cloze_fetch_data() in wp-pro-quiz.php:
 *
 *   {word}                     one accepted answer, worth 1
 *   {word|3}                   one accepted answer, worth 3
 *   {[one][two]}               either accepted, each worth 1
 *   {[one|2][two|3]}           either accepted, worth 2 and 3
 *
 * And from LDLMS_Cloze_Answer::get_student_answers(), the comparison itself:
 * html_entity_decode with ENT_QUOTES, trim, then lowercase - and an EXACT
 * match against the accepted set, not a substring or a fuzzy one.
 *
 * The lowercasing is filterable in LearnDash and is filterable here, under the
 * same name, so a site that turned it off does not silently change behaviour
 * by moving to this engine.
 *
 * ALL GAPS OR NOTHING, AND THAT IS A DECISION WORTH SEEING
 *
 * Grader marks a question right or wrong; it has no notion of partial credit,
 * and giving it one would raise a question nobody has answered - under
 * negative marking, is two gaps out of three a wrong answer that earns the
 * penalty, or a partial success that does not? That is a policy decision about
 * students' marks and not one to make quietly inside a parser.
 *
 * So a cloze question is correct when every gap is correct. For a one-gap
 * question - which is most of them - that is identical to LearnDash. For a
 * multi-gap question it is harsher than LearnDash with per-gap points, so
 * gapCounts() exists to report how many questions that actually affects
 * before anybody decides whether to build partial credit.
 */
final class ClozeTemplate
{
    /** What prompt() puts where a gap was. */
    public const PLACEHOLDER = '[[gap]]';

    /** @var array<int, array{accepted:string[], points:float}> */
    private array $gaps;

    private string $prompt;

    private function __construct(string $template)
    {
        $this->gaps   = [];
        $this->prompt = $template;

        // Non-greedy, multiline, case-insensitive - the same pattern LearnDash
        // uses, so a template that parses there parses identically here.
        if (! preg_match_all('#\{(.*?)\}#im', $template, $matches, PREG_SET_ORDER)) {
            return;
        }

        foreach ($matches as $match) {
            $this->gaps[] = self::gapFrom((string) $match[1]);

            // Replaced one occurrence at a time, at the position found, so two
            // identical gaps in one sentence both become placeholders rather
            // than the first being replaced twice.
            $position = strpos($this->prompt, (string) $match[0]);

            if ($position !== false) {
                $this->prompt = substr_replace(
                    $this->prompt,
                    self::PLACEHOLDER,
                    $position,
                    strlen((string) $match[0])
                );
            }
        }
    }

    public static function parse(string $template): self
    {
        return new self($template);
    }

    /**
     * The template for a question, from its single stored answer row.
     *
     * Returns null when the question has no answer row at all - a cloze
     * question with nothing in it, which the import reported and left in place
     * to be repaired rather than dropped.
     */
    public static function forQuestion(int $questionId): ?self
    {
        return self::forQuestions([$questionId])[$questionId] ?? null;
    }

    /**
     * forQuestion() for every cloze question on a paper, in ONE query -
     * PaperReader::paper() and review() used to call forQuestion() once
     * per cloze question inside their own per-question loop, which is
     * the same "50 round trips for a 50-question paper" shape as
     * QuestionPoints::forQuestions()'s own docblock warns about.
     *
     * @param int[] $questionIds
     * @return array<int, self> question ID => its template - absent
     *                           entirely when that question has no
     *                           answer row at all, matching
     *                           forQuestion()'s own null return for
     *                           that case
     */
    public static function forQuestions(array $questionIds): array
    {
        global $wpdb;

        $questionIds = array_values(array_unique(array_map('intval', $questionIds)));

        if ($questionIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($questionIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT question_id, text FROM %i
              WHERE question_id IN ('
            . $placeholders
            . ')
              ORDER BY question_id ASC, position ASC',
            Tables::questionAnswers(),
            ...$questionIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $templates = [];

        foreach ($rows as $row) {
            $questionId = (int) $row->question_id;

            // The FIRST row per question only, matching forQuestion()'s
            // own ORDER BY position ASC LIMIT 1 - a cloze question has
            // exactly one answer row in practice (see the class
            // docblock), but a second stray row must not silently
            // replace the template already chosen.
            if (isset($templates[$questionId])) {
                continue;
            }

            $templates[$questionId] = self::parse((string) $row->text);
        }

        return $templates;
    }

    /**
     * The sentence with every gap replaced by a neutral placeholder.
     *
     * THE ONLY FORM OF THIS TEXT THAT MAY LEAVE THE SERVER before an attempt
     * is graded. The raw template is an answer key written in plain sight.
     */
    public function prompt(): string
    {
        return $this->prompt;
    }

    public function gapCount(): int
    {
        return count($this->gaps);
    }

    /**
     * What would have been accepted for one gap.
     *
     * FOR THE REVIEW SCREEN ONLY. This is the answer key, in the plainest
     * possible form, and PaperReader reaches it through review() - which
     * refuses an attempt that is still in progress - and never through
     * paper(). Nothing else should call it.
     *
     * @return string[]
     */
    public function acceptedFor(int $index): array
    {
        return $this->gaps[$index]['accepted'] ?? [];
    }

    /**
     * The full marks available, summed across gaps.
     *
     * Used for reporting rather than scoring - Grader awards the question's own
     * points and does not split them - but a template declaring {a|2}{b|3} is
     * telling you it expects to be worth 5, and a report that ignored that
     * would be hiding the reason a mark looks wrong.
     */
    public function declaredPoints(): float
    {
        return round(array_sum(array_column($this->gaps, 'points')), 2);
    }

    /**
     * Which gaps the student got right.
     *
     * Positional: the Nth string answers the Nth gap. A missing or blank entry
     * is simply wrong rather than an error - a student who fills two of three
     * gaps has answered the question, badly.
     *
     * @param string[] $filled
     * @return bool[] One per gap, in order.
     */
    public function markGaps(array $filled): array
    {
        $result = [];

        foreach ($this->gaps as $index => $gap) {
            $given = isset($filled[$index]) ? self::normalise((string) $filled[$index]) : '';

            // An empty gap is never correct, even against an accepted answer
            // that is itself empty - which a malformed template can produce
            // and which would otherwise mark a blank paper full marks.
            $result[] = $given !== '' && in_array($given, $gap['accepted'], true);
        }

        return $result;
    }

    /**
     * @param string[] $filled
     */
    public function isCorrect(array $filled): bool
    {
        $marks = $this->markGaps($filled);

        // A template with no gaps cannot be answered correctly. Marking it
        // right would give full marks for a question with nothing to answer.
        if ($marks === []) {
            return false;
        }

        return ! in_array(false, $marks, true);
    }

    /**
     * Has the student put anything at all in this question?
     *
     * The distinction Grader needs: a blank is never penalised under negative
     * marking, and a wrong guess is. Filling one gap of three is an attempt.
     *
     * @param string[] $filled
     */
    public static function attempted(array $filled): bool
    {
        foreach ($filled as $value) {
            if (trim((string) $value) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * How many gaps each cloze question in the bank has.
     *
     * Reported so the all-or-nothing decision above can be judged against real
     * data rather than argued about. If every cloze question turns out to have
     * one gap, partial credit is a distinction without a difference and there
     * is nothing to build.
     *
     * @return array<int, int> question ID => gap count
     */
    public static function gapCounts(): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT q.id, a.text
               FROM %i q
               JOIN %i a ON a.question_id = q.id
              WHERE q.type = %s',
            Tables::questions(),
            Tables::questionAnswers(),
            'cloze_answer'
        ));

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row->id] = self::parse((string) $row->text)->gapCount();
        }

        return $counts;
    }

    /**
     * @return array{accepted:string[], points:float}
     */
    private static function gapFrom(string $inner): array
    {
        $accepted = [];
        $points   = [];

        // {[one][two]} - several accepted answers, each optionally with its
        // own mark after a pipe.
        if (preg_match_all('#\[(.*?)\]#im', $inner, $multi)) {
            foreach ($multi[1] as $option) {
                [$text, $mark] = self::splitPoints((string) $option);

                $accepted[] = self::normalise($text);
                $points[]   = $mark;
            }
        } else {
            // {word} or {word|3}
            [$text, $mark] = self::splitPoints($inner);

            $accepted[] = self::normalise($text);
            $points[]   = $mark;
        }

        return [
            // Deduplicated: a template listing the same word twice is not two
            // chances, and leaving duplicates in would make markGaps' in_array
            // do the same work twice for no reason.
            'accepted' => array_values(array_unique(array_filter($accepted, static fn (string $v): bool => $v !== ''))),

            // The BEST of the alternatives, matching how a student is marked:
            // they are credited for the answer they gave, and declaredPoints()
            // is a ceiling rather than a sum of every spelling.
            'points'   => $points === [] ? 1.0 : max($points),
        ];
    }

    /**
     * @return array{0:string, 1:float}
     */
    private static function splitPoints(string $value): array
    {
        if (! str_contains($value, '|')) {
            return [$value, 1.0];
        }

        [$text, $mark] = explode('|', $value, 2);

        // A non-numeric mark falls back to 1 rather than 0. Reading "two" as
        // zero would silently make a question worthless; reading it as 1 keeps
        // it worth something and leaves the typo visible in the template.
        return [$text, is_numeric(trim($mark)) ? (float) trim($mark) : 1.0];
    }

    /**
     * The comparison LearnDash performs, in the order it performs it - now
     * shared with FreeAnswer through TextNormalizer rather than kept here
     * twice.
     */
    private static function normalise(string $value): string
    {
        return TextNormalizer::normalise($value);
    }
}
