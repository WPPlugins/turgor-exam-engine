<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Turning a category NAME into the id every writer actually stores.
 *
 * A NAME, NOT A NUMBER, IS THE IDENTITY
 *
 * LearnDash's own pro_quiz_category has an id too, and the first version of
 * this feature copied it straight into turgee_questions.category_id - which
 * worked only for as long as LearnDash's category table was still there to
 * look a name up in. This site has already deactivated LearnDash on
 * staging; a raw foreign id with nothing local to resolve it against is not
 * a category any more, it is a number. So the identity this plugin owns is
 * the NAME - "Cell Biology" means the same thing whoever asks for it - and
 * an id in turgee_question_categories exists only because every other table in
 * this schema points at things by bigint id, not because the name needed
 * one.
 *
 * ONE ROW PER NAME, MADE ON FIRST USE
 *
 * There is no admin screen for pre-declaring categories, on purpose - the
 * Question Studio's category field and the LearnDash importer are the only two
 * writers, and both already know the name they want; a separate "create a
 * category first" step would be a second place to keep the same list in
 * sync. getOrCreate() is idempotent and safe under a race: two requests
 * creating "Cell Biology" for the first time at once both get the same row
 * back, via INSERT ... ON DUPLICATE KEY UPDATE against the UNIQUE key on
 * name, rather than one of them throwing a duplicate-key error.
 */
final class QuestionCategoryWriter
{
    public const MAX_NAME = 191;

    /**
     * The id for this category name, creating the row if nothing matches
     * yet. Matching is exact after trimming, EXCEPT for case: the UNIQUE
     * key on `name` inherits this table's collation, the same
     * case-insensitive default every other unique text column in this
     * schema uses - so "Cell Biology" and "cell biology" collide at the
     * database and this method has no way to disagree with it. Nothing
     * here title-cases or slugifies a name typed by an editor; the
     * collision is MySQL's doing, not this method's.
     *
     * @throws \RuntimeException if $name is blank, or the write fails.
     */
    public static function getOrCreate(string $name): int
    {
        global $wpdb;

        $name = trim($name);

        if ($name === '') {
            throw new \RuntimeException('A category name is required.');
        }

        if (mb_strlen($name) > self::MAX_NAME) {
            $name = mb_substr($name, 0, self::MAX_NAME);
        }

        // Rows saved before plain text stopped going through wp_kses_post()
        // hold "&amp;" where the name has an "&"; the old form posts them back
        // as a bare "&". Reuse such a row rather than add a near-duplicate.
        // The exact name still wins, so a site that has both keeps using the
        // plain one.
        if (strpos($name, '&') !== false) {
            $exact = $wpdb->get_var($wpdb->prepare(
                'SELECT id FROM %i WHERE name = %s',
                Tables::questionCategories(),
                $name
            ));

            if ($exact === null) {
                $legacy = $wpdb->get_var($wpdb->prepare(
                    'SELECT id FROM %i WHERE name = %s',
                    Tables::questionCategories(),
                    wp_kses_post($name)
                ));

                if ($legacy !== null) {
                    return (int) $legacy;
                }
            }
        }

        $result = $wpdb->query($wpdb->prepare(
            'INSERT INTO %i (name) VALUES (%s)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)',
            Tables::questionCategories(),
            $name
        ));

        if ($result === false) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new \RuntimeException('Could not save the category: ' . $wpdb->last_error);
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return (int) $wpdb->insert_id;
    }
}
