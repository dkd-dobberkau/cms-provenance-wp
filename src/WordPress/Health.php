<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\WordPress;

/**
 * Checks that decide whether pages actually get signed.
 *
 * Without a usable key the Renderer still serves every page, with an unsigned
 * record (L2), and nothing tells anyone. These checks make that visible in
 * Site Health, as an admin notice and in `wp cps check`.
 */
final class Health
{
    public const CRITICAL = 'critical';
    public const RECOMMENDED = 'recommended';
    public const GOOD = 'good';

    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function register(): void
    {
        add_filter('site_status_tests', [$this, 'addSiteHealthTests']);
        add_action('admin_notices', [$this, 'adminNotices']);
    }

    /**
     * @return array{status: string, label: string, description: string}
     */
    public function signingKey(): array
    {
        $keyStore = $this->plugin->keyStore();
        $directory = $keyStore->directory();
        $where = defined('CMS_PROVENANCE_KEY_DIR')
            ? sprintf(__('CMS_PROVENANCE_KEY_DIR points to %s.', 'cms-provenance'), $directory)
            : sprintf(__('CMS_PROVENANCE_KEY_DIR is not defined, so the plugin looks in %s.', 'cms-provenance'), $directory);

        try {
            $key = $keyStore->activeKey();
        } catch (\Throwable $exception) {
            return $this->result(self::CRITICAL, __('The signing keys cannot be read', 'cms-provenance'), $exception->getMessage() . ' ' . $where);
        }

        if ($key === null) {
            return $this->result(
                self::CRITICAL,
                __('No active signing key: pages are served unsigned', 'cms-provenance'),
                __('Every page still carries a provenance record, but without a signature it reaches only level L2.', 'cms-provenance') . ' ' . $where
                    . ' ' . __('Restore the key directory from a backup, or create a key with "wp cps keys generate".', 'cms-provenance')
            );
        }

        try {
            $secret = $keyStore->secretKey($key->keyId);
            $matches = hash_equals($key->publicKey, sodium_crypto_sign_publickey_from_secretkey($secret));
            sodium_memzero($secret);
        } catch (\Throwable $exception) {
            return $this->result(
                self::CRITICAL,
                __('The signing key cannot be used: pages are served unsigned', 'cms-provenance'),
                sprintf(__('Key %1$s: %2$s', 'cms-provenance'), $key->keyId, $exception->getMessage())
            );
        }

        if (!$matches) {
            return $this->result(
                self::CRITICAL,
                __('The signing key is damaged: pages are served unsigned', 'cms-provenance'),
                sprintf(__('The private and the public part of key %s do not belong together.', 'cms-provenance'), $key->keyId)
            );
        }

        if ($this->insideWebRoot($directory)) {
            return $this->result(
                self::RECOMMENDED,
                __('The signing key lies inside the web root', 'cms-provenance'),
                sprintf(__('Key %1$s is in %2$s, below the WordPress directory. Only Apache honours the protection file there; nginx and other servers may deliver it. Define CMS_PROVENANCE_KEY_DIR in wp-config.php with a directory outside the web root.', 'cms-provenance'), $key->keyId, $directory)
            );
        }

        return $this->result(
            self::GOOD,
            __('Pages are signed with an active key', 'cms-provenance'),
            sprintf(__('Key %1$s can sign. %2$s', 'cms-provenance'), $key->keyId, $where)
        );
    }

    /**
     * Requests the Audit Endpoint over HTTP, as a verifier would.
     *
     * @return array{status: string, label: string, description: string}
     */
    public function auditEndpoint(): array
    {
        $url = $this->plugin->endpointBase();
        $response = wp_remote_get($url, ['timeout' => 10, 'headers' => ['Accept' => 'application/json']]);

        if (is_wp_error($response)) {
            return $this->result(self::RECOMMENDED, __('The audit endpoint could not be checked', 'cms-provenance'), sprintf(__('Request to %1$s failed: %2$s', 'cms-provenance'), $url, $response->get_error_message()));
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code === 200 && is_array($body) && isset($body['specVersion'])) {
            return $this->result(self::GOOD, __('The audit endpoint is reachable', 'cms-provenance'), sprintf(__('%s answers with the document listing.', 'cms-provenance'), $url));
        }

        return $this->result(
            self::CRITICAL,
            __('The audit endpoint is not reachable', 'cms-provenance'),
            sprintf(__('%1$s answered with HTTP %2$d instead of the document listing. The web server has to pass this path to WordPress; nginx and PHP\'s built-in server need a rule for it (see the README).', 'cms-provenance'), $url, $code)
        );
    }

    /**
     * @param array<string, mixed> $tests
     * @return array<string, mixed>
     */
    public function addSiteHealthTests(array $tests): array
    {
        $tests['direct']['cms_provenance_signing_key'] = [
            'label' => __('CMS Provenance signing key', 'cms-provenance'),
            'test' => fn (): array => $this->siteHealthResult('cms_provenance_signing_key', $this->signingKey()),
        ];
        $tests['direct']['cms_provenance_audit_endpoint'] = [
            'label' => __('CMS Provenance audit endpoint', 'cms-provenance'),
            'test' => fn (): array => $this->siteHealthResult('cms_provenance_audit_endpoint', $this->auditEndpoint()),
        ];

        return $tests;
    }

    /** Key problems on every admin page; the endpoint check stays in Site Health (it makes a request). */
    public function adminNotices(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $error = get_option('cms_provenance_activation_error');
        if (is_string($error) && $error !== '') {
            $this->notice('error', __('CMS Provenance could not create a signing key:', 'cms-provenance') . ' ' . $error);
        }

        $key = $this->signingKey();
        if ($key['status'] === self::GOOD) {
            return;
        }
        $this->notice(
            $key['status'] === self::CRITICAL ? 'error' : 'warning',
            'CMS Provenance: ' . $key['label'] . '. ' . $key['description']
        );
    }

    /**
     * @param array{status: string, label: string, description: string} $result
     * @return array<string, mixed>
     */
    private function siteHealthResult(string $test, array $result): array
    {
        return [
            'label' => $result['label'],
            'status' => $result['status'],
            'badge' => ['label' => __('Provenance', 'cms-provenance'), 'color' => $result['status'] === self::GOOD ? 'blue' : 'red'],
            'description' => '<p>' . esc_html($result['description']) . '</p>',
            'actions' => '<p><a href="' . esc_url($this->plugin->endpointBase()) . '">' . esc_html__('Open the audit endpoint', 'cms-provenance') . '</a></p>',
            'test' => $test,
        ];
    }

    /** @return array{status: string, label: string, description: string} */
    private function result(string $status, string $label, string $description): array
    {
        return ['status' => $status, 'label' => $label, 'description' => $description];
    }

    private function notice(string $type, string $message): void
    {
        printf('<div class="notice notice-%s"><p>%s</p></div>', esc_attr($type), esc_html($message));
    }

    private function insideWebRoot(string $directory): bool
    {
        $root = realpath(ABSPATH);
        $path = realpath($directory) ?: $directory;

        return $root !== false && str_starts_with(rtrim($path, '/') . '/', rtrim($root, '/') . '/');
    }
}
