<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Import\Writer;
use Turgor\LMS\Schema\Tables;
use RuntimeException;
use Throwable;

/**
 * Setting which questions a quiz asks, and in what order.
 *
 * THE SAME SHAPE AS CourseStructure, WITH TWO DIFFERENCES THAT MATTER
 *
 * First, turgee_quiz_questions.section_id is NOT NULL, where the course table lets
 * it be null. A quiz section is a heading inside the paper - LearnDash calls
 * them question categories - and a row without one cannot be written at all. So
 * a question keeps the section it was in, and a new one joins the section the
 * quiz already uses rather than inventing a value the reader cannot resolve.
 *
 * Second, and this changes the UI rather than the writer: there are 26,937
 * questions on this site. The course builder can render every lesson in a
 * <select> because there are 194. Nothing here can list the pool, which is why
 * the picker searches.
 *
 * IDS HERE ARE OURS, NOT POSTS
 *
 * quiz_id is turgee_quizzes.id and question_id is turgee_questions.id. Neither is a
 * post ID, and the distinction is not cosmetic: 26,916 sfwd-question posts
 * exist alongside 26,937 rows in turgee_questions, so the two sets are close enough
 * in size to swap silently and never line up. Everything in this class takes
 * internal IDs, and the admin screen converts once, at the edge.
 */
