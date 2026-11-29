<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\WordPress;

use CmsProvenance\WordPress\Facts\Fact;
use CmsProvenance\WordPress\Facts\FactAnnotation;
use CmsProvenance\WordPress\Signing\KeyStore;

/**
 * The Audit Endpoint at /.well-known/content-provenance (Section 3.4).
 *
 * Requests are matched on the path in an early init hook rather than through
 * rewrite rules. That works without flushing permalinks and does not depend on
 * the permalink structure. The web server must pass /.well-known/ paths to
 * WordPress; many nginx setups deny dot-paths by default.
 */
final class WellKnown
{
    private const SPEC_VERSION = '0.4';
    private const PATH = '#^/\.well-known/content-provenance(?:/(keys|facts)(?:/([^/]+))?)?/?$#';

    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function register(): void
    {
        add_action('init', [$this, 'maybeServe'], 0);
    }

    public function maybeServe(): void
    {
        $path = (string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (preg_match(self::PATH, $path, $match) !== 1) {
            return;
        }
        // This runs on init, before WordPress refuses a blocked network site
        // (ms_site_check). Leave such a request to WordPress.
        if (is_multisite() && self::siteIsBlocked(get_site())) {
            return;
        }
        // It also runs before plugins that require a login for the whole site
        // (they usually hook template_redirect). Such a plugin, or the site,
        // returns false here, as it does for the REST API.
        if (!apply_filters('cms_provenance_endpoint_enabled', true)) {
            return;
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            $this->respond(405, ['error' => 'Method not allowed'], ['Allow' => 'GET, HEAD']);
        }

        $section = $match[1] ?? '';
        $id = isset($match[2]) ? rawurldecode($match[2]) : '';

        match (true) {
            $section === '' => $this->listing(),
            $section === 'keys' && $id === '' => $this->keyList(),
            $section === 'keys' => $this->key($id),
            $section === 'facts' && $id !== '' => $this->fact($id),
            default => $this->respond(404, ['error' => 'Not found']), // no listing of facts is defined (Section 3.4)
        };
    }

    /** Archived, marked as spam, deleted (1) or not yet activated (2), as ms_site_check() refuses it. */
    public static function siteIsBlocked(?\WP_Site $site): bool
    {
        return $site === null
            || (string) $site->archived !== '0'
            || (string) $site->spam !== '0'
            || (string) $site->deleted !== '0';
    }

    private function listing(): void
    {
        $repository = $this->plugin->repository();
        $types = $this->plugin->postTypes();
        $size = max(1, min(500, (int) apply_filters('cms_provenance_page_size', 100)));
        $page = max(1, (int) ($_GET['page'] ?? 1));

        $counts = $repository->countPublished($types);
        $lastPage = max(1, (int) ceil($counts['total'] / $size));
        if ($page > $lastPage) {
            $this->respond(404, ['error' => 'Page out of range']);
        }

        $documents = [];
        foreach ($repository->listPublished($types, $page, $size) as $row) {
            $documents[] = $this->entry($row);
        }

        $base = $this->plugin->endpointBase();
        $links = ['first' => 1, 'last' => $lastPage];
        if ($page > 1) {
            $links['prev'] = $page - 1;
        }
        if ($page < $lastPage) {
            $links['next'] = $page + 1;
        }
        $link = [];
        foreach ($links as $relation => $number) {
            $link[] = '<' . $base . '?page=' . $number . '>; rel="' . $relation . '"';
        }

        $this->respond(200, [
            '@context' => ['https://schema.org', 'https://cms-provenance.org/ns/v1'],
            'specVersion' => self::SPEC_VERSION,
            'generator' => 'WordPress ' . get_bloginfo('version') . ' + cms-provenance ' . CMS_PROVENANCE_VERSION,
            // The Endpoint claims the lowest level among its Documents (Section 4).
            // Unsigned Documents are listed as L2; signed ones as their Record claims.
            'cpsConformance' => $counts['total'] > 0 && $counts['signed'] === $counts['total']
                ? (int) ($counts['lowest'] ?? 2)
                : min(2, (int) ($counts['lowest'] ?? 2)),
            'site' => ['url' => home_url('/'), 'keys' => $base . '/keys'],
            'totalItems' => $counts['total'],
            'page' => $page,
            'pageSize' => $size,
            'documents' => $documents,
        ], ['Link' => implode(', ', $link)]);
    }

    /** @return array<string, mixed> */
    private function entry(object $row): array
    {
        $entry = [
            'url' => get_permalink((int) $row->post_id),
            '@id' => (string) $row->document_uri,
            'datePublished' => RecordBuilder::rfc3339((string) $row->first_published_at),
            'lastSubstantiveRevision' => RecordBuilder::rfc3339((string) $row->last_substantive_at),
        ];
        if (!empty($row->maintained_at)) {
            $entry['maintainedDate'] = RecordBuilder::rfc3339((string) $row->maintained_at);
        }

        $signed = !empty($row->record_json) ? json_decode((string) $row->record_json) : null;
        if ($signed instanceof \stdClass && isset($signed->signature, $signed->contentHash)) {
            $entry['cpsConformance'] = (int) $signed->cpsConformance;
            $entry['contentHash'] = $signed->contentHash;
            $entry['signature'] = $signed->signature;
        } else {
            // Not rendered with the current key yet: listed, but not signed and so not above L2.
            $entry['cpsConformance'] = 2;
        }

        return $entry;
    }

    private function keyList(): void
    {
        $entries = array_map(
            static fn ($key): array => $key->toEntry(),
            $this->plugin->keyStore()->all()
        );
        $this->respond(200, ['keys' => $entries]);
    }

    private function key(string $keyId): void
    {
        $key = KeyStore::isValidKeyId($keyId) ? $this->plugin->keyStore()->find($keyId) : null;
        if ($key === null) {
            $this->respond(404, ['error' => 'Unknown key']);
        }
        $this->respond(200, $key->toEntry());
    }

    /** Section 3.3: one Fact as a W3C Web Annotation. */
    private function fact(string $factId): void
    {
        $postId = preg_match('/^[A-Za-z0-9_-]{1,100}$/', $factId) === 1 ? $this->plugin->factRepository()->postIdFor($factId) : null;
        $post = $postId !== null ? get_post($postId) : null;
        if (
            !$post instanceof \WP_Post
            || $post->post_status !== 'publish'
            || $post->post_password !== ''
            || !in_array($post->post_type, $this->plugin->postTypes(), true)
        ) {
            $this->respond(404, ['error' => 'Unknown fact']);
        }

        $fact = $this->claimedFact($post->ID, $factId);
        if ($fact === null) {
            $this->respond(404, ['error' => 'Unknown fact']);
        }
        $this->respond(200, FactAnnotation::build($fact, (string) get_permalink($post)), [], 'application/ld+json; charset=utf-8');
    }

    /**
     * The Fact as the signed Record claims it: the Renderer puts the words as
     * shown into the claim and leaves out Facts whose words are not on the
     * page, so the annotation agrees with the Record. Before the page has been
     * signed, the stored Fact is used.
     */
    private function claimedFact(int $postId, string $factId): ?Fact
    {
        $signature = $this->plugin->repository()->signature($postId);
        if ($signature !== null) {
            $record = json_decode((string) $signature->record_json, true);
            foreach ((array) ($record['claim'] ?? []) as $claim) {
                if (is_array($claim) && str_ends_with((string) ($claim['@id'] ?? ''), '#' . Fact::FRAGMENT_PREFIX . $factId)) {
                    try {
                        return Fact::fromClaim($claim);
                    } catch (\InvalidArgumentException) {
                        return null;
                    }
                }
            }

            return null;
        }

        foreach ($this->plugin->factRepository()->forPost($postId) as $fact) {
            if ($fact->id === $factId) {
                return $fact;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function respond(int $status, array $body, array $headers = [], string $contentType = 'application/json; charset=utf-8'): never
    {
        status_header($status);
        header('Content-Type: ' . $contentType);
        header('Access-Control-Allow-Origin: *'); // Section 3.4: browser-based verifiers
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=300');
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') {
            echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        exit;
    }
}
