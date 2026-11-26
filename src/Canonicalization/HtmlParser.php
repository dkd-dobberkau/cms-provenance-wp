<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\Canonicalization;

/**
 * Parses published HTML with an HTML5 parser (Annex A.1 asks for the WHATWG
 * parsing algorithm).
 *
 * PHP 8.4 ships one (\Dom\HTMLDocument). Most WordPress hosts run older PHP,
 * so on those the Masterminds HTML5 parser is used. Both give a DOM whose
 * nodes expose nodeType, localName, childNodes, parentNode, data,
 * hasAttribute() and getAttribute(), which is all CanonicalText relies on.
 * That keeps one traversal for both parsers.
 *
 * The two parsers can differ on malformed markup. The conformance vectors
 * decide whether a given parser is good enough; see tests/run.php.
 */
final class HtmlParser
{
    public static function parse(string $html): object
    {
        if (class_exists('Dom\\HTMLDocument')) {
            return \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
        }

        $parser = new \Masterminds\HTML5(['disable_html_ns' => true]);

        return $parser->loadHTML(self::decodeSupplementaryReferences($html));
    }

    /**
     * Masterminds decodes numeric character references with mb_decode_numericentity()
     * and a mask that its own source marks "UNTESTED: may fail on some planes". In
     * practice references above U+FFFF, such as &#917537; (a tag character that
     * A.2.4 step 1 removes), stay as literal text, and the hash then differs from
     * every conforming implementation. The conformance vector 02-invisible-and-unicode
     * catches this.
     *
     * Code points above U+FFFF are never markup, so decoding them before parsing
     * gives the result the HTML tokenizer would. Everything else is left to the
     * parser (this includes the windows-1252 remapping of U+0080 to U+009F and
     * the replacement of surrogates and out-of-range values).
     *
     * Known limit: inside raw-text elements that are not excluded by A.2.2 (xmp,
     * noembed, noframes) references must stay undecoded; this shim decodes them.
     * Such elements do not occur in WordPress themes in practice.
     */
    private static function decodeSupplementaryReferences(string $html): string
    {
        if (!str_contains($html, '&#')) {
            return $html;
        }

        return (string) preg_replace_callback(
            '/&#(?:[xX]([0-9a-fA-F]{1,8})|([0-9]{1,8}));?/',
            static function (array $match): string {
                $codePoint = ($match[1] ?? '') !== '' ? hexdec($match[1]) : (int) ($match[2] ?? 0);

                return ($codePoint >= 0x10000 && $codePoint <= 0x10FFFF)
                    ? (string) mb_chr((int) $codePoint, 'UTF-8')
                    : $match[0];
            },
            $html
        );
    }

    public static function parserName(): string
    {
        return class_exists('Dom\\HTMLDocument') ? 'Dom\\HTMLDocument (PHP ' . PHP_VERSION . ')' : 'Masterminds\\HTML5';
    }
}
