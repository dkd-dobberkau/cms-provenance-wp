<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\Signing;

/**
 * The public half of a Site Key (Section 3.4, key entry).
 */
final class SigningKey
{
    public function __construct(
        public readonly string $keyId,
        public readonly string $publicKey,
        public readonly string $createdAt,
        public readonly ?string $retiredAt,
    ) {
    }

    public function isActive(): bool
    {
        return $this->retiredAt === null;
    }

    /**
     * Key entry as served at /.well-known/content-provenance/keys. Never
     * contains private members (Section 3.4).
     *
     * @return array<string, mixed>
     */
    public function toEntry(): array
    {
        return [
            'keyId' => $this->keyId,
            'algorithm' => RecordSigner::ALGORITHM,
            'publicKeyJwk' => [
                'kty' => 'OKP',
                'crv' => 'Ed25519',
                'x' => sodium_bin2base64($this->publicKey, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
            ],
            'createdAt' => $this->createdAt,
            'retiredAt' => $this->retiredAt,
        ];
    }
}
