<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\Facts;

/**
 * The W3C Web Annotation of a Fact (Section 3.3), as served at
 * /.well-known/content-provenance/facts/{id}. Mirrors cps_facts.annotation()
 * of the conformance suite's reference implementation.
 */
final class FactAnnotation
{
    public const FACTS_PATH = '/.well-known/content-provenance/facts/';
    private const CONTEXT = ['http://www.w3.org/ns/anno.jsonld', 'https://cms-provenance.org/ns/v1'];
    private const DEFAULT_VOCABULARY = 'https://schema.org/';
    private const OPTIONAL_BODY = ['evidence', 'confidence', 'validFrom', 'validUntil'];

    /** @return array<string, mixed> */
    public static function build(Fact $fact, string $documentUrl): array
    {
        $claim = $fact->claim($documentUrl);
        $parts = parse_url($documentUrl);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');

        $body = [
            'id' => $claim['@id'],
            'subject' => $fact->subject,
            'predicate' => self::predicateUri($fact->predicate),
            'object' => $fact->object,
        ];
        foreach (self::OPTIONAL_BODY as $name) {
            if (isset($claim[$name])) {
                $body[$name] = $claim[$name];
            }
        }

        return [
            '@context' => self::CONTEXT,
            'id' => $origin . self::FACTS_PATH . $fact->id,
            'type' => 'Annotation',
            'motivation' => 'describing',
            'body' => $body,
            'target' => [
                'source' => Fact::stripFragment($documentUrl),
                'selector' => [
                    ['type' => 'FragmentSelector', 'conformsTo' => 'http://tools.ietf.org/rfc/rfc3986', 'value' => $fact->fragment()],
                    ['type' => 'TextQuoteSelector', 'exact' => $fact->text],
                ],
            ],
        ];
    }

    /** Section 3.3: a bare term is read as a schema.org term. */
    public static function predicateUri(string $predicate): string
    {
        return preg_match('/^[a-z][a-z0-9+.-]*:/i', $predicate) === 1 ? $predicate : self::DEFAULT_VOCABULARY . $predicate;
    }
}
