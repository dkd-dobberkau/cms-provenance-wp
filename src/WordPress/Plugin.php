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
    private ?PageSigner $pageSigner = null;

    public static function boot(string $pluginFile): void
    {
        $plugin = self::instance();

        register_activation_hook($pluginFile, [$plugin, 'activate']);

        (new Lifecycle($plugin))->register();
        (new Renderer($plugin))->register();
        (new WellKnown($plugin))->register();
        (new Editor($plugin))->register();
        Cli::register($plugin);

        add_action('admin_notices', [$plugin, 'adminNotices']);
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public function activate(): void
    {
        Schema::install();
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
        return $this->recordBuilder ??= new RecordBuilder();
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

    /** Origin of the site. The well-known path lives at the host root (RFC 8615). */
    public function endpointBase(): string
    {
        $parts = wp_parse_url(home_url());
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return $origin . '/.well-known/content-provenance';
    }

    public function adminNotices(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $error = get_option('cms_provenance_activation_error');
        if (is_string($error) && $error !== '') {
            echo '<div class="notice notice-error"><p>' . esc_html('CMS Provenance could not create a signing key: ' . $error) . '</p></div>';
        }
        if (!defined('CMS_PROVENANCE_KEY_DIR') && str_starts_with(WP_CONTENT_DIR, ABSPATH)) {
            echo '<div class="notice notice-warning"><p>'
                . esc_html__('CMS Provenance keeps its signing keys inside wp-content. Only Apache honours the protection file there. Define CMS_PROVENANCE_KEY_DIR in wp-config.php with a directory outside the web root.', 'cms-provenance')
                . '</p></div>';
        }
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
