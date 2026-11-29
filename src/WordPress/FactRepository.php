<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\WordPress;

use CmsProvenance\WordPress\Facts\Fact;
use CmsProvenance\WordPress\Facts\InvalidFact;

/**
 * Facts (Layer 3) as post meta: the list in _cps_facts, and one _cps_fact_id
 * row per Fact so that /.well-known/content-provenance/facts/{id} finds the
 * Document. Fact ids are unique across the site, because the Fact path names
 * no Document.
 */
final class FactRepository
{
    public const FACTS_META = '_cps_facts';
    public const INDEX_META = '_cps_fact_id';
    public const PROBLEMS_META = '_cps_fact_problems';
    public const TEXT_META = '_cps_facts_text';

    /**
     * The Facts that count: valid, and with an id this post holds in the index
     * (not taken by another post). Entries that fail are kept as entered, so
     * the editor can show and fix them, but they are never published.
     *
     * @return list<Fact>
     */
    public function forPost(int $postId): array
    {
        $owned = array_flip(array_map('strval', get_post_meta($postId, self::INDEX_META) ?: []));
        $facts = [];
        foreach ($this->entered($postId) as $data) {
            try {
                $fact = Fact::fromArray($data);
            } catch (\InvalidArgumentException) {
                continue;
            }
            if (isset($owned[$fact->id])) {
                $facts[] = $fact;
            }
        }

        return $facts;
    }

    /**
     * Facts as entered in the editor, valid or not.
     *
     * @return list<array<string, mixed>>
     */
    public function entered(int $postId): array
    {
        $stored = get_post_meta($postId, self::FACTS_META, true);

        return is_array($stored) ? array_values(array_filter($stored, 'is_array')) : [];
    }

    /**
     * Stores Facts as entered and decides which of them count: valid ones
     * whose id no other post uses and that appear once in this post. The
     * problems are stored for the editor and returned.
     *
     * The classic editor's text form cannot store a line that does not parse
     * as a Fact. It passes the text as entered, which is kept until the next
     * save without such lines, so the meta box shows that text again instead
     * of dropping the line. A save from the block editor passes none.
     *
     * @param list<array<string, mixed>> $entered
     * @param list<string>               $problems problems found before, such as unparsable lines
     * @param string|null                $unparsedText the text form as entered, when lines of it did not parse
     * @return list<string>
     */
    public function storeInput(int $postId, array $entered, array $problems = [], ?string $unparsedText = null): array
    {
        if ($unparsedText === null || trim($unparsedText) === '') {
            delete_post_meta($postId, self::TEXT_META);
        } else {
            // Kept as entered ("<https://…>" marks a URI object, so no tag stripping);
            // the meta box escapes it. wp_slash: update_post_meta() unslashes.
            update_post_meta($postId, self::TEXT_META, wp_slash($unparsedText));
        }

        $clean = self::sanitize($entered);
        $owned = [];
        foreach ($clean as $position => $data) {
            try {
                $fact = Fact::fromArray($data);
            } catch (InvalidFact $exception) {
                foreach ($exception->problems as $problem) {
                    /* translators: 1: position of the fact in the list, 2: the problem */
                    $problems[] = sprintf(__('Fact %1$d: %2$s', 'cms-provenance'), $position + 1, FactMessages::text($problem));
                }
                continue;
            }
            if (isset($owned[$fact->id])) {
                $problems[] = sprintf(__('Fact %1$d: the id %2$s is used twice on this page.', 'cms-provenance'), $position + 1, $fact->id);
                continue;
            }
            $owner = $this->postIdFor($fact->id, $postId);
            if ($owner !== null) {
                // Stored as data, not text: the message names the other post, and whether
                // it may do so depends on who reads it later (see problemText()).
                $problems[] = ['taken' => $fact->id, 'position' => $position + 1, 'owner' => $owner];
                continue;
            }
            $owned[$fact->id] = true;
        }

        if ($clean === []) {
            delete_post_meta($postId, self::FACTS_META);
        } else {
            update_post_meta($postId, self::FACTS_META, $clean);
        }
        delete_post_meta($postId, self::INDEX_META);
        foreach (array_keys($owned) as $factId) {
            add_post_meta($postId, self::INDEX_META, (string) $factId);
        }
        $this->saveProblems($postId, $problems);

        return $this->problems($postId);
    }

