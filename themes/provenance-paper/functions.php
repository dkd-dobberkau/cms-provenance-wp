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

add_action('init', static function (): void {
    register_block_pattern_category('provenance-paper', [
        'label' => __('Provenance Paper', 'provenance-paper'),
    ]);
});