final class QuizStructure
{
    /**
     * Replaces the quiz's question list with exactly these IDs, in this order.
     *
     * WHOLE LIST, NOT A DIFF - same reasoning as CourseTree::set.
     *
     * @param int[] $questionIds turgee_questions.id values.
     * @throws RuntimeException if the write fails; nothing is committed.
     */
    public static function setQuestions(int $quizId, array $questionIds): void
    {
        global $wpdb;

        if ($quizId <= 0) {
            throw new RuntimeException('A quiz ID is required.');
        }

        $questionIds = CourseStructure::clean($questionIds);

        $table = Tables::quizQuestions();

        // Read the sections BEFORE deleting, so a question that was in a
        // section goes back into it and a quiz somebody grouped into topics
        // does not silently collapse into one flat paper.
        $sections = self::sectionsFor($quizId);
        $default  = self::defaultSection($quizId, $sections);

        $wpdb->query('START TRANSACTION');

        try {
            $deleted = $wpdb->query($wpdb->prepare(
                'DELETE FROM %i WHERE quiz_id = %d',
                $table,
                $quizId
            ));

            if ($deleted === false) {
                throw new RuntimeException('Could not clear the existing questions.');
            }

            foreach ($questionIds as $position => $questionId) {
                $inserted = $wpdb->insert($table, [
                    'quiz_id'     => $quizId,
                    'section_id'  => $sections[$questionId] ?? $default,
                    'question_id' => $questionId,
                    'position'    => $position,
                ]);

                if ($inserted === false) {
                    throw new RuntimeException('Could not add question ' . $questionId . '.');
                }
            }

            $wpdb->query('COMMIT');
        } catch (Throwable $e) {
            // A half-written paper is worse than an unchanged one: this is the
            // table PaperReader builds a student's paper from, and the grader
            // scores out of what it contains.
            $wpdb->query('ROLLBACK');

            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new RuntimeException($e->getMessage(), 0, $e);
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
    }

    /**
     * The questions currently on the quiz, in order.
     *
     * @return int[]
     */
    public static function questionIds(int $quizId): array
    {
        global $wpdb;

        if ($quizId <= 0) {
            return [];
        }

        $ids = (array) $wpdb->get_col($wpdb->prepare(
            'SELECT question_id FROM %i
              WHERE quiz_id = %d
              ORDER BY position ASC, id ASC',
            Tables::quizQuestions(),
            $quizId
        ));

        return array_map('intval', $ids);
    }

    /**
     * turgee_quizzes.id for a quiz POST, or 0.
     *
     * Zero rather than null, and the caller must check it: a quiz post with no
     * imported row is one this plugin knows nothing about, and writing
     * questions against quiz_id 0 would produce rows no reader can reach and
     * no screen can delete.
     */
    public static function quizIdForPost(int $postId): int
    {
        global $wpdb;

        if ($postId <= 0) {
            return 0;
        }

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE quiz_post_id = %d',
            Tables::quizzes(),
            $postId
        ));
    }

    /**
     * The turgee_quizzes row for a quiz post, creating one if this site owns it.
     *
     * WHY A QUIZ COULD NOT BE BUILT AT ALL WITHOUT THIS
     *
     * quizIdForPost() returns 0 for a quiz post with no imported row, and the
     * builder used that to refuse the whole screen: "this quiz has not been
     * imported, so its questions cannot be edited here yet". Which is correct
     * for a LearnDash quiz nobody has imported - and completely wrong for a
     * quiz somebody just created, which will never be imported because
     * LearnDash has never heard of it. Writing questions for a new quiz -
     * the case the quiz builder exists for - was unreachable.
     *
     * A ROW IS ONLY CREATED WHEN LEARNDASH HAS NO QUIZ BEHIND THE POST
     *
     * This is the part that has to be right. turgee_quizzes is UNIQUE on
     * quiz_post_id AND on ld_pro_quiz_id, and QuizImporter inserts with
     * ON DUPLICATE KEY UPDATE while deliberately never updating
     * ld_pro_quiz_id. So a native row sitting on the same quiz_post_id would
     * absorb that upsert, keep its NULL ld_pro_quiz_id, and the importer's
     * follow-up `SELECT id WHERE ld_pro_quiz_id = %d` would find nothing - an
     * import that reports failure on a quiz that is actually there.
     *
     * `quiz_pro_id` post meta is LearnDash's flat mirror of which pro-quiz a
     * post belongs to, and it is what the importer maps posts by. Present and
     * positive means "LearnDash owns this one, it just has not been imported",
     * and this returns 0 so the screen can say so.
     *
     * @return int turgee_quizzes.id, or 0 when the post belongs to LearnDash.
     */
    public static function ensureQuizForPost(int $postId): int
    {
        global $wpdb;

        if ($postId <= 0) {
            return 0;
        }

        $existing = self::quizIdForPost($postId);

        if ($existing > 0) {
            return $existing;
        }

        if (self::belongsToLearnDash($postId)) {
            return 0;
        }

        $inserted = $wpdb->insert(Tables::quizzes(), [
            'quiz_post_id'   => $postId,
            // NULL, not 0. The UNIQUE key on ld_pro_quiz_id permits any number
            // of NULLs; a zero would make the second native quiz collide with
            // the first.
            'ld_pro_quiz_id' => null,

            // A quiz written here starts on the site's Quiz Settings, which
            // is what that screen promises. The columns default to 0 for the
            // importer's sake - a LearnDash quiz arrives with its own values
            // and must keep them - so a new quiz has to ask for this.
            'uses_default_time_limit'         => 1,
            'uses_default_passing_percent'    => 1,
            'uses_default_max_attempts'       => 1,
            'uses_default_questions_per_page' => 1,
        ]);

        if ($inserted === false) {
            return 0;
        }

        return (int) $wpdb->insert_id;
    }

    /**
     * Whether LearnDash has a pro-quiz behind this post.
     *
     * Read-only, and reading post meta is not writing it - the rule src/ obeys
     * is about mutating posts, because the app caches their IDs.
     */
    public static function belongsToLearnDash(int $postId): bool
    {
        $proQuizId = get_post_meta($postId, 'quiz_pro_id', true);

        return is_numeric($proQuizId) && (int) $proQuizId > 0;
    }

    /**
     * The quiz's sections, in paper order.
     *
     * @return list<array{id:int, title:string, position:int, time_limit:?int}>
     */
    public static function sections(int $quizId): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT id, title, position, time_limit FROM %i WHERE quiz_id = %d ORDER BY position ASC, id ASC',
            Tables::quizSections(),
            $quizId
        ));

        return array_map(static fn (object $row): array => [
            'id'         => (int) $row->id,
            'title'      => (string) $row->title,
            'position'   => (int) $row->position,
            'time_limit' => $row->time_limit === null ? null : (int) $row->time_limit,
        ], $rows);
    }

    /**
     * question ID => section ID, for the questions on the quiz.
     *
     * @return array<int, int>
     */
    public static function questionSections(int $quizId): array
    {
        return self::sectionsFor($quizId);
    }

    /**
     * Writes the quiz's sections from the builder: renames, time limits,
     * order, new ones and removed ones.
     *
     * A REMOVED SECTION'S QUESTIONS STAY ON THE PAPER. They move to the
     * first section left, or to no section when none is - taking a heading
     * away must never take questions with it.
     *
     * @param list<array{id:int, title:string, time_limit:?int, remove:bool}> $rows In the order wanted.
     * @throws RuntimeException if the write fails; nothing is committed.
     */
    public static function saveSections(int $quizId, array $rows): void
    {
        global $wpdb;

        $table    = Tables::quizSections();
        $existing = array_column(self::sections($quizId), 'id');

        $keep   = [];
        $remove = [];
        $create = [];

        foreach ($rows as $row) {
            $id    = (int) $row['id'];
            $title = trim((string) $row['title']);

            if ($id > 0) {
                if (! in_array($id, $existing, true)) {
                    continue; // Not this quiz's section.
                }

                if (! empty($row['remove'])) {
                    $remove[] = $id;
                    continue;
                }

                $keep[] = ['id' => $id, 'title' => $title, 'time_limit' => $row['time_limit']];
            } elseif ($title !== '' && empty($row['remove'])) {
                $create[] = ['title' => $title, 'time_limit' => $row['time_limit']];
            }
        }

        $wpdb->query('START TRANSACTION');

        try {
            // Out of the way first: (quiz_id, position) is UNIQUE, so moving
            // two sections past each other in place would collide.
            Writer::query(
                $wpdb->prepare(
                    'UPDATE %i SET position = position + 1000000 WHERE quiz_id = %d',
                    $table,
                    $quizId
                ),
                'moving sections aside'
            );

            $position = 0;

            foreach ($keep as $section) {
                $updated = $wpdb->update($table, [
                    'title'      => $section['title'] === '' ? __('Section', 'turgor-exam-engine') : mb_substr($section['title'], 0, 255),
                    'time_limit' => $section['time_limit'],
                    'position'   => $position++,
                ], ['id' => $section['id']]);

                if ($updated === false) {
                    throw new RuntimeException('Could not save section ' . $section['id'] . '.');
                }
            }

            foreach ($create as $section) {
                $inserted = $wpdb->insert($table, [
                    'quiz_id'    => $quizId,
                    'title'      => mb_substr($section['title'], 0, 255),
                    'time_limit' => $section['time_limit'],
                    'position'   => $position++,
                ]);

                if ($inserted === false) {
                    throw new RuntimeException('Could not add the section "' . $section['title'] . '".');
                }

                $keep[] = ['id' => (int) $wpdb->insert_id];
            }

            if ($remove !== []) {
                $fallback = $keep === [] ? 0 : (int) $keep[0]['id'];

                foreach ($remove as $id) {
                    Writer::query(
                        $wpdb->prepare(
                            'UPDATE %i SET section_id = %d WHERE quiz_id = %d AND section_id = %d',
                            Tables::quizQuestions(),
                            $fallback,
                            $quizId,
                            $id
                        ),
                        sprintf('moving questions out of section %d', $id)
                    );

                    if ($wpdb->delete($table, ['id' => $id], ['%d']) === false) {
                        throw new RuntimeException('Could not remove section ' . $id . '.');
                    }
                }
            }

            // Questions in no section yet join the first one, now that there
            // is one - the same rule setQuestions() applies to a new question.
            if ($existing === [] && $keep !== []) {
                Writer::query(
                    $wpdb->prepare(
                        'UPDATE %i SET section_id = %d WHERE quiz_id = %d AND section_id = 0',
                        Tables::quizQuestions(),
                        (int) $keep[0]['id'],
                        $quizId
                    ),
                    'placing questions in the first section'
                );
            }

            $wpdb->query('COMMIT');
        } catch (Throwable $e) {
            $wpdb->query('ROLLBACK');

            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there
            throw new RuntimeException($e->getMessage(), 0, $e);
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
    }

    /**
     * Puts questions into sections, and the paper into section order.
     *
     * A section is a heading over a run of questions, so a paper whose
     * questions alternate between two sections would show the same heading
     * again and again. Questions are re-ordered by section, keeping their
     * order within it.
     *
     * @param array<int, int> $assignments question ID => section ID; a section
     *        that is not this quiz's is ignored.
     */
    public static function assignSections(int $quizId, array $assignments): void
    {
        global $wpdb;

        $sections = self::sections($quizId);

        if ($sections === []) {
            return;
        }

        $order = [];

        foreach ($sections as $section) {
            $order[$section['id']] = $section['position'];
        }

        $current = self::sectionsFor($quizId);
        $ids     = self::questionIds($quizId);

        foreach ($assignments as $questionId => $sectionId) {
            if (isset($order[(int) $sectionId]) && isset($current[(int) $questionId])) {
                $current[(int) $questionId] = (int) $sectionId;
            }
        }

        $rank = [];

        foreach ($ids as $index => $questionId) {
            $rank[$questionId] = [$order[$current[$questionId] ?? 0] ?? -1, $index];
        }

        usort($ids, static fn (int $a, int $b): int => $rank[$a] <=> $rank[$b]);

        foreach ($ids as $position => $questionId) {
            Writer::query(
                $wpdb->prepare(
                    'UPDATE %i SET section_id = %d, position = %d WHERE quiz_id = %d AND question_id = %d',
                    Tables::quizQuestions(),
                    $current[$questionId] ?? 0,
                    $position,
                    $quizId,
                    $questionId
                ),
                sprintf('placing question %d', $questionId)
            );
        }
    }

    /**
     * question ID => section ID, for the questions currently on the quiz.
     *
     * @return array<int, int>
     */
    private static function sectionsFor(int $quizId): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT question_id, section_id FROM %i
              WHERE quiz_id = %d',
            Tables::quizQuestions(),
            $quizId
        ));

        $sections = [];

        foreach ($rows as $row) {
            $sections[(int) $row->question_id] = (int) $row->section_id;
        }

        return $sections;
    }

    /**
     * Where a question the quiz has never held before goes.
     *
     * The section the quiz already uses, so a newly added question lands in
     * the paper with the others rather than in a section that does not exist.
     * Falling back to 0 when the quiz has no sections at all, which is what
     * the importer writes for a quiz LearnDash never categorised - a value
     * PaperReader already reads today.
     *
     * @param array<int, int> $sections
     */
    private static function defaultSection(int $quizId, array $sections): int
    {
        if ($sections !== []) {
            $used = array_values($sections);
            sort($used);

            return (int) $used[0];
        }

        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i
              WHERE quiz_id = %d ORDER BY position ASC, id ASC LIMIT 1',
            Tables::quizSections(),
            $quizId
        ));
    }

    /**
     * Whether this quiz shuffles question/answer order per attempt - see
     * PaperReader::shuffled() for where these are actually read. No "use
     * site default" concept, unlike the four settings QuizSettings manages:
     * a shuffle is naturally a per-quiz yes/no with an off default, not a
     * value with a site-wide fallback worth inheriting.
     *
     * @return array{questions:bool, answers:bool}
     */
    public static function randomization(int $quizId): array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT randomize_questions, randomize_answers FROM %i WHERE id = %d',
            Tables::quizzes(),
            $quizId
        ));

        return [
            'questions' => $row !== null && (int) $row->randomize_questions === 1,
            'answers'   => $row !== null && (int) $row->randomize_answers === 1,
        ];
    }

    public static function setRandomization(int $quizId, bool $randomizeQuestions, bool $randomizeAnswers): void
    {
        global $wpdb;

        $wpdb->update(
            Tables::quizzes(),
            [
                'randomize_questions' => $randomizeQuestions ? 1 : 0,
                'randomize_answers'   => $randomizeAnswers ? 1 : 0,
            ],
            ['id' => $quizId],
            ['%d', '%d'],
            ['%d']
        );
    }

    /**
     * @return array{enabled:bool, rate:float} rate is a fraction of a question's marks, 0..1
     */
    public static function negativeMarking(int $quizId): array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT negative_marking, negative_rate FROM %i WHERE id = %d',
            Tables::quizzes(),
            $quizId
        ));

        return [
            'enabled' => $row !== null && (int) $row->negative_marking === 1,
            'rate'    => $row !== null ? (float) $row->negative_rate : 0.0,
        ];
    }

    /**
     * Turns negative marking on or off for one quiz. $rate is the share of
     * a question's marks taken off for a wrong answer when the question has
     * no penalty of its own (0.25 = a quarter); it is clamped to 0..1.
     */
    public static function setNegativeMarking(int $quizId, bool $enabled, float $rate): void
    {
        global $wpdb;

        $wpdb->update(
            Tables::quizzes(),
            [
                'negative_marking' => $enabled ? 1 : 0,
                'negative_rate'    => max(0.0, min(1.0, $rate)),
            ],
            ['id' => $quizId],
            ['%d', '%f'],
            ['%d']
        );
    }

    /**
     * Whether any signed-in student may sit this quiz without a course or an
     * enrolment. See CourseAccess::userCanReadStep().
     */
    public static function openToAll(int $quizId): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT open_to_all FROM %i WHERE id = %d',
            Tables::quizzes(),
            $quizId
        )) === 1;
    }

    public static function setOpenToAll(int $quizId, bool $open): void
    {
        global $wpdb;

        $wpdb->update(Tables::quizzes(), ['open_to_all' => $open ? 1 : 0], ['id' => $quizId], ['%d'], ['%d']);
    }
}
