<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Imports quizzes, their sections, and which questions sit where.
 *
 * Runs after QuestionImporter: placement references turgee_questions.id, so the
 * bank has to exist first.
 *
 * IDENTITY IS THE pro_quiz_master ROW
 *
 * The same lesson turgee_questions learned expensively. There are 462 masters
 * against 373 sfwd-quiz posts, so keying on the post would silently drop 89
 * quizzes - and "silently" is the operative word: it would report success.
 * The post is attached when one exists, because the app links to quizzes by
 * post ID.
 *
 * SECTIONS COME FROM QUESTION CATEGORIES
 *
 * LearnDash has no notion of a section inside a quiz. It has global question
 * categories, and each question may name one. The app, meanwhile, renders
 * "topics" - which is what the merged quiz engine design maps categories onto.
 *
 * So a quiz's sections are the distinct categories its own questions use,
 * ordered by where they first appear. Questions with no category land in a
 * single default section, because turgee_quiz_questions.section_id is NOT NULL and
 * a quiz with no sections would have nowhere to put them.
 */
final class QuizImporter
{
    private const DEFAULT_SECTION_TITLE = 'Questions';

    /**
     * @return array{quizzes:int, sections:int, placements:int, skipped:int, done:bool, errors:string[]}
     */
    public static function importAll(int $batchSize = 100, int $offset = 0): array
    {
        // Rebuilds quiz sections and the order of every paper. Questions the
        // editor wrote survive - see placeQuestions - but the arrangement of
        // the imported ones does not, and after cutover that arrangement is
        // something the quiz builder owns.
        Cutover::guard('quiz papers');

        global $wpdb;

        if (! self::tableExists(self::masterTable())) {
            return [
                'quizzes'    => 0,
                'sections'   => 0,
                'placements' => 0,
                'skipped'    => 0,
                'done'       => true,
                'errors'     => [sprintf('%s does not exist - nothing to import.', self::masterTable())],
            ];
        }

        $masters = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i ORDER BY id ASC LIMIT %d OFFSET %d',
            self::masterTable(),
            $batchSize,
            $offset
        ));

        $postByProQuizId = self::postIdsFor(array_map(static fn ($m) => (int) $m->id, $masters));

        $quizzes    = 0;
        $sections   = 0;
        $placements = 0;
        $skipped    = 0;
        $errors     = [];

        foreach ($masters as $master) {
            $proQuizId = (int) $master->id;

            try {
                $result = self::importOne($master, $postByProQuizId[$proQuizId] ?? null);
            } catch (\Throwable $e) {
                $skipped++;
                $errors[] = sprintf('quiz %d: %s', $proQuizId, $e->getMessage());
                continue;
            }

            $quizzes++;
            $sections   += $result['sections'];
            $placements += $result['placements'];
        }

        return [
            'quizzes'    => $quizzes,
            'sections'   => $sections,
            'placements' => $placements,
            'skipped'    => $skipped,
            'done'       => count($masters) < $batchSize,
            'errors'     => $errors,
        ];
    }

    public static function sourceCount(): int
    {
        global $wpdb;

        if (! self::tableExists(self::masterTable())) {
            return 0;
        }

        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', self::masterTable()));
    }

    /**
     * @return array{sections:int, placements:int}
     */
    private static function importOne(object $master, ?int $postId): array
    {
        global $wpdb;

        $proQuizId = (int) $master->id;

        $wpdb->query('START TRANSACTION');

        try {
            $quizId    = self::writeQuiz($master, $postId);
            $sectionIds = self::rebuildSections($quizId, $proQuizId);
            $placements = self::placeQuestions($quizId, $proQuizId, $sectionIds);

            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }

        return ['sections' => count($sectionIds), 'placements' => $placements];
    }

    private static function writeQuiz(object $master, ?int $postId): int
    {
        global $wpdb;

        $proQuizId = (int) $master->id;

        // LearnDash stores 0 for "no limit" in both of these. Carrying the 0
        // across would mean a quiz that expires instantly and one nobody can
        // attempt, so both become NULL.
        $timeLimit = (int) ($master->time_limit ?? 0);
        $timeLimit = $timeLimit > 0 ? $timeLimit : null;

        // quiz_run_once is LearnDash's "one attempt only". It is the closest
        // thing it has to max_attempts; anything richer is an add-on setting
        // this importer deliberately does not guess at.
        $maxAttempts = ! empty($master->quiz_run_once) ? 1 : null;

        $passingPercent = $postId !== null ? self::passingPercent($postId) : null;

        $columns = [
            'ld_pro_quiz_id'      => [$proQuizId, '%d'],
            'quiz_post_id'        => [$postId, '%d'],
            'time_limit'          => [$timeLimit, '%d'],
            'max_attempts'        => [$maxAttempts, '%d'],
            'passing_percent'     => [$passingPercent, '%f'],
            'randomize_questions' => [! empty($master->question_random) ? 1 : 0, '%d'],
            'randomize_answers'   => [! empty($master->answer_random) ? 1 : 0, '%d'],
        ];

        $names        = [];
        $placeholders = [];
        $args         = [];
        $updates      = [];

        foreach ($columns as $name => [$value, $format]) {
            $names[] = $name;

            if ($value === null) {
                $placeholders[] = 'NULL';
            } else {
                $placeholders[] = $format;
                $args[]         = $value;
            }

            if ($name !== 'ld_pro_quiz_id') {
                $updates[] = "{$name} = VALUES({$name})";
            }
        }

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare(); column names and placeholders come from fixed lists in this method
        Writer::query(
            $wpdb->prepare(
                'INSERT INTO %i ('
                . implode(', ', $names)
                . ')
                 VALUES ('
                . implode(', ', $placeholders)
                . ')
                 ON DUPLICATE KEY UPDATE '
                . implode(', ', $updates),
                Tables::quizzes(),
                ...$args
            ),
            sprintf('quiz %d', $proQuizId)
        );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE ld_pro_quiz_id = %d',
            Tables::quizzes(),
            $proQuizId
        ));
    }

    /**
     * The quiz's sections, keyed by the LearnDash category they came from.
     *
     * Rebuilt rather than upserted, because a category removed from every
     * question should take its section with it. turgee_quiz_questions is rebuilt
     * immediately afterwards inside the same transaction, so the placements
     * this deletes are always replaced.
     *
     * @return array<int, int> category_id => turgee_quiz_sections.id
     */
    private static function rebuildSections(int $quizId, int $proQuizId): array
    {
        global $wpdb;

        $questionTable = self::questionTable();

        // Ordered by first appearance, so a quiz's sections come out in the
        // order a student meets them rather than in category-id order.
        $categories = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT category_id, MIN(sort) AS first_sort
               FROM %i
              WHERE quiz_id = %d
              GROUP BY category_id
              ORDER BY first_sort ASC, category_id ASC",
            $questionTable,
            $proQuizId
        ));

        $deleted = $wpdb->query($wpdb->prepare(
            'DELETE FROM %i WHERE quiz_id = %d',
            Tables::quizSections(),
            $quizId
        ));

        if ($deleted === false) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new \RuntimeException('could not clear sections: ' . $wpdb->last_error);
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $names     = self::categoryNames();
        $sectionIds = [];
        $position   = 0;

        foreach ($categories as $category) {
            $categoryId = (int) $category->category_id;

            $title = $categoryId > 0 && isset($names[$categoryId])
                ? $names[$categoryId]
                : self::DEFAULT_SECTION_TITLE;

            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- every value is passed through $wpdb->prepare(); only placeholders and table names are built in code
            Writer::query(
                $wpdb->prepare(
                    'INSERT INTO %i
                        (quiz_id, category_id, title, position)
                     VALUES (%d, '
                    . ($categoryId > 0 ? '%d' : 'NULL')
                    . ', %s, %d)',
                    Tables::quizSections(),
                    ...($categoryId > 0
                        ? [$quizId, $categoryId, $title, $position]
                        : [$quizId, $title, $position])
                ),
                sprintf('section %d of quiz %d', $position, $quizId)
            );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

            $sectionIds[$categoryId] = (int) $wpdb->insert_id;
            $position++;
        }

        return $sectionIds;
    }

    /**
     * @param array<int, int> $sectionIds
     */
    private static function placeQuestions(int $quizId, int $proQuizId, array $sectionIds): int
    {
        global $wpdb;

        $questionTable = self::questionTable();

        // CLEARS WHAT THE IMPORT CAN REBUILD, AND ONLY THAT.
        //
        // This used to delete every placement for the quiz. That was right
        // while every question in the bank came from LearnDash, and became
        // wrong the moment the quiz builder could write one: a question with
        // no ld_question_id cannot be re-placed by the loop below, because
        // the loop reads LearnDash's tables. Clearing it meant an import
        // silently took an editor's own questions off the paper.
        //
        // "Native" is not a flag anybody has to remember to set - it is
        // ld_question_id IS NULL, which is the definition of "the importer did
        // not put this here". A source column would be a second answer to the
        // same question, needing a migration and a backfill, and able to
        // disagree with the first.
        //
        // A placement whose question row has vanished goes too. It can never
        // render, and leaving it would make the paper count a question that is
        // not there.
        $deleted = $wpdb->query($wpdb->prepare(
            'DELETE qq FROM %i qq
               LEFT JOIN %i q ON q.id = qq.question_id
              WHERE qq.quiz_id = %d
                AND (q.id IS NULL OR q.ld_question_id IS NOT NULL)',
            Tables::quizQuestions(),
            Tables::questions(),
            $quizId
        ));

        if ($deleted === false) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new \RuntimeException('could not clear placements: ' . $wpdb->last_error);
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        // Joined to turgee_questions so a question the bank never took - one whose
        // answer_data could not be read - is not placed as a dangling id.
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT q.id AS turgee_id, s.category_id
               FROM %i s
               JOIN %i q ON q.ld_question_id = s.id
              WHERE s.quiz_id = %d
              ORDER BY s.sort ASC, s.id ASC',
            $questionTable,
            Tables::questions(),
            $proQuizId
        ));

        $positionInSection = [];
        $placed            = 0;

        foreach ($rows as $row) {
            $categoryId = (int) $row->category_id;
            $sectionId  = $sectionIds[$categoryId] ?? null;

            if ($sectionId === null) {
                continue;
            }

            $position = $positionInSection[$sectionId] ?? 0;

            Writer::query(
                $wpdb->prepare(
                    'INSERT INTO %i
                        (quiz_id, section_id, question_id, position)
                     VALUES (%d, %d, %d, %d)',
                    Tables::quizQuestions(),
                    $quizId,
                    $sectionId,
                    (int) $row->turgee_id,
                    $position
                ),
                sprintf('placement of question %d in quiz %d', (int) $row->turgee_id, $quizId)
            );

            $positionInSection[$sectionId] = $position + 1;
            $placed++;
        }

        self::rehomeNativePlacements($quizId, $sectionIds, $positionInSection);

        return $placed;
    }

    /**
     * Puts the editor's own questions back after the imported ones.
     *
     * TWO THINGS BREAK IF THIS DOES NOT RUN.
     *
     * SECTIONS ARE RECREATED, NOT UPDATED. rebuildSections deletes every
     * turgee_quiz_sections row for the quiz and inserts fresh ones, so their
     * primary keys change on every import. A surviving placement still points
     * at the old id, and PaperReader would hand back a question in a section
     * that no longer exists.
     *
     * POSITIONS RESTART. The imported questions are numbered from zero again,
     * so a native question sitting at position 5 would surface in the middle
     * of them - a question the editor added at the end of the paper quietly
     * moving into it.
     *
     * They go last, in the order they were already in, which is where the
     * quiz builder adds a question and the only answer that does not reorder somebody
     * else's paper.
     *
     * @param array<int, int> $sectionIds   category_id => turgee_quiz_sections.id
     * @param array<int, int> $positionInSection section id => next free position
     */
    private static function rehomeNativePlacements(
        int $quizId,
        array $sectionIds,
        array $positionInSection
    ): int {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT qq.id
               FROM %i qq
               JOIN %i q ON q.id = qq.question_id
              WHERE qq.quiz_id = %d
                AND q.ld_question_id IS NULL
              ORDER BY qq.position ASC, qq.id ASC',
            Tables::quizQuestions(),
            Tables::questions(),
            $quizId
        ));

        if ($rows === []) {
            return 0;
        }

        $sectionId = self::sectionForNative($quizId, $sectionIds);
        $position  = $positionInSection[$sectionId] ?? 0;

        foreach ($rows as $row) {
            Writer::query(
                $wpdb->prepare(
                    'UPDATE %i
                        SET section_id = %d, position = %d
                      WHERE id = %d',
                    Tables::quizQuestions(),
                    $sectionId,
                    $position,
                    (int) $row->id
                ),
                sprintf('re-homing native placement %d of quiz %d', (int) $row->id, $quizId)
            );

            $position++;
        }

        return count($rows);
    }

    /**
     * A section the surviving native questions can live in.
     *
     * section_id is NOT NULL, so there always has to be one. A quiz whose
     * LearnDash side has no questions left produces no sections at all, and
     * the editor's own questions would have nowhere to go - so one is made.
     *
     * @param array<int, int> $sectionIds
     */
    private static function sectionForNative(int $quizId, array $sectionIds): int
    {
        global $wpdb;

        if ($sectionIds !== []) {
            return (int) reset($sectionIds);
        }

        $existing = $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i
              WHERE quiz_id = %d ORDER BY position ASC, id ASC LIMIT 1',
            Tables::quizSections(),
            $quizId
        ));

        if ($existing !== null) {
            return (int) $existing;
        }

        Writer::query(
            $wpdb->prepare(
                'INSERT INTO %i (quiz_id, category_id, title, position)
                 VALUES (%d, NULL, %s, 0)',
                Tables::quizSections(),
                $quizId,
                self::DEFAULT_SECTION_TITLE
            ),
            sprintf('default section for quiz %d', $quizId)
        );

        return (int) $wpdb->insert_id;
    }

    /**
     * @return array<int, string>
     */
    private static function categoryNames(): array
    {
        // Shared with QuestionImporter, which resolves the same LearnDash
        // category id to the same name for a different reason (see
        // LearnDashTables::categoryNames()'s own docblock).
        return LearnDashTables::categoryNames();
    }

    /**
     * The pass mark, from the quiz post's LearnDash settings.
     *
     * Stored as a fraction (0.8) in some versions and a percentage (80) in
     * others, so anything at or below 1 is read as a fraction. A quiz that
     * demanded 0.8% to pass would let everyone through, which is the failure
     * worth guarding against.
     */
    private static function passingPercent(int $postId): ?float
    {
        $meta = get_post_meta($postId, '_sfwd-quiz', true);

        if (! is_array($meta) || ! isset($meta['sfwd-quiz_passingpercentage'])) {
            return null;
        }

        $value = (float) $meta['sfwd-quiz_passingpercentage'];

        if ($value <= 0) {
            return null;
        }

        return $value <= 1 ? $value * 100 : $value;
    }

    /**
     * @param int[] $proQuizIds
     * @return array<int, int>
     */
    private static function postIdsFor(array $proQuizIds): array
    {
        global $wpdb;

        if ($proQuizIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($proQuizIds), '%d'));

        // `quiz_pro_id` is LearnDash's flat mirror of the quiz_pro setting.
        // Joined to posts so a meta row outliving its post cannot produce a
        // dangling quiz_post_id.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT pm.post_id, pm.meta_value FROM %i pm
               JOIN %i p ON p.ID = pm.post_id
              WHERE pm.meta_key = 'quiz_pro_id'
                AND pm.meta_value IN ({$placeholders})
                AND p.post_type = 'sfwd-quiz'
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

    private static function masterTable(): string
    {
        global $wpdb;

        return LearnDashTables::master();
    }

    private static function questionTable(): string
    {
        global $wpdb;

        return LearnDashTables::question();
    }

    private static function tableExists(string $table): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== null;
    }
}
