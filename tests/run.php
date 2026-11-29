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
use CmsProvenance\WordPress\Facts\Fact;
use CmsProvenance\WordPress\Facts\FactAnchors;
use CmsProvenance\WordPress\Facts\FactAnnotation;
use CmsProvenance\WordPress\Facts\FactProblem;
use CmsProvenance\WordPress\Facts\FactText;
use CmsProvenance\WordPress\Facts\InvalidFact;
use CmsProvenance\WordPress\Record\RecordCheck;
use CmsProvenance\WordPress\Signing\KeyStore;
use CmsProvenance\WordPress\Signing\PageSigner;
use CmsProvenance\WordPress\Signing\RecordSigner;

// Test code ships inside the plugin directory: never run it over HTTP.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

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

// --- Facts (Section 3.3) against vectors/facts --------------------------------
// JCS works on decoded JSON (objects, lists), not on PHP associative arrays.
$asJson = static fn (mixed $value): mixed => json_decode(json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
$factDirs = glob($vectors . '/facts/*', GLOB_ONLYDIR) ?: [];
foreach ($factDirs as $dir) {
    $name = 'facts/' . basename($dir);
    $expected = json_decode((string) file_get_contents($dir . '/expected.json'), true, 512, JSON_THROW_ON_ERROR);
    $input = (string) file_get_contents($dir . '/input.html');
    $plain = (string) file_get_contents($dir . '/plain.html');
    preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $input, $m);
    $claims = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR)['claim'];

    $facts = [];
    foreach ($claims as $claim) {
        $fact = Fact::fromClaim($claim);
        $facts[] = $fact;
        $check("$name: claim round trip for {$fact->id}", $jcs->canonicalize($asJson($fact->claim($expected['documentUrl']))) === $jcs->canonicalize($asJson($claim)));
        $check(
            "$name: annotation for {$fact->id}",
            $jcs->canonicalize($asJson(FactAnnotation::build($fact, $expected['documentUrl']))) === $jcs->canonicalize($asJson($expected['annotations'][$fact->id]))
        );
    }

    $anchored = FactAnchors::insert($plain, $facts);
    preg_match_all('#<span id="(fact-[^"]+)"[^>]*><span itemprop="text">(.*?)</span></span>#s', $anchored, $found, PREG_SET_ORDER);
    $anchors = [];
    foreach ($found as [, $id, $inner]) {
        $anchors[$id] = $canonicalText->normalise(html_entity_decode($inner, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    ksort($anchors);
    $wanted = $expected['anchors'];
    ksort($wanted);
    $check("$name: anchors", $anchors === $wanted, json_encode($anchors, JSON_UNESCAPED_UNICODE));
    $check("$name: anchors keep the canonical text", $canonicalText->extract($anchored) === $canonicalText->extract($plain));
    $check("$name: inserting twice changes nothing", FactAnchors::insert($anchored, $facts) === $anchored);
}
$check('found facts vectors', count($factDirs) >= 3, 'found ' . count($factDirs));

$invalid = 0;
foreach ([
    ['id' => 'a b', 'text' => 'x', 'subject' => 'https://e.org/s', 'predicate' => 'name', 'object' => 'v'],
    ['id' => 'a', 'text' => 'x', 'subject' => 'not a uri', 'predicate' => 'name', 'object' => 'v'],
    ['id' => 'a', 'text' => 'x', 'subject' => 'https://e.org/s', 'predicate' => 'name', 'object' => 'v', 'confidence' => 'sure'],
    ['id' => 'a', 'text' => 'x', 'subject' => 'https://e.org/s', 'predicate' => 'name', 'object' => ['@id' => 'relative']],
    ['id' => 'a', 'text' => '', 'subject' => 'https://e.org/s', 'predicate' => 'name', 'object' => 'v'],
] as $data) {
    try {
        Fact::fromArray($data);
    } catch (InvalidArgumentException) {
        $invalid++;
    }
}
$check('invalid facts are rejected', $invalid === 5, "$invalid of 5");
$check(
    'quotes inside script and title are not anchored',
    !str_contains(FactAnchors::insert('<title>Paris</title><script>var c = "Paris";</script>', [Fact::fromArray(['id' => 'c', 'text' => 'Paris', 'subject' => 'https://e.org/s', 'predicate' => 'name', 'object' => 'v'])]), 'fact-c')
);

// Editor text form: one fact per line.
$lines = "paris | Paris | https://en.wikipedia.org/wiki/Louvre | containedInPlace | <https://en.wikipedia.org/wiki/Paris> | https://en.wikipedia.org/wiki/Louvre | asserted\n"
    . "count | 44 countries | https://e.org/wp | description | Attended by 44 countries |  | estimated | 1998-12-01\n"
    . "\n"
    . "broken | words | not-a-uri | name | v\n"
    . "paris | again | https://e.org/s | name | v\n"
    . "pipe | a | b | https://e.org/s | name | v | https://e.org/e | asserted | 2020-01-01 | 2021-01-01 | extra";
$parsed = FactText::parse($lines);
$check('fact text: valid lines parse', array_map(static fn (Fact $f): string => $f->id, $parsed['facts']) === ['paris', 'count'], json_encode(array_map(static fn (Fact $f): string => $f->id, $parsed['facts'])));
$check('fact text: <URI> object becomes {"@id"}', $parsed['facts'][0]->object === ['@id' => 'https://en.wikipedia.org/wiki/Paris']);
$check('fact text: empty optional field in the middle', $parsed['facts'][1]->evidence === null && $parsed['facts'][1]->validFrom === '1998-12-01');
$check('fact text: invalid, duplicate and overlong lines are reported', count($parsed['problems']) === 3, json_encode($parsed['problems']));
$check(
    'fact text: problems carry codes, lines and ids for translation',
    array_map(static fn (FactProblem $p): array => [$p->code, $p->line, $p->factId, $p->values], $parsed['problems']) === [
        [FactProblem::INVALID_SUBJECT, 4, 'broken', []],
        [FactProblem::DUPLICATE_ID, 5, null, ['paris']],
        [FactProblem::TOO_MANY_FIELDS, 6, null, [9]],
    ],
    json_encode($parsed['problems'])
);
$check(
    'fact text: problems read as English text',
    array_map('strval', $parsed['problems']) === [
        'Line 4: broken: subject must be an absolute URI',
        'Line 5: paris is used twice',
        'Line 6: more than 9 fields (a "|" in the quoted words?)',
    ],
    json_encode(array_map('strval', $parsed['problems']))
);
try {
    Fact::fromArray(['id' => 'x', 'text' => 'w', 'subject' => 'https://e.org/s', 'predicate' => 'name', 'object' => 'v', 'confidence' => 'sure', 'validUntil' => 'soon']);
    $invalid = null;
} catch (InvalidFact $exception) {
    $invalid = $exception;
}
$check(
    'invalid fact: one problem per field, English message as before',
    $invalid !== null
        && array_map(static fn (FactProblem $p): string => $p->code, $invalid->problems) === [FactProblem::INVALID_CONFIDENCE, FactProblem::INVALID_DATE]
        && $invalid->getMessage() === 'x: confidence must be measured, estimated or asserted; validUntil must be a date (YYYY-MM-DD) or an RFC 3339 date-time',
    $invalid?->getMessage() ?? 'no exception'
);
$reparsed = FactText::parse(FactText::format($parsed['facts']));
$check('fact text: format and parse round trip', $reparsed['problems'] === [] && FactText::format($reparsed['facts']) === FactText::format($parsed['facts']));

// URIs in a Fact are signed and published; consumers of the record may render
// them as links. Schemes that run code in a browser are refused, others pass.
$withUri = static fn (string $field, string $uri): array => [$field => $uri] + ['id' => 'u', 'text' => 'w', 'subject' => 'https://e.org/s', 'predicate' => 'name', 'object' => 'v'];
$refusedUri = static function (array $data): bool {
    try {
        Fact::fromArray($data);
    } catch (InvalidFact) {
        return true;
    }

    return false;
};
foreach (['javascript:alert(1)', 'JavaScript:alert(1)', 'vbscript:msgbox', 'data:text/html,x', 'file:///etc/passwd'] as $uri) {
    $check("fact subject $uri is refused", $refusedUri($withUri('subject', $uri)));
    $check("fact evidence $uri is refused", $refusedUri($withUri('evidence', $uri)));
    $check("fact object URI $uri is refused", $refusedUri(['id' => 'u', 'text' => 'w', 'subject' => 'https://e.org/s', 'predicate' => 'name', 'object' => ['@id' => $uri]]));
    $check("fact predicate $uri is refused", $refusedUri($withUri('predicate', $uri)));
}
$check('a schema.org term as predicate is accepted', !$refusedUri($withUri('predicate', 'containedInPlace')));
$check('a predicate URI is accepted', !$refusedUri($withUri('predicate', 'https://schema.org/containedInPlace')));
foreach (['https://e.org/x', 'urn:isbn:9780000000000', 'did:example:123', 'mailto:a@e.org'] as $uri) {
    $check("fact subject $uri is accepted", !$refusedUri($withUri('subject', $uri)));
}

// --- Record completeness (Section 3.1; an incomplete Record claims at most L1) ---
$complete = json_decode('{"@context":["https://schema.org","https://cms-provenance.org/ns/v1"],"@type":"WebPage","@id":"urn:uuid:00000000-0000-4000-8000-000000000003","generator":"test","datePublished":"2026-11-27T10:00:00Z","lastSubstantiveRevision":"2026-11-27T10:00:00Z","author":[{"@type":"Person","@id":"urn:uuid:00000000-0000-4000-8000-000000000004"}]}');
$check('complete record has no problems', RecordCheck::problems($complete) === [], json_encode(RecordCheck::problems($complete)));
$noAuthor = clone $complete;
$noAuthor->author = [];
$check('record without author is incomplete', RecordCheck::problems($noAuthor) === ['author is missing: at least one author is required']);
$badDate = clone $complete;
$badDate->datePublished = '27.11.2026';
$check('record with a malformed date is incomplete', count(RecordCheck::problems($badDate)) === 1);

// --- Key store and page signer ---------------------------------------------
$dir = sys_get_temp_dir() . '/cps-test-' . bin2hex(random_bytes(4));
$store = new KeyStore($dir);
$check('no key before generate', $store->activeKey() === null);
$first = $store->generate();
$check('active key after generate', $store->activeKey()?->keyId === $first->keyId);
$keyFiles = glob($dir . '/*.json') ?: [];
$check('one key file after generate', count($keyFiles) === 1);
$check('key file is mode 0600', $keyFiles !== [] && (fileperms($keyFiles[0]) & 0o777) === 0o600);
// The key id is public (/keys). A file name derived from it would give anyone the
// URL of the private key wherever the directory is web-served.
$check('key file name cannot be derived from the public key id', $keyFiles !== [] && basename($keyFiles[0]) !== $first->keyId . '.json' && strlen(basename($keyFiles[0], '.json')) >= strlen($first->keyId) + 33, $keyFiles[0] ?? '');
$check('key is found by id despite the file name', $store->find($first->keyId)?->keyId === $first->keyId && strlen($store->secretKey($first->keyId)) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);
$legacy = sys_get_temp_dir() . '/cps-test-legacy-' . bin2hex(random_bytes(4));
$legacyKey = (new KeyStore($legacy))->generate();
rename(glob($legacy . '/*.json')[0], $legacy . '/' . $legacyKey->keyId . '.json');
file_put_contents($legacy . '/other.json', '{"keyId":"something-else"}');
$check('a key file from before the change is still read', strlen((new KeyStore($legacy))->secretKey($legacyKey->keyId)) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);
$check('a key file from before the change is renamed on reading', !is_file($legacy . '/' . $legacyKey->keyId . '.json') && count(glob($legacy . '/' . $legacyKey->keyId . '-*.json') ?: []) === 1);
$check('other JSON in the key directory keeps its name', is_file($legacy . '/other.json'));
array_map('unlink', [...(glob($legacy . '/*.json') ?: []), ...(glob($legacy . '/.lock') ?: [])]);
@rmdir($legacy);

// Group access to the private key is refused, not only access by others.
$grouped = glob($dir . '/*.json')[0];
chmod($grouped, 0o640);
$refused = false;
try {
    $store->secretKey($first->keyId);
} catch (RuntimeException) {
    $refused = true;
}
chmod($grouped, 0o600);
$check('a key file readable by its group is refused', $refused);

// glob would read "[ab]" in the directory name as a character class.
$bracketed = sys_get_temp_dir() . '/cps-test-[ab]-' . bin2hex(random_bytes(4));
$bracketedKey = (new KeyStore($bracketed))->generate();
$check('a key directory with glob characters in its name works', (new KeyStore($bracketed))->find($bracketedKey->keyId) !== null);
foreach (array_diff(scandir($bracketed) ?: [], ['.', '..']) as $name) {
    unlink($bracketed . '/' . $name);
}
@rmdir($bracketed);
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

array_map('unlink', [...(glob($dir . '/*.json') ?: []), ...(glob($dir . '/.lock') ?: [])]);
@rmdir($dir);

// --- Report --------------------------------------------------------------------
echo "\n$passed passed, " . count($failures) . " failed\n";
foreach ($failures as $failure) {
    echo "FAIL $failure\n";
}
exit($failures === [] ? 0 : 1);
