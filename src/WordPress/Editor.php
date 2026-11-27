<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\WordPress;

use CmsProvenance\WordPress\Facts\FactText;

/**
 * Editor surface for Layer 1: sources, "save as substantive revision" and
 * "confirm as still accurate" (Stories E-2, E-3, A-1).
 *
 * This is a classic meta box on purpose: it works in the block editor (shown
 * below the content) and in the classic editor, and it is saved by a normal
 * form post. A Gutenberg sidebar panel is the planned replacement.
 *
 * The block editor posts the meta box form on every save but never reloads
 * the box, so a ticked "substantive revision" stayed ticked and turned the
 * next typo fix into a substantive revision too. assets/editor.js clears the
 * one-shot checkboxes after each save and refreshes the dates from the
 * `cps_provenance` REST field.
 */
final class Editor
{
    public const REST_FIELD = 'cps_provenance';

    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function register(): void
    {
        add_action('add_meta_boxes', [$this, 'addMetaBox']);
        add_action('save_post', [$this, 'save'], 10, 2);
        add_action('rest_api_init', [$this, 'registerRestField']);
        add_action('enqueue_block_editor_assets', [$this, 'enqueueBlockEditorScript']);
        add_action('show_user_profile', [$this, 'profileField']);
        add_action('edit_user_profile', [$this, 'profileField']);
        add_action('personal_options_update', [$this, 'saveProfile']);
        add_action('edit_user_profile_update', [$this, 'saveProfile']);
    }

    public function addMetaBox(): void
    {
        foreach ($this->plugin->postTypes() as $postType) {
            add_meta_box('cms-provenance', __('Provenance', 'cms-provenance'), [$this, 'render'], $postType, 'side', 'default');
        }
    }

    public function render(\WP_Post $post): void
    {
        $status = $this->status($post->ID);
        wp_nonce_field('cps_save_' . $post->ID, 'cps_nonce');

        $rows = [
            'firstPublished' => __('First published', 'cms-provenance'),
            'lastSubstantiveRevision' => __('Last substantive revision', 'cms-provenance'),
            'maintainedDate' => __('Confirmed as accurate', 'cms-provenance'),
        ];
        echo '<p data-cps-none' . ($status === null ? '' : ' hidden') . '>'
            . esc_html__('The record is created when the post is first published.', 'cms-provenance') . '</p>';
        echo '<p data-cps-dates' . ($status === null ? ' hidden' : '') . '>';
        foreach ($rows as $field => $label) {
            printf(
                '<strong>%s</strong><br><span data-cps-field="%s">%s</span><br>',
                esc_html($label),
                esc_attr($field),
                esc_html($status[$field] ?? '–')
            );
        }
        echo '</p>';

        echo '<p><label><input type="checkbox" name="cps_substantive" value="1"> '
            . esc_html__('This save is a substantive revision', 'cms-provenance') . '</label><br><span class="description">'
            . esc_html__('Leave unchecked for typo fixes and technical saves.', 'cms-provenance') . '</span></p>';
        echo '<p><label><input type="checkbox" name="cps_maintained" value="1"> '
            . esc_html__('Confirm the content as still accurate', 'cms-provenance') . '</label></p>';

        echo '<p><label for="cps_sources"><strong>' . esc_html__('Sources', 'cms-provenance') . '</strong></label>'
            . '<textarea id="cps_sources" name="cps_sources" rows="4" class="widefat" placeholder="https://example.org/study | What it supports | 2026-11-26">'
            . esc_textarea($this->sourcesAsText($post->ID)) . '</textarea>'
            . '<span class="description">' . esc_html__('One per line: URL | description | access date (YYYY-MM-DD).', 'cms-provenance') . '</span></p>';

        $facts = $this->plugin->factRepository();
        $problems = $facts->problems($post->ID);
        echo '<div data-cps-fact-problems class="notice notice-warning inline"' . ($problems === [] ? ' hidden' : '') . '><ul>';
        foreach ($problems as $problem) {
            echo '<li>' . esc_html($problem) . '</li>';
        }
        echo '</ul></div>';
        echo '<p><label for="cps_facts"><strong>' . esc_html__('Facts', 'cms-provenance') . '</strong></label>'
            . '<textarea id="cps_facts" name="cps_facts" rows="5" class="widefat code" placeholder="revenue-2025 | 12.4 million EUR | https://example.org/company | revenue | 12400000 | https://example.org/report.pdf | measured">'
            . esc_textarea(FactText::format($facts->forPost($post->ID))) . '</textarea>'
            . '<span class="description">'
            . esc_html__('One per line: id | quoted words | subject URI | predicate (URI or schema.org term) | object | evidence URI | confidence (measured, estimated, asserted) | valid from | valid until. Fields after the object are optional. Write a URI object as <https://…>. The quoted words must appear in the text exactly as written, within one paragraph and without formatting in between; the first occurrence is marked.', 'cms-provenance')
            . '</span></p>';
    }

