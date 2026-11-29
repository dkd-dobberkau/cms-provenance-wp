<?php

declare(strict_types=1);

namespace CmsProvenance\WordPress\WordPress;

/**
 * Keeps provenance records and signatures in step with what editors do.
 */
final class Lifecycle
{
    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function register(): void
    {
        add_action('transition_post_status', [$this, 'onTransition'], 10, 3);
        add_action('save_post', [$this, 'onSave'], 20, 2);

        // Anything that changes the rendered text of many pages at once.
        foreach (['switch_theme', 'customize_save_after'] as $hook) {
            add_action($hook, [$this->plugin->repository(), 'invalidateAll']);
        }
        add_action('activated_plugin', [$this, 'onPluginToggled'], 10, 2);
        add_action('deactivated_plugin', [$this, 'onPluginToggled'], 10, 2);
        // Updated code runs on every site that uses it.
        add_action('upgrader_process_complete', [$this->plugin->repository(), 'invalidateNetwork']);
    }

    /** A plugin switched on or off for the whole network changes every site's pages. */
    public function onPluginToggled(string $pluginFile, bool $networkWide = false): void
    {
        $repository = $this->plugin->repository();
        $networkWide ? $repository->invalidateNetwork() : $repository->invalidateAll();
    }

    /** First publication creates the record: identifier and first publication time are fixed from here on. */
    public function onTransition(string $newStatus, string $oldStatus, \WP_Post $post): void
    {
        if ($newStatus !== 'publish' || !in_array($post->post_type, $this->plugin->postTypes(), true)) {
            return;
        }

        $this->plugin->repository()->ensure($post);
        $this->plugin->recordBuilder()->authorUri((int) $post->post_author);
    }

    /** A saved post is a new rendering; the old signature no longer describes it. */
    public function onSave(int $postId, \WP_Post $post): void
    {
        if (wp_is_post_revision($postId) || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) {
            return;
        }
        if (in_array($post->post_type, $this->plugin->postTypes(), true)) {
            $this->plugin->repository()->invalidate($postId);
        }
    }
}
