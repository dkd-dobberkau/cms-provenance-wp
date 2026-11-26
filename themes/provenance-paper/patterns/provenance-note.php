<?php
/**
 * Title: Provenance note
 * Slug: provenance-paper/provenance-note
 * Categories: provenance-paper
 * Description: Tells readers where to verify the page. Place it outside <main> so it does not change the signed text.
 */
$endpoint = home_url('/.well-known/content-provenance');
?>
<!-- wp:group {"className":"is-style-note","style":{"spacing":{"padding":{"top":"1.4rem","bottom":"1.4rem","left":"1.6rem","right":"1.6rem"},"blockGap":"0.6rem"}},"layout":{"type":"default"}} -->
<div class="wp-block-group is-style-note" style="padding-top:1.4rem;padding-right:1.6rem;padding-bottom:1.4rem;padding-left:1.6rem">
	<!-- wp:paragraph {"className":"is-style-eyebrow","style":{"color":{"text":"var(--wp--preset--color--accent)"}}} -->
	<p class="is-style-eyebrow has-text-color" style="color:var(--wp--preset--color--accent)"><?php echo esc_html__('Provenance', 'provenance-paper'); ?></p>
	<!-- /wp:paragraph -->
	<!-- wp:paragraph -->
	<p><?php echo esc_html__('This page carries a signed provenance record in its <head>. The signature covers the text of the article as served.', 'provenance-paper'); ?></p>
	<!-- /wp:paragraph -->
	<!-- wp:paragraph -->
	<p><?php echo esc_html__('Verify:', 'provenance-paper'); ?> <a href="<?php echo esc_url($endpoint); ?>"><?php echo esc_html(wp_parse_url($endpoint, PHP_URL_PATH) ?: $endpoint); ?></a></p>
	<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
