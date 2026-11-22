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

        // A title saved before plain text stopped going through wp_kses_post()
        // holds "&amp;" for an "&", and the old form posts it back as "&".
        // Use that passage rather than make a second one with the same title.
        if ($row === null && strpos($title, '&') !== false) {
            $row = $wpdb->get_row($wpdb->prepare(
                'SELECT id FROM %i WHERE title = %s',
                Tables::passages(),
                wp_kses_post($title)
            ));
        }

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

    /**
     * What stops this passage being saved, by field: `title` or `text`.
     * $exceptId is the passage being changed, which may keep its own title.
     *
     * @return list<array{field:string, message:string}>
     */
    public static function problems(string $title, string $body, ?int $exceptId = null): array
    {
        global $wpdb;

        $problems = [];
        $title    = mb_substr(trim($title), 0, self::MAX_TITLE);

        if ($title === '') {
            $problems[] = ['field' => 'title', 'message' => __('Give the passage a title.', 'turgor-exam-engine')];
        } else {
            $owner = $wpdb->get_var($wpdb->prepare(
                'SELECT id FROM %i WHERE title = %s',
                Tables::passages(),
                $title
            ));

            // A title saved before plain text stopped going through
            // wp_kses_post() holds "&amp;"; it is the same title (see resolve()).
            if ($owner === null && strpos($title, '&') !== false) {
                $owner = $wpdb->get_var($wpdb->prepare(
                    'SELECT id FROM %i WHERE title = %s',
                    Tables::passages(),
                    wp_kses_post($title)
                ));
            }

            if ($owner !== null && (int) $owner !== (int) $exceptId) {
                $problems[] = ['field' => 'title', 'message' => __('Another passage already has this title.', 'turgor-exam-engine')];
            }
        }

        if (! QuestionWriter::hasContent($body)) {
            $problems[] = ['field' => 'text', 'message' => __('Write the passage text.', 'turgor-exam-engine')];
        }

        return $problems;
    }

    /** @throws RuntimeException when the write fails. */
    public static function create(string $title, string $body): int
    {
        global $wpdb;

        if ($wpdb->insert(Tables::passages(), ['title' => mb_substr(trim($title), 0, self::MAX_TITLE), 'body' => $body]) === false) {
            throw new RuntimeException(esc_html__('Could not save the passage.', 'turgor-exam-engine'));
        }

        return (int) $wpdb->insert_id;
    }

    /** @throws RuntimeException when the write fails. */
    public static function update(int $passageId, string $title, string $body): void
    {
        global $wpdb;

        $saved = $wpdb->update(
            Tables::passages(),
            ['title' => mb_substr(trim($title), 0, self::MAX_TITLE), 'body' => $body],
            ['id' => $passageId]
        );

        if ($saved === false) {
            throw new RuntimeException(esc_html__('Could not save the passage.', 'turgor-exam-engine'));
        }
    }
}
