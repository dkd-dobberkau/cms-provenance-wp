<?php
/**
 * Provenance Paper: theme setup.
 *
 * Everything visual lives in theme.json and assets/css/theme.css. This file
 * only loads that stylesheet and registers the block styles the patterns use.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

add_action('after_setup_theme', static function (): void {
    load_theme_textdomain('provenance-paper', get_template_directory() . '/languages');
    add_editor_style('assets/css/theme.css');
});

add_action('wp_enqueue_scripts', static function (): void {
    $theme = wp_get_theme();
    wp_enqueue_style(
        'provenance-paper',
        get_template_directory_uri() . '/assets/css/theme.css',
        [],
        (string) $theme->get('Version')
    );
    // CSS cannot translate: the label of the made-up record card comes in as a
    // custom property. Quotes and backslashes are escaped, angle brackets dropped.
    $exampleLabel = str_replace(['<', '>', "\r", "\n"], ['', '', ' ', ' '], __('Example', 'provenance-paper'));
    wp_add_inline_style('provenance-paper', ':root{--pp-example-label:"' . addcslashes($exampleLabel, '"\\') . '"}');

    wp_enqueue_script(
        'provenance-paper-record-panel',
        get_template_directory_uri() . '/assets/js/record-panel.js',
        [],
        (string) $theme->get('Version'),
        ['in_footer' => true, 'strategy' => 'defer']
    );
    wp_localize_script('provenance-paper-record-panel', 'provenancePaperPanel', [
        'signedRecord' => __('Signed record', 'provenance-paper'),
        'unsignedRecord' => __('Unsigned record', 'provenance-paper'),
        'signed' => __('Signed', 'provenance-paper'),
        'recorded' => __('Recorded', 'provenance-paper'),
        'noKey' => __('no key yet', 'provenance-paper'),
        'pending' => __('pending', 'provenance-paper'),
        /* translators: 1: conformance level such as L4, 2: "signed with Ed25519" or "not signed" */
        'level' => __('Provenance record, level %1$s, %2$s', 'provenance-paper'),
        /* translators: %s: signature algorithm */
        'signedWith' => __('signed with %s', 'provenance-paper'),
        'notSigned' => __('not signed', 'provenance-paper'),
        /* translators: %s: date the source was accessed */
        'accessed' => __('accessed %s', 'provenance-paper'),
        'noListing' => __('no listing', 'provenance-paper'),
        'endpoint' => home_url('/.well-known/content-provenance'),
    ]);
});

add_action('init', static function (): void {
    $styles = [
        'core/paragraph' => [
            'eyebrow' => __('Eyebrow', 'provenance-paper'),
            'lead' => __('Lead', 'provenance-paper'),
        ],
        'core/code' => [
            'record-card' => __('Record card', 'provenance-paper'),
        ],
        'core/group' => [
            'stamp' => __('Stamp', 'provenance-paper'),
            'note' => __('Note', 'provenance-paper'),
        ],
        'core/post-template' => [
            'log' => __('Log', 'provenance-paper'),
        ],
    ];

    foreach ($styles as $block => $variants) {
        foreach ($variants as $name => $label) {
            register_block_style($block, ['name' => $name, 'label' => $label]);
        }
    }
});

/*
 * Favicon for sites without a site icon. A site icon set in the Customizer or
 * Site Editor wins. With a link in the head, browsers do not request
 * /favicon.ico, which nginx answers with 404 when the file is missing.
 */
add_action('wp_head', static function (): void {
    if (has_site_icon()) {
        return;
    }
    printf(
        '<link rel="icon" href="%s" type="image/svg+xml">' . "\n",
        esc_url(get_template_directory_uri() . '/assets/favicon.svg')
    );
}, 99);

add_action('init', static function (): void {
    register_block_pattern_category('provenance-paper', [
        'label' => __('Provenance Paper', 'provenance-paper'),
    ]);
});

/**
 * Bind the header navigation to the menu with the slug "primary".
 *
 * A template part in the theme cannot name a menu by ID. Without a ref,
 * WordPress shows the most recently created menu, so any new or re-saved
 * menu silently replaces the header. A menu with the slug "primary" wins;
 * without one, WordPress keeps its own fallback.
 */
add_filter('render_block_data', static function (array $block): array {
    if (
        ($block['blockName'] ?? '') !== 'core/navigation'
        || !empty($block['attrs']['ref'])
        || !str_contains((string) ($block['attrs']['className'] ?? ''), 'pp-nav')
    ) {
        return $block;
    }

    $menuId = provenance_paper_primary_menu_id();
    if ($menuId !== null) {
        $block['attrs']['ref'] = $menuId;
    }

    return $block;
});

function provenance_paper_primary_menu_id(): ?int
{
    static $menuId = false;
    if ($menuId === false) {
        $menu = get_page_by_path('primary', OBJECT, 'wp_navigation');
        $menuId = $menu instanceof WP_Post && $menu->post_status === 'publish' ? $menu->ID : null;
    }

    return $menuId;
}
