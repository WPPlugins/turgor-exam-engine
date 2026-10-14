<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Throwable;
use Turgor\LMS\Assets;
use Turgor\LMS\Render\Kses;
use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Write\QuizAttempt;

/**
 * Turgor Exam Engine -> Results: every quiz attempt, and the two things an
 * admin needs to do to one.
 *
 * GIVE A STUDENT THEIR RETAKES BACK. A retake limit with no way to lift it
 * for one person leaves a student who lost a paper to a dropped connection
 * locked out for good. "Reset retakes" stops that student's finished attempts
 * counting against the limit (QuizAttempt::resetAllowance()); their scores
 * stay on record.
 *
 * MARK AGAIN AFTER A KEY IS FIXED. Editing a wrong answer key in Questions
 * changes the next paper, not the ones already graded. "Re-mark" runs
 * QuizAttempt::regrade() over one attempt or every attempt at a quiz.
 *
 * This is the plain list. Class reports - completion rates, score
 * distributions, rosters - are Turgor Exam Engine Pro's.
 */
final class Results
{
    public const SLUG = 'turgee-results';

    /** Student scores are personal data: administrators only. */
    public const CAPABILITY = 'manage_options';

    private const NONCE = 'turgee_results';

    private const PER_PAGE = 50;

    public static function boot(): void
    {
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
    }

    /**
     * @param array<string, scalar> $args
     */
    public static function url(array $args = []): string
    {
        return add_query_arg(array_merge(['page' => self::SLUG], $args), admin_url('admin.php'));
    }

    public static function enqueue(string $hook): void
    {
        if (strpos($hook, self::SLUG) === false) {
            return;
        }

        Chrome::enqueue();

        // Only for its data-tg-confirm prompt; everything else in it finds
        // nothing on this page and stops.
        wp_enqueue_script('turgee-quiz-builder', Assets::url() . 'quiz-builder.js', [], Assets::version('quiz-builder.js'), true);
    }

