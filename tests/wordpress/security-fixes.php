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

// Test code ships inside the plugin directory: never run it over HTTP.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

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

// --- Only the canonical rendering of a post is signed ---------------------------
// One signature row per post is what the Audit Endpoint publishes, so variants
// (oEmbed view, page 2, comment pages, reply links) must not replace it.
$gatePostId = wp_insert_post(['post_title' => 'CPS gate test', 'post_content' => '<p>One</p><!--nextpage--><p>Two</p>', 'post_status' => 'publish']);
$savedQuery = $GLOBALS['wp_query'];
$savedGet = $_GET;
try {
    $at = static function (array $vars) use ($gatePostId): bool {
        $GLOBALS['wp_query'] = new WP_Query(['p' => $gatePostId] + $vars);
        $GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];

        return Renderer::isVariant();
    };
    $_GET = [];
    $check('the canonical rendering is no variant', $at([]) === false);
    $check('the oEmbed view is a variant', $at(['embed' => true]) === true);
    $check('page 2 of a paginated post is a variant', $at(['page' => 2]) === true);
    $check('a comment page is a variant', $at(['cpage' => 2]) === true);
    $_GET = ['replytocom' => '5'];
    $check('a reply link is a variant', $at([]) === true);
    $_GET = [];
    add_filter('cms_provenance_should_sign', '__return_false');
    $check('the filter can exclude a rendering', $at([]) === true);
    remove_filter('cms_provenance_should_sign', '__return_false');
} finally {
    $GLOBALS['wp_query'] = $savedQuery;
    $GLOBALS['wp_the_query'] = $savedQuery;
    $_GET = $savedGet;
    wp_delete_post($gatePostId, true);
}

// --- Sources are validated when the record is built, not only when stored -------
global $wpdb;
$sourcePostId = wp_insert_post(['post_title' => 'CPS legacy sources', 'post_content' => '<p>x</p>', 'post_status' => 'publish']);
try {
    // A row written before the sanitize_callback existed, straight into the table.
    $wpdb->insert($wpdb->postmeta, ['post_id' => $sourcePostId, 'meta_key' => '_cps_sources', 'meta_value' => serialize([
        ['url' => 'javascript:alert(1)', 'name' => 'Legacy', 'accessDate' => 'yesterday'],
        ['url' => 'https://example.org/', 'name' => 'Good', 'accessDate' => '2026-01-01'],
    ])]);
    wp_cache_delete($sourcePostId, 'post_meta');
    $record = (new CmsProvenance\WordPress\WordPress\RecordBuilder())->build(get_post($sourcePostId), (object) ['document_uri' => 'urn:uuid:00000000-0000-4000-8000-000000000009', 'first_published_at' => '2026-01-01 00:00:00', 'last_substantive_at' => '2026-01-01 00:00:00', 'maintained_at' => null], 3);
    $urls = array_map(static fn (object $source): string => $source->url, $record->citation ?? []);
    $check('a stored javascript: source is not signed', $urls === ['https://example.org/'], implode(', ', $urls));
} finally {
    wp_delete_post($sourcePostId, true);
}

// --- Facts and sources are cleaned on every write, not only by the editors -------
// XML-RPC custom_fields and other callers of update_post_meta() bypass the
// editors' save handlers; a sanitize_callback catches all of them.
$metaPostId = wp_insert_post(['post_title' => 'CPS meta test', 'post_content' => '<p>x</p>', 'post_status' => 'draft']);
try {
    update_post_meta($metaPostId, '_cps_sources', [
        ['url' => 'javascript:alert(1)', 'name' => 'Bad', 'accessDate' => '2026-01-01'],
        ['url' => 'https://example.org/', 'name' => '<b>Good</b>', 'accessDate' => '2026-01-01'],
        ['url' => new stdClass(), 'name' => 'Object', 'accessDate' => '2026-01-01'],
        'not a row',
    ]);
    $stored = get_post_meta($metaPostId, '_cps_sources', true);
    $check('only valid sources are stored', $stored === [['url' => 'https://example.org/', 'name' => 'Good', 'accessDate' => '2026-01-01']], var_export($stored, true));

    update_post_meta($metaPostId, '_cps_facts', [
        ['id' => 'a', 'text' => '<b>Paris</b>', 'subject' => 'https://e.org/s', 'predicate' => 'name', 'object' => 'v', 'extra' => 'x'],
        ['id' => new stdClass(), 'text' => 'x', 'object' => ['@id' => new stdClass()]],
        'not a fact',
    ]);
    $stored = get_post_meta($metaPostId, '_cps_facts', true);
    $check('facts are stored cleaned, as entered', is_array($stored) && count($stored) === 2 && ($stored[0]['text'] ?? '') === 'Paris' && !isset($stored[0]['extra']), var_export($stored, true));
    $check('object members in a fact are dropped, not stored', is_array($stored) && !isset($stored[1]['id']) && ($stored[1]['object'] ?? null) === ['@id' => ''], var_export($stored, true));
} finally {
    wp_delete_post($metaPostId, true);
}

