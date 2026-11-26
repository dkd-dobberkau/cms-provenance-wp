<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\WordPress;

/**
 * Database tables. Provenance data is deliberately not post meta: post meta is
 * easy to overwrite and is copied around by import/export tools. The document
 * table is the record of first publication and substantive revisions; the
 * signature table is a cache of the latest signed rendering and can be rebuilt
 * at any time.
 */
final class Schema
{
    public const VERSION = '1';

    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();
        $documents = $wpdb->prefix . 'cps_documents';
        $signatures = $wpdb->prefix . 'cps_signatures';

        dbDelta("CREATE TABLE {$documents} (
            post_id bigint(20) unsigned NOT NULL,
            document_uri varchar(64) NOT NULL,
            first_published_at datetime NOT NULL,
            last_substantive_at datetime NOT NULL,
            maintained_at datetime DEFAULT NULL,
            PRIMARY KEY  (post_id),
            UNIQUE KEY document_uri (document_uri)
        ) {$charset};");

        dbDelta("CREATE TABLE {$signatures} (
            post_id bigint(20) unsigned NOT NULL,
            render_digest char(64) NOT NULL,
            content_hash varchar(71) NOT NULL,
            key_id varchar(64) NOT NULL,
            record_json longtext NOT NULL,
            signed_at datetime NOT NULL,
            PRIMARY KEY  (post_id)
        ) {$charset};");

        update_option('cms_provenance_schema_version', self::VERSION, false);
    }
}
