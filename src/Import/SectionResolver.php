<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Converts LearnDash's positional section headings into real containment.
 *
 * LearnDash stores sections as {ID, post_title, order, type} where `order` is a
 * splice index into the flat lesson list. Splices are applied in stored order,
 * each against the already-mutated array. We reproduce that exactly, then walk
 * the resulting sequence: a heading opens a section, and every lesson after it
 * belongs to that section until the next heading. Lessons appearing before any
 * heading are loose (section_ld_id === null).
 */
final class SectionResolver
{
    /**
     * @param int[] $lessonIds Ordered lesson post IDs.
     * @return array{
     *   sections: list<array{ld_id:int, title:string, position:int}>,
     *   placements: list<array{item_type:string, item_id:int, section_ld_id:int|null, position:int}>
     * }
     */
    public static function resolve(array $lessonIds, string $sectionsJson): array
    {
        $items = array_values(array_map('intval', $lessonIds));

        foreach (self::parseSections($sectionsJson) as $section) {
            $offset = min($section['order'], count($items));
            array_splice($items, $offset, 0, [$section]);
        }

        $sections       = [];
        $placements     = [];
        $topPosition    = 0;
        $currentSection = null;
        $inner          = 0;

        foreach ($items as $item) {
            if (is_array($item)) {
                $sections[] = [
                    'ld_id'    => $item['ID'],
                    'title'    => $item['post_title'],
                    'position' => $topPosition++,
                ];
                $currentSection = $item['ID'];
                $inner          = 0;
                continue;
            }

            $placements[] = [
                'item_type'     => 'lesson',
                'item_id'       => $item,
                'section_ld_id' => $currentSection,
                'position'      => $currentSection === null ? $topPosition++ : $inner++,
            ];
        }

        return ['sections' => $sections, 'placements' => $placements];
    }

    /**
     * @return list<array{ID:int, post_title:string, order:int}>
     */
    private static function parseSections(string $json): array
    {
        if (trim($json) === '') {
            return [];
        }

        $decoded = json_decode($json, true);
        if (! is_array($decoded)) {
            return [];
        }

        $out  = [];
        $seen = [];
        foreach ($decoded as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $id    = isset($entry['ID']) ? (int) $entry['ID'] : 0;
            $title = isset($entry['post_title']) ? (string) $entry['post_title'] : '';
            if ($id <= 0 || $title === '' || ! isset($entry['order'])) {
                continue;
            }
            if (isset($seen[$id])) {
                // Duplicate section ID: corrupt or hand-edited data. LearnDash's
                // own builder cannot produce this. Keep the first occurrence and
                // drop the rest, otherwise the inner lesson-position counter would
                // reset mid-section and produce colliding positions.
                continue;
            }
            $seen[$id] = true;
            $out[]     = ['ID' => $id, 'post_title' => $title, 'order' => max(0, (int) $entry['order'])];
        }

        return $out;
    }
}
