<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The shared nonce domain for the setup forms on ImportPage (protecting
 * edits after an import, and the Play Billing settings Turgor Exam Engine
 * Pro adds there). ImportPage verifies against this same string.
 *
 * It used to also render a per-route table for switching API routes over
 * from an older API one at a time. Every route is now always served (see
 * Api\Routes), so there is nothing left to switch.
 */
final class SetupPage
{
    public const NONCE_ACTION = 'turgee_lms_setup';
}
