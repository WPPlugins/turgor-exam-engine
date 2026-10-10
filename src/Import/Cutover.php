<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

use RuntimeException;

/**
 * The moment this site stopped being a projection of LearnDash.
 *
 * WHY A LATCH EXISTS AT ALL
 *
 * The importer was built as a pure projection: LearnDash holds the truth, we
 * rebuild our tables from it, and re-running is a rebuild rather than a merge.
 * That is what makes idempotency cheap, and it was correct for as long as the
 * only way content changed was through LearnDash.
 *
 * It stopped being correct the moment the builders could write. A course tree
 * rearranged in our course builder, a lesson's topics, a quiz's paper, a
 * section somebody named - none of that exists in `ld_course_steps`, so a
 * re-import does not refresh it. It deletes it, reports success, and says
 * nothing.
 *
 * QuizImporter now spares questions the editor wrote, which is worth having
 * and is not the same thing: it protects one corner of one table. The order of
 * a course, the topics under a lesson and the order of a paper are all still
 * rebuilt from a plugin that is deactivated.
 *
 * So after cutover the importer cannot refresh anything. It can only destroy,
 * and the buttons that run it are one click apart from each other on the Tools
 * page with no confirmation between them.
 *
 * WHAT THIS DOES AND DOES NOT STOP
 *
 * It gates the three importers that REBUILD things editors now own - course
 * structure, lesson structure, and quiz papers.
 *
 * It does not gate the ones that are additive or keyed on LearnDash's own IDs
 * and cannot tread on native work: questions (upserted by ld_question_id, so a
 * native question has no matching row), and the attempt and progress importers
 * (which carry a `source` column precisely so they prune only their own rows).
 * Repairing the 36 corrupt questions in LearnDash and re-importing them is a
 * real thing somebody may still want to do, and blocking it would be blocking
 * a repair to make a point.
 *
 * Enrollment and course access are deliberately NOT decided here. They project
 * a deactivated plugin's state, so they are probably stale - but whether this
 * site's enrollments are now owned by purchases or still by LearnDash groups
 * is a question about how students get access, and not one to answer as a side
 * effect of a change about content editing.
 *
 * REOPENING IS ALLOWED, AND HAS TO BE
 *
 * A latch nobody can lift is a plugin somebody edits the database to get past.
 * Reopening is one deliberate action that says what it is for, and the
 * timestamp of the original cutover is kept either way, so "when did this site
 * stop being a projection" stays answerable.
 */
final class Cutover
{
    public const OPTION = 'turgee_lms_cutover_at';

    /** Kept when the latch is lifted, so the date is not lost. */
    public const HISTORY_OPTION = 'turgee_lms_cutover_history';

    /**
     * Whether this site now owns its own content.
     */
    public static function done(): bool
    {
        return self::at() !== '';
    }

    /**
     * When cutover happened, as a MySQL datetime, or '' if it has not.
     */
    public static function at(): string
    {
        $value = get_option(self::OPTION, '');

        return is_string($value) ? $value : '';
    }

    /**
     * Every cutover this site has had, oldest first.
     *
     * A list rather than one value, because reopening and closing again is a
     * thing somebody might do during a migration, and "it was closed, then it
     * was not, then it was" is more useful than the last date alone.
     *
     * @return string[]
     */
    public static function history(): array
    {
        $value = get_option(self::HISTORY_OPTION, []);

        return is_array($value) ? array_values(array_filter(array_map('strval', $value))) : [];
    }

    public static function close(): string
    {
        $now = current_time('mysql');

        update_option(self::OPTION, $now);

        $history   = self::history();
        $history[] = $now;

        update_option(self::HISTORY_OPTION, $history);

        return $now;
    }

    public static function reopen(): void
    {
        // The option is emptied, not deleted, and the history is untouched -
        // "this site was cut over on the 26th and somebody reopened it" is a
        // fact worth keeping.
        update_option(self::OPTION, '');
    }

    /**
     * Refuses an import that would rebuild something an editor now owns.
     *
     * @throws RuntimeException when this site has been cut over.
     */
    public static function guard(string $what): void
    {
        if (! self::done()) {
            return;
        }

        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
        throw new RuntimeException(sprintf(
            'Refusing to rebuild %s: this site was cut over from LearnDash on %s, so its '
                . 'courses, lessons and quizzes are edited here and not there. Re-importing would '
                . 'replace them with LearnDash\'s, which is a deletion rather than a refresh. '
                . 'Reopen the import from the LMS Tools page if that is genuinely what you want.',
            $what,
            self::at()
        ));
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
    }
}
