<?php
/**
 * Rebuilds the content of https://demo.cms-provenance.org/ in WordPress.
 *
 * Run through WP-CLI as an administrator, so that the fact markup
 * (itemscope, itemtype, itemprop) is not stripped by kses:
 *
 *     wp eval-file demo/import.php --user=admin
 *
 * Safe to run again: pages are matched by slug, the author by login, the
 * image by its file hash and the menu by its title.
 *
 * No declare(strict_types=1): wp eval-file runs this file through eval(),
 * where the declaration is not allowed.
 */

if (!defined('WP_CLI') || !WP_CLI) {
    exit(1);
}

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

const CPS_DEMO_DIR = __DIR__;
const CPS_DEMO_HASH_META = '_cps_demo_sha256';
const CPS_DEMO_NAV_TITLE = 'Demo navigation';

if (!current_user_can('unfiltered_html')) {
    WP_CLI::error('Run as an administrator (--user=admin), otherwise the fact markup is stripped.');
}

$manifest = json_decode((string) file_get_contents(CPS_DEMO_DIR . '/pages.json'), true, 512, JSON_THROW_ON_ERROR);

// The demo is in English.
update_option('WPLANG', '');
update_option('blogname', $manifest['site']['title']);
update_option('blogdescription', $manifest['site']['tagline']);
WP_CLI::log('Site: ' . $manifest['site']['title'] . ' (en_US)');

$authorId = cps_demo_author();
$image = cps_demo_image($manifest['pages'], $authorId);

$pageIds = [];
foreach ($manifest['pages'] as $page) {
    $pageIds[$page['slug']] = cps_demo_page($page, $authorId, $image);
}

$front = array_values(array_filter($manifest['pages'], static fn (array $page): bool => !empty($page['front'])));
if ($front !== []) {
    update_option('show_on_front', 'page');
    update_option('page_on_front', $pageIds[$front[0]['slug']]);
    WP_CLI::log('Front page: ' . $front[0]['title']);
}

cps_demo_navigation($manifest['pages'], $pageIds);

WP_CLI::success(count($pageIds) . ' pages imported from ' . $manifest['source']);

function cps_demo_author(): int
{
    $user = get_user_by('login', 'editorial');
    if ($user instanceof WP_User) {
        return $user->ID;
    }

    $id = wp_insert_user([
        'user_login' => 'editorial',
        'user_pass' => wp_generate_password(32),
        'user_email' => 'editorial@example.org',
        'display_name' => 'Demo editorial team',
        'nickname' => 'Demo editorial team',
        'role' => 'editor',
    ]);
    if (is_wp_error($id)) {
        WP_CLI::error('Author: ' . $id->get_error_message());
    }
    WP_CLI::log('Author created: Demo editorial team');

    return (int) $id;
}

/**
 * @param list<array<string, mixed>> $pages
 * @return array{id: int, url: string}|null
 */
function cps_demo_image(array $pages, int $authorId): ?array
{
    $files = array_values(array_filter(array_column($pages, 'image')));
    if ($files === []) {
        return null;
    }

    $path = CPS_DEMO_DIR . '/' . $files[0];
    $hash = hash_file('sha256', $path);
    $existing = get_posts([
        'post_type' => 'attachment',
        'post_status' => 'inherit',
        'meta_key' => CPS_DEMO_HASH_META,
        'meta_value' => $hash,
        'fields' => 'ids',
        'numberposts' => 1,
    ]);

    if ($existing !== []) {
        $id = (int) $existing[0];
    } else {
        // media_handle_sideload moves the file, so hand it a copy.
        $copy = wp_tempnam(basename($path));
        copy($path, $copy);
        $id = media_handle_sideload(['name' => basename($path), 'tmp_name' => $copy], 0, null, ['post_author' => $authorId]);
        if (is_wp_error($id)) {
            WP_CLI::error('Image: ' . $id->get_error_message());
        }
        update_post_meta($id, CPS_DEMO_HASH_META, $hash);
        WP_CLI::log('Image imported: ' . basename($path));
    }

    $url = (string) wp_get_attachment_url($id);
    $served = get_attached_file($id);
    if ($served === false || hash_file('sha256', $served) !== $hash) {
        WP_CLI::warning('The served image differs from the original; its C2PA manifest may be lost.');
    }

    return ['id' => $id, 'url' => wp_make_link_relative($url)];
}

/**
 * @param array<string, mixed>                 $page
 * @param array{id: int, url: string}|null     $image
 */
