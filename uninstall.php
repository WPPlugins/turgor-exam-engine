<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * Removes the plugin's data only if the site owner switched on "Delete all
 * data when the plugin is deleted" in Settings; otherwise it does nothing.
 * See Schema\DataRemoval.
 *
 * @package TurgorExamEngine
 */

declare(strict_types=1);

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$turgeeAutoload = __DIR__ . '/vendor/autoload.php';

if (! file_exists($turgeeAutoload)) {
    return;
}

require_once $turgeeAutoload;

\Turgor\LMS\Schema\DataRemoval::uninstall();
