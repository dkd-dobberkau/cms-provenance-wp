<?php

/**
 * Runs when the plugin is deleted in wp-admin. What goes and what stays:
 * see CmsProvenance\WordPress\WordPress\Uninstall and the README.
 */

declare(strict_types=1);

use CmsProvenance\WordPress\WordPress\Uninstall;

if (!defined('WP_UNINSTALL_PLUGIN') || !is_file(__DIR__ . '/vendor/autoload.php')) {
    exit;
}

require __DIR__ . '/vendor/autoload.php';

$deleteRecords = Uninstall::deletesRecords();

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
        switch_to_blog((int) $siteId);
        Uninstall::site($deleteRecords);
        restore_current_blog();
    }
} else {
    Uninstall::site($deleteRecords);
}
Uninstall::network($deleteRecords);
