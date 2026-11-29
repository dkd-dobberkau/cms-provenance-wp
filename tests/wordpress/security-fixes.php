<?php

/**
 * WordPress test for the fixes of the security review of 2026-11-29. Needs a
 * WordPress site with the plugin active:
 *
 *   ddev wp eval-file tests/wordpress/security-fixes.php
 *
 * Exits with 1 if a check fails. No strict_types: wp eval-file evaluates the file.
 * Creates posts and a contributor and deletes them again.
 */

use CmsProvenance\WordPress\WordPress\Cli;
use CmsProvenance\WordPress\WordPress\Health;
use CmsProvenance\WordPress\WordPress\Plugin;
use CmsProvenance\WordPress\WordPress\Renderer;

$failures = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failures): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok ? '' : ': ' . $detail) . "\n";
    $failures += $ok ? 0 : 1;
};

// --- A visitor's own pending comment is not signed for everyone -----------------
// WordPress shows a logged-out commenter their unapproved comments, keyed on the
// comment_author_email cookie or on ?unapproved&moderation-hash. Such a rendering
// is personal and must not be signed or stored as the post's signature.
$cookie = 'comment_author_email_' . COOKIEHASH;
$savedCookie = $_COOKIE;
$savedGet = $_GET;
try {
    unset($_COOKIE[$cookie], $_GET['unapproved'], $_GET['moderation-hash']);
    $check('an ordinary anonymous request is not personalised', Renderer::isPersonalised() === false);

    $_COOKIE[$cookie] = 'visitor@example.test';
    $check('a request with the commenter cookie is personalised', Renderer::isPersonalised() === true);
    unset($_COOKIE[$cookie]);

    $commentPostId = wp_insert_post(['post_title' => 'CPS comment test', 'post_content' => '<p>x</p>', 'post_status' => 'publish']);
    $commentId = wp_insert_comment(['comment_post_ID' => $commentPostId, 'comment_author' => 'Visitor', 'comment_author_email' => 'visitor@example.test', 'comment_content' => 'pending', 'comment_approved' => '0', 'comment_date_gmt' => gmdate('Y-m-d H:i:s')]);
    $_GET['unapproved'] = (string) $commentId;
    $_GET['moderation-hash'] = 'not-the-hash';
    $check('an unapproved link with a wrong hash is not personalised', Renderer::isPersonalised() === false);
    $_GET['moderation-hash'] = wp_hash(get_comment($commentId)->comment_date_gmt);
    $check('the moderation link right after commenting is personalised', Renderer::isPersonalised() === true);
} finally {
    $_COOKIE = $savedCookie;
    $_GET = $savedGet;
    if (isset($commentPostId)) {
        wp_delete_post($commentPostId, true);
    }
}

// --- The duplicate-id message does not reveal posts the user cannot read -------
$repository = Plugin::instance()->factRepository();
$fact = static fn (string $id): array => [['id' => $id, 'text' => 'x', 'subject' => 'https://example.org/s', 'predicate' => 'name', 'object' => 'y']];
wp_set_current_user(1);
$privateId = wp_insert_post(['post_title' => 'CPS secret plan', 'post_content' => '<p>x</p>', 'post_status' => 'private']);
$contributorId = wp_insert_user(['user_login' => 'cps-test-contributor', 'user_pass' => wp_generate_password(32), 'role' => 'contributor']);
try {
    $repository->storeInput($privateId, $fact('cps-private-probe'));

    wp_set_current_user($contributorId);
    $draftId = wp_insert_post(['post_title' => 'CPS contributor draft', 'post_content' => '<p>x</p>', 'post_status' => 'draft', 'post_author' => $contributorId]);
    $problems = $repository->storeInput($draftId, $fact('cps-private-probe'));
    $text = implode(' ', $problems);
    $check('a contributor is told the id is taken', count($problems) === 1, $text);
    $check('a contributor does not see the title of a private post', !str_contains($text, 'CPS secret plan'), $text);
    $check('a contributor does not see the ID of a private post', !str_contains($text, '(ID ' . $privateId . ')'), $text);

    wp_set_current_user(1);
    $text = implode(' ', $repository->storeInput($draftId, $fact('cps-private-probe')));
    $check('an administrator still sees which post holds the id', str_contains($text, 'CPS secret plan') && str_contains($text, '(ID ' . $privateId . ')'), $text);

    // The stored problems are shown later to whoever opens the post: an editor's
    // save must not leave the title there for the contributor to read.
    wp_set_current_user($contributorId);
    $text = implode(' ', $repository->problems($draftId));
    $check('after an administrator saved, the contributor is told the id is taken', str_contains($text, 'cps-private-probe'), $text);
    $check('after an administrator saved, the contributor does not see the title', !str_contains($text, 'CPS secret plan') && !str_contains($text, '(ID ' . $privateId . ')'), $text);
    wp_set_current_user(1);
    $text = implode(' ', $repository->problems($draftId));
    $check('an administrator reading the stored problems sees the title', str_contains($text, 'CPS secret plan'), $text);
} finally {
    wp_set_current_user(1);
    wp_delete_post($privateId, true);
    if (isset($draftId)) {
        wp_delete_post($draftId, true);
    }
    if (!is_wp_error($contributorId)) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($contributorId);
    }
}

// --- The Audit Endpoint stays closed for a blocked network site ----------------
// It answers on init, before WordPress refuses archived, spam, deleted and
// inactive sites (ms_site_check runs after init), so it checks the status itself.
use CmsProvenance\WordPress\WordPress\WellKnown;

if (!class_exists('WP_Site')) {
    require_once ABSPATH . WPINC . '/class-wp-site.php';
}
$site = static fn (array $status): WP_Site => new WP_Site((object) ($status + ['blog_id' => 9, 'archived' => '0', 'spam' => '0', 'deleted' => '0']));
$check('an active site serves the endpoint', WellKnown::siteIsBlocked($site([])) === false);
$check('an archived site does not', WellKnown::siteIsBlocked($site(['archived' => '1'])) === true);
$check('a site marked as spam does not', WellKnown::siteIsBlocked($site(['spam' => '1'])) === true);
$check('a deleted site does not', WellKnown::siteIsBlocked($site(['deleted' => '1'])) === true);
$check('a site not yet activated does not', WellKnown::siteIsBlocked($site(['deleted' => '2'])) === true);

// --- wp cps check fails when the key lies inside the web root ------------------
$result = static fn (string $status): array => ['status' => $status, 'label' => 'x', 'description' => 'x'];
$check('check passes with a good key', Cli::fails(['signing key' => $result(Health::GOOD)]) === false);
$check('check fails with a key inside the web root', Cli::fails(['signing key' => $result(Health::RECOMMENDED)]) === true);
$check('check fails with a critical endpoint', Cli::fails(['signing key' => $result(Health::GOOD), 'audit endpoint' => $result(Health::CRITICAL)]) === true);
$check('check passes with a merely recommended endpoint', Cli::fails(['signing key' => $result(Health::GOOD), 'audit endpoint' => $result(Health::RECOMMENDED)]) === false);

exit($failures === 0 ? 0 : 1);
