<?php
/**
 * Title: Hero with record card and stamp
 * Slug: provenance-paper/hero
 * Categories: provenance-paper, banner
 * Description: Large serif headline, lead text, two buttons, an example record card and a stamp that shows the level the audit endpoint claims for the site (filled by assets/js/record-panel.js).
 */
$endpoint = home_url('/.well-known/content-provenance');
?>
<!-- wp:group {"align":"wide","style":{"spacing":{"padding":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|70"}}},"layout":{"type":"default"}} -->
<div class="wp-block-group alignwide" style="padding-top:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--70)">
	<!-- wp:paragraph {"className":"is-style-eyebrow"} -->
	<p class="is-style-eyebrow"><?php echo esc_html__('Signed', 'provenance-paper'); ?><span class="pp-sep">·</span><?php echo esc_html__('Verifiable', 'provenance-paper'); ?><span class="pp-sep">·</span><?php echo esc_html__('In the open', 'provenance-paper'); ?></p>
	<!-- /wp:paragraph -->

	<!-- wp:columns {"verticalAlignment":"center","style":{"spacing":{"blockGap":{"left":"var:preset|spacing|60"}}}} -->
	<div class="wp-block-columns are-vertically-aligned-center">
		<!-- wp:column {"verticalAlignment":"center","width":"58%"} -->
		<div class="wp-block-column is-vertically-aligned-center" style="flex-basis:58%">
			<!-- wp:heading {"level":1} -->
			<h1 class="wp-block-heading"><?php echo wp_kses(__('Every page here is <em>signed</em>.', 'provenance-paper'), ['em' => []]); ?></h1>
			<!-- /wp:heading -->

			<!-- wp:paragraph {"className":"is-style-lead"} -->
			<p class="is-style-lead"><?php echo esc_html__('Each post and page carries a provenance record: who wrote it, when it first appeared, when it last changed in substance.', 'provenance-paper'); ?> <mark><?php echo esc_html__('Anyone can check it.', 'provenance-paper'); ?></mark></p>
			<!-- /wp:paragraph -->

			<!-- wp:paragraph {"textColor":"muted"} -->
			<p class="has-muted-color has-text-color"><?php echo esc_html__('An Ed25519 signature covers the text as it is served. The audit endpoint lists every document, its content hash and its conformance level, following the Content Provenance Specification.', 'provenance-paper'); ?></p>
			<!-- /wp:paragraph -->

			<!-- wp:buttons {"style":{"spacing":{"margin":{"top":"var:preset|spacing|40"}}}} -->
			<div class="wp-block-buttons" style="margin-top:var(--wp--preset--spacing--40)">
				<!-- wp:button -->
				<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="<?php echo esc_url($endpoint); ?>"><?php echo esc_html__('Open the audit endpoint →', 'provenance-paper'); ?></a></div>
				<!-- /wp:button -->
				<!-- wp:button {"className":"is-style-outline"} -->
				<div class="wp-block-button is-style-outline"><a class="wp-block-button__link wp-element-button" href="https://cms-provenance.org"><?php echo esc_html__('Read the specification', 'provenance-paper'); ?></a></div>
				<!-- /wp:button -->
			</div>
			<!-- /wp:buttons -->
		</div>
		<!-- /wp:column -->

		<!-- wp:column {"verticalAlignment":"center","width":"42%"} -->
		<div class="wp-block-column is-vertically-aligned-center" style="flex-basis:42%">
			<!-- wp:group {"className":"is-style-stamp pp-site-stamp","style":{"spacing":{"margin":{"left":"auto","bottom":"var:preset|spacing|40"}}},"layout":{"type":"default"}} -->
			<div class="wp-block-group is-style-stamp pp-site-stamp" style="margin-left:auto;margin-bottom:var(--wp--preset--spacing--40)">
				<!-- wp:paragraph {"className":"pp-stamp-label"} -->
				<p class="pp-stamp-label"><?php echo esc_html__('Site', 'provenance-paper'); ?></p>
				<!-- /wp:paragraph -->
				<!-- wp:paragraph {"className":"pp-stamp-level"} -->
				<p class="pp-stamp-level">L–</p>
				<!-- /wp:paragraph -->
				<!-- wp:paragraph {"className":"pp-stamp-note"} -->
				<p class="pp-stamp-note"><?php echo esc_html__('audit endpoint', 'provenance-paper'); ?></p>
				<!-- /wp:paragraph -->
			</div>
			<!-- /wp:group -->

			<!-- wp:code {"className":"is-style-record-card pp-record-example"} -->
			<pre class="wp-block-code is-style-record-card pp-record-example"><code>{
  "@type": "BlogPosting",
  "datePublished": "2026-11-26T21:49:38Z",
  "lastSubstantiveRevision": "2026-11-26T21:49:38Z",
  "cpsConformance": 4,
  "signature": {
    "algorithm": "Ed25519",
    "keyId": "site-key-2026-11"
  }
}</code></pre>
			<!-- /wp:code -->
		</div>
		<!-- /wp:column -->
	</div>
	<!-- /wp:columns -->
</div>
<!-- /wp:group -->
