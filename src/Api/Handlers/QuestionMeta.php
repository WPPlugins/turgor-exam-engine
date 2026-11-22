<?php
declare(strict_types=1);

namespace Turgor\LMS\Api\Handlers;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Admin\QuestionDraft;
use Turgor\LMS\Admin\QuestionForm;
use Turgor\LMS\Read\QuestionCategories;
use Turgor\LMS\Read\QuestionSearch;
use Turgor\LMS\Render\ProUpsell;
use Turgor\LMS\Write\QuestionWriter;
use WP_REST_Response;

/** What Question Studio's dropdowns and suggestions offer. */
final class QuestionMeta
{
    public static function handle(): WP_REST_Response
    {
        $types = array_merge(['single', QuestionDraft::TRUE_FALSE], array_slice(QuestionWriter::CREATABLE, 1));

        $categories = [];

        foreach (QuestionCategories::all() as $id => $name) {
            $categories[] = ['id' => $id, 'name' => $name];
        }

        return new WP_REST_Response([
            'types'           => array_map(static fn (string $type): array => [
                'value'       => $type,
                'label'       => QuestionForm::shortTypeName($type),
                'description' => QuestionForm::typeName($type),
            ], $types),
            'categories'      => $categories,
            'difficulties'    => array_map(static fn (string $difficulty): array => [
                'value' => $difficulty,
                'label' => QuestionForm::difficultyName($difficulty),
            ], QuestionWriter::DIFFICULTIES),
            'pro_active'      => ProUpsell::proActive(),
            'second_language' => QuestionSearch::anyTranslated(),
        ] + QuestionSearch::topics());
    }
}
