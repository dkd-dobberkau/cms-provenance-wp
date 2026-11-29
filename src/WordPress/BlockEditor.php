<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\WordPress;

/**
 * Block editor: the "Provenance" sidebar panel and the "Fact" toolbar button
 * (assets/sidebar.js).
 *
 * Facts and sources are post meta registered for the REST API, so the editor
 * saves them with the post, tracks unsaved changes and offers undo. The server
 * still decides: after each save, rest_after_insert checks what arrived
 * (FactRepository::storeInput, SourceList) and reports problems through the
 * `cps_provenance` field of the response.
 *
 * "Substantive revision" and "confirm as accurate" are actions, not data: the
 * sidebar calls the revision route after a successful save and then clears
 * them, so they never carry over to the next save.
 */
final class BlockEditor
{
    private const ROUTE_NAMESPACE = 'cms-provenance/v1';

    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function register(): void
    {
        add_action('init', [$this, 'registerMeta'], 20);
        add_action('rest_api_init', [$this, 'registerRest']);
        add_action('enqueue_block_editor_assets', [$this, 'enqueue']);
    }

    public function registerMeta(): void
    {
        $auth = static fn (bool $allowed, string $metaKey, int $postId): bool => current_user_can('edit_post', $postId);
        $string = ['type' => 'string'];

        foreach ($this->plugin->postTypes() as $postType) {
            register_post_meta($postType, FactRepository::FACTS_META, [
                'single' => true,
                'type' => 'array',
                'default' => [],
                'auth_callback' => $auth,
                // For every writer, not only the editors: XML-RPC custom_fields store raw values.
                'sanitize_callback' => [FactRepository::class, 'sanitize'],
                'show_in_rest' => ['schema' => [
                    'type' => 'array',
                    'context' => ['edit'], // entered data, valid or not; the published part is in the record
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => [
                            'id' => $string,
                            'text' => $string,
                            'subject' => $string,
                            'predicate' => $string,
                            'object' => ['type' => ['string', 'object'], 'properties' => ['@id' => $string]],
                            'evidence' => $string,
                            'confidence' => $string,
                            'validFrom' => $string,
                            'validUntil' => $string,
                        ],
                    ],
                ]],
            ]);
            register_post_meta($postType, RecordBuilder::SOURCES_META, [
                'single' => true,
                'type' => 'array',
                'default' => [],
                'auth_callback' => $auth,
                'sanitize_callback' => static fn (mixed $rows): array => SourceList::fromRows(is_array($rows) ? $rows : []),
                'show_in_rest' => ['schema' => [
                    'type' => 'array',
                    'context' => ['edit'], // entered data, valid or not; the published part is in the record
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => ['url' => $string, 'name' => $string, 'accessDate' => $string],
                    ],
                ]],
            ]);
        }
    }

    public function registerRest(): void
    {
        foreach ($this->plugin->postTypes() as $postType) {
            add_action('rest_after_insert_' . $postType, [$this, 'afterInsert'], 10, 2);
        }

        register_rest_route(self::ROUTE_NAMESPACE, '/posts/(?P<id>\d+)/revision', [
            'methods' => \WP_REST_Server::CREATABLE,
            'callback' => [$this, 'revision'],
            'permission_callback' => static fn (\WP_REST_Request $request): bool => current_user_can('edit_post', (int) $request['id']),
            'args' => [
                'substantive' => ['type' => 'boolean', 'default' => false],
                'maintained' => ['type' => 'boolean', 'default' => false],
            ],
        ]);
    }

    /** Checks the facts and sources a REST save wrote. */
    public function afterInsert(\WP_Post $post, \WP_REST_Request $request): void
    {
        $meta = $request->get_param('meta');
        if (!is_array($meta)) {
            return;
        }
        if (array_key_exists(FactRepository::FACTS_META, $meta)) {
            $this->plugin->factRepository()->storeInput($post->ID, (array) $meta[FactRepository::FACTS_META]);
        }
        if (array_key_exists(RecordBuilder::SOURCES_META, $meta)) {
            update_post_meta($post->ID, RecordBuilder::SOURCES_META, SourceList::fromRows((array) $meta[RecordBuilder::SOURCES_META]));
        }
    }

    public function revision(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $postId = (int) $request['id'];
        $repository = $this->plugin->repository();
        if ($repository->find($postId) === null) {
            return new \WP_Error('cps_not_published', __('The record is created when the post is first published.', 'cms-provenance'), ['status' => 409]);
        }
        if ($request['substantive']) {
            $repository->touchSubstantive($postId);
        }
        if ($request['maintained']) {
            $repository->confirmMaintained($postId);
        }

        return new \WP_REST_Response(['record' => RecordBuilder::dates($repository->find($postId))]);
    }

    public function enqueue(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen === null || !in_array($screen->post_type, $this->plugin->postTypes(), true)) {
            return;
        }

        $handle = 'cms-provenance-sidebar';
        wp_enqueue_script(
            $handle,
            plugins_url('assets/sidebar.js', CMS_PROVENANCE_FILE),
            ['wp-plugins', 'wp-editor', 'wp-element', 'wp-components', 'wp-data', 'wp-core-data', 'wp-api-fetch', 'wp-notices', 'wp-rich-text', 'wp-block-editor', 'wp-i18n'],
            CMS_PROVENANCE_VERSION,
            ['in_footer' => true]
        );
        wp_enqueue_style($handle, plugins_url('assets/sidebar.css', CMS_PROVENANCE_FILE), ['wp-components'], CMS_PROVENANCE_VERSION);
        wp_set_script_translations($handle, 'cms-provenance', dirname(CMS_PROVENANCE_FILE) . '/languages');
        wp_localize_script($handle, 'cmsProvenanceSidebar', [
            'factsMeta' => FactRepository::FACTS_META,
            'sourcesMeta' => RecordBuilder::SOURCES_META,
            'restField' => Editor::REST_FIELD,
            'revisionPath' => '/' . self::ROUTE_NAMESPACE . '/posts/%d/revision',
        ]);
    }
}
