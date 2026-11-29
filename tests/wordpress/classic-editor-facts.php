<?php

/**
 * WordPress test: the classic editor's Facts meta box keeps a line that does
 * not parse, instead of dropping it on save. Needs a WordPress site with the
 * plugin active:
 *
 *   ddev wp eval-file tests/wordpress/classic-editor-facts.php
 *
 * Exits with 1 if a check fails. No strict_types: wp eval-file evaluates the file. Creates a draft and deletes it again.
 */

// Test code ships inside the plugin directory: never run it over HTTP.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use CmsProvenance\WordPress\WordPress\Editor;
use CmsProvenance\WordPress\WordPress\Plugin;

wp_set_current_user(1);
$editor = new Editor(Plugin::instance());
$repository = Plugin::instance()->factRepository();
$postId = wp_insert_post(['post_title' => 'CPS classic editor test', 'post_content' => '<p>Paris is a city.</p>', 'post_status' => 'draft']);

/** Saves the meta box with $text, as the classic editor posts it, and returns the text the box shows next. */
$save = static function (string $text) use ($editor, $postId): string {
    $_POST = ['cps_nonce' => wp_create_nonce('cps_save_' . $postId), 'cps_sources' => '', 'cps_facts' => wp_slash($text)];
    $editor->save($postId, get_post($postId));
    ob_start();
    $editor->render(get_post($postId));
    preg_match('#<textarea id="cps_facts"[^>]*>(.*?)</textarea>#s', (string) ob_get_clean(), $match);

    return html_entity_decode($match[1] ?? '', ENT_QUOTES);
};
$failures = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failures): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok ? '' : ': ' . $detail) . "\n";
    $failures += $ok ? 0 : 1;
};

try {
    $valid = 'paris-classic-test | Paris | https://en.wikipedia.org/wiki/Paris | containedInPlace | <https://en.wikipedia.org/wiki/France>';
    $text = "broken-line | wo\\rds | not-a-uri | name | v\n" . $valid;

    $shown = $save($text);
    $check('an unparsable line stays, in order, with backslashes and <URI> objects', $shown === $text, $shown);
    $check('the valid line is stored as a Fact', count($repository->forPost($postId)) === 1);

    $shown = $save($valid);
    $check('once fixed, the box shows the stored Facts', $repository->unparsedText($postId) === null && $shown === $valid, $shown);

    // Another post already holds the id: the fact does not count, but stays in the box.
    $otherId = wp_insert_post(['post_title' => 'CPS classic editor test, other', 'post_content' => '<p>Paris.</p>', 'post_status' => 'draft']);
    $taken = 'taken-classic-test | Paris | https://en.wikipedia.org/wiki/Paris | name | Paris';
    $repository->storeInput($otherId, [['id' => 'taken-classic-test', 'text' => 'Paris', 'subject' => 'https://en.wikipedia.org/wiki/Paris', 'predicate' => 'name', 'object' => 'Paris']]);
    $shown = $save($valid . "\n" . $taken);
    $check('a fact whose id another post uses stays in the box', $shown === $valid . "\n" . $taken && count($repository->forPost($postId)) === 1, $shown);

    $save($text);
    $repository->storeInput($postId, $repository->entered($postId));
    $check('a save from the block editor clears the kept text', $repository->unparsedText($postId) === null);
} finally {
    wp_delete_post($postId, true);
    if (isset($otherId)) {
        wp_delete_post($otherId, true);
    }
}

exit($failures === 0 ? 0 : 1);
