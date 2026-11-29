<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\WordPress;

/**
 * Sources of a post (the Record's `citation`): http(s) URL, name, access date.
 * Entered as fields in the block editor sidebar or as lines in the classic
 * meta box; both go through fromRows().
 */
final class SourceList
{
    /**
     * Valid sources only; rows without a URL, a name or a YYYY-MM-DD date are dropped.
     *
     * @param array<mixed> $rows
     * @return list<array{url: string, name: string, accessDate: string}>
     */
    public static function fromRows(array $rows): array
    {
        $sources = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            // Rows can come from any writer of the meta (XML-RPC, importers): no casts of non-scalars.
            $field = static fn (string $key): string => is_scalar($row[$key] ?? null) ? (string) $row[$key] : '';
            $url = esc_url_raw(trim($field('url')), ['http', 'https']);
            $name = sanitize_text_field($field('name'));
            $date = trim($field('accessDate'));
            if ($url === '' || $name === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
                continue;
            }
            $sources[] = ['url' => $url, 'name' => $name, 'accessDate' => $date];
        }

        return $sources;
    }

    /** @return list<array{url: string, name: string, accessDate: string}> one source per line: URL | name | date */
    public static function fromText(string $text): array
    {
        $rows = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $parts = array_map('trim', explode('|', $line));
            $rows[] = ['url' => $parts[0] ?? '', 'name' => $parts[1] ?? '', 'accessDate' => $parts[2] ?? ''];
        }

        return self::fromRows($rows);
    }

    /** @param array<mixed> $stored */
    public static function asText(array $stored): string
    {
        return implode("\n", array_map(
            static fn (array $source): string => $source['url'] . ' | ' . $source['name'] . ' | ' . $source['accessDate'],
            self::fromRows($stored)
        ));
    }
}
