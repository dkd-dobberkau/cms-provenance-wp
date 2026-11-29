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
 * from earlier versions are renamed the same way when the store reads them.
 *
 * Generating and rotating take an exclusive lock on the directory, so two
 * requests that activate the plugin at the same time create one key, not two.
 */
final class KeyStore
{
    private const KEY_ID_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/';
    private const RANDOM_SUFFIX = '/-[0-9a-f]{32}\.json$/';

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
        return $this->locked(function (): SigningKey {
            if ($this->activeKey() !== null) {
                throw new \RuntimeException('An active key exists. Rotate the key to replace it.');
            }

            return $this->create();
        });
    }

    /** Retires the active key and creates a new one. */
    public function rotate(): SigningKey
    {
        return $this->locked(function (): SigningKey {
            $active = $this->activeKey();
            if ($active !== null) {
                $this->write($this->existingPath($active->keyId), ['retiredAt' => gmdate('Y-m-d\TH:i:s\Z')] + $this->read($active->keyId));
            }

            return $this->create();
        });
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
        foreach ($this->files() as $file) {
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

    /** The 64-byte libsodium secret key. Refuses a key file that its group or others can access. */
    public function secretKey(string $keyId): string
    {
        if (!self::isValidKeyId($keyId)) {
            throw new \InvalidArgumentException('Invalid key id.');
        }
        $file = $this->existingPath($keyId);
        $permissions = @fileperms($file);
        if ($permissions !== false && ($permissions & 0o077) !== 0) {
            throw new \RuntimeException('Private key file is accessible to its group or others (chmod 600): ' . $file);
        }

        return sodium_base642bin($this->read($keyId)['secretKey'], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    private function locked(callable $operation): mixed
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Cannot create key directory: ' . $this->directory);
        }
        $previous = umask(0o077);
        $lock = @fopen(rtrim($this->directory, '/') . '/.lock', 'c');
        umask($previous);
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cannot lock key directory: ' . $this->directory);
        }
        try {
            return $operation();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function create(): SigningKey
    {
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

    /** "<keyId>-<32 hex>.json", or "<keyId>.json" where renaming it failed. */
    private function findPath(string $keyId): ?string
    {
        if (!self::isValidKeyId($keyId)) {
            throw new \InvalidArgumentException('Invalid key id.');
        }
        $pattern = '/^' . preg_quote($keyId, '/') . '(?:-[0-9a-f]{32})?\.json$/';
        foreach ($this->files() as $file) {
            if (preg_match($pattern, basename($file)) === 1) {
                return $file;
            }
        }

        return null;
    }

    /**
     * The key files, read with scandir rather than glob: a directory name with
     * glob characters ("[", "*") would otherwise match other paths or none.
     * A file named "<keyId>.json" by an earlier version is renamed first.
     *
     * @return list<string>
     */
    private function files(): array
    {
        $directory = rtrim($this->directory, '/');
        $files = [];
        foreach (is_dir($directory) ? (scandir($directory) ?: []) : [] as $name) {
            if (!str_ends_with($name, '.json') || !is_file($directory . '/' . $name)) {
                continue;
            }
            $files[] = preg_match(self::RANDOM_SUFFIX, $name) === 1 ? $directory . '/' . $name : $this->renameLegacy($directory, $name);
        }

        return $files;
    }

    /** Gives a legacy "<keyId>.json" the random suffix. Keeps the old name if renaming fails (read-only directory). */
    private function renameLegacy(string $directory, string $name): string
    {
        $file = $directory . '/' . $name;
        $keyId = substr($name, 0, -strlen('.json'));
        $data = json_decode((string) @file_get_contents($file), true);
        // Only the key file of that id; any other JSON in the directory keeps its name.
        if (!self::isValidKeyId($keyId) || !is_array($data) || ($data['keyId'] ?? null) !== $keyId) {
            return $file;
        }
        $renamed = $directory . '/' . $keyId . '-' . bin2hex(random_bytes(16)) . '.json';

        return @rename($file, $renamed) ? $renamed : $file;
    }
}
