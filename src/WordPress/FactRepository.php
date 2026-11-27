<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\WordPress;

use CmsProvenance\WordPress\Facts\Fact;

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

    /** @return list<Fact> */
    public function forPost(int $postId): array
    {
        $stored = get_post_meta($postId, self::FACTS_META, true);
        if (!is_array($stored)) {
            return [];
        }

        $facts = [];
        foreach ($stored as $data) {
            try {
                $facts[] = Fact::fromArray(is_array($data) ? $data : []);
            } catch (\InvalidArgumentException) {
                continue; // stored data is validated on save; skip anything that no longer passes
            }
        }

        return $facts;
    }

    /** @param list<Fact> $facts */
    public function save(int $postId, array $facts): void
    {
        if ($facts === []) {
            delete_post_meta($postId, self::FACTS_META);
        } else {
            update_post_meta($postId, self::FACTS_META, array_map(static fn (Fact $fact): array => $fact->toArray(), $facts));
        }

        delete_post_meta($postId, self::INDEX_META);
        foreach ($facts as $fact) {
            add_post_meta($postId, self::INDEX_META, $fact->id);
        }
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

    /** @param list<string> $problems */
    public function saveProblems(int $postId, array $problems): void
    {
        if ($problems === []) {
            delete_post_meta($postId, self::PROBLEMS_META);
        } else {
            update_post_meta($postId, self::PROBLEMS_META, array_values($problems));
        }
    }

    /** @return list<string> */
    public function problems(int $postId): array
    {
        $stored = get_post_meta($postId, self::PROBLEMS_META, true);

        return is_array($stored) ? array_values(array_map('strval', $stored)) : [];
    }
}
