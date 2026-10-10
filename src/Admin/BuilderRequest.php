<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * What kind of request is saving this post.
 *
 * ONE LINE IN ITS OWN CLASS, AND IT EARNED THAT
 *
 * Both builders must ignore an autosave: WordPress fires save_post for one,
 * with no metabox fields in the request, and acting on it would empty a course
 * or a quiz on a timer.
 *
 * The check is `defined('DOING_AUTOSAVE') && DOING_AUTOSAVE`, and a constant
 * cannot be undefined. So a test that sets it poisons the rest of the PHP
 * process: CourseBuilderTest defined it, QuizBuilder was written afterwards,
 * and every quiz save in the full suite silently returned early. The file
 * carried a comment saying "no later test calls save()" - true when written,
 * false one commit later, which is what a comment guarding an invariant is
 * worth compared to a seam that makes the invariant unnecessary.
 *
 * The filter exists for that reason and no other. Production reads the
 * constant exactly as before.
 */
final class BuilderRequest
{
    public static function isAutosave(): bool
    {
        /**
         * Filters whether this request is an autosave.
         *
         * For tests. A constant cannot be unset, so the branch is otherwise
         * only reachable by poisoning the process for everything that follows.
         *
         * @param bool $isAutosave Whether WordPress is autosaving.
         */
        return (bool) apply_filters(
            'turgee_builder_is_autosave',
            defined('DOING_AUTOSAVE') && DOING_AUTOSAVE
        );
    }

    /**
     * The named fields of the current POST, unslashed and run through
     * sanitize_text_field() at every level, and nothing else from $_POST.
     *
     * Only for builder screens whose posted fields are all plain text, ids
     * and flags. Call it after the nonce and capability checks.
     *
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    public static function textFields(array $keys): array
    {
        $fields = [];

        foreach ($keys as $key) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers verify the nonce first
            if (isset($_POST[$key])) {
                // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by self::sanitizeText() on the next line
                $fields[$key] = self::sanitizeText(wp_unslash($_POST[$key]));
            }
        }

        return $fields;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function sanitizeText($value)
    {
        if (is_array($value)) {
            $clean = [];

            foreach ($value as $key => $item) {
                $clean[sanitize_key((string) $key)] = self::sanitizeText($item);
            }

            return $clean;
        }

        return is_scalar($value) ? sanitize_text_field((string) $value) : '';
    }
}