// --- Deleting a network site drops its provenance tables -----------------------
global $wpdb;
$dropped = apply_filters('wpmu_drop_tables', [$wpdb->get_blog_prefix(5) . 'posts'], 5);
$check('site deletion drops the documents table', in_array($wpdb->get_blog_prefix(5) . 'cps_documents', $dropped, true), implode(', ', $dropped));
$check('site deletion drops the signatures table', in_array($wpdb->get_blog_prefix(5) . 'cps_signatures', $dropped, true), implode(', ', $dropped));

// --- Plugin (de)activation and updates invalidate the stored signatures --------
// The signature table is a cache; the test empties it, the next page view refills it.
$repository = Plugin::instance()->repository();
$signedAgain = static function () use ($repository): void {
    $repository->saveSignature(999999, str_repeat('0', 64), 'sha256:' . str_repeat('0', 64), 'test', '{}');
};
foreach ([
    'a plugin activated on this site' => static fn () => do_action('activated_plugin', 'x/x.php', false),
    'a plugin activated network-wide' => static fn () => do_action('activated_plugin', 'x/x.php', true),
    'a plugin deactivated network-wide' => static fn () => do_action('deactivated_plugin', 'x/x.php', true),
    // Core's own callbacks on this hook need a real upgrader: call ours only.
    'an update' => static fn () => has_action('upgrader_process_complete', [$repository, 'invalidateNetwork']) !== false && $repository->invalidateNetwork(),
] as $event => $trigger) {
    $signedAgain();
    $trigger();
    $check($event . ' invalidates the signatures', $repository->signature(999999) === null);
}
$repository->invalidate(999999);

// --- wp cps keys: a refused key operation is a CLI error, not a fatal error -----
// The site has an active key, so generate is refused. Run in its own process:
// WP_CLI::error() ends the process it runs in.
$generate = WP_CLI::runcommand('cps keys generate', ['return' => 'all', 'launch' => true, 'exit_error' => false]);
$check('generate with an active key exits with 1', $generate->return_code === 1, (string) $generate->return_code);
$check('generate with an active key names the reason', str_contains($generate->stderr, 'Error: An active key exists'), $generate->stderr);
$check('generate with an active key is no fatal error', !str_contains($generate->stderr . $generate->stdout, 'Fatal error') && !str_contains($generate->stderr . $generate->stdout, 'critical error'), $generate->stderr);

// --- wp cps check fails when the key lies inside the web root ------------------
$result = static fn (string $status): array => ['status' => $status, 'label' => 'x', 'description' => 'x'];
$check('check passes with a good key', Cli::fails(['signing key' => $result(Health::GOOD)]) === false);
$check('check fails with a key inside the web root', Cli::fails(['signing key' => $result(Health::RECOMMENDED)]) === true);
$check('check fails with a critical endpoint', Cli::fails(['signing key' => $result(Health::GOOD), 'audit endpoint' => $result(Health::CRITICAL)]) === true);
$check('check passes with a merely recommended endpoint', Cli::fails(['signing key' => $result(Health::GOOD), 'audit endpoint' => $result(Health::RECOMMENDED)]) === false);

exit($failures === 0 ? 0 : 1);
