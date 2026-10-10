<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Reads PHP-serialized data LearnDash stored (answer data, attempt answers).
 *
 * Never builds objects: allowed_classes is false, so a stored object comes
 * back as __PHP_Incomplete_Class and nothing's constructor or destructor runs.
 *
 * A malformed blob is data, not a programming error - the callers report it
 * as a skipped question or a raw answer - so its parse warning is caught here
 * rather than written to every import's error log.
 */
final class SerializedData
{
    /**
     * @return mixed The parsed value, or false when the blob is not valid.
     */
    public static function parse(string $blob)
    {
        if (! is_serialized($blob)) {
            return false;
        }

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- scoped to this one call and restored straight after
        set_error_handler(static fn (): bool => true);

        try {
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- LearnDash's own storage format; no classes are ever instantiated
            return unserialize(trim($blob), ['allowed_classes' => false]);
        } finally {
            restore_error_handler();
        }
    }
}
