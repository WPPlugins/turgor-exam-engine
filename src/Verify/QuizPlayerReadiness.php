<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Import\LearnDashTables;
use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Score\ClozeTemplate;
use Turgor\LMS\Score\QuestionTypes;

/**
 * How many quizzes can actually be sat, and what is stopping the rest.
 *
 * WHY THIS IS A REPORT AND NOT A NOTE IN A DOCBLOCK
 *
 * Render\QuizPlayer refuses a paper containing a question this engine cannot
 * mark - free text, sorting, matrix, cloze - because submit() would otherwise
 * grade it wrong. That refusal is correct and it is also a claim about scale
 * that nobody has measured: it might block one quiz on this site or it might
 * block all 462, and those are completely different situations with completely
 * different next steps.
 *
 * Asserting either without looking is exactly the mistake that has already
 * been made here more than once - "1,517 questions" when it was 27,035, "347
 * blockers" when most were add-ons. So the number comes out of the database.
 *
 * IT ALSO ANSWERS THE OTHER TWO WAYS A QUIZ PAGE COMES UP EMPTY
 *
 * Quiz posts with nothing imported behind them, and the five attempt routes
 * not being served. All three produce the same thing for a student - a page
 * with no quiz on it - and they have three different fixes, so a report that
 * lumped them together would send somebody to the wrong one.
 *
 * READ-ONLY. Counts and type names; no question text, no student data.
 */
