<?php
/**
 * Plugin Name:       CMS Provenance
 * Plugin URI:        https://cms-provenance.org
 * Description:       Verifiable provenance for WordPress content: provenance records, Ed25519 signatures and a well-known audit endpoint, following the Content Provenance Specification (draft 0.4).
 * Version:           0.2.0-dev
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cms-provenance
 * Domain Path:       /languages
 * Update URI:        false
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

define('CMS_PROVENANCE_VERSION', '0.2.0-dev');
define('CMS_PROVENANCE_FILE', __FILE__);

if (!is_file(__DIR__ . '/vendor/autoload.php')) {
    add_action('admin_notices', static function (): void {
        echo '<div class="notice notice-error"><p>CMS Provenance: dependencies are missing. Run <code>composer install --no-dev</code> in the plugin directory.</p></div>';
    });

    return;
}

require __DIR__ . '/vendor/autoload.php';

\CmsProvenance\WordPress\WordPress\Plugin::boot(__FILE__);
