<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use RuntimeException;
use Turgor\LMS\Access\Roles;
use Turgor\LMS\Assets;
use Turgor\LMS\Render\Kses;
use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Write\Assignments;

/**
 * Turgor Exam Engine > Assignments: answers waiting for a mark, and the ones
 * already marked.
 *
 * WHO SEES WHAT
 *
 * Same rule as Results: staff who can edit others' posts see every
 * submission; an Instructor sees only submissions to lessons they wrote.
 * Every action is checked against that scope again when posted.
 */
final class AssignmentsPage
{
    public const SLUG = 'turgee-assignments';

    public const CAPABILITY = Roles::GRADE;

    public const NONCE = 'turgee_assignments';

    private const PER_PAGE = 30;

    public static function boot(): void
    {
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
    }

    /**
     * The shared admin styles, on this screen only. Without them the empty
     * state's check icon draws at the size of the whole page.
     */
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

    public static function url(array $args = []): string
    {
        return add_query_arg(array_merge(['page' => self::SLUG], $args), admin_url('admin.php'));
    }

    public static function render(): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to view this page.', 'turgor-exam-engine'));
        }

        $notices = self::handlePost();

        echo '<div class="wrap tg-admin tg-assignments">';
        echo wp_kses(
            Chrome::header(
                __('Assignments', 'turgor-exam-engine'),
                'check',
                __('Written answers from students. Read each one, give it a mark and feedback; the student is emailed if you have that email turned on.', 'turgor-exam-engine')
            ),
            Kses::allowed()
        );

        foreach ($notices as [$kind, $message]) {
            printf('<div class="notice notice-%s"><p>%s</p></div>', esc_attr($kind), esc_html($message));
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing a view, not acting
        $mark = isset($_GET['mark']) ? absint(wp_unslash($_GET['mark'])) : 0;

        if ($mark > 0) {
            self::renderMarking($mark);
        } else {
            self::renderList();
        }

        echo '</div>';
    }

    /**
     * May the current user see this submission?
     */
    public static function canSee(int $submissionId): bool
    {
        $submission = Assignments::find($submissionId);

        if ($submission === null) {
            return false;
        }

        return ResultsScope::seesAll() || (int) get_post_field('post_author', (int) $submission->step_id) === get_current_user_id();
    }

    /**
     * @return list<array{0:string, 1:string}>
     */
    private static function handlePost(): array
    {
        if (! isset($_POST['turgee_assignment_mark'])) {
            return [];
        }

        $nonce = isset($_POST['_wpnonce']) ? sanitize_key(wp_unslash($_POST['_wpnonce'])) : '';
        $id    = absint(wp_unslash($_POST['turgee_assignment_mark']));

        if (wp_verify_nonce($nonce, self::NONCE) === false || ! current_user_can(self::CAPABILITY)) {
            return [['error', __('Security check failed. Reload the page and try again.', 'turgor-exam-engine')]];
        }

        if (! self::canSee($id)) {
            return [['error', __('You can only mark assignments on lessons you wrote.', 'turgor-exam-engine')]];
        }

        $score    = isset($_POST['turgee_score']) ? (float) sanitize_text_field(wp_unslash($_POST['turgee_score'])) : 0.0;
        $feedback = isset($_POST['turgee_feedback']) ? sanitize_textarea_field(wp_unslash($_POST['turgee_feedback'])) : '';

        try {
            Assignments::grade($id, get_current_user_id(), $score, $feedback);
        } catch (RuntimeException $e) {
            return [['error', $e->getMessage()]];
        }

        return [['success', __('Marked.', 'turgor-exam-engine')]];
    }

    private static function renderList(): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only filter
        $status = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : 'submitted';
        $status = in_array($status, ['submitted', 'graded', 'all'], true) ? $status : 'submitted';

        echo '<p>';

        foreach (['submitted' => __('Waiting for a mark', 'turgor-exam-engine'), 'graded' => __('Marked', 'turgor-exam-engine'), 'all' => __('All', 'turgor-exam-engine')] as $key => $label) {
            printf(
                '<a class="button%s" href="%s">%s</a> ',
                $key === $status ? ' button-primary' : '',
                esc_url(self::url(['status' => $key])),
                esc_html($label)
            );
        }

        echo '</p>';

        $where = [];
        $args  = [Tables::assignmentSubmissions(), $wpdb->posts, $wpdb->users];

        if ($status !== 'all') {
            $where[] = 's.status = %s';
            $args[]  = $status;
        }

        if (! ResultsScope::seesAll()) {
            $where[] = 'p.post_author = %d';
            $args[]  = get_current_user_id();
        }

        $args[] = self::PER_PAGE;

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the only interpolated text is fixed SQL conditions with %s/%d placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT s.id, s.step_id, s.status, s.score, s.submitted_at, p.post_title, u.display_name
               FROM %i s
               JOIN %i p ON p.ID = s.step_id
               JOIN %i u ON u.ID = s.user_id'
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where))
            . ' ORDER BY s.submitted_at DESC LIMIT %d',
            ...$args
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        if ($rows === []) {
            echo '<p>' . esc_html__('Nothing here yet.', 'turgor-exam-engine') . '</p>';

            return;
        }

        echo '<table class="widefat striped"><thead><tr>';

        foreach ([__('Student', 'turgor-exam-engine'), __('Assignment', 'turgor-exam-engine'), __('Submitted', 'turgor-exam-engine'), __('Mark', 'turgor-exam-engine'), ''] as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }

        echo '</tr></thead><tbody>';

        foreach ($rows as $row) {
            printf(
                '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td><a class="button" href="%s">%s</a></td></tr>',
                esc_html((string) $row->display_name),
                esc_html((string) $row->post_title),
                esc_html(get_date_from_gmt((string) $row->submitted_at, get_option('date_format') . ' ' . get_option('time_format'))),
                esc_html($row->score === null ? '-' : (string) (float) $row->score),
                esc_url(self::url(['mark' => (int) $row->id])),
                esc_html((string) $row->status === 'graded' ? __('Review', 'turgor-exam-engine') : __('Mark', 'turgor-exam-engine'))
            );
        }

        echo '</tbody></table>';
    }

    private static function renderMarking(int $id): void
    {
        printf('<p><a href="%s">&larr; %s</a></p>', esc_url(self::url()), esc_html__('Back to assignments', 'turgor-exam-engine'));

        $submission = self::canSee($id) ? Assignments::find($id) : null;

        // A submission the viewer may not see reads the same as one that does
        // not exist, so an address cannot be used to probe.
        if ($submission === null) {
            echo '<p>' . esc_html__('That submission was not found.', 'turgor-exam-engine') . '</p>';

            return;
        }

        $student = get_userdata((int) $submission->user_id);
        $max     = Assignments::settings((int) $submission->step_id)['max'];

        printf(
            '<h2>%s</h2><p class="description">%s</p>',
            esc_html(get_the_title((int) $submission->step_id)),
            esc_html(sprintf(
                /* translators: %s: the student's name */
                __('Answer from %s', 'turgor-exam-engine'),
                $student === false ? '' : $student->display_name
            ))
        );

        echo '<div class="tg-assignments__answer" style="background:#fff;border:1px solid #c3c4c7;padding:1em;max-width:60em">'
            . wp_kses_post((string) $submission->body) . '</div>';

        echo '<form method="post" style="margin-top:1em">';
        wp_nonce_field(self::NONCE);
        printf('<input type="hidden" name="turgee_assignment_mark" value="%d">', (int) $submission->id);
        printf(
            '<p><label>%s <input type="number" step="any" min="0" max="%s" name="turgee_score" value="%s" class="small-text"> / %s</label></p>',
            esc_html__('Mark', 'turgor-exam-engine'),
            esc_attr((string) $max),
            esc_attr($submission->score === null ? '' : (string) (float) $submission->score),
            esc_html((string) $max)
        );
        printf(
            '<p><label>%s<br><textarea name="turgee_feedback" rows="5" class="large-text">%s</textarea></label></p>',
            esc_html__('Feedback for the student', 'turgor-exam-engine'),
            esc_textarea((string) $submission->feedback)
        );
        echo '<p><button type="submit" class="button button-primary">' . esc_html__('Save mark', 'turgor-exam-engine') . '</button></p>';
        echo '</form>';
    }
}
