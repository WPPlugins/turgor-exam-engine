<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use RuntimeException;
use Turgor\LMS\Schema\Tables;

/**
 * Writing a passage: a reading text that several questions share.
 *
 * A passage is named, and the name is its identity, the same way a category is
 * (see QuestionCategoryWriter): an editor types the title of the passage to use
 * and the text it holds. Typing a title that exists attaches the question to
 * that passage; a new title makes one.
 *
 * Text typed against an existing title REPLACES that passage's text, for every
 * question that uses it, because that is what editing a shared passage means.
 * Left blank, the existing text is kept, so adding a second question to a
 * passage never needs the text pasted again.
 */
final class QuestionPassage
{
    public const MAX_TITLE = 191;

    /**
     * The id for this passage, or null when no title was given.
     *
     * @throws RuntimeException if a new passage has no text, or the write fails.
     */
    public static function resolve(string $title, string $body): ?int
    {
        global $wpdb;

        $title = mb_substr(trim($title), 0, self::MAX_TITLE);

        if ($title === '') {
            return null;
        }

        $hasBody = QuestionWriter::hasContent($body);
        $row     = $wpdb->get_row($wpdb->prepare(
            'SELECT id FROM %i WHERE title = %s',
            Tables::passages(),
            $title
        ));

        if ($row !== null) {
            if ($hasBody && $wpdb->update(Tables::passages(), ['body' => $body], ['id' => (int) $row->id]) === false) {
                throw new RuntimeException('Could not save the passage.');
            }

            return (int) $row->id;
        }

        if (! $hasBody) {
            throw new RuntimeException('A new passage needs its text.');
        }

        if ($wpdb->insert(Tables::passages(), ['title' => $title, 'body' => $body]) === false) {
            throw new RuntimeException('Could not save the passage.');
        }

        return (int) $wpdb->insert_id;
    }
}
