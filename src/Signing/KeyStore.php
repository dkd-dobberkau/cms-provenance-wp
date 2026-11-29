<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\Signing;

/**
 * File-based Site Key storage. Private keys never go into the database, into
 * a Document or into the Audit Endpoint (Section 7).
 *
 * One JSON file per key in a directory that should lie outside the web root.
 * Files are created with mode 0600. A key that has been retired stays on disk
 * and stays published, so signatures made before the rotation keep verifying.
 *
 * The key id is public (it is listed at /keys), so the file name carries a
 * random suffix: where the directory is web-served after all, the URL of a
 * private key cannot be derived from the listing. Files named "<keyId>.json"
 * from earlier versions are still read.
 */
final class KeyStore
{
    private const KEY_ID_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/';

    public function __construct(private readonly string $directory)
    {
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public static function isValidKeyId(string $keyId): bool
    {
        return preg_match(self::KEY_ID_PATTERN, $keyId) === 1;
    }

    /** Generates the first key. Refuses while an active key exists. */
    public function generate(): SigningKey
    {
        if ($this->activeKey() !== null) {
            throw new \RuntimeException('An active key exists. Use rotate() to replace it.');
        }

        return $this->create();
    }

    /** Retires the active key and creates a new one. */
    public function rotate(): SigningKey
    {
        $active = $this->activeKey();
        if ($active !== null) {
            $this->write($this->existingPath($active->keyId), ['retiredAt' => gmdate('Y-m-d\TH:i:s\Z')] + $this->read($active->keyId));
        }

        return $this->create();
    }

    public function activeKey(): ?SigningKey
    {
        $active = array_values(array_filter($this->all(), static fn (SigningKey $key): bool => $key->isActive()));

        return $active === [] ? null : $active[count($active) - 1];
    }

    /** @return list<SigningKey> oldest first, retired keys included */
    public function all(): array
    {
        $keys = [];
        foreach (glob(rtrim($this->directory, '/') . '/*.json') ?: [] as $file) {
            $data = json_decode((string) file_get_contents($file), true);
            if (!is_array($data) || !isset($data['keyId'], $data['publicKey'], $data['createdAt'])) {
                continue;
            }
            $keys[] = new SigningKey(
                (string) $data['keyId'],
                (string) sodium_base642bin($data['publicKey'], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
                (string) $data['createdAt'],
                isset($data['retiredAt']) ? (string) $data['retiredAt'] : null,
            );
        }
        usort($keys, static fn (SigningKey $a, SigningKey $b): int => [$a->createdAt, $a->keyId] <=> [$b->createdAt, $b->keyId]);

        return $keys;
    }

    public function find(string $keyId): ?SigningKey
    {
        foreach ($this->all() as $key) {
            if ($key->keyId === $keyId) {
                return $key;
            }
        }

        return null;
    }

    /** The 64-byte libsodium secret key. Refuses a key file readable by others. */
    public function secretKey(string $keyId): string
    {
        if (!self::isValidKeyId($keyId)) {
            throw new \InvalidArgumentException('Invalid key id.');
        }
        $file = $this->existingPath($keyId);
        $permissions = @fileperms($file);
        if ($permissions !== false && ($permissions & 0o007) !== 0) {
            throw new \RuntimeException('Private key file is readable by others: ' . $file);
        }

        return sodium_base642bin($this->read($keyId)['secretKey'], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    private function create(): SigningKey
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Cannot create key directory: ' . $this->directory);
        }

        $base = 'site-key-' . gmdate('Y-m');
        $keyId = $base;
        for ($n = 2; $this->findPath($keyId) !== null; $n++) {
            $keyId = $base . '-' . $n;
        }

        $pair = sodium_crypto_sign_keypair();
        $createdAt = gmdate('Y-m-d\TH:i:s\Z');
        $file = rtrim($this->directory, '/') . '/' . $keyId . '-' . bin2hex(random_bytes(16)) . '.json';
        $this->write($file, [
            'keyId' => $keyId,
            'algorithm' => RecordSigner::ALGORITHM,
            'secretKey' => sodium_bin2base64(sodium_crypto_sign_secretkey($pair), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
            'publicKey' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
            'createdAt' => $createdAt,
            'retiredAt' => null,
        ]);
        sodium_memzero($pair);

        return new SigningKey($keyId, sodium_crypto_sign_publickey_from_secretkey($this->secretKey($keyId)), $createdAt, null);
    }

    /** @return array<string, mixed> */
    private function read(string $keyId): array
    {
        $data = json_decode((string) file_get_contents($this->existingPath($keyId)), true);
        if (!is_array($data)) {
            throw new \RuntimeException('Unreadable key file for ' . $keyId);
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    private function write(string $file, array $data): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        // Create with 0600 from the start; never write the secret to a file other users can read.
        $previous = umask(0o077);
        try {
            if (file_put_contents($file, $json, LOCK_EX) === false) {
                throw new \RuntimeException('Cannot write key file: ' . $file);
            }
            chmod($file, 0o600);
        } finally {
            umask($previous);
        }
    }

    private function existingPath(string $keyId): string
    {
        return $this->findPath($keyId) ?? throw new \RuntimeException('No key file for ' . $keyId);
    }

    /** "<keyId>-<32 hex>.json", or "<keyId>.json" as written by earlier versions. */
    private function findPath(string $keyId): ?string
    {
        if (!self::isValidKeyId($keyId)) {
            throw new \InvalidArgumentException('Invalid key id.');
        }
        $directory = rtrim($this->directory, '/');
        $legacy = $directory . '/' . $keyId . '.json';
        if (is_file($legacy)) {
            return $legacy;
        }
        $pattern = '/^' . preg_quote($keyId, '/') . '-[0-9a-f]{32}\.json$/';
        foreach (glob($directory . '/*.json') ?: [] as $file) {
            if (preg_match($pattern, basename($file)) === 1) {
                return $file;
            }
        }

        return null;
    }
}