final class QuizPlayerReadiness
{
    /**
     * @return array<string, mixed>
     */
    public static function run(): array
    {
        global $wpdb;

        $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', Tables::quizzes()));

        // Quizzes carrying at least one question this engine cannot mark.
        // Counted as DISTINCT quizzes rather than questions, because one such
        // question blocks the whole paper - a count of questions would read as
        // smaller than the problem is.
        // Placeholders COUNTED from the list, never written out. A literal
        // "(%s, %s)" here is the same list in two places, and it went wrong
        // the first time the list grew: cloze_answer became markable, the
        // constant gained a third entry, and this query kept two placeholders
        // for three arguments.
        $gradable = implode(', ', array_fill(0, count(QuestionTypes::AUTO_GRADED), '%s'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $gradable only holds %d/%s placeholders, one per value passed to prepare()
        $blocked = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(DISTINCT qq.quiz_id)
               FROM %i qq
               JOIN %i q ON q.id = qq.question_id
              WHERE q.type NOT IN ('
            . $gradable
            . ')',
            Tables::quizQuestions(),
            Tables::questions(),
            ...QuestionTypes::AUTO_GRADED
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        // Quizzes with no questions at all. Not blocked by a type - blocked by
        // being empty, which is a different repair and would otherwise hide
        // inside "sittable".
        $empty = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i z
              WHERE NOT EXISTS (
                SELECT 1 FROM %i qq WHERE qq.quiz_id = z.id
              )',
                Tables::quizzes(),
                Tables::quizQuestions()
            )
        );

        return [
            'quizzes'         => $total,
            'blocked'         => $blocked,
            'empty'           => $empty,
            'sittable'        => max(0, $total - $blocked - $empty),
            'types'           => self::typeBreakdown(),
            'cloze'           => self::clozeShape(),
            'suspect'         => self::suspectTypes(),
            'orphan_posts'    => self::orphanQuizPosts(),
            'blocked_quizzes' => self::blockedQuizList(),
            'empty_quizzes'   => self::emptyQuizList(),
        ];
    }

    /**
     * WHICH 14, NOT JUST HOW MANY. `$blocked` above answers "is this a big
     * problem" - a number that says nothing about what to do next. This
     * answers "which ones, and edit them where". Every one of these
     * questions is a genuine WpProQuiz type this engine has not been
     * taught to mark, or a corrupted type value inherited faithfully from
     * LearnDash's own source data (see suspectTypes()) - LearnDash could
     * not mark them either. Fixing one is now possible from this admin
     * screen (the quiz builder's composer edits a question's type and
     * answers directly), which it was not before sub-project #6 - this is
     * the list that makes that reachable rather than theoretical.
     *
     * @return list<array{quiz_id:int, quiz_post_id:int|null, title:string, edit_url:string, types:string[]}>
     */
    private static function blockedQuizList(): array
    {
        global $wpdb;

        $gradable = implode(', ', array_fill(0, count(QuestionTypes::AUTO_GRADED), '%s'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $gradable only holds %d/%s placeholders, one per value passed to prepare()
        $quizIds = (array) $wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT qq.quiz_id
               FROM %i qq
               JOIN %i q ON q.id = qq.question_id
              WHERE q.type NOT IN ('
            . $gradable
            . ')
              ORDER BY qq.quiz_id ASC',
            Tables::quizQuestions(),
            Tables::questions(),
            ...QuestionTypes::AUTO_GRADED
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $out = [];

        foreach ($quizIds as $rawQuizId) {
            $quizId = (int) $rawQuizId;

            $quizPostId = $wpdb->get_var($wpdb->prepare(
                'SELECT quiz_post_id FROM %i WHERE id = %d',
                Tables::quizzes(),
                $quizId
            ));
            $quizPostId = $quizPostId === null ? null : (int) $quizPostId;

            $out[] = [
                'quiz_id'      => $quizId,
                'quiz_post_id' => $quizPostId,
                'title'        => $quizPostId !== null ? (string) get_the_title($quizPostId) : '',
                'edit_url'     => $quizPostId !== null ? (string) get_edit_post_link($quizPostId, 'raw') : '',
                'types'        => QuestionTypes::unsupportedOn($quizId),
            ];
        }

        return $out;
    }

    /**
     * WHICH 9, NOT JUST HOW MANY - same reasoning as blockedQuizList(), for
     * the other way a quiz page comes up empty. A quiz with zero questions
     * is not a type problem the composer can fix by editing one question;
     * it is either a draft nobody finished importing questions into, or a
     * quiz post that legitimately has none yet. Naming it is still the
     * useful thing to hand back - "go look at #4821" beats "9 of them,
     * somewhere".
     *
     * @return list<array{quiz_id:int, quiz_post_id:int|null, title:string, edit_url:string}>
     */
    private static function emptyQuizList(): array
    {
        global $wpdb;

        $quizIds = (array) $wpdb->get_col(
            $wpdb->prepare(
                'SELECT z.id FROM %i z
              WHERE NOT EXISTS (
                SELECT 1 FROM %i qq WHERE qq.quiz_id = z.id
              )
              ORDER BY z.id ASC',
                Tables::quizzes(),
                Tables::quizQuestions()
            )
        );

        $out = [];

        foreach ($quizIds as $rawQuizId) {
            $quizId = (int) $rawQuizId;

            $quizPostId = $wpdb->get_var($wpdb->prepare(
                'SELECT quiz_post_id FROM %i WHERE id = %d',
                Tables::quizzes(),
                $quizId
            ));
            $quizPostId = $quizPostId === null ? null : (int) $quizPostId;

            $out[] = [
                'quiz_id'      => $quizId,
                'quiz_post_id' => $quizPostId,
                'title'        => $quizPostId !== null ? (string) get_the_title($quizPostId) : '',
                'edit_url'     => $quizPostId !== null ? (string) get_edit_post_link($quizPostId, 'raw') : '',
            ];
        }

        return $out;
    }

    /**
     * Questions whose `type` is not a question type at all - and where the
     * value came from.
     *
     * WHAT THIS ANSWERS, AND WHY IT IS NOT A GUESS
     *
     * The first run of this report showed types like `iv. tongue`,
     * `both i and ii are correct` and `(a) 900cc, (b) 650cc, (c) 1400cc`
     * sitting alongside `single` and `cloze_answer`. Those are answer options
     * in the type column, and there are exactly two explanations:
     *
     *   1. Our importer put them there, in which case it is our bug and the
     *      repair is a re-import.
     *   2. LearnDash's own table already held them, in which case we copied
     *      corrupt data faithfully and the repair is in the source.
     *
     * Those need completely different work, and the difference is knowable:
     * read wp_learndash_pro_quiz_question.answer_type for the SAME questions
     * and put the two values side by side. So this reads it rather than
     * reasoning about it - the same discipline that turned "1,517 questions"
     * into 27,035 and "347 blockers" into a handful.
     *
     * EVERY QUESTION, NOT ONE SAMPLE PER VALUE
     *
     * The first version took MIN(ld_question_id) per distinct type, looked up
     * that ONE question's source value, and then attributed the whole group's
     * count to whatever that single sample said. Against production it
     * reported "34 match and 22 do not, the second group is ours" while the
     * table beside it showed all 26 values identical on both sides. The
     * sentence and the table could not both be right, and the sentence was an
     * aggregate pretending to be a measurement - the same mistake as counting
     * add-ons as blockers, in a smaller box.
     *
     * A GROUP BY across the join costs the same and is exact.
     *
     * THREE VERDICTS, BECAUSE "NOT MATCHING" HID TWO DIFFERENT THINGS
     *
     * A question whose source row cannot be found is not evidence the importer
     * wrote a bad value - the row may have been deleted from LearnDash after
     * the import, or the question may never have carried a source id at all.
     * The first version filed all of those under "ours", which is an
     * accusation the data does not support. They get their own verdict now.
     *
     * @return array{available:bool, rows:array<int, array{
     *     ours:string, source:string|null, questions:int, verdict:string}>,
     *     inherited:int, ours:int, unknown:int, no_source_id:int, orphan_source:int}
     */
    private static function suspectTypes(): array
    {
        global $wpdb;

        $empty = [
            'available'     => true,
            'rows'          => [],
            'inherited'     => 0,
            'ours'          => 0,
            'truncated'     => 0,
            'width'         => 0,
            'unknown'       => 0,
            'no_source_id'  => 0,
            'orphan_source' => 0,
        ];

        $placeholders = implode(', ', array_fill(0, count(QuestionTypes::WPPROQUIZ_TYPES), '%s'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $suspectCount = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i
              WHERE type NOT IN ('
            . $placeholders
            . ')',
            Tables::questions(),
            ...QuestionTypes::WPPROQUIZ_TYPES
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        if ($suspectCount === 0) {
            return $empty;
        }

        $source = LearnDashTables::question();

        // The source table may be gone - after LearnDash is finally removed
        // this report still runs and still has to say something honest. It
        // says "cannot check" rather than implying the data is clean.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $source)) === null) {
            return array_merge($empty, ['available' => false, 'unknown' => $suspectCount]);
        }

        // A LEFT JOIN on ld_question_id, which is the pro_quiz_question row
        // each question was imported from. Every question is compared against
        // its OWN source row - not against a sample, and not against an
        // aggregate that happens to be the same size.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT q.type AS ours,
                    s.answer_type AS theirs,
                    q.ld_question_id IS NULL AS no_id,
                    COUNT(*) AS questions
               FROM %i q
               LEFT JOIN '
            . $source
            . ' s ON s.id = q.ld_question_id
              WHERE q.type NOT IN ('
            . $placeholders
            . ')
              GROUP BY q.type, s.answer_type, q.ld_question_id IS NULL
              ORDER BY questions DESC, q.type ASC',
            Tables::questions(),
            ...QuestionTypes::WPPROQUIZ_TYPES
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $out          = [];
        $inherited    = 0;
        $ours         = 0;
        $truncated    = 0;
        $unknown      = 0;
        $noSourceId   = 0;
        $orphanSource = 0;

        // Read from the live schema rather than written as 32 here. A width
        // repeated in two places is a width that will one day be changed in
        // one of them, and this check would then quietly stop finding
        // anything - which looks exactly like good news.
        $width = self::typeColumnWidth();

        foreach ($rows as $row) {
            $count  = (int) $row->questions;
            $theirs = $row->theirs === null ? null : (string) $row->theirs;

            if ($theirs === null) {
                $verdict  = 'unknown';
                $unknown += $count;

                // Two ways to have no source value, and they are different
                // stories: never recorded one, or recorded one that has since
                // been deleted from LearnDash.
                if ((int) $row->no_id === 1) {
                    $noSourceId += $count;
                } else {
                    $orphanSource += $count;
                }
            } elseif ($theirs === (string) $row->ours) {
                $verdict    = 'inherited';
                $inherited += $count;
            } elseif (self::wasTruncated((string) $row->ours, $theirs, $width)) {
                $verdict     = 'truncated';
                $truncated  += $count;
            } else {
                $verdict = 'ours';
                $ours   += $count;
            }

            $out[] = [
                'ours'      => (string) $row->ours,
                'source'    => $theirs,
                'questions' => $count,
                'verdict'   => $verdict,
            ];
        }

        return [
            'available'     => true,
            'rows'          => $out,
            'inherited'     => $inherited,
            'ours'          => $ours,
            'truncated'     => $truncated,
            'width'         => $width,
            'unknown'       => $unknown,
            'no_source_id'  => $noSourceId,
            'orphan_source' => $orphanSource,
        ];
    }

    /**
     * Did MySQL cut this value down on the way in, rather than the importer
     * writing something different?
     *
     * WHY THIS IS WORTH TELLING APART FROM "OURS"
     *
     * Both are our fault and they are not the same fault. "The importer wrote
     * a different value" means a parsing bug and a code fix. "The column was
     * too narrow and MySQL truncated silently" means the value arrived intact
     * and the schema lost the tail of it - a different repair, and one that
     * would go on happening to every long value until the column changes.
     *
     * Against production the difference was invisible: both sides displayed
     * truncated in a fixed-width table, so the report said "the importer wrote
     * them" about two values that were in fact identical up to the exact byte
     * where the column ran out.
     *
     * NOT AN ACTIVE PROBLEM FOR REAL DATA, AND THAT IS WORTH KNOWING TOO. The
     * longest genuine WpProQuiz type is `matrix_sort_answer` at 18 characters,
     * so a 32-wide column never truncates a real type. It only ever bites
     * values that were already corrupt, which is why nothing has noticed.
     */
    private static function wasTruncated(string $ours, string $theirs, int $width): bool
    {
        if ($width <= 0 || strlen($theirs) <= $width) {
            return false;
        }

        return $ours === substr($theirs, 0, $width);
    }

    /**
     * The declared width of turgee_questions.type, from the live schema.
     *
     * Returns 0 when it cannot be read, which makes wasTruncated() answer no -
     * the safe direction, because it files an unexplained difference under
     * "ours" rather than excusing it as a truncation nobody verified.
     */
    private static function typeColumnWidth(): int
    {
        global $wpdb;

        $column = $wpdb->get_row(
            $wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', Tables::questions(), 'type')
        );

        if ($column === null || ! preg_match('/varchar\((\d+)\)/i', (string) $column->Type, $m)) {
            return 0;
        }

        return (int) $m[1];
    }

    /**
     * How many gaps the fill-in-the-blank questions actually have.
     *
     * WHY THIS IS REPORTED RATHER THAN ASSUMED
     *
     * ClozeTemplate marks a question right only when EVERY gap is right,
     * because Grader has no notion of partial credit and giving it one raises
     * a question nobody has answered: under negative marking, is two gaps out
     * of three a wrong answer that earns the penalty, or a partial success
     * that does not? That is a decision about students' marks.
     *
     * It only matters at all for questions with more than one gap. If every
     * cloze question in the bank turns out to have one, all-or-nothing is
     * identical to per-gap marking and there is nothing to decide - so the
     * report says which it is instead of leaving the question hanging.
     *
     * @return array{questions:int, multi_gap:int, most_gaps:int, broken:int}
     */
    private static function clozeShape(): array
    {
        global $wpdb;

        $counts = ClozeTemplate::gapCounts();

        // gapCounts() JOINs to the answer row, so a cloze question with no
        // template at all is absent from it rather than counted as zero. Those
        // are unanswerable and worth their own number.
        $total = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE type = %s',
            Tables::questions(),
            'cloze_answer'
        ));

        $multi = count(array_filter($counts, static fn (int $gaps): bool => $gaps > 1));

        return [
            'questions' => $total,
            'multi_gap' => $multi,
            'most_gaps' => $counts === [] ? 0 : max($counts),
            'broken'    => max(0, $total - count($counts))
                + count(array_filter($counts, static fn (int $gaps): bool => $gaps === 0)),
        ];
    }

    /**
     * Every question type in the bank with a count, auto-graded or not.
     *
     * The whole distribution rather than only the problem types, because
     * "1,200 free_answer" means one thing next to 27,035 single-choice and
     * quite another next to 1,500.
     *
     * @return array<int, array{type:string, questions:int, quizzes:int, auto_graded:bool}>
     */
    private static function typeBreakdown(): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT q.type,
                    COUNT(DISTINCT q.id) AS questions,
                    COUNT(DISTINCT qq.quiz_id) AS quizzes
               FROM %i q
               LEFT JOIN %i qq ON qq.question_id = q.id
              GROUP BY q.type
              ORDER BY questions DESC',
                Tables::questions(),
                Tables::quizQuestions()
            )
        );

        return array_map(
            static fn ($row): array => [
                'type'        => (string) $row->type,
                'questions'   => (int) $row->questions,
                'quizzes'     => (int) $row->quizzes,
                'auto_graded' => QuestionTypes::isAutoGraded((string) $row->type),
            ],
            $rows
        );
    }

    /**
     * Published sfwd-quiz posts with no imported quiz behind them.
     *
     * These are the pages that render "not available" no matter who visits.
     * Counted from the posts side rather than the quizzes side, because the
     * failure is a URL a student can reach, not a row that is missing.
     */
    private static function orphanQuizPosts(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM %i p
              WHERE p.post_type = 'sfwd-quiz'
                AND p.post_status = 'publish'
                AND NOT EXISTS (
                  SELECT 1 FROM %i z WHERE z.quiz_post_id = p.ID
                )",
                $wpdb->posts,
                ...(array) Tables::quizzes()
            )
        );
    }
}
