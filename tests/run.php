<?php

/**
 * Framework-free test runner. Runs the Annex A vectors of the conformance
 * repository against this implementation, plus tests of key handling and the
 * sign/verify round trip.
 *
 *   php tests/run.php
 *
 * Vectors are read from CPS_VECTORS_DIR, default tests/conformance/vectors
 * (add the conformance repository there as a git submodule).
 */

declare(strict_types=1);

use CmsProvenance\WordPress\Canonicalization\CanonicalText;
use CmsProvenance\WordPress\Canonicalization\HtmlParser;
use CmsProvenance\WordPress\Canonicalization\JsonCanonicalizer;
use CmsProvenance\WordPress\Signing\KeyStore;
use CmsProvenance\WordPress\Signing\PageSigner;
use CmsProvenance\WordPress\Signing\RecordSigner;

$root = dirname(__DIR__);
if (is_file($root . '/vendor/autoload.php')) {
    require $root . '/vendor/autoload.php';
} else {
    // Fallback without Composer: PSR-4 for this plugin and, via CPS_HTML5_DIR, for Masterminds\HTML5.
    spl_autoload_register(static function (string $class) use ($root): void {
        $maps = ['CmsProvenance\\WordPress\\' => $root . '/src/'];
        if (getenv('CPS_HTML5_DIR')) {
            $maps['Masterminds\\'] = rtrim((string) getenv('CPS_HTML5_DIR'), '/') . '/src/';
        }
        foreach ($maps as $prefix => $dir) {
            if (str_starts_with($class, $prefix)) {
                $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        }
    });
}

$vectors = getenv('CPS_VECTORS_DIR') ?: $root . '/tests/conformance/vectors';
if (!is_dir($vectors . '/canonicalization')) {
    fwrite(STDERR, "Vectors not found in $vectors. Set CPS_VECTORS_DIR or add the conformance repository.\n");
    exit(2);
}

$passed = 0;
$failures = [];
$check = static function (string $name, bool $ok, string $detail = '') use (&$passed, &$failures): void {
    if ($ok) {
        $passed++;
        return;
    }
    $failures[] = $name . ($detail !== '' ? "\n    " . $detail : '');
};
$json = static fn (string $file): stdClass => json_decode((string) file_get_contents($file), false, 512, JSON_THROW_ON_ERROR);

$canonicalText = new CanonicalText();
$jcs = new JsonCanonicalizer();
$signer = new RecordSigner($canonicalText, $jcs);
$testKey = $json($vectors . '/keys/test-key.json');
$secretKey = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair((string) hex2bin($testKey->privateKeySeedHex)));
$publicKey = (string) hex2bin($testKey->publicKeyHex);

echo 'Parser: ' . HtmlParser::parserName() . ', PHP ' . PHP_VERSION . "\n";

// --- Annex A vectors -------------------------------------------------------
$dirs = glob($vectors . '/canonicalization/*', GLOB_ONLYDIR) ?: [];
foreach ($dirs as $dir) {
    $name = basename($dir);
    $html = (string) file_get_contents($dir . '/input.html');
    $expected = $json($dir . '/expected.json');

    $text = $canonicalText->extract($html);
    $check("$name: canonical text", $text === file_get_contents($dir . '/expected-text.txt'), 'got ' . json_encode($text, JSON_UNESCAPED_UNICODE));
    $check("$name: contentHash", $canonicalText->contentHash($html) === $expected->contentHash);

    $record = $json($dir . '/record.json');
    $record->contentHash = $expected->contentHash;
    $canonical = $jcs->canonicalizeRecord($record);
    $check("$name: canonical record", $canonical === $expected->canonicalRecord);
    $check("$name: canonical record sha256", hash('sha256', $canonical) === $expected->canonicalRecordSha256);

    $signed = $signer->sign($record, $testKey->keyId, $secretKey);
    $check("$name: signature equals reference", $signed->signature == $expected->signedRecord->signature);
    $check("$name: reference record verifies against page", $signer->verify($html, $expected->signedRecord, $publicKey));

    $tampered = $json($dir . '/expected.json')->signedRecord;
    $tampered->cpsConformance = 4;
    $check("$name: changed record fails", !$signer->verify($html, $tampered, $publicKey));

    $changedPage = str_replace('</p>', ' changed</p>', $html);
    $check("$name: changed page fails", $changedPage === $html || !$signer->verify($changedPage, $expected->signedRecord, $publicKey));
}
$check('found canonicalization vectors', count($dirs) >= 8, 'found ' . count($dirs));

