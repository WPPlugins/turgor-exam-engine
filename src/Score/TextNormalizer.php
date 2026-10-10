<?php
declare(strict_types=1);

namespace Turgor\LMS\Score;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The one comparison rule every typed-text question type shares: decode
 * entities, trim, strip a stray NBSP, then lowercase unless the filter says
 * not to.
 *
 * EXTRACTED FROM ClozeTemplate, NOT INVENTED HERE. Read out of LearnDash's
 * own LDLMS_Cloze_Answer::get_student_answers() - html_entity_decode with
 * ENT_QUOTES, trim, then lowercase, and an EXACT match against the accepted
 * set, not a substring or a fuzzy one. FreeAnswer needs the identical rule,
 * and writing it a second time is exactly the duplication
 * QuestionTypes's own docblock already calls out as a recurring mistake in
 * this codebase - two definitions of "matches" that agree today and drift
 * the first time either is touched.
 */
final class TextNormalizer
{
    /** Return false to compare typed-text answers case-sensitively. */
    public const LOWERCASE_FILTER = 'turgee_cloze_answers_to_lowercase';

    public static function normalise(string $value): string
    {
        $value = trim(html_entity_decode($value, ENT_QUOTES));

        // A non-breaking space survives trim() because trim() only knows
        // about ASCII whitespace. A student typing an ordinary space would
        // then be marked wrong by an invisible character.
        $value = trim(str_replace("\xc2\xa0", ' ', $value));

        /**
         * Filters whether typed-text answers are compared case-insensitively.
         *
         * @param bool $lowercase Whether to lowercase before comparing.
         */
        if (! apply_filters(self::LOWERCASE_FILTER, true)) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::LOWERCASE_FILTER is 'turgee_cloze_answers_to_lowercase'
            return $value;
        }

        return function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
    }
}
