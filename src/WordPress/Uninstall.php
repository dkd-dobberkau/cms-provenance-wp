<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\WordPress;

/**
 * What deleting the plugin removes (uninstall.php).
 *
 * By default only what can be rebuilt: the signature cache, the plugin's
 * options and the stored fact problems. The provenance records stay: a
 * document's identifier and first publication time must not change
 * (Section 3.1), and a reinstall would otherwise give every post a new
 * identity that no earlier verifier knows. Facts, sources and author
 * identities stay as editorial data.
 *
 * With CMS_PROVENANCE_DELETE_RECORDS_ON_UNINSTALL set to true everything the
 * plugin stored goes. The key directory is never touched: old signatures are
 * verified with it.
 */
final class Uninstall
{
    private const OPTIONS = ['cms_provenance_schema_version', 'cms_provenance_activation_error'];

    public static function deletesRecords(): bool
    {
        return defined('CMS_PROVENANCE_DELETE_RECORDS_ON_UNINSTALL') && CMS_PROVENANCE_DELETE_RECORDS_ON_UNINSTALL === true;
    }

    /** One site: its tables, options and post meta. $prefix defaults to the current site's. */
    public static function site(bool $deleteRecords, ?string $prefix = null): void
    {
        global $wpdb;
        $prefix ??= $wpdb->prefix;

        $wpdb->query("DROP TABLE IF EXISTS {$prefix}cps_signatures");
        foreach (self::OPTIONS as $option) {
            $wpdb->delete($prefix . 'options', ['option_name' => $option]);
            wp_cache_delete($option, 'options');
        }
        self::deleteMeta($prefix . 'postmeta', 'post_id', 'post_meta', FactRepository::PROBLEMS_META);

        if ($deleteRecords) {
            $wpdb->query("DROP TABLE IF EXISTS {$prefix}cps_documents");
            foreach ([FactRepository::FACTS_META, FactRepository::INDEX_META, FactRepository::TEXT_META, RecordBuilder::SOURCES_META] as $key) {
                self::deleteMeta($prefix . 'postmeta', 'post_id', 'post_meta', $key);
            }
        }
    }

    /** User meta is shared by all sites of a network: once per uninstall. */
    public static function network(bool $deleteRecords, ?string $userMetaTable = null): void
    {
        if (!$deleteRecords) {
            return;
        }
        global $wpdb;
        foreach ([RecordBuilder::AUTHOR_URI_META, RecordBuilder::IDENTITY_META] as $key) {
            self::deleteMeta($userMetaTable ?? $wpdb->usermeta, 'user_id', 'user_meta', $key);
        }
    }

    /**
     * Deletes one meta key from every object, as delete_metadata(..., true)
     * does, but for a given table (the tests use copies). The meta cache of
     * each affected object is cleared: with a persistent object cache the
     * deleted values would otherwise still be read.
     */
    private static function deleteMeta(string $table, string $idColumn, string $cacheGroup, string $key): void
    {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT {$idColumn} FROM {$table} WHERE meta_key = %s", $key));
        $wpdb->delete($table, ['meta_key' => $key]);
        foreach ($ids as $id) {
            wp_cache_delete((int) $id, $cacheGroup);
        }
    }
}