function cps_demo_page(array $page, int $authorId, ?array $image): int
{
    $content = (string) file_get_contents(CPS_DEMO_DIR . '/content/' . $page['slug'] . '.html');
    if (str_contains($content, '__IMAGE_')) {
        if ($image === null) {
            WP_CLI::error('Page ' . $page['slug'] . ' needs an image.');
        }
        $content = str_replace(['__IMAGE_ID__', '__IMAGE_URL__'], [(string) $image['id'], $image['url']], $content);
    }

    $data = [
        'post_type' => 'page',
        'post_status' => 'publish',
        'post_title' => $page['title'],
        'post_name' => $page['slug'],
        'post_content' => $content,
        'post_author' => $authorId,
        'menu_order' => (int) $page['order'],
        'comment_status' => 'closed',
        'ping_status' => 'closed',
    ];

    $existing = get_page_by_path($page['slug'], OBJECT, 'page');
    if ($existing instanceof WP_Post) {
        $data['ID'] = $existing->ID;
        $id = wp_update_post(wp_slash($data), true);
        $verb = 'updated';
    } else {
        $id = wp_insert_post(wp_slash($data), true);
        $verb = 'created';
    }
    if (is_wp_error($id)) {
        WP_CLI::error('Page ' . $page['slug'] . ': ' . $id->get_error_message());
    }

    // Read by CmsProvenance\WordPress\WordPress\RecordBuilder::sources() and emitted as `citation`.
    update_post_meta($id, '_cps_sources', $page['sources']);

    // Layer 3: the same validation as the editor; a broken demo fact stops the import.
    $facts = [];
    foreach ($page['facts'] ?? [] as $data) {
        try {
            $facts[] = \CmsProvenance\WordPress\Facts\Fact::fromArray($data);
        } catch (\InvalidArgumentException $exception) {
            WP_CLI::error('Page ' . $page['slug'] . ', fact ' . $exception->getMessage());
        }
    }
    $problems = \CmsProvenance\WordPress\WordPress\Plugin::instance()->factRepository()->storeInput(
        (int) $id,
        array_map(static fn ($fact): array => $fact->toArray(), $facts)
    );
    if ($problems !== []) {
        WP_CLI::error('Page ' . $page['slug'] . ': ' . implode(' ', $problems));
    }

    $anchored = preg_match_all('/id="fact-[^"]+"/', $content);
    WP_CLI::log(sprintf('Page %s: %s (%d sources, %d facts, %d already anchored in the content)', $verb, $page['title'], count($page['sources']), count($facts), $anchored));

    return (int) $id;
}

/**
 * The header navigation block falls back to the most recent wp_navigation post.
 *
 * @param list<array<string, mixed>> $pages
 * @param array<string, int>         $pageIds
 */
function cps_demo_navigation(array $pages, array $pageIds): void
{
    $links = [];
    foreach ($pages as $page) {
        if (!empty($page['front'])) {
            continue;
        }
        $id = $pageIds[$page['slug']];
        $links[] = cps_demo_nav_link($page['title'], (string) get_permalink($id), $id);
    }
    $links[] = cps_demo_nav_link('Audit listing', home_url('/.well-known/content-provenance'));
    $links[] = cps_demo_nav_link('Vocabulary', 'https://cms-provenance.org/ns/v1');
    $links[] = cps_demo_nav_link('cms-provenance.org', 'https://cms-provenance.org/');

    // The theme binds its header to the menu with the slug "primary" (see provenance-paper/functions.php).
    $data = [
        'post_type' => 'wp_navigation',
        'post_status' => 'publish',
        'post_title' => CPS_DEMO_NAV_TITLE,
        'post_name' => 'primary',
        'post_content' => implode("\n", $links),
    ];

    $existing = get_page_by_path('primary', OBJECT, 'wp_navigation')
        ?? (get_posts(['post_type' => 'wp_navigation', 'title' => CPS_DEMO_NAV_TITLE, 'numberposts' => 1, 'post_status' => 'publish'])[0] ?? null);
    if ($existing instanceof WP_Post) {
        $data['ID'] = $existing->ID;
        $menuId = wp_update_post(wp_slash($data), true);
    } else {
        $menuId = wp_insert_post(wp_slash($data), true);
    }
    if (is_wp_error($menuId)) {
        WP_CLI::error('Navigation: ' . $menuId->get_error_message());
    }
    WP_CLI::log('Navigation: ' . count($links) . ' links (slug "primary")');

    // WordPress creates a menu holding only a page list when a theme first renders
    // a navigation block without one. Left in place, it shows up as a second menu.
    foreach (get_posts(['post_type' => 'wp_navigation', 'post_status' => 'any', 'numberposts' => -1, 'exclude' => [(int) $menuId]]) as $menu) {
        if (trim(preg_replace('/\s+/', ' ', $menu->post_content)) === '<!-- wp:page-list /-->') {
            wp_delete_post($menu->ID, true);
            WP_CLI::log('Removed auto-created menu: ' . $menu->post_title . ' (ID ' . $menu->ID . ')');
        }
    }
}

function cps_demo_nav_link(string $label, string $url, int $pageId = 0): string
{
    $attributes = ['label' => $label, 'url' => $url, 'kind' => $pageId > 0 ? 'post-type' : 'custom'];
    if ($pageId > 0) {
        $attributes += ['type' => 'page', 'id' => $pageId];
    }

    return '<!-- wp:navigation-link ' . wp_json_encode($attributes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' /-->';
}
