<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\WordPress;

/**
 * WP-CLI commands: wp cps keys|backfill|sign-all.
 */
final class Cli
{
    public function __construct(private readonly Plugin $plugin)
    {
    }

    public static function register(Plugin $plugin): void
    {
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('cps', new self($plugin));
        }
    }

    /**
     * Manage Site Keys.
     *
     * ## OPTIONS
     *
     * <action>
     * : generate (first key), rotate (retire the active key and create a new one) or list.
     *
     * ## EXAMPLES
     *
     *     wp cps keys generate
     *     wp cps keys rotate
     *     wp cps keys list
     *
     * @param list<string> $args
     */
    public function keys(array $args): void
    {
        $store = $this->plugin->keyStore();
        switch ($args[0] ?? '') {
            case 'generate':
                $key = $store->generate();
                \WP_CLI::success('Created key ' . $key->keyId . ' in ' . $store->directory() . '. Back this directory up.');
                break;
            case 'rotate':
                $key = $store->rotate();
                $this->plugin->repository()->invalidateAll();
                \WP_CLI::success('Retired the previous key and created ' . $key->keyId . '. Run "wp cps sign-all" to sign pages with it.');
                break;
            case 'list':
                \WP_CLI\Utils\format_items(
                    'table',
                    array_map(static fn ($key): array => [
                        'keyId' => $key->keyId,
                        'createdAt' => $key->createdAt,
                        'retiredAt' => $key->retiredAt ?? '-',
                    ], $store->all()),
                    ['keyId', 'createdAt', 'retiredAt']
                );
                break;
            default:
                \WP_CLI::error('Usage: wp cps keys <generate|rotate|list>');
        }
    }

    /**
     * Create provenance records for published content that has none.
     *
     * The first publication time is the post date. The last substantive revision
     * starts at the last modification time, the best information that exists.
     * Authors and sources are not guessed.
     *
     * ## OPTIONS
     *
     * [--dry-run]
     * : Report what would be created.
     *
     * @param list<string>          $args
     * @param array<string, string> $assoc
     */
    public function backfill(array $args, array $assoc): void
    {
        global $wpdb;
        $dryRun = isset($assoc['dry-run']);
        $repository = $this->plugin->repository();
        $created = 0;

        foreach ($this->plugin->postTypes() as $postType) {
            $ids = get_posts(['post_type' => $postType, 'post_status' => 'publish', 'posts_per_page' => -1, 'fields' => 'ids', 'has_password' => false]);
            foreach ($ids as $id) {
                if ($repository->find((int) $id) !== null) {
                    continue;
                }
                $created++;
                if ($dryRun) {
                    \WP_CLI::line('Would create record for #' . $id);
                    continue;
                }
                $post = get_post((int) $id);
                $document = $repository->ensure($post);
                if (!empty($post->post_modified_gmt) && !str_starts_with($post->post_modified_gmt, '0000')) {
                    $wpdb->update($wpdb->prefix . 'cps_documents', ['last_substantive_at' => $post->post_modified_gmt], ['post_id' => $document->post_id]);
                }
                $this->plugin->recordBuilder()->authorUri((int) $post->post_author);
            }
        }

        \WP_CLI::success(($dryRun ? 'Would create ' : 'Created ') . $created . ' record(s).');
    }

    /**
     * Fetch every published document anonymously so that each is rendered and signed.
     *
     * A signature binds to the rendered page, so a page is only signed once it
     * has been rendered for an anonymous visitor with the current key.
     *
     * ## OPTIONS
     *
     * [--insecure]
     * : Do not verify TLS certificates (local development).
     *
     * @subcommand sign-all
     *
     * @param list<string>          $args
     * @param array<string, string> $assoc
     */
    public function sign_all(array $args, array $assoc): void
    {
        $repository = $this->plugin->repository();
        $total = $repository->countPublished($this->plugin->postTypes())['total'];
        $signed = 0;
        $failed = 0;

        foreach ($repository->listPublished($this->plugin->postTypes(), 1, max(1, $total)) as $row) {
            $url = get_permalink((int) $row->post_id);
            $response = wp_remote_get($url, [
                'timeout' => 30,
                'redirection' => 3,
                'sslverify' => !isset($assoc['insecure']),
                'headers' => ['Cache-Control' => 'no-cache'],
            ]);
            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
                $failed++;
                \WP_CLI::warning('Could not fetch ' . $url);
                continue;
            }
            if ($repository->signature((int) $row->post_id) !== null) {
                $signed++;
            } else {
                $failed++;
                \WP_CLI::warning('Rendered but not signed (page cache in front, or no active key): ' . $url);
            }
        }

        \WP_CLI::success("$signed of $total documents signed.");
        if ($failed > 0) {
            \WP_CLI::halt(1);
        }
    }
}
