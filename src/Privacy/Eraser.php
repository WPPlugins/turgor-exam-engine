<?php
declare(strict_types=1);

namespace Turgor\LMS\Privacy;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Tools > Erase Personal Data, and the same erase when a user is deleted.
 *
 * WHAT GOES: attempts (with their answers and section rows), course progress,
 * enrollment, the progress cache, time on lessons, ratings and reports.
 *
 * WHAT STAYS: entitlements and the Google Play purchase log. They are the
 * site's record that a payment bought access; tax and refund rules usually
 * oblige the owner to keep them. WordPress's convention is to say so, which
 * is what items_retained and the message are for.
 *
 * PAGING: attempts are removed PER_PAGE at a time so a student with thousands
 * does not time out one request. Each call removes the next batch of what is
 * still there (the page number is not an offset, because rows are being
 * deleted underneath it), and reports done once none are left.
 */
final class Eraser
{
    public const PER_PAGE = 20;

    /**
     * @return array{items_removed:bool, items_retained:bool, messages:list<string>, done:bool}
     */
    public static function erase(string $email, int $page = 1): array
    {
        $user = get_user_by('email', $email);

        if (! $user instanceof \WP_User) {
            return ['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true];
        }

        return self::eraseUser((int) $user->ID, true);
    }

    /**
     * One batch of erasing for a user ID.
     *
     * @return array{items_removed:bool, items_retained:bool, messages:list<string>, done:bool}
     */
    public static function eraseUser(int $userId, bool $smallTables): array
    {
        global $wpdb;

        $removed = 0;

        // Small tables go on the first call that finds them; later calls find none.
        if ($smallTables) {
            foreach ([Tables::progress(), Tables::enrollment(), Tables::progressCache(), Tables::timeLog(), Tables::ratings(), Tables::contentReports(), Tables::assignmentSubmissions()] as $table) {
                $removed += (int) $wpdb->delete($table, ['user_id' => $userId], ['%d']);
            }
        }

        $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            'SELECT id FROM %i WHERE user_id = %d ORDER BY id ASC LIMIT %d',
            Tables::attempts(),
            $userId,
            self::PER_PAGE
        )));

        if ($ids !== []) {
            $holders = implode(',', array_fill(0, count($ids), '%d'));

            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $holders is only a run of %d placeholders
            $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE attempt_id IN ({$holders})", Tables::attemptAnswers(), ...$ids));
            $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE attempt_id IN ({$holders})", Tables::attemptSections(), ...$ids));
            $removed += (int) $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE id IN ({$holders})", Tables::attempts(), ...$ids));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        }

        $retained = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE user_id = %d', Tables::entitlements(), $userId))
            + (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE user_id = %d', Tables::playPurchaseLog(), $userId));

        $messages = [];
        if ($retained > 0) {
            $messages[] = __('Records of purchases and the course access they granted were kept, because they are the site\'s payment records.', 'turgor-exam-engine');
        }

        return [
            'items_removed'  => $removed > 0,
            'items_retained' => $retained > 0,
            'messages'       => $messages,
            'done'           => count($ids) < self::PER_PAGE,
        ];
    }

    /** `deleted_user`: erase everything erasable for the account just removed. */
    public static function onUserDeleted(int $userId): void
    {
        do {
            $result = self::eraseUser($userId, true);
        } while (! $result['done']);
    }
}
