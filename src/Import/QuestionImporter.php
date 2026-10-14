<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Score\QuestionTypes;
use Turgor\LMS\Write\QuestionCategoryWriter;

/**
 * Imports LearnDash's question bank into turgee_questions and turgee_question_answers.
 *
 * 27,035 questions against 145 total attempts: this is the asset the migration
 * exists to carry across, and the only part of it that could not be recreated.
 *
 * WHY IT WALKS ROWS, NOT POSTS
 *
 * The first version enumerated `sfwd-question` posts with get_posts() and
 * looked up each one's `question_pro_id`. Against the live site it imported
 * 1,517 questions out of 27,035, skipped nothing, and reported "Finished" -
 * the worst shape a migration bug can take: a confident number that is 94%
 * short, with no error to notice.
 *
 * The obvious diagnosis was that most questions have no post, because
 * LearnDash only creates them through an admin-triggered 3.x data upgrade.
 * That turned out to be WRONG: resolving posts by direct query finds them for
 * roughly 26,790 of the 27,035. The posts exist; get_posts() was not returning
 * them all, and the precise reason was never established.
 *
 * Which is the argument for this design rather than against it. The
 * pro_quiz_question row is the question - it is where the text, the answers
 * and the scoring live - so the import is driven by rows and the post is
 * merely attached when one can be found. That is true whether or not the post
 * conversion ever ran, and it does not depend on knowing why a WP_Query
 * behaved as it did.
 *
 * A post is attached because the app links to questions by post ID; its
 * absence is never a reason to drop a question.
 *
 * WHY IT DOES NOT CALL LEARNDASH
 *
 * `answer_data` is a serialized array of `WpProQuiz_Model_AnswerTypes` objects
 * with private properties. The obvious reader is LearnDash's own
 * `get_object_as_array()`, but this importer has to keep working after
 * LearnDash is deactivated - that is the entire point of the programme. So the
 * blob is read structurally: objects are cast to arrays and PHP's
 * "\0ClassName\0" private-property prefixes are stripped. That works whether
 * the class is loaded or PHP hands back __PHP_Incomplete_Class.
 */
