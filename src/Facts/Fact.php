<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\Facts;

/**
 * One Fact of Section 3.3: quoted words in a Document plus the statement they
 * make (subject, predicate, object), with optional evidence, confidence and
 * validity. Framework-free; the WordPress layer stores it as post meta.
 */
final class Fact
{
    public const FRAGMENT_PREFIX = 'fact-';
    public const CONFIDENCE = ['measured', 'estimated', 'asserted'];
    private const ID_PATTERN = '/^[A-Za-z0-9_-]{1,100}$/';
    private const DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2}))?$/';

    /**
     * @param string|array{'@id': string} $object a literal, or a URI as {"@id": URI}
     */
    private function __construct(
        public readonly string $id,
        public readonly string $text,
        public readonly string $subject,
        public readonly string $predicate,
        public readonly string|array $object,
        public readonly ?string $evidence,
        public readonly ?string $confidence,
        public readonly ?string $validFrom,
        public readonly ?string $validUntil,
    ) {
    }

    /**
     * @param array<string, mixed> $data keys as in a Claim, with "id" instead of "@id"
     * @throws InvalidFact listing every problem
     */
    public static function fromArray(array $data): self
    {
        $string = static fn (string $key): ?string => isset($data[$key]) && is_string($data[$key]) && trim($data[$key]) !== '' ? trim($data[$key]) : null;
        $problems = [];

        $id = $string('id');
        if ($id === null || preg_match(self::ID_PATTERN, $id) !== 1) {
            $problems[] = new FactProblem(FactProblem::INVALID_ID, [], $id);
        }
        $text = $string('text');
        if ($text === null) {
            $problems[] = new FactProblem(FactProblem::MISSING_TEXT, [], $id);
        }
        $subject = $string('subject');
        if ($subject === null || !self::isAbsoluteUri($subject)) {
            $problems[] = new FactProblem(FactProblem::INVALID_SUBJECT, [], $id);
        }
        $predicate = $string('predicate');
        // A schema.org term, or a URI under the same scheme rules as the other URIs.
        if ($predicate === null || preg_match('/\s/', $predicate) === 1
            || (preg_match('/^[a-z][a-z0-9+.-]*:/i', $predicate) === 1 && !self::isAbsoluteUri($predicate))) {
            $problems[] = new FactProblem(FactProblem::INVALID_PREDICATE, [], $id);
        }

        $object = $data['object'] ?? null;
        if (is_array($object)) {
            $uri = isset($object['@id']) && is_string($object['@id']) ? trim($object['@id']) : '';
            if (!self::isAbsoluteUri($uri)) {
                $problems[] = new FactProblem(FactProblem::INVALID_OBJECT_URI, [], $id);
            }
            $object = ['@id' => $uri];
        } elseif (!is_string($object) || trim($object) === '') {
            $problems[] = new FactProblem(FactProblem::MISSING_OBJECT, [], $id);
            $object = '';
        } else {
            $object = trim($object);
        }

        $evidence = $string('evidence');
        if ($evidence !== null && !self::isAbsoluteUri($evidence)) {
            $problems[] = new FactProblem(FactProblem::INVALID_EVIDENCE, [], $id);
        }
        $confidence = $string('confidence');
        if ($confidence !== null && !in_array($confidence, self::CONFIDENCE, true)) {
            $problems[] = new FactProblem(FactProblem::INVALID_CONFIDENCE, [], $id);
        }
        $validFrom = $string('validFrom');
        $validUntil = $string('validUntil');
        foreach (['validFrom' => $validFrom, 'validUntil' => $validUntil] as $name => $date) {
            if ($date !== null && preg_match(self::DATE_PATTERN, $date) !== 1) {
                $problems[] = new FactProblem(FactProblem::INVALID_DATE, [$name], $id);
            }
        }

        if ($problems !== []) {
            throw new InvalidFact($id, $problems);
        }

        return new self((string) $id, (string) $text, (string) $subject, (string) $predicate, $object, $evidence, $confidence, $validFrom, $validUntil);
    }

    /**
     * A Claim of the Record (Section 3.3) as found in a Record, with the Document URL in its @id.
     *
     * @param array<string, mixed> $claim
     */
    public static function fromClaim(array $claim): self
    {
        $identifier = (string) ($claim['@id'] ?? '');
        $fragment = (string) parse_url($identifier, PHP_URL_FRAGMENT);
        $data = $claim;
        $data['id'] = str_starts_with($fragment, self::FRAGMENT_PREFIX) ? substr($fragment, strlen(self::FRAGMENT_PREFIX)) : '';

        return self::fromArray($data);
    }

    public function fragment(): string
    {
        return self::FRAGMENT_PREFIX . $this->id;
    }

    /** @return array<string, mixed> storable form, the inverse of fromArray() */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id,
            'text' => $this->text,
            'subject' => $this->subject,
            'predicate' => $this->predicate,
            'object' => $this->object,
            'evidence' => $this->evidence,
            'confidence' => $this->confidence,
            'validFrom' => $this->validFrom,
            'validUntil' => $this->validUntil,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @return array<string, mixed> the Claim for the Record of the Document at $documentUrl */
    public function claim(string $documentUrl): array
    {
        $data = $this->toArray();
        unset($data['id']);

        return ['@type' => 'Claim', '@id' => self::stripFragment($documentUrl) . '#' . $this->fragment()] + $data;
    }

    public static function stripFragment(string $url): string
    {
        return explode('#', $url, 2)[0];
    }

    /**
     * An absolute URI (Section 3.3), but not one whose scheme runs code or reads
     * local files where a consumer of the signed record renders it as a link.
     */
    private static function isAbsoluteUri(string $value): bool
    {
        return preg_match('/^[a-z][a-z0-9+.-]*:\S+$/i', $value) === 1
            && preg_match('/^(?:javascript|vbscript|data|file):/i', $value) !== 1;
    }
}
