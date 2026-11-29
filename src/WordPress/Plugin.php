<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\WordPress;

use CmsProvenance\WordPress\Canonicalization\CanonicalText;
use CmsProvenance\WordPress\Canonicalization\JsonCanonicalizer;
use CmsProvenance\WordPress\Signing\KeyStore;
use CmsProvenance\WordPress\Signing\PageSigner;
use CmsProvenance\WordPress\Signing\RecordSigner;

/**
 * Wires the framework-free core (Canonicalization, Signing) into WordPress.
 */
final class Plugin
{
    private static ?self $instance = null;

    private ?KeyStore $keyStore = null;
    private ?DocumentRepository $repository = null;
    private ?RecordBuilder $recordBuilder = null;
    private ?FactRepository $factRepository = null;
    private ?PageSigner $pageSigner = null;

    public static function boot(string $pluginFile): void
    {
        $plugin = self::instance();

        register_activation_hook($pluginFile, [$plugin, 'activate']);
        // Sites added to a network later get their tables as well.
        add_action('wp_initialize_site', static function (\WP_Site $site) use ($pluginFile): void {
            if (!function_exists('is_plugin_active_for_network')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            if (!is_plugin_active_for_network(plugin_basename($pluginFile))) {
                return;
            }
            switch_to_blog((int) $site->blog_id);
            Schema::install();
            restore_current_blog();
        }, 200);
        // Core drops only its own tables of a deleted site; the provenance tables go with them.
        add_filter('wpmu_drop_tables', static function (array $tables, int $siteId): array {
            global $wpdb;
            $prefix = $wpdb->get_blog_prefix($siteId);

            return [...$tables, $prefix . 'cps_documents', $prefix . 'cps_signatures'];
        }, 10, 2);
        add_action('init', static function () use ($pluginFile): void {
            load_plugin_textdomain('cms-provenance', false, dirname(plugin_basename($pluginFile)) . '/languages');
        }, 0);

        (new Lifecycle($plugin))->register();
        (new Renderer($plugin))->register();
        (new WellKnown($plugin))->register();
        (new Editor($plugin))->register();
        (new BlockEditor($plugin))->register();
        (new Health($plugin))->register();
        (new FactOutput($plugin))->register();
        Cli::register($plugin);
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * Network activation creates the tables of every site; the key directory is
     * shared, so the key is created once.
     */
    public function activate(bool $networkWide = false): void
    {
        if ($networkWide && is_multisite()) {
            foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
                switch_to_blog((int) $siteId);
                Schema::install();
                restore_current_blog();
            }
        } else {
            Schema::install();
        }
        try {
            if ($this->keyStore()->activeKey() === null) {
                $this->keyStore()->generate();
            }
        } catch (\Throwable $exception) {
            update_option('cms_provenance_activation_error', $exception->getMessage(), false);
        }
    }

    /**
     * Private keys belong outside the web root. Define CMS_PROVENANCE_KEY_DIR in
     * wp-config.php. The fallback inside wp-content is protected for Apache only.
     */
    public function keyStore(): KeyStore
    {
        if ($this->keyStore === null) {
            $directory = defined('CMS_PROVENANCE_KEY_DIR')
                ? (string) CMS_PROVENANCE_KEY_DIR
                : WP_CONTENT_DIR . '/cps-keys';
            $this->keyStore = new KeyStore($directory);
            $this->protectDefaultDirectory($directory);
        }

        return $this->keyStore;
    }

    public function repository(): DocumentRepository
    {
        return $this->repository ??= new DocumentRepository();
    }

    public function recordBuilder(): RecordBuilder
    {
        return $this->recordBuilder ??= new RecordBuilder($this->factRepository());
    }

    public function factRepository(): FactRepository
    {
        return $this->factRepository ??= new FactRepository();
    }

    public function pageSigner(): PageSigner
    {
        return $this->pageSigner ??= new PageSigner(
            new CanonicalText(),
            new RecordSigner(new CanonicalText(), new JsonCanonicalizer()),
            $this->keyStore()
        );
    }

    /** @return list<string> post types that carry provenance records */
    public function postTypes(): array
    {
        return array_values((array) apply_filters('cms_provenance_post_types', ['post', 'page']));
    }

    /**
     * Whether this site can claim L4: the Audit Endpoint lives at the host root
     * (RFC 8615), so only a site served from the root of its host lists its own
     * documents there. A site in a subdirectory (a subdirectory multisite site,
     * or WordPress installed below the root) claims L3 at most.
     */
    public function servesWellKnown(): bool
    {
        $path = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);

        return $path === '' || $path === '/';
    }

    /** Origin of the site. The well-known path lives at the host root (RFC 8615). */
    public function endpointBase(): string
    {
        $parts = wp_parse_url(home_url());
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return $origin . '/.well-known/content-provenance';
    }

    private function protectDefaultDirectory(string $directory): void
    {
        if (defined('CMS_PROVENANCE_KEY_DIR') || !is_dir($directory)) {
            return;
        }
        if (!is_file($directory . '/.htaccess')) {
            @file_put_contents($directory . '/.htaccess', "Require all denied\nDeny from all\n");
        }
        if (!is_file($directory . '/index.php')) {
            @file_put_contents($directory . '/index.php', "<?php // Silence is golden.\n");
        }
    }
}