final class QuestionImporter
{
    /**
     * @return array{questions:int, answers:int, skipped:int, done:bool, errors:string[], flagged:string[]}
     */
    public static function importAll(int $batchSize = 500, int $offset = 0): array
    {
        global $wpdb;

        $table = self::sourceTable();

        if (! self::sourceTableExists()) {
            return [
                'questions' => 0,
                'answers'   => 0,
                'skipped'   => 0,
                'done'      => true,
                'errors'    => [sprintf('%s does not exist - nothing to import.', $table)],
                'flagged'   => [],
            ];
        }

        // Ordered by id so batching is stable across requests. Without an
        // explicit order MySQL may return rows differently on each call and a
        // resumed run would skip some rows and repeat others.
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i ORDER BY id ASC LIMIT %d OFFSET %d",
            $table,
            $batchSize,
            $offset
        ));

        $postByProQuizId = self::postIdsFor(array_map(static fn ($row) => (int) $row->id, $rows));
        $categoryIds     = self::resolveCategoryIds();

        $questions = 0;
        $answers   = 0;
        $skipped   = 0;
        $errors    = [];
        $flagged   = [];

        foreach ($rows as $row) {
            $proQuizId = (int) $row->id;

            try {
                $written = self::importOne($row, $postByProQuizId[$proQuizId] ?? null, $categoryIds);
            } catch (\Throwable $e) {
                // One unreadable question must not abort a run of 27,035.
                $skipped++;
                $errors[] = sprintf('question %d: %s', $proQuizId, $e->getMessage());
                continue;
            }

            if ($written === null) {
                $skipped++;
                continue;
            }

            $questions++;
            $answers += $written;

            // Imported, but a scored type with nothing to choose from is
            // unanswerable. Reported so it can be repaired, not dropped.
            if ($written === 0 && self::requiresOptions((string) $row->answer_type)) {
                $title = trim(wp_strip_all_tags((string) $row->title));

                $flagged[] = sprintf(
                    'question %d (%s): %s',
                    $proQuizId,
                    (string) $row->answer_type,
                    // The title decides at a glance whether these are real
                    // content missing its options or empty legacy rows.
                    $title === '' ? '(no title)' : mb_substr($title, 0, 70)
                );
            }
        }

        return [
            'questions' => $questions,
            'answers'   => $answers,
            'skipped'   => $skipped,
            'done'      => count($rows) < $batchSize,
            'errors'    => $errors,
            'flagged'   => $flagged,
        ];
    }

    /**
     * How many questions the source holds, so a run can be measured against
     * something rather than trusted.
     */
    public static function sourceCount(): int
    {
        global $wpdb;

        if (! self::sourceTableExists()) {
            return 0;
        }

        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', self::sourceTable()));
    }

    private static function sourceTable(): string
    {
        global $wpdb;

        return LearnDashTables::question();
    }

    private static function sourceTableExists(): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', self::sourceTable())) !== null;
    }

    /**
     * Post IDs for a batch of pro_quiz_question IDs, in one query.
     *
     * Resolved as a batch rather than per question: at 27,035 rows a
     * per-question meta lookup is 27,035 queries.
     *
     * @param int[] $proQuizIds
     * @return array<int, int> pro_quiz_question ID => post ID
     */
    private static function postIdsFor(array $proQuizIds): array
    {
        global $wpdb;

        if ($proQuizIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($proQuizIds), '%d'));

        // Joined to posts rather than trusting the meta alone. A
        // question_pro_id row outlives the post it belonged to, so meta
        // by itself would point question_post_id at nothing - a dangling
        // reference that looks like a successful link.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT pm.post_id, pm.meta_value FROM %i pm
               JOIN %i p ON p.ID = pm.post_id
              WHERE pm.meta_key = 'question_pro_id'
                AND pm.meta_value IN ({$placeholders})
                AND p.post_type = 'sfwd-question'
                AND p.post_status NOT IN ('trash', 'auto-draft')
              ORDER BY pm.post_id ASC",
            $wpdb->postmeta,
            $wpdb->posts,
            ...$proQuizIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $map = [];

        foreach ($rows as $row) {

            // Lowest post ID wins when two posts claim the same row. The
            // UNIQUE key would reject the second anyway; choosing here keeps
            // the failure out of the write path, and ORDER BY makes the
            // choice the same on every run rather than whatever the
            // database happened to return first.
            $proQuizId = (int) $row->meta_value;

            if (! isset($map[$proQuizId])) {
                $map[$proQuizId] = (int) $row->post_id;
            }
        }

        return $map;
    }

    /**
     * LearnDash's own category_id, resolved to a row in
     * turgee_question_categories - once per batch, not once per question, since
     * a site's whole category list is a handful of rows next to 27,035
     * questions.
     *
     * A category_id of 0 - LearnDash's "uncategorised" - and any id with no
     * matching name are both left out of the map on purpose. Neither is a
     * category to get-or-create; QuestionCategoryWriter::getOrCreate()
     * would refuse a blank name anyway, and importOne() reads a missing
     * entry as "no category" via the null-coalesce, exactly what an
     * uncategorised LearnDash question actually is.
     *
     * @return array<int, int> LearnDash category_id => turgee_question_categories.id
     */
    private static function resolveCategoryIds(): array
    {
        $resolved = [];

        foreach (LearnDashTables::categoryNames() as $ldCategoryId => $name) {
            if ($ldCategoryId <= 0 || trim($name) === '') {
                continue;
            }

            $resolved[$ldCategoryId] = QuestionCategoryWriter::getOrCreate($name);
        }

        return $resolved;
    }

    /**
     * @param array<int, int> $categoryIds LearnDash category_id => turgee_question_categories.id
     * @return int|null Number of answers written, or null when the question is
     *                  not importable.
     */
    private static function importOne(object $source, ?int $postId, array $categoryIds = []): ?int
    {
        global $wpdb;

        $proQuizId = (int) $source->id;
        $parsed    = self::parseAnswers((string) $source->answer_data);

        $perAnswerPoints = ! empty($source->answer_points_activated);

        // WpProQuiz keeps a rating scale as ONE answer holding the whole
        // scale - "Disagree { [1] [2] [3] [4] [5] } Agree" - and scores the
        // n-th point n. Stored here as one row per point, with that score.
        if ((string) $source->answer_type === 'assessment_answer') {
            $parsed          = self::assessmentScale($parsed);
            $perAnswerPoints = true;
        }

        $wpdb->query('START TRANSACTION');

        try {
            $postSql     = $postId !== null ? '%d' : 'NULL';
            $localCategoryId = $categoryIds[(int) $source->category_id] ?? null;
            $categorySql = $localCategoryId !== null ? '%d' : 'NULL';
            $args        = [$proQuizId];

            if ($postId !== null) {
                $args[] = $postId;
            }

            array_push(
                $args,
                (string) $source->answer_type,
                (string) $source->title,
                (string) $source->question,
                (float) $source->points
                // LearnDash has no per-question negative marking; it belongs to
                // the exam plugin and is applied at quiz level, so it is
                // written as NULL ("not set") in the SQL below rather than
                // invented here.
            );

            if ($localCategoryId !== null) {
                $args[] = $localCategoryId;
            }

            array_push(
                $args,
                (string) $source->tip_msg,
                (string) $source->correct_msg
            );

            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $postSql, $categorySql is a fixed SQL fragment chosen above (a placeholder, NULL or nothing)
            Writer::query(
                $wpdb->prepare(
                    'INSERT INTO %i
                        (ld_question_id, question_post_id, type, title, text, points,
                         negative_points, category_id, hint, explanation)
                     VALUES (%d, '
                    . $postSql
                    . ', %s, %s, %s, %f, NULL, '
                    . $categorySql
                    . ', %s, %s)
                     ON DUPLICATE KEY UPDATE
                        question_post_id = VALUES(question_post_id),
                        type = VALUES(type),
                        title = VALUES(title),
                        text = VALUES(text),
                        points = VALUES(points),
                        category_id = VALUES(category_id),
                        hint = VALUES(hint),
                        explanation = VALUES(explanation)',
                    Tables::questions(),
                    ...$args
                ),
                sprintf('question %d', $proQuizId)
            );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

            $questionId = (int) $wpdb->get_var($wpdb->prepare(
                'SELECT id FROM %i WHERE ld_question_id = %d',
                Tables::questions(),
                $proQuizId
            ));

            // Cleared and rebuilt rather than upserted. Answers carry no
            // natural key - the same text legitimately repeats across
            // questions - so an upsert has nothing to match on and a re-run
            // would silently double every answer list. That is invisible in a
            // bank of 27,035.
            $deleted = $wpdb->query($wpdb->prepare(
                'DELETE FROM %i WHERE question_id = %d',
                Tables::questionAnswers(),
                $questionId
            ));

            if ($deleted === false) {
                throw new \RuntimeException('could not clear existing answers: ' . $wpdb->last_error);
            }

            $written = 0;

            foreach ($parsed as $position => $answer) {
                $pointsSql   = $perAnswerPoints ? '%f' : 'NULL';
                $answerArgs  = [$questionId, $position, $answer['text'], $answer['correct'] ? 1 : 0, $answer['match'] ?? ''];

                if ($perAnswerPoints) {
                    $answerArgs[] = $answer['points'];
                }

                // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $pointsSql is a fixed SQL fragment chosen above (a placeholder, NULL or nothing)
                Writer::query(
                    $wpdb->prepare(
                        'INSERT INTO %i
                            (question_id, position, text, is_correct, match_text, points)
                         VALUES (%d, %d, %s, %d, NULLIF(%s, \'\'), '
                        . $pointsSql
                        . ')',
                        Tables::questionAnswers(),
                        ...$answerArgs
                    ),
                    sprintf('answer %d of question %d', $position, $proQuizId)
                );
                // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

                $written++;
            }

            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }

        return $written;
    }

    /**
     * Whether a question type is unanswerable without options.
     *
     * An earlier version refused to import ANY question whose answer_data
     * parsed to nothing, reasoning that a question with no correct option is
     * worse than one visibly absent. Against the real bank that dropped ~174
     * questions in silence - because LearnDash has types that legitimately
     * carry no options at all: essays, free text and assessment scales await
     * manual grading, which the merged quiz engine design already accounts for.
     *
     * Only `single` and `multiple` are unanswerable without options; the same
     * two the design names as the only ones needing automatic scoring. Those
     * are still imported - a question in the bank is repairable, a question
     * never imported is gone - but they are reported so somebody can look.
     */
    private static function requiresOptions(string $type): bool
    {
        // The same two types, and the same reason: a question answered by
        // choosing from options is the only kind positional marking means
        // anything for. This list was written out here and again in
        // Verify\LearnDashInventory, and was about to be written a third time
        // in the quiz player. Score\QuestionTypes owns it now.
        // An essay is the one markable type with nothing to choose from.
        return QuestionTypes::isAutoGraded($type) && ! in_array($type, QuestionTypes::NEEDS_NO_OPTIONS, true);
    }

    /**
     * The marks LearnDash's own answer blob carries.
     *
     * Exposed for QuestionPointsAudit, which found three questions flagged
     * `answer_points_activated` whose imported answers are all worth zero, and
     * called that an import defect. It is not entitled to that conclusion:
     * parseAnswers() defaults a MISSING `_points` to 1.0, so a stored 0.00 can
     * only mean the blob said 0 - which would make those questions unscored in
     * LearnDash too, and put them with the 235 that need no decision rather
     * than on a deadline.
     *
     * LIMITATION, stated rather than hidden: this uses the same reader the
     * import used, so a bug in THAT reader is invisible here - both sides would
     * make it identically. What it does distinguish is "the blob says 0" from
     * "the blob says 4 and we stored 0", and that is the question being asked.
     *
     * @return float[] Empty when the blob cannot be read at all.
     */
    public static function answerPointsIn(string $blob): array
    {
        try {
            return array_map(
                static fn (array $answer): float => $answer['points'],
                self::parseAnswers($blob)
            );
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * WpProQuiz's one-answer rating scale as one row per point.
     *
     * "Disagree { [1] [2] [3] } Agree" becomes three points, labelled 1, 2
     * and 3 and scored 1, 2 and 3, with the words either side of the braces
     * on the first and last point. A scale with no [..] points is left as it
     * was - and is then unanswerable, which the Tools page reports.
     *
     * @param array<int, array{text:string, correct:bool, points:float, match:string}> $parsed
     * @return array<int, array{text:string, correct:bool, points:float, match:string}>
     */
    public static function assessmentScale(array $parsed): array
    {
        if (count($parsed) !== 1 || ! preg_match('/^(.*?)\{(.*)\}(.*)$/s', $parsed[0]['text'], $parts)) {
            return $parsed;
        }

        preg_match_all('/\[([^\]]*)\]/', $parts[2], $points);

        if ($points[1] === []) {
            return $parsed;
        }

        $scale = [];
        $last  = count($points[1]) - 1;

        foreach ($points[1] as $index => $label) {
            $text = trim($label);

            if ($index === 0 && trim($parts[1]) !== '') {
                $text = trim($parts[1]) . ' (' . $text . ')';
            }

            if ($index === $last && trim($parts[3]) !== '') {
                $text = trim($parts[3]) . ' (' . $text . ')';
            }

            $scale[] = ['text' => $text, 'correct' => true, 'points' => (float) ($index + 1), 'match' => ''];
        }

        return $scale;
    }

    /**
     * Reads WpProQuiz's serialized answer array without needing its classes.
     *
     * @return array<int, array{text:string, correct:bool, points:float, match:string}>
     */
    private static function parseAnswers(string $blob): array
    {
        if (trim($blob) === '') {
            return [];
        }

        // A malformed blob is data, not a programming error - it is reported
        // through the return value and the caller turns it into a skipped
        // question with a named ID.
        $data = SerializedData::parse($blob);

        if ($data === false || ! is_array($data)) {
            throw new \RuntimeException('answer_data is not a readable serialized array');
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
                'points'  => isset($fields['_points']) ? (float) $fields['_points'] : 1.0,
                // A matching question's partner for this item. Empty for
                // every other type.
                'match'   => isset($fields['_sortString']) ? (string) $fields['_sortString'] : '',
            ];
        }

        return $answers;
    }

    /**
     * Casts a serialized object to a plain array, stripping PHP's private and
     * protected property name mangling.
     *
     * A private property `$_answer` on class `Foo` serialises with the key
     * "\0Foo\0_answer"; a protected one uses "\0*\0_answer". Both survive a
     * cast to array with the mangling intact, and both appear identically
     * whether the class was loaded or PHP substituted __PHP_Incomplete_Class.
     *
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
            $position = strrpos($key, "\0");
            $fields[$position === false ? $key : substr($key, $position + 1)] = $value;
        }

        return $fields;
    }
}
