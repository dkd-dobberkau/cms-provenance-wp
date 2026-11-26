<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\Signing;

use CmsProvenance\WordPress\Canonicalization\CanonicalText;

/**
 * Signs a provenance record for a rendered page (Annex A.5.1).
 *
 * The content hash is computed from the same HTML that is delivered, so a
 * verifier fetching the page recomputes exactly what was signed. The record
 * itself is built by the CMS integration; this class only binds it to the
 * rendered text and signs it.
 */
final class PageSigner
{
    public function __construct(
        private readonly CanonicalText $canonicalText,
        private readonly RecordSigner $recordSigner,
        private readonly KeyStore $keyStore,
    ) {
    }

    /**
     * @param string $keyUrlBase absolute URL prefix of the key documents, ending with "/"
     *
     * @return \stdClass|null the signed record, or null without an active key
     */
    public function sign(string $html, \stdClass $record, string $keyUrlBase): ?\stdClass
    {
        $key = $this->keyStore->activeKey();
        if ($key === null) {
            return null;
        }

        $record = clone $record;
        unset($record->signature);
        $record->key = $keyUrlBase . $key->keyId;
        $record->contentHash = $this->canonicalText->contentHash($html);

        return $this->recordSigner->sign($record, $key->keyId, $this->keyStore->secretKey($key->keyId));
    }

    /**
     * JSON for the <script type="application/ld+json"> element. Escapes what
     * could end the script element early; emits no invisible characters
     * (Section 7).
     */
    public static function toJson(\stdClass $record): string
    {
        return json_encode(
            $record,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR
        );
    }
}
