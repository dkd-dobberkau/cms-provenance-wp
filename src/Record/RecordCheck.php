<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\Record;

/**
 * Whether a Provenance Record is complete (Section 3.1). An incomplete Record
 * claims at most L1 (Section 4). Mirrors problems() in cps_record.py of the
 * conformance suite. Framework-free.
 */
final class RecordCheck
{
    public const VOCABULARY = 'https://cms-provenance.org/ns/v1';
    private const REQUIRED_TEXT = ['@type', '@id', 'generator'];
    private const REQUIRED_DATE_TIMES = ['datePublished', 'lastSubstantiveRevision'];
    private const OPTIONAL_DATE_TIMES = ['maintainedDate', 'dateModified'];
    private const URI = '/^[A-Za-z][A-Za-z0-9+.-]*:\S+$/';
    private const DATE_TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/';

    /** @return list<string> why the Record is not complete; empty if it is */
    public static function problems(\stdClass $record): array
    {
        $problems = [];
        $context = $record->{'@context'} ?? null;
        if (!in_array(self::VOCABULARY, is_array($context) ? $context : [$context], true)) {
            $problems[] = '@context does not include the vocabulary ' . self::VOCABULARY;
        }
        foreach (self::REQUIRED_TEXT as $member) {
            if (!self::text($record->{$member} ?? null)) {
                $problems[] = $member . ' is missing';
            }
        }
        if (self::text($record->{'@id'} ?? null) && preg_match(self::URI, (string) $record->{'@id'}) !== 1) {
            $problems[] = '@id is not a URI';
        }
        foreach (self::REQUIRED_DATE_TIMES as $member) {
            if (!isset($record->{$member})) {
                $problems[] = $member . ' is missing';
            } elseif (!self::dateTime($record->{$member})) {
                $problems[] = $member . ' is not an RFC 3339 date-time';
            }
        }
        foreach (self::OPTIONAL_DATE_TIMES as $member) {
            if (isset($record->{$member}) && !self::dateTime($record->{$member})) {
                $problems[] = $member . ' is not an RFC 3339 date-time';
            }
        }

        $authors = $record->author ?? null;
        $authors = $authors instanceof \stdClass ? [$authors] : $authors;
        if (!is_array($authors) || $authors === []) {
            $problems[] = 'author is missing: at least one author is required';
        } else {
            foreach (array_values($authors) as $position => $author) {
                $id = $author instanceof \stdClass ? ($author->{'@id'} ?? null) : null;
                if (!self::text($id) || preg_match(self::URI, (string) $id) !== 1) {
                    $problems[] = sprintf('author %d has no @id URI', $position + 1);
                }
            }
        }

        foreach (array_values(is_array($record->citation ?? null) ? $record->citation : []) as $position => $source) {
            foreach (['url', 'name', 'accessDate'] as $member) {
                if (!$source instanceof \stdClass || !self::text($source->{$member} ?? null)) {
                    $problems[] = sprintf('citation %d: %s is missing', $position + 1, $member);
                }
            }
        }

        return $problems;
    }

    private static function text(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    private static function dateTime(mixed $value): bool
    {
        return is_string($value) && preg_match(self::DATE_TIME, $value) === 1;
    }
}