// --- Spec rules not covered by single vectors --------------------------------
$check(
    'invisible bytes do not change the hash',
    $canonicalText->contentHash('<main><p>Signed text</p></main>')
        === $canonicalText->contentHash("<main><p>Sig\u{200B}ned\u{00AD} te\u{2060}xt\u{FEFF}</p></main>")
);
$check(
    'head content, scripts and data-cps-ignore are excluded',
    $canonicalText->extract('<html><head><title>T</title></head><body><main><p>A</p><script>x()</script><p data-cps-ignore>nonce 1</p></main></body></html>') === 'A'
);
$check(
    'supplementary-plane references decode (decimal, hex, no semicolon)',
    $canonicalText->extract('<main><p>a&#128512;b&#x1F600;c&#128512d</p></main>') === "a\u{1F600}b\u{1F600}c\u{1F600}d"
);
$check(
    'escaped ampersand is not a reference',
    $canonicalText->extract('<main><p>&amp;#128512;</p></main>') === '&#128512;'
);
$check(
    'BMP references and named entities are left to the parser',
    $canonicalText->extract('<main><p>&#60;b&#62; &eacute; &#x41;</p></main>') === '<b> é A'
);
$rejected = false;
try {
    $jcs->canonicalizeRecord((object) ['cpsConformance' => 2.5]);
} catch (InvalidArgumentException) {
    $rejected = true;
}
$check('non-integer numbers are rejected (A.4)', $rejected);

// --- Key store and page signer ---------------------------------------------
$dir = sys_get_temp_dir() . '/cps-test-' . bin2hex(random_bytes(4));
$store = new KeyStore($dir);
$check('no key before generate', $store->activeKey() === null);
$first = $store->generate();
$check('active key after generate', $store->activeKey()?->keyId === $first->keyId);
$check('key file is mode 0600', (fileperms($dir . '/' . $first->keyId . '.json') & 0o777) === 0o600);
$refused = false;
try {
    $store->generate();
} catch (RuntimeException) {
    $refused = true;
}
$check('generate refuses to replace an active key', $refused);

$pageSigner = new PageSigner($canonicalText, $signer, $store);
$page = '<!doctype html><html><head><title>T</title></head><body><main><h1>Hello</h1><p>Signed text.</p></main></body></html>';
$record = (object) [
    '@context' => ['https://schema.org', 'https://cms-provenance.org/ns/v1'],
    '@type' => 'WebPage',
    '@id' => 'urn:uuid:00000000-0000-4000-8000-000000000002',
    'cpsConformance' => 3,
];
$signedByStore = $pageSigner->sign($page, $record, 'https://example.org/.well-known/content-provenance/keys/');
$check('page signer returns a signed record', $signedByStore !== null && isset($signedByStore->signature->signatureValue));
$check('signed record carries absolute key URL', ($signedByStore->key ?? '') === 'https://example.org/.well-known/content-provenance/keys/' . $first->keyId);

// Round trip as a verifier does it: read the record back from the JSON-LD in the served page.
$served = str_replace('</head>', '<script type="application/ld+json">' . PageSigner::toJson($signedByStore) . '</script></head>', $page);
preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $served, $m);
$decoded = json_decode($m[1], false, 512, JSON_THROW_ON_ERROR);
$check('verifier verifies the served page', $signer->verify($served, $decoded, $first->publicKey));
$check('JSON-LD in head does not change the hash', $canonicalText->contentHash($page) === $canonicalText->contentHash($served));
$check('edited page fails verification', !$signer->verify(str_replace('Signed text.', 'Edited text.', $served), $decoded, $first->publicKey));

$second = $store->rotate();
$check('rotate creates a new active key', $store->activeKey()?->keyId === $second->keyId && $second->keyId !== $first->keyId);
$check('rotate keeps the retired key listed', $store->find($first->keyId)?->retiredAt !== null && count($store->all()) === 2);
$entry = $first->toEntry();
$check('key entry is JWK without private members', ($entry['publicKeyJwk']['kty'] ?? '') === 'OKP' && !array_key_exists('d', $entry['publicKeyJwk']));
$check('old signature still verifies with retired key', $signer->verify($served, $decoded, $store->find($first->keyId)->publicKey));

array_map('unlink', glob($dir . '/*.json') ?: []);
@rmdir($dir);

// --- Report --------------------------------------------------------------------
echo "\n$passed passed, " . count($failures) . " failed\n";
foreach ($failures as $failure) {
    echo "FAIL $failure\n";
}
exit($failures === [] ? 0 : 1);