    /**
     * The shape of the Facts meta, valid Facts or not: a list of entries, each
     * cleaned. Also the meta's sanitize_callback, so writers other than the
     * editors (XML-RPC, importers) store the same shape.
     *
     * @return list<array<string, mixed>>
     */
    public static function sanitize(mixed $entered): array
    {
        return is_array($entered) ? array_values(array_map([self::class, 'clean'], array_filter($entered, 'is_array'))) : [];
    }

    /**
     * Strings trimmed and stripped of tags; an object stays a literal or {"@id": URI}.
     *
     * @param array<mixed> $data
     * @return array<string, mixed>
     */
    private static function clean(array $data): array
    {
        $text = static fn (mixed $value): string => is_scalar($value) ? trim(wp_strip_all_tags((string) $value)) : '';
        $clean = [];
        foreach (['id', 'text', 'subject', 'predicate', 'evidence', 'confidence', 'validFrom', 'validUntil'] as $key) {
            if ($text($data[$key] ?? null) !== '') {
                $clean[$key] = $text($data[$key]);
            }
        }
        $object = $data['object'] ?? '';
        $clean['object'] = is_array($object) ? ['@id' => $text($object['@id'] ?? null)] : $text($object);

        return $clean;
    }

    /** The post that holds the Fact, whatever its status, or null. */
    public function postIdFor(string $factId, int $excludePostId = 0): ?int
    {
        global $wpdb;
        $postId = $wpdb->get_var($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s AND post_id <> %d LIMIT 1",
            self::INDEX_META,
            $factId,
            $excludePostId
        ));

        return $postId === null ? null : (int) $postId;
    }

    /** @param list<string|array{taken: string, position: int, owner: int}> $problems */
    public function saveProblems(int $postId, array $problems): void
    {
        if ($problems === []) {
            delete_post_meta($postId, self::PROBLEMS_META);
        } else {
            update_post_meta($postId, self::PROBLEMS_META, array_values($problems));
        }
    }

    /** The text form as entered in the classic editor, while lines of it do not parse; null otherwise. */
    public function unparsedText(int $postId): ?string
    {
        $stored = get_post_meta($postId, self::TEXT_META, true);

        return is_string($stored) && $stored !== '' ? $stored : null;
    }

    /**
     * The stored problems as text for the current user.
     *
     * @return list<string>
     */
    public function problems(int $postId): array
    {
        $stored = get_post_meta($postId, self::PROBLEMS_META, true);

        return is_array($stored) ? array_values(array_map([$this, 'problemText'], $stored)) : [];
    }

    /**
     * A taken id names the post that holds it only to a user who may read that
     * post: the lookup covers private and unpublished posts, ids are easy to
     * guess, and the problems are shown to everyone who edits this post.
     */
    private function problemText(mixed $problem): string
    {
        if (!is_array($problem) || !isset($problem['taken'], $problem['position'], $problem['owner'])) {
            return is_scalar($problem) ? (string) $problem : '';
        }
        $owner = (int) $problem['owner'];

        return current_user_can('read_post', $owner)
            ? sprintf(__('Fact %1$d: %2$s is already used by "%3$s" (ID %4$d); fact ids must be unique across the site.', 'cms-provenance'), (int) $problem['position'], (string) $problem['taken'], get_the_title($owner), $owner)
            : sprintf(__('Fact %1$d: %2$s is already used elsewhere on the site; fact ids must be unique across the site.', 'cms-provenance'), (int) $problem['position'], (string) $problem['taken']);
    }
}
