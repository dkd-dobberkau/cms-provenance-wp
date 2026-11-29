<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\WordPress;

use CmsProvenance\WordPress\Facts\Fact;

/**
 * Builds the Layer 1 Provenance Record of a post (Section 3.1) as a decoded
 * JSON-LD object. It contains no hash and no signature; PageSigner adds those
 * from the rendered page.
 */
final class RecordBuilder
{
    public const SOURCES_META = '_cps_sources';
    public const IDENTITY_META = 'cps_external_identity';
    public const AUTHOR_URI_META = 'cps_author_uri';

    public function __construct(private readonly ?FactRepository $facts = null)
    {
    }

    public function build(\WP_Post $post, object $document, int $level): \stdClass
    {
        $record = new \stdClass();
        $record->{'@context'} = ['https://schema.org', 'https://cms-provenance.org/ns/v1'];
        $record->{'@type'} = (string) apply_filters('cms_provenance_record_type', $post->post_type === 'post' ? 'Article' : 'WebPage', $post);
        $record->{'@id'} = (string) $document->document_uri;
        $record->headline = html_entity_decode(wp_strip_all_tags(get_the_title($post)), ENT_QUOTES, 'UTF-8');
        $record->author = $this->authors($post);
        $record->datePublished = self::rfc3339((string) $document->first_published_at);
        $record->lastSubstantiveRevision = self::rfc3339((string) $document->last_substantive_at);
        if (!empty($document->maintained_at)) {
            $record->maintainedDate = self::rfc3339((string) $document->maintained_at);
        }
        $sources = $this->sources($post->ID);
        if ($sources !== []) {
            $record->citation = $sources;
        }
        $claims = $this->claims($post);
        if ($claims !== []) {
            $record->claim = $claims; // Section 3.3; the Renderer drops claims whose words are not on the page
        }
        $record->generator = 'WordPress ' . get_bloginfo('version') . ' + cms-provenance ' . CMS_PROVENANCE_VERSION;
        $record->cpsConformance = $level;

        return $record;
    }

    /**
     * The editor-facing dates of a document row, or null before first publication.
     *
     * @return array{firstPublished: string, lastSubstantiveRevision: string, maintainedDate: ?string}|null
     */
    public static function dates(?object $document): ?array
    {
        if ($document === null) {
            return null;
        }

        return [
            'firstPublished' => self::rfc3339((string) $document->first_published_at),
            'lastSubstantiveRevision' => self::rfc3339((string) $document->last_substantive_at),
            'maintainedDate' => empty($document->maintained_at) ? null : self::rfc3339((string) $document->maintained_at),
        ];
    }

    public static function rfc3339(string $utcMysql): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($utcMysql . ' UTC'));
    }

    /**
     * Authors are identified by a URI. An external identity (ORCID, profile URL)
     * wins. Otherwise an opaque urn:uuid per user is used, so that no login name
     * or author archive slug leaks (Section 7 allows pseudonymous URIs). The
     * display name is the public byline and can be switched off.
     *
     * @return list<\stdClass>
     */
    private function authors(\WP_Post $post): array
    {
        $user = get_userdata((int) $post->post_author);
        if (!$user instanceof \WP_User) {
            return [];
        }

        $author = new \stdClass();
        $author->{'@type'} = 'Person';
        $author->{'@id'} = $this->authorUri($user->ID);
        if (apply_filters('cms_provenance_expose_author_name', true, $user)) {
            $author->name = $user->display_name;
        }

        return [$author];
    }

    public function authorUri(int $userId): string
    {
        $identity = trim((string) get_user_meta($userId, self::IDENTITY_META, true));
        if ($identity !== '' && wp_http_validate_url($identity) !== false) {
            return $identity;
        }

        $opaque = (string) get_user_meta($userId, self::AUTHOR_URI_META, true);
        if ($opaque === '') {
            $opaque = 'urn:uuid:' . wp_generate_uuid4();
            update_user_meta($userId, self::AUTHOR_URI_META, $opaque);
        }

        return $opaque;
    }

    /**
     * Each source has a URL, a description and an access date (Section 3.1).
     *
     * @return list<\stdClass>
     */
    /**
     * Claims as decoded JSON objects: the JCS canonicalizer (Annex A.4) takes
     * objects and lists, not PHP associative arrays.
     *
     * @return list<\stdClass>
     */
    private function claims(\WP_Post $post): array
    {
        $facts = $this->facts?->forPost($post->ID) ?? [];
        if ($facts === []) {
            return [];
        }
        $documentUrl = (string) get_permalink($post);

        return array_map(
            static fn (Fact $fact): \stdClass => json_decode((string) wp_json_encode($fact->claim($documentUrl), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), false),
            $facts
        );
    }

    private function sources(int $postId): array
    {
        $stored = get_post_meta($postId, self::SOURCES_META, true);
        if (!is_array($stored)) {
            return [];
        }

        // Validated again on read: rows stored before the meta's sanitize_callback,
        // or under a post type added later, never reached SourceList.
        $sources = [];
        foreach (SourceList::fromRows($stored) as $source) {
            $sources[] = (object) [
                '@type' => 'WebPage',
                'url' => (string) $source['url'],
                'name' => (string) $source['name'],
                'accessDate' => (string) $source['accessDate'],
            ];
        }

        return $sources;
    }
}
