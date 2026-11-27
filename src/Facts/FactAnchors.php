<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\Facts;

/**
 * Wraps the quoted words of each Fact in <span id="fact-{id}">, so the Fact
 * URI resolves to them (Section 3.3). The stored content is not changed; this
 * runs on output.
 *
 * Wrapping adds an inline element around text that is already there, so the
 * canonical text (Annex A.2) stays the same. A quote is wrapped only where it
 * lies inside one text node; a quote that spans markup ("<em>published</em>
 * in 1655") is left unwrapped, and the Web Annotation still identifies it by
 * its TextQuoteSelector. A Fact whose fragment id is already in the HTML is
 * left alone.
 */
final class FactAnchors
{
    /** Elements whose content is not text of the Document. */
    private const RAW_TEXT = ['script', 'style', 'textarea', 'title', 'noscript', 'template', 'xmp', 'iframe', 'noembed', 'noframes'];

    /**
     * @param list<Fact>                        $facts
     * @param null|callable(string): list<string> $variants other spellings of a quote to try, such as the typographic form
     */
    public static function insert(string $html, array $facts, ?callable $variants = null): string
    {
        foreach ($facts as $fact) {
            if (self::hasFragment($html, $fact->fragment())) {
                continue;
            }
            $candidates = array_values(array_unique(array_merge([$fact->text], $variants !== null ? $variants($fact->text) : [])));
            foreach ($candidates as $quote) {
                $wrapped = self::wrapFirst($html, $quote, $fact);
                if ($wrapped !== null) {
                    $html = $wrapped;
                    break;
                }
            }
        }

        return $html;
    }

    public static function hasFragment(string $html, string $fragment): bool
    {
        return preg_match('/\sid\s*=\s*(["\']?)' . preg_quote($fragment, '/') . '\1(?=[\s>\/])/i', $html) === 1;
    }

    private static function wrapFirst(string $html, string $quote, Fact $fact): ?string
    {
        $tokens = preg_split('/(<!--.*?-->|<[^>]*>)/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if ($tokens === false) {
            return null;
        }

        $rawText = null;
        foreach ($tokens as $index => $token) {
            if ($token[0] === '<') {
                if ($rawText === null && preg_match('/^<([a-z][a-z0-9-]*)[\s>\/]/i', $token, $match) === 1 && in_array(strtolower($match[1]), self::RAW_TEXT, true)) {
                    $rawText = strtolower($match[1]);
                } elseif ($rawText !== null && preg_match('/^<\/' . $rawText . '\s*>/i', $token) === 1) {
                    $rawText = null;
                }
                continue;
            }
            if ($rawText !== null) {
                continue;
            }

            $text = html_entity_decode($token, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $position = mb_strpos($text, $quote, 0, 'UTF-8');
            if ($position === false) {
                continue;
            }

            $before = mb_substr($text, 0, $position, 'UTF-8');
            $after = mb_substr($text, $position + mb_strlen($quote, 'UTF-8'), null, 'UTF-8');
            $tokens[$index] = self::escape($before)
                . '<span id="' . self::escape($fact->fragment()) . '" class="cps-fact" itemscope itemtype="https://schema.org/Claim">'
                . '<span itemprop="text">' . self::escape($quote) . '</span></span>'
                . self::escape($after);

            return implode('', $tokens);
        }

        return null;
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