    public function save(int $postId, \WP_Post $post): void
    {
        $nonce = isset($_POST['cps_nonce']) ? sanitize_text_field(wp_unslash((string) $_POST['cps_nonce'])) : '';
        if (
            !wp_verify_nonce($nonce, 'cps_save_' . $postId)
            || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)
            || wp_is_post_revision($postId)
            || !current_user_can('edit_post', $postId)
            || !in_array($post->post_type, $this->plugin->postTypes(), true)
        ) {
            return;
        }

        update_post_meta($postId, RecordBuilder::SOURCES_META, $this->parseSources((string) wp_unslash($_POST['cps_sources'] ?? '')));
        if (isset($_POST['cps_facts'])) {
            $this->saveFacts($postId, (string) wp_unslash($_POST['cps_facts']));
        }

        $repository = $this->plugin->repository();
        if ($repository->find($postId) === null) {
            return; // not published yet; the record is created on first publication
        }
        if (!empty($_POST['cps_substantive'])) {
            $repository->touchSubstantive($postId);
        }
        if (!empty($_POST['cps_maintained'])) {
            $repository->confirmMaintained($postId);
        }
    }

    /**
     * Valid lines are stored; invalid lines and ids another post already uses
     * are reported, not stored. The fact path /facts/{id} names no Document,
     * so an id must be unique across the site.
     */
    private function saveFacts(int $postId, string $text): void
    {
        $repository = $this->plugin->factRepository();
        $parsed = FactText::parse($text);
        $problems = $parsed['problems'];
        $facts = [];
        foreach ($parsed['facts'] as $fact) {
            $owner = $repository->postIdFor($fact->id, $postId);
            if ($owner !== null) {
                $problems[] = sprintf(__('%1$s is already used by "%2$s" (ID %3$d); fact ids must be unique across the site.', 'cms-provenance'), $fact->id, get_the_title($owner), $owner);
                continue;
            }
            $facts[] = $fact;
        }

        $repository->save($postId, $facts);
        $repository->saveProblems($postId, $problems);
    }

    /** Read-only REST field, edit context only, so the editor can refresh the box after a save. */
    public function registerRestField(): void
    {
        register_rest_field($this->plugin->postTypes(), self::REST_FIELD, [
            'get_callback' => fn (array $post): ?array => current_user_can('edit_post', (int) $post['id'])
                ? ['record' => $this->status((int) $post['id']), 'factProblems' => $this->plugin->factRepository()->problems((int) $post['id'])]
                : null,
            'schema' => [
                'description' => 'Provenance record dates (RFC 3339, UTC; null before first publication) and the problems of the last facts save.',
                'type' => ['object', 'null'],
                'context' => ['edit'],
                'readonly' => true,
                'properties' => [
                    'record' => [
                        'type' => ['object', 'null'],
                        'properties' => [
                            'firstPublished' => ['type' => 'string'],
                            'lastSubstantiveRevision' => ['type' => 'string'],
                            'maintainedDate' => ['type' => ['string', 'null']],
                        ],
                    ],
                    'factProblems' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
            ],
        ]);
    }

    public function enqueueBlockEditorScript(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen === null || !in_array($screen->post_type, $this->plugin->postTypes(), true)) {
            return;
        }

        wp_enqueue_script(
            'cms-provenance-editor',
            plugins_url('assets/editor.js', CMS_PROVENANCE_FILE),
            ['wp-data', 'wp-core-data', 'wp-api-fetch', 'wp-notices'],
            CMS_PROVENANCE_VERSION,
            ['in_footer' => true]
        );
        wp_localize_script('cms-provenance-editor', 'cmsProvenanceEditor', ['field' => self::REST_FIELD]);
    }

    /** @return array{firstPublished: string, lastSubstantiveRevision: string, maintainedDate: ?string}|null */
    private function status(int $postId): ?array
    {
        $document = $this->plugin->repository()->find($postId);
        if ($document === null) {
            return null;
        }

        return [
            'firstPublished' => RecordBuilder::rfc3339((string) $document->first_published_at),
            'lastSubstantiveRevision' => RecordBuilder::rfc3339((string) $document->last_substantive_at),
            'maintainedDate' => empty($document->maintained_at) ? null : RecordBuilder::rfc3339((string) $document->maintained_at),
        ];
    }

    public function profileField(\WP_User $user): void
    {
        wp_nonce_field('cps_profile_' . $user->ID, 'cps_profile_nonce');
        echo '<h2>' . esc_html__('Provenance', 'cms-provenance') . '</h2><table class="form-table"><tr><th><label for="cps_external_identity">'
            . esc_html__('External identity', 'cms-provenance') . '</label></th><td>'
            . '<input type="url" name="cps_external_identity" id="cps_external_identity" class="regular-text" value="'
            . esc_attr((string) get_user_meta($user->ID, RecordBuilder::IDENTITY_META, true)) . '" placeholder="https://orcid.org/0000-0000-0000-0000">'
            . '<p class="description">' . esc_html__('ORCID or profile URL, published as the author URI. Without one, an opaque identifier is used.', 'cms-provenance')
            . '</p></td></tr></table>';
    }

    public function saveProfile(int $userId): void
    {
        $nonce = isset($_POST['cps_profile_nonce']) ? sanitize_text_field(wp_unslash((string) $_POST['cps_profile_nonce'])) : '';
        if (!wp_verify_nonce($nonce, 'cps_profile_' . $userId) || !current_user_can('edit_user', $userId)) {
            return;
        }

        $identity = esc_url_raw(trim((string) wp_unslash($_POST['cps_external_identity'] ?? '')), ['https']);
        if ($identity === '') {
            delete_user_meta($userId, RecordBuilder::IDENTITY_META);
        } else {
            update_user_meta($userId, RecordBuilder::IDENTITY_META, $identity);
        }
    }

    /** @return list<array{url: string, name: string, accessDate: string}> */
    private function parseSources(string $text): array
    {
        $sources = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $parts = array_map('trim', explode('|', $line));
            if (count($parts) < 3) {
                continue;
            }
            $url = esc_url_raw($parts[0], ['http', 'https']);
            $name = sanitize_text_field($parts[1]);
            $date = $parts[2];
            if ($url === '' || $name === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
                continue;
            }
            $sources[] = ['url' => $url, 'name' => $name, 'accessDate' => $date];
        }

        return $sources;
    }

    private function sourcesAsText(int $postId): string
    {
        $stored = get_post_meta($postId, RecordBuilder::SOURCES_META, true);
        if (!is_array($stored)) {
            return '';
        }

        return implode("\n", array_map(
            static fn (array $source): string => $source['url'] . ' | ' . $source['name'] . ' | ' . $source['accessDate'],
            array_filter($stored, 'is_array')
        ));
    }
}
