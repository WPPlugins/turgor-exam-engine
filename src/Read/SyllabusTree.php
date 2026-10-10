<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * A course's ordered items (StructureReader::courseItems) as a tree:
 * sections holding topics holding lessons and quizzes.
 *
 * One shape for every reader - the course page draws it, the app's outline
 * endpoint sends it - so the website and the app cannot disagree about
 * where anything sits.
 */
final class SyllabusTree
{
    /**
     * The flat, ordered item list folded into the course's real shape:
     * sections holding topics holding lessons and quizzes, with lessons and
     * quizzes also allowed directly in a section or in the course.
     *
     * Each section and topic appears ONCE, as a heading with its contents
     * under it - not a "Section › Topic" heading repeated for every group,
     * which read as several unrelated sections. Items in no section or topic
     * sit in the course itself, unheaded; a course with no sections at all
     * keeps its single "Course Content" heading.
     *
     * @param array<int, array{type:string, id:int, title:string, section:string, topic:string}> $items
     * @return list<array<string, mixed>>
     */
    public static function nest(array $items): array
    {
        $root    = [];
        $section = null; // index into $root of the open section
        $topic   = null; // [container, index] of the open topic
        $current = ['section' => null, 'topic' => null];

        $structured = false;

        foreach ($items as $item) {
            if ($item['section'] !== '' || $item['topic'] !== '') {
                $structured = true;
            }
        }

        if (! $structured) {
            return [[
                'kind'  => 'section',
                'title' => __('Course Content', 'turgor-exam-engine'),
                'items' => array_map(static fn (array $item): array => ['kind' => 'item'] + $item, $items),
            ]];
        }

        foreach ($items as $item) {
            if ($item['section'] !== $current['section']) {
                $current = ['section' => $item['section'], 'topic' => null];
                $topic   = null;
                $section = null;

                if ($item['section'] !== '') {
                    $root[]  = ['kind' => 'section', 'title' => $item['section'], 'items' => []];
                    $section = array_key_last($root);
                }
            }

            if ($item['topic'] !== $current['topic']) {
                $current['topic'] = $item['topic'];
                $topic            = null;

                if ($item['topic'] !== '') {
                    $node = ['kind' => 'topic', 'title' => $item['topic'], 'items' => []];

                    if ($section !== null) {
                        $root[$section]['items'][] = $node;
                        $topic = ['section', array_key_last($root[$section]['items'])];
                    } else {
                        $root[] = $node;
                        $topic  = ['root', array_key_last($root)];
                    }
                }
            }

            $leaf = ['kind' => 'item'] + $item;

            if ($topic !== null && $topic[0] === 'section') {
                $root[$section]['items'][$topic[1]]['items'][] = $leaf;
            } elseif ($topic !== null) {
                $root[$topic[1]]['items'][] = $leaf;
            } elseif ($section !== null) {
                $root[$section]['items'][] = $leaf;
            } else {
                $root[] = $leaf;
            }
        }

        return $root;
    }
}
