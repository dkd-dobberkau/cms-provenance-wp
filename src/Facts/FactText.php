<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\Facts;

/**
 * The one-line-per-Fact text form used in the editor's meta box:
 *
 *     id | quoted words | subject | predicate | object | evidence | confidence | validFrom | validUntil
 *
 * Fields after object are optional. An object in angle brackets is a URI
 * ({"@id": URI}), as in Turtle; anything else is a literal. The quoted words
 * cannot contain "|".
 */
final class FactText
{
    private const FIELDS = ['id', 'text', 'subject', 'predicate', 'object', 'evidence', 'confidence', 'validFrom', 'validUntil'];

    /**
     * @return array{facts: list<Fact>, problems: list<string>}
     */
    public static function parse(string $text): array
    {
        $facts = [];
        $problems = [];
        $seen = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $number => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $values = array_map('trim', explode('|', $line));
            if (count($values) > count(self::FIELDS)) {
                $problems[] = sprintf('Line %d: more than %d fields (a "|" in the quoted words?)', $number + 1, count(self::FIELDS));
                continue;
            }
            $data = array_combine(array_slice(self::FIELDS, 0, count($values)), $values);
            // "<https://…>" marks a URI object; check before stripping tags, which would remove it.
            $uriObject = isset($data['object']) && preg_match('/^<([^<>\s]+)>$/', $data['object'], $match) === 1 ? $match[1] : null;
            $data = array_map(static fn (string $value): string => trim(strip_tags($value)), $data);
            if ($uriObject !== null) {
                $data['object'] = ['@id' => $uriObject];
            }

            try {
                $fact = Fact::fromArray($data);
            } catch (\InvalidArgumentException $exception) {
                $problems[] = sprintf('Line %d: %s', $number + 1, $exception->getMessage());
                continue;
            }
            if (isset($seen[$fact->id])) {
                $problems[] = sprintf('Line %d: %s is used twice', $number + 1, $fact->id);
                continue;
            }
            $seen[$fact->id] = true;
            $facts[] = $fact;
        }

        return ['facts' => $facts, 'problems' => $problems];
    }

    /** @param list<Fact> $facts */
    public static function format(array $facts): string
    {
        return implode("\n", array_map(static function (Fact $fact): string {
            $data = $fact->toArray();
            if (is_array($data['object'])) {
                $data['object'] = '<' . $data['object']['@id'] . '>';
            }
            $values = array_map(static fn (string $field): string => (string) ($data[$field] ?? ''), self::FIELDS);
            while ($values !== [] && end($values) === '') {
                array_pop($values);
            }

            return implode(' | ', $values);
        }, $facts));
    }
}
