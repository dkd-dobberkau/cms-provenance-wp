<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\WordPress;

/**
 * Reads and writes the provenance tables. All timestamps are stored as UTC.
 */
final class DocumentRepository
{
    private function documents(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'cps_documents';
    }

    private function signatures(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'cps_signatures';
    }

    public function find(int $postId): ?object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->documents()} WHERE post_id = %d", $postId));

        return $row ?: null;
    }

    /**
     * Creates the record on first publication. The identifier and the first
     * publication time never change afterwards (Section 3.1).
     */
    public function ensure(\WP_Post $post): object
    {
        $existing = $this->find($post->ID);
        if ($existing !== null) {
            return $existing;
        }

        global $wpdb;
        $published = $this->validGmt($post->post_date_gmt) ?? gmdate('Y-m-d H:i:s');
        $row = [
            'post_id' => $post->ID,
            'document_uri' => 'urn:uuid:' . wp_generate_uuid4(),
            'first_published_at' => $published,
            'last_substantive_at' => $published,
        ];
        if ($wpdb->insert($this->documents(), $row) === false && !$this->tablesExist()) {
            // A site of a multisite network created before the plugin knew about it.
            Schema::install();
            $wpdb->insert($this->documents(), $row);
        }

        return $this->find($post->ID) ?? throw new \RuntimeException('Could not create provenance record for post ' . $post->ID);
    }

    private function tablesExist(): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($this->documents()))) === $this->documents();
    }

    /** Only a deliberate substantive save moves this (Story E-3). */
    public function touchSubstantive(int $postId): void
    {
        global $wpdb;
        $wpdb->update($this->documents(), ['last_substantive_at' => gmdate('Y-m-d H:i:s')], ['post_id' => $postId]);
    }

    /** "Confirm as still accurate": updates maintainedDate only, never the substantive revision. */
    public function confirmMaintained(int $postId): void
    {
        global $wpdb;
        $wpdb->update($this->documents(), ['maintained_at' => gmdate('Y-m-d H:i:s')], ['post_id' => $postId]);
    }

    public function signature(int $postId): ?object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->signatures()} WHERE post_id = %d", $postId));

        return $row ?: null;
    }

    public function saveSignature(int $postId, string $renderDigest, string $contentHash, string $keyId, string $recordJson): void
    {
        global $wpdb;
        $wpdb->replace($this->signatures(), [
            'post_id' => $postId,
            'render_digest' => $renderDigest,
            'content_hash' => $contentHash,
            'key_id' => $keyId,
            'record_json' => $recordJson,
            'signed_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /** A signature is only valid for the rendering it was made for. */
    public function invalidate(int $postId): void
    {
        global $wpdb;
        $wpdb->delete($this->signatures(), ['post_id' => $postId]);
    }

    /** After a theme or plugin change every rendering may differ. */
    public function invalidateAll(): void
    {
        global $wpdb;
        $wpdb->query("TRUNCATE TABLE {$this->signatures()}");
    }

    /**
     * Every site of the network, for changes that reach all of them: a plugin
     * (de)activated network-wide, an update. A site created before the plugin
     * knew about it has no table yet; that is not an error.
     */
    public function invalidateNetwork(): void
    {
        if (!is_multisite()) {
            $this->invalidateAll();

            return;
        }
        global $wpdb;
        $suppressed = $wpdb->suppress_errors(true);
        try {
            foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
                $wpdb->query('TRUNCATE TABLE ' . $wpdb->get_blog_prefix((int) $siteId) . 'cps_signatures');
            }
        } finally {
            $wpdb->suppress_errors($suppressed);
        }
    }

    /**
     * Published, public documents with their latest signed record, if any.
     *
     * @param list<string> $postTypes
     *
     * @return list<object>
     */
    public function listPublished(array $postTypes, int $page, int $pageSize): array
    {
        global $wpdb;
        [$where, $args] = $this->publishedWhere($postTypes);
        $args[] = $pageSize;
        $args[] = ($page - 1) * $pageSize;

        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT d.*, s.record_json FROM {$this->documents()} d
             INNER JOIN {$wpdb->posts} p ON p.ID = d.post_id
             LEFT JOIN {$this->signatures()} s ON s.post_id = d.post_id
             WHERE {$where} ORDER BY d.post_id ASC LIMIT %d OFFSET %d",
            ...$args
        ));
    }

    /**
     * @param list<string> $postTypes
     *
     * @return array{total: int, signed: int}
     */
    public function countPublished(array $postTypes): array
    {
        global $wpdb;
        [$where, $args] = $this->publishedWhere($postTypes);
        $row = $wpdb->get_row($wpdb->prepare(
            // lowest: the lowest level a signed Record claims (JSON_EXTRACT works in MySQL, MariaDB and SQLite).
            "SELECT COUNT(*) AS total, COUNT(s.post_id) AS signed, MIN(JSON_EXTRACT(s.record_json, '$.cpsConformance') + 0) AS lowest FROM {$this->documents()} d
             INNER JOIN {$wpdb->posts} p ON p.ID = d.post_id
             LEFT JOIN {$this->signatures()} s ON s.post_id = d.post_id
             WHERE {$where}",
            ...$args
        ));

        return [
            'total' => (int) ($row->total ?? 0),
            'signed' => (int) ($row->signed ?? 0),
            'lowest' => isset($row->lowest) ? (int) $row->lowest : null,
        ];
    }

    /**
     * @param list<string> $postTypes
     *
     * @return array{0: string, 1: list<string>}
     */
    private function publishedWhere(array $postTypes): array
    {
        $placeholders = implode(',', array_fill(0, count($postTypes), '%s'));

        return ["p.post_status = 'publish' AND p.post_password = '' AND p.post_type IN ({$placeholders})", array_values($postTypes)];
    }

    private function validGmt(string $value): ?string
    {
        return ($value !== '' && !str_starts_with($value, '0000')) ? $value : null;
    }
}
