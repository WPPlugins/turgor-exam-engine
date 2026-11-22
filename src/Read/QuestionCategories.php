<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * The category list, for the Question Studio's autocomplete and the picker's
 * badges - the read half of QuestionCategoryWriter.
 */
final class QuestionCategories
{
    /**
     * Every category that exists, id => name, alphabetical - what the
     * Studio's <datalist> offers so an editor reusing "Cell Biology"
     * sees it rather than typing a near-duplicate.
     *
     * @return array<int, string>
     */
    public static function all(): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results(
            $wpdb->prepare('SELECT id, name FROM %i ORDER BY name ASC', Tables::questionCategories())
        );

        $names = [];

        foreach ($rows as $row) {
            $names[(int) $row->id] = (string) $row->name;
        }

        return $names;
    }

    /**
     * One category's name, or '' if the id is 0, null, or no longer exists -
     * a question's category_id can outlive the row it pointed to if
     * something else in this schema ever prunes turgee_question_categories
     * (nothing does today), and '' is what every other lookup-miss in this
     * codebase returns rather than throwing.
     */
    public static function name(?int $categoryId): string
    {
        if ($categoryId === null || $categoryId <= 0) {
            return '';
        }

        global $wpdb;

        return (string) ($wpdb->get_var($wpdb->prepare(
            'SELECT name FROM %i WHERE id = %d',
            Tables::questionCategories(),
            $categoryId
        )) ?? '');
    }
}
