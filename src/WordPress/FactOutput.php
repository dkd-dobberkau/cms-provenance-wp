<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\WordPress;

use CmsProvenance\WordPress\Facts\FactAnchors;

/**
 * Wraps the quoted words of a post's Facts in <span id="fact-{id}"> on output
 * (Section 3.3). The stored content is not changed.
 *
 * Runs late on the_content, after wptexturize (10), shortcodes (11) and
 * wp_filter_content_tags (12), so it sees the text as served. The typographic
 * form of a quote is tried as well: editors type "it's", the page shows
 * "it’s".
 */
final class FactOutput
{
    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function register(): void
    {
        add_filter('the_content', [$this, 'anchor'], 20);
    }

    public function anchor(string $content): string
    {
        $post = get_post();
        if (!$post instanceof \WP_Post || !in_array($post->post_type, $this->plugin->postTypes(), true)) {
            return $content;
        }

        $facts = $this->plugin->factRepository()->forPost($post->ID);
        if ($facts === []) {
            return $content;
        }

        return FactAnchors::insert($content, $facts, [self::class, 'otherSpellings']);
    }

    /**
     * Forms in which a quote may appear on the page besides the one the editor
     * typed: the typographic form wptexturize gives it ("it's" -> "it’s").
     * Used for anchoring and, by the Renderer, to put the words as shown into
     * the claim, which must quote the Document exactly (Section 3.3).
     *
     * @return list<string>
     */
    public static function otherSpellings(string $quote): array
    {
        $typographic = html_entity_decode(wptexturize($quote), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return $typographic === $quote ? [] : [$typographic];
    }
}