    public static function render(): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to view this page.', 'turgor-exam-engine'));
        }

        $notices = self::handlePost();

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- filters on a read-only list
        $filters = [
            'quiz'    => isset($_GET['quiz']) ? absint(wp_unslash($_GET['quiz'])) : 0,
            'student' => isset($_GET['student']) ? sanitize_text_field(wp_unslash($_GET['student'])) : '',
            'status'  => isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : '',
        ];
        $page = isset($_GET['paged']) ? max(1, absint(wp_unslash($_GET['paged']))) : 1;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        echo '<div class="wrap tg-admin tg-results">';

        echo wp_kses(
            Chrome::header(
                __('Results', 'turgor-exam-engine'),
                'chart-bar',
                __('Every quiz attempt. Mark written answers, reset a student\'s retakes, or mark attempts again after correcting a question.', 'turgor-exam-engine'),
                Menu::helpButton('results')
            ),
            Kses::allowed()
        );

        foreach ($notices as [$kind, $message]) {
            printf('<div class="notice notice-%s"><p>%s</p></div>', esc_attr($kind), esc_html($message));
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing a view, not acting
        $marking = isset($_GET['mark']) ? absint(wp_unslash($_GET['mark'])) : 0;

        if ($marking > 0) {
            self::renderMarking($marking);
            echo '</div>';

            return;
        }

        self::renderFilters($filters);

        if ($filters['quiz'] > 0) {
            echo '<form method="post" class="tg-results__bulk">';
            wp_nonce_field(self::NONCE);
            printf('<input type="hidden" name="quiz_id" value="%d">', (int) $filters['quiz']);
            printf(
                '<button type="submit" name="turgee_results_action" value="regrade_quiz" class="button" data-tg-confirm="%s">%s</button> '
                . '<span class="description">%s</span>',
                esc_attr__('Mark every submitted attempt at this quiz again, against its current questions and answer keys? Scores may change.', 'turgor-exam-engine'),
                esc_html__('Re-mark every attempt at this quiz', 'turgor-exam-engine'),
                esc_html__('After correcting an answer key or a question\'s marks.', 'turgor-exam-engine')
            );
            echo '</form>';
        }

        $result = self::query($filters, $page);

        printf(
            '<p>%s</p>',
            esc_html(sprintf(
                /* translators: %s: number of attempts */
                _n('%s attempt', '%s attempts', $result['total'], 'turgor-exam-engine'),
                number_format_i18n($result['total'])
            ))
        );

        echo '<table class="widefat striped"><thead><tr>';

        foreach ([
            __('Student', 'turgor-exam-engine'),
            __('Quiz', 'turgor-exam-engine'),
            __('Submitted', 'turgor-exam-engine'),
            __('Score', 'turgor-exam-engine'),
            __('Result', 'turgor-exam-engine'),
            __('Actions', 'turgor-exam-engine'),
        ] as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }

        echo '</tr></thead><tbody>';

        if ($result['rows'] === []) {
            echo '<tr><td colspan="6">' . esc_html__('No attempts match these filters.', 'turgor-exam-engine') . '</td></tr>';
        }

        foreach ($result['rows'] as $row) {
            self::renderRow($row);
        }

        echo '</tbody></table>';

        $pages = (int) ceil($result['total'] / self::PER_PAGE);

        if ($pages > 1) {
            $links = paginate_links([
                'base'    => add_query_arg('paged', '%#%'),
                'format'  => '',
                'current' => $page,
                'total'   => $pages,
            ]);

            if (is_string($links)) {
                echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post($links) . '</div></div>';
            }
        }

        echo '</div>';
    }

    /**
     * @return list<array{0:string, 1:string}>
     */
    public static function handlePost(): array
    {
        if (! isset($_POST['turgee_results_action'])) {
            return [];
        }

        $nonce = isset($_POST['_wpnonce']) ? sanitize_key(wp_unslash($_POST['_wpnonce'])) : '';

        if (wp_verify_nonce($nonce, self::NONCE) === false || ! current_user_can(self::CAPABILITY)) {
            return [['error', __('Security check failed. Reload the page and try again.', 'turgor-exam-engine')]];
        }

        $do = sanitize_key(wp_unslash($_POST['turgee_results_action']));

        try {
            switch ($do) {
                case 'reset':
                    $userId = isset($_POST['user_id']) ? absint(wp_unslash($_POST['user_id'])) : 0;
                    $quizId = isset($_POST['quiz_id']) ? absint(wp_unslash($_POST['quiz_id'])) : 0;
                    $count  = QuizAttempt::resetAllowance($userId, $quizId);

                    return [['success', sprintf(
                        /* translators: %d: number of attempts */
                        _n(
                            'Retakes reset: %d attempt no longer counts against the limit. Its score is kept.',
                            'Retakes reset: %d attempts no longer count against the limit. Their scores are kept.',
                            $count,
                            'turgor-exam-engine'
                        ),
                        $count
                    )]];

                case 'regrade':
                    $attemptId = isset($_POST['attempt_id']) ? absint(wp_unslash($_POST['attempt_id'])) : 0;
                    $graded    = QuizAttempt::regrade($attemptId);

                    if ($graded === null) {
                        return [['error', __('That attempt has not been submitted, so there is nothing to mark.', 'turgor-exam-engine')]];
                    }

                    return [['success', sprintf(
                        /* translators: 1: score, 2: maximum score */
                        __('Marked again: %1$s out of %2$s.', 'turgor-exam-engine'),
                        self::number((float) $graded['score']),
                        self::number((float) $graded['max_score'])
                    )]];

                case 'mark':
                    $attemptId = isset($_POST['attempt_id']) ? absint(wp_unslash($_POST['attempt_id'])) : 0;
                    $marks     = isset($_POST['marks']) && is_array($_POST['marks'])
                        ? map_deep(wp_unslash($_POST['marks']), 'sanitize_text_field')
                        : [];
                    $graded    = null;

                    foreach ($marks as $questionId => $points) {
                        $points = trim((string) $points);

                        // Blank is "not yet", not zero.
                        if ($points === '') {
                            continue;
                        }

                        if (! is_numeric($points)) {
                            return [['error', __('A mark must be a number.', 'turgor-exam-engine')]];
                        }

                        $graded = QuizAttempt::markManually($attemptId, absint($questionId), (float) $points);
                    }

                    if ($graded === null) {
                        return [['error', __('Type a mark for at least one answer.', 'turgor-exam-engine')]];
                    }

                    return [['success', sprintf(
                        /* translators: 1: score, 2: maximum score */
                        __('Marks saved. The attempt now scores %1$s out of %2$s.', 'turgor-exam-engine'),
                        self::number((float) $graded['score']),
                        self::number((float) $graded['max_score'])
                    ) . ((int) $graded['pending'] > 0
                        ? ' ' . sprintf(
                            /* translators: %d: answers still to mark */
                            _n('%d answer still to mark.', '%d answers still to mark.', (int) $graded['pending'], 'turgor-exam-engine'),
                            (int) $graded['pending']
                        )
                        : '')]];

                case 'regrade_quiz':
                    $quizId = isset($_POST['quiz_id']) ? absint(wp_unslash($_POST['quiz_id'])) : 0;
                    $count  = 0;

                    foreach (self::submittedAttempts($quizId) as $attemptId) {
                        if (QuizAttempt::regrade($attemptId) !== null) {
                            $count++;
                        }
                    }

                    return [['success', sprintf(
                        /* translators: %d: number of attempts */
                        _n('%d attempt marked again.', '%d attempts marked again.', $count, 'turgor-exam-engine'),
                        $count
                    )]];
            }
        } catch (Throwable $e) {
            return [['error', $e->getMessage()]];
        }

        return [];
    }

    /**
     * @return int[]
     */
    private static function submittedAttempts(int $quizId): array
    {
        global $wpdb;

        return array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM %i WHERE quiz_id = %d AND status <> 'in_progress' ORDER BY id ASC",
            Tables::attempts(),
            $quizId
        )));
    }

    /**
     * @param array{quiz:int, student:string, status:string} $filters
     * @return array{total:int, rows:list<object>}
     */
    public static function query(array $filters, int $page = 1): array
    {
        global $wpdb;

        $where = ['1=1'];
        $args  = [];

        if ($filters['quiz'] > 0) {
            $where[] = 'a.quiz_id = %d';
            $args[]  = $filters['quiz'];
        }

        if ($filters['student'] !== '') {
            $like    = '%' . $wpdb->esc_like($filters['student']) . '%';
            $where[] = '(u.user_login LIKE %s OR u.user_email LIKE %s OR u.display_name LIKE %s)';
            array_push($args, $like, $like, $like);
        }

        if ($filters['status'] === 'in_progress') {
            $where[] = "a.status = 'in_progress'";
        } elseif ($filters['status'] === 'awaiting') {
            $where[] = "a.status <> 'in_progress' AND a.not_evaluated_count > 0";
        } elseif ($filters['status'] === 'finished') {
            $where[] = "a.status <> 'in_progress'";
        }

        $whereSql = implode(' AND ', $where);

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $whereSql only holds fixed SQL and placeholders; every value goes through prepare()
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i a LEFT JOIN %i u ON u.ID = a.user_id WHERE {$whereSql}",
            Tables::attempts(),
            $wpdb->users,
            ...$args
        ));

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT a.*, u.display_name, u.user_email, z.quiz_post_id
               FROM %i a
          LEFT JOIN %i u ON u.ID = a.user_id
          LEFT JOIN %i z ON z.id = a.quiz_id
              WHERE {$whereSql}
              ORDER BY a.id DESC
              LIMIT %d OFFSET %d",
            Tables::attempts(),
            $wpdb->users,
            Tables::quizzes(),
            ...array_merge($args, [self::PER_PAGE, max(0, ($page - 1) * self::PER_PAGE)])
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        return ['total' => $total, 'rows' => array_values($rows)];
    }

    /**
     * @param array{quiz:int, student:string, status:string} $filters
     */
    private static function renderFilters(array $filters): void
    {
        global $wpdb;

        $quizzes = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT DISTINCT z.id, z.quiz_post_id FROM %i a JOIN %i z ON z.id = a.quiz_id ORDER BY z.id DESC',
            Tables::attempts(),
            Tables::quizzes()
        ));

        echo '<form method="get" class="tg-question-bank__filters">';
        printf('<input type="hidden" name="page" value="%s">', esc_attr(self::SLUG));

        $options = '<option value="0">' . esc_html__('All quizzes', 'turgor-exam-engine') . '</option>';

        foreach ($quizzes as $quiz) {
            $options .= sprintf(
                '<option value="%d"%s>%s</option>',
                (int) $quiz->id,
                selected($filters['quiz'], (int) $quiz->id, false),
                esc_html(self::quizTitle((int) $quiz->id, $quiz->quiz_post_id === null ? null : (int) $quiz->quiz_post_id))
            );
        }

        echo '<select name="quiz" aria-label="' . esc_attr__('Quiz', 'turgor-exam-engine') . '">'
            . wp_kses($options, Kses::allowed()) . '</select>';

        printf(
            '<input type="search" name="student" value="%s" placeholder="%s" aria-label="%s">',
            esc_attr($filters['student']),
            esc_attr__('Student name or email', 'turgor-exam-engine'),
            esc_attr__('Student', 'turgor-exam-engine')
        );

        printf(
            '<select name="status" aria-label="%s"><option value="">%s</option><option value="finished"%s>%s</option><option value="awaiting"%s>%s</option><option value="in_progress"%s>%s</option></select>',
            esc_attr__('Status', 'turgor-exam-engine'),
            esc_html__('Any status', 'turgor-exam-engine'),
            selected($filters['status'], 'finished', false),
            esc_html__('Submitted', 'turgor-exam-engine'),
            selected($filters['status'], 'awaiting', false),
            esc_html__('Waiting for marking', 'turgor-exam-engine'),
            selected($filters['status'], 'in_progress', false),
            esc_html__('In progress', 'turgor-exam-engine')
        );

        printf('<button type="submit" class="button">%s</button>', esc_html__('Filter', 'turgor-exam-engine'));
        echo '</form>';
    }

    private static function renderRow(object $row): void
    {
        $finished = (string) $row->status !== 'in_progress';
        $max      = $row->max_score === null ? 0.0 : (float) $row->max_score;

        $student = $row->display_name === null
            ? sprintf(
                /* translators: %d: user ID */
                __('(deleted user #%d)', 'turgor-exam-engine'),
                (int) $row->user_id
            )
            : (string) $row->display_name;

        $score = '—';
        $verdict = '';

        if ($finished && $max > 0.0) {
            $score = sprintf(
                '%s / %s (%s%%)',
                self::number((float) $row->score),
                self::number($max),
                self::number(round(((float) $row->score / $max) * 100, 2))
            );

            $verdict = QuizAttempt::rowPassed($row)
                ? __('Passed', 'turgor-exam-engine')
                : __('Not passed', 'turgor-exam-engine');
        }

        if ($finished && (int) $row->not_evaluated_count > 0) {
            $verdict .= ($verdict === '' ? '' : ' · ') . __('waiting for marking', 'turgor-exam-engine');
        }

        if ((int) $row->excluded_from_limit === 1) {
            $verdict .= ($verdict === '' ? '' : ' · ') . __('retake reset', 'turgor-exam-engine');
        }

        echo '<tr>';

        printf(
            '<td><a href="%s">%s</a><br><span class="description">%s</span></td>',
            esc_url(self::url(['student' => (string) ($row->user_email ?? '')])),
            esc_html($student),
            esc_html((string) ($row->user_email ?? ''))
        );

        printf(
            '<td><a href="%s">%s</a></td>',
            esc_url(self::url(['quiz' => (int) $row->quiz_id])),
            esc_html(self::quizTitle((int) $row->quiz_id, $row->quiz_post_id === null ? null : (int) $row->quiz_post_id))
        );

        printf(
            '<td>%s</td>',
            esc_html($finished && $row->submitted_at !== null
                ? get_date_from_gmt((string) $row->submitted_at, get_option('date_format') . ' ' . get_option('time_format'))
                : __('In progress', 'turgor-exam-engine'))
        );

        printf('<td>%s</td><td>%s</td>', esc_html($score), esc_html($verdict));

        echo '<td>';

        if ($finished && (int) $row->not_evaluated_count > 0) {
            printf(
                '<a class="button button-small button-primary" href="%s" style="margin-right:.5em">%s</a>',
                esc_url(self::url(['mark' => (int) $row->id])),
                esc_html(sprintf(
                    /* translators: %d: written answers waiting */
                    __('Mark (%d)', 'turgor-exam-engine'),
                    (int) $row->not_evaluated_count
                ))
            );
        }

        if ($finished) {
            self::actionButton(
                'regrade',
                ['attempt_id' => (int) $row->id],
                __('Re-mark', 'turgor-exam-engine'),
                ''
            );

            self::actionButton(
                'reset',
                ['user_id' => (int) $row->user_id, 'quiz_id' => (int) $row->quiz_id],
                __('Reset retakes', 'turgor-exam-engine'),
                __('Let this student take this quiz again? Their finished attempts stop counting against the retake limit; their scores are kept.', 'turgor-exam-engine')
            );
        }

        echo '</td></tr>';
    }

    /**
     * @param array<string, int> $fields
     */
    private static function actionButton(string $action, array $fields, string $label, string $confirm): void
    {
        echo '<form method="post" style="display:inline-block;margin-right:.5em">';
        wp_nonce_field(self::NONCE);

        foreach ($fields as $name => $value) {
            printf('<input type="hidden" name="%s" value="%d">', esc_attr($name), (int) $value);
        }

        printf(
            '<button type="submit" name="turgee_results_action" value="%s" class="button button-small"%s>%s</button>',
            esc_attr($action),
            $confirm === '' ? '' : ' data-tg-confirm="' . esc_attr($confirm) . '"',
            esc_html($label)
        );

        echo '</form>';
    }

    /**
     * The written answers on one attempt, each with a box for its mark.
     */
    private static function renderMarking(int $attemptId): void
    {
        global $wpdb;

        $attempt = $wpdb->get_row($wpdb->prepare(
            'SELECT a.*, u.display_name, z.quiz_post_id FROM %i a
          LEFT JOIN %i u ON u.ID = a.user_id
          LEFT JOIN %i z ON z.id = a.quiz_id
              WHERE a.id = %d',
            Tables::attempts(),
            $wpdb->users,
            Tables::quizzes(),
            $attemptId
        ));

        printf('<p><a href="%s">&larr; %s</a></p>', esc_url(self::url()), esc_html__('All attempts', 'turgor-exam-engine'));

        if ($attempt === null) {
            echo '<p>' . esc_html__('That attempt does not exist.', 'turgor-exam-engine') . '</p>';

            return;
        }

        $answers = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT aa.question_id, aa.filled, aa.status, aa.evaluated, aa.points_awarded, q.title, q.text, q.points
               FROM %i aa
               JOIN %i q ON q.id = aa.question_id
              WHERE aa.attempt_id = %d AND q.type IN ('essay')
              ORDER BY aa.id ASC",
            Tables::attemptAnswers(),
            Tables::questions(),
            $attemptId
        ));

        printf(
            '<h2>%s</h2>',
            esc_html(sprintf(
                /* translators: 1: student name, 2: quiz title */
                __('%1$s - %2$s', 'turgor-exam-engine'),
                (string) ($attempt->display_name ?? '#' . $attempt->user_id),
                self::quizTitle((int) $attempt->quiz_id, $attempt->quiz_post_id === null ? null : (int) $attempt->quiz_post_id)
            ))
        );

        if ($answers === []) {
            echo '<p>' . esc_html__('There are no written answers on this attempt.', 'turgor-exam-engine') . '</p>';

            return;
        }

        echo '<form method="post">';
        wp_nonce_field(self::NONCE);
        printf('<input type="hidden" name="attempt_id" value="%d">', (int) $attemptId);

        foreach ($answers as $answer) {
            $decoded = $answer->filled === null ? [] : json_decode((string) $answer->filled, true);
            $written = is_array($decoded) ? (string) ($decoded[0] ?? '') : '';
            $max     = (float) $answer->points;
            $marked  = (int) $answer->evaluated === 1 && $answer->points_awarded !== null;

            echo '<div class="tg-question-bank__usage">';
            echo '<div>' . wp_kses_post((string) $answer->text) . '</div>';

            if ((string) $answer->status !== 'answered') {
                echo '<p><em>' . esc_html__('Not answered.', 'turgor-exam-engine') . '</em></p></div>';
                continue;
            }

            // What the student wrote, as text: it is theirs, not an editor's,
            // and is never rendered as markup.
            printf('<blockquote style="white-space:pre-wrap">%s</blockquote>', esc_html($written));

            printf(
                '<p><label>%s <input type="number" class="small-text" min="0" max="%s" step="any" name="marks[%d]" value="%s"></label> %s</p>',
                esc_html__('Marks', 'turgor-exam-engine'),
                esc_attr(self::number($max)),
                (int) $answer->question_id,
                esc_attr($marked ? self::number((float) $answer->points_awarded) : ''),
                esc_html(sprintf(
                    /* translators: %s: the most this answer can earn */
                    __('out of %s', 'turgor-exam-engine'),
                    self::number($max)
                ))
            );

            echo '</div>';
        }

        printf(
            '<p><button type="submit" name="turgee_results_action" value="mark" class="button button-primary">%s</button></p>',
            esc_html__('Save marks', 'turgor-exam-engine')
        );

        echo '</form>';
    }

    private static function quizTitle(int $quizId, ?int $postId): string
    {
        $title = $postId === null ? '' : get_the_title($postId);

        return $title !== ''
            ? $title
            : sprintf(
                /* translators: %d: quiz ID */
                __('Quiz #%d', 'turgor-exam-engine'),
                $quizId
            );
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
