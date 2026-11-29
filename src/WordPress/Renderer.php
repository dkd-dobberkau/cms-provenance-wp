<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\WordPress;

use CmsProvenance\WordPress\Canonicalization\CanonicalText;
use CmsProvenance\WordPress\Record\RecordCheck;
use CmsProvenance\WordPress\Signing\PageSigner;

/**
 * Emits and signs the Provenance Record of the page that is being delivered.
 *
 * The specification binds the signature to the rendered text of the page, not
 * to post_content: themes, shortcodes, blocks and widgets all change what a
 * verifier sees. So the whole response is captured with an output buffer, the
 * canonical text is taken from it, and the JSON-LD is injected into the head
 * afterwards. The head is excluded from the canonical text (A.2.2), so
 * injecting the record does not change the hash.
 *
 * The signature is stored with a digest of what it covers: the canonical text,
 * the unsigned record and the key. A later request extracts the canonical text
 * (well below a millisecond for a typical page) and signs again only when that
 * digest differs. Markup that changes per request (nonces in scripts, cache
 * busters, anything outside the content root) therefore does not cause a new
 * signature. Per-request text inside the content root (a personalised greeting)
 * must carry data-cps-ignore, otherwise every request signs again.
 *
 * Only anonymous requests are signed: the admin bar and other per-user markup
 * are not part of what a verifier fetches. A logged-out commenter counts as a
 * user here: WordPress shows them their own comments awaiting moderation, and
 * the site must not sign, or list, text it has not published.
 */
final class Renderer
{
    private ?\WP_Post $post = null;

    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function register(): void
    {
        // Late, so that this buffer is the innermost one. Page-cache plugins start
        // theirs earlier and then store the response that already carries the record.
        add_action('template_redirect', [$this, 'start'], 9999);
    }

    public function start(): void
    {
        if (
            is_admin()
            || !is_singular($this->plugin->postTypes())
            || is_user_logged_in()
            || self::isPersonalised()
            || self::isVariant()
            || is_preview()
            || is_customize_preview()
            || is_feed()
            || is_404()
            || post_password_required()
            || strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET'
        ) {
            return;
        }

        $post = get_queried_object();
        if (!$post instanceof \WP_Post || $post->post_status !== 'publish') {
            return;
        }

        $this->post = $post;
        ob_start([$this, 'process']);
    }

    /**
     * Whether WordPress renders this logged-out request for one visitor: it shows
     * unapproved comments to the commenter, keyed on the comment author cookie
     * (which the client sets) or on ?unapproved with a moderation hash.
     */
    public static function isPersonalised(): bool
    {
        return wp_get_unapproved_comment_author_email() !== '';
    }

    /**
     * Whether this is another rendering of the post than its page: the oEmbed
     * view, page 2 and later of a paginated post, a comment page or a reply
     * link. The post has one stored signature, which the Audit Endpoint
     * publishes; only the canonical rendering may replace it. Plugins that vary
     * the page per visitor can exclude a request with cms_provenance_should_sign.
     */
    public static function isVariant(): bool
    {
        return is_embed()
            || (int) get_query_var('page') > 1
            || (int) get_query_var('cpage') > 0
            || isset($_GET['replytocom'])
            || !apply_filters('cms_provenance_should_sign', true);
    }

    /** Output buffer callback. Never lets an error take the page down. */
    public function process(string $html): string
    {
        try {
            return $this->inject($html);
        } catch (\Throwable $throwable) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('[cms-provenance] ' . $throwable->getMessage());
            }

            return $html;
        }
    }

    private function inject(string $html): string
    {
        $headEnd = stripos($html, '</head>');
        if ($this->post === null || $headEnd === false || http_response_code() !== 200) {
            return $html;
        }

        $repository = $this->plugin->repository();
        $document = $repository->ensure($this->post);
        $key = $this->plugin->keyStore()->activeKey();

        // L4 is claimed only because the Audit Endpoint lists every document with a stored signature.
        $level = $key === null ? 2 : ($this->plugin->servesWellKnown() ? 4 : 3);
        $record = $this->plugin->recordBuilder()->build($this->post, $document, $level);
        // Section 4: an incomplete Record (no author, for instance) claims at most L1.
        if (RecordCheck::problems($record) !== []) {
            $record->cpsConformance = 1;
        }
        $json = PageSigner::toJson($record);

        if ($key !== null) {
            $digest = self::renderDigest((new CanonicalText())->extract($html), $json, $key->keyId);
            $stored = $repository->signature($this->post->ID);

            if ($stored !== null && hash_equals((string) $stored->render_digest, $digest)) {
                $json = (string) $stored->record_json;
            } else {
                // The digest covers the unfiltered record; filtering depends only on the canonical text, so it is deterministic.
                $record = $this->withQuotedClaims($record, $html);
                $signed = $this->plugin->pageSigner()->sign($html, $record, $this->plugin->endpointBase() . '/keys/');
                if ($signed !== null) {
                    $json = PageSigner::toJson($signed);
                    $repository->saveSignature($this->post->ID, $digest, (string) $signed->contentHash, $key->keyId, $json);
                }
            }
        }

        if ($key === null) {
            $json = PageSigner::toJson($this->withQuotedClaims($record, $html));
        }

        return substr_replace($html, '<script type="application/ld+json">' . $json . '</script>' . "\n", $headEnd, 0);
    }

    /** What a stored signature was made for. Raw HTML is not part of it: only the canonical text is signed. */
    private static function renderDigest(string $canonicalText, string $recordJson, string $keyId): string
    {
        return hash('sha256', $canonicalText . "\0" . $recordJson . "\0" . $keyId);
    }

    /**
     * Section 3.3 / L4: every Fact the Record lists must quote words that are in
     * the canonical text, exactly as shown. The claim takes the spelling found
     * on the page (typographic quotes); a Fact whose words are gone (edited
     * text, a theme that hides the content) is left out rather than claimed.
     */
    private function withQuotedClaims(\stdClass $record, string $html): \stdClass
    {
        if (empty($record->claim) || !is_array($record->claim)) {
            return $record;
        }

        $canonicalText = new CanonicalText();
        $text = $canonicalText->extract($html);
        $kept = [];
        foreach ($record->claim as $claim) {
            $typed = (string) ($claim->text ?? '');
            foreach (array_merge([$typed], FactOutput::otherSpellings($typed)) as $spelling) {
                $quoted = $canonicalText->normalise($spelling);
                if ($quoted !== '' && str_contains($text, $quoted)) {
                    $claim = clone $claim;
                    $claim->text = $spelling;
                    $kept[] = $claim;
                    break;
                }
            }
        }

        $record = clone $record;
        if ($kept === []) {
            unset($record->claim);
        } else {
            $record->claim = $kept;
        }

        return $record;
    }
}
