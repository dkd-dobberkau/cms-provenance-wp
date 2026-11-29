<?php

/**
 * WordPress test: what deleting the plugin removes. Needs a WordPress site
 * with the plugin active:
 *
 *   ddev wp eval-file tests/wordpress/uninstall.php
 *
 * Exits with 1 if a check fails. No strict_types: wp eval-file evaluates the file.
 * Works on copies of the tables under the prefix cpstest_, never on the site's
 * own data, and drops them again.
 */

// Test code ships inside the plugin directory: never run it over HTTP.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use CmsProvenance\WordPress\WordPress\Uninstall;

$failures = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failures): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok ? '' : ': ' . $detail) . "\n";
    $failures += $ok ? 0 : 1;
};

global $wpdb;
$prefix = 'cpstest_';
$tables = ['cps_documents', 'cps_signatures', 'options', 'postmeta', 'usermeta'];

/** Fresh empty copies of the tables, with one row of everything the plugin stores. */
$setUp = static function () use ($wpdb, $prefix, $tables): void {
    foreach ($tables as $table) {
        $wpdb->query("DROP TABLE IF EXISTS cpstest_$table");
        $wpdb->query("CREATE TABLE cpstest_$table LIKE {$wpdb->prefix}$table");
    }
    $wpdb->insert($prefix . 'cps_documents', ['post_id' => 1, 'document_uri' => 'urn:uuid:00000000-0000-4000-8000-000000000001', 'first_published_at' => '2026-01-01 00:00:00', 'last_substantive_at' => '2026-01-01 00:00:00']);
    foreach (['cms_provenance_schema_version', 'cms_provenance_activation_error', 'blogname'] as $option) {
        $wpdb->insert($prefix . 'options', ['option_name' => $option, 'option_value' => 'x', 'autoload' => 'off']);
    }
    foreach (['_cps_facts', '_cps_sources', '_cps_fact_id', '_cps_facts_text', '_cps_fact_problems', '_edit_lock'] as $key) {
        $wpdb->insert($prefix . 'postmeta', ['post_id' => 1, 'meta_key' => $key, 'meta_value' => 'x']);
    }
    foreach (['cps_author_uri', 'cps_external_identity', 'nickname'] as $key) {
        $wpdb->insert($prefix . 'usermeta', ['user_id' => 1, 'meta_key' => $key, 'meta_value' => 'x']);
    }
};
$exists = static fn (string $table): bool => $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $prefix . $table)) !== null;
$options = static fn (): array => $wpdb->get_col("SELECT option_name FROM {$prefix}options ORDER BY option_name");
$postMeta = static fn (): array => $wpdb->get_col("SELECT meta_key FROM {$prefix}postmeta ORDER BY meta_key");
$userMeta = static fn (): array => $wpdb->get_col("SELECT meta_key FROM {$prefix}usermeta ORDER BY meta_key");

try {
    // Default: the records stay, so that a reinstall keeps every document's id and first publication.
    $setUp();
    Uninstall::site(false, $prefix);
    Uninstall::network(false, $prefix . 'usermeta');
    $check('the signature cache is dropped', !$exists('cps_signatures'));
    $check('the documents table stays', $exists('cps_documents') && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$prefix}cps_documents") === 1);
    $check('the plugin options are removed, others stay', $options() === ['blogname'], implode(', ', $options()));
    $check('only the stored fact problems go from post meta', $postMeta() === ['_cps_fact_id', '_cps_facts', '_cps_facts_text', '_cps_sources', '_edit_lock'], implode(', ', $postMeta()));
    $check('author identities stay', $userMeta() === ['cps_author_uri', 'cps_external_identity', 'nickname'], implode(', ', $userMeta()));

    // CMS_PROVENANCE_DELETE_RECORDS_ON_UNINSTALL: everything the plugin stored goes.
    $setUp();
    // A persistent object cache would still hand out the deleted meta.
    wp_cache_set(1, ['_cps_facts' => ['x']], 'post_meta');
    wp_cache_set(1, ['cps_author_uri' => ['x']], 'user_meta');
    Uninstall::site(true, $prefix);
    Uninstall::network(true, $prefix . 'usermeta');
    $check('the post meta cache of affected posts is cleared', wp_cache_get(1, 'post_meta') === false);
    $check('the user meta cache of affected users is cleared', wp_cache_get(1, 'user_meta') === false);
    $check('with the constant, the documents table is dropped too', !$exists('cps_documents') && !$exists('cps_signatures'));
    $check('with the constant, all plugin post meta goes', $postMeta() === ['_edit_lock'], implode(', ', $postMeta()));
    $check('with the constant, the author identities go', $userMeta() === ['nickname'], implode(', ', $userMeta()));
} finally {
    wp_cache_delete(1, 'post_meta');
    wp_cache_delete(1, 'user_meta');
    foreach ($tables as $table) {
        $wpdb->query("DROP TABLE IF EXISTS cpstest_$table");
    }
}

$check('the site keeps its own tables', $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->prefix . 'cps_documents')) !== null);

exit($failures === 0 ? 0 : 1);
