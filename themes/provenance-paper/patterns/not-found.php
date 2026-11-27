<?php
/**
 * Title: Not found
 * Slug: provenance-paper/not-found
 * Categories: provenance-paper
 * Inserter: no
 * Description: Content of the 404 template; a pattern so that its text can be translated.
 */
?>
<!-- wp:paragraph {"className":"is-style-eyebrow"} -->
<p class="is-style-eyebrow">404</p>
<!-- /wp:paragraph -->
<!-- wp:heading {"level":1} -->
<h1 class="wp-block-heading"><?php echo wp_kses(__('No record <em>here</em>.', 'provenance-paper'), ['em' => []]); ?></h1>
<!-- /wp:heading -->
<!-- wp:paragraph {"className":"is-style-lead"} -->
<p class="is-style-lead"><?php echo esc_html__('This address has no document. It may have moved, or it never existed.', 'provenance-paper'); ?></p>
<!-- /wp:paragraph -->
<!-- wp:search {"showLabel":false} /-->
