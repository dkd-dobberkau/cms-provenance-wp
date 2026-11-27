<?php
/**
 * Title: Record panel
 * Slug: provenance-paper/record-panel
 * Categories: provenance-paper
 * Inserter: no
 * Description: Stamp, record excerpt and facts or sources, filled by assets/js/record-panel.js from the page's own JSON-LD record. Lives in an <aside> outside <main>, so it never changes the signed text.
 */
?>
<!-- wp:html -->
<aside class="pp-panel" data-cps-panel aria-label="<?php echo esc_attr__('Provenance record of this page', 'provenance-paper'); ?>" hidden>
	<div class="wp-block-group is-style-stamp pp-panel-stamp" aria-hidden="true">
		<p class="pp-stamp-label" data-cps-stamp-top><?php echo esc_html__('No record', 'provenance-paper'); ?></p>
		<p class="pp-stamp-level" data-cps-stamp-level>L–</p>
		<p class="pp-stamp-note" data-cps-stamp-bottom><?php echo esc_html__('not signed', 'provenance-paper'); ?></p>
	</div>
	<p class="screen-reader-text" data-cps-stamp-text></p>
	<pre class="wp-block-code is-style-record-card pp-panel-record"><code data-cps-fragment></code></pre>
	<section class="pp-panel-list" data-cps-facts hidden>
		<h2 class="is-style-eyebrow pp-panel-heading">— <?php echo esc_html__('Facts on this page', 'provenance-paper'); ?></h2>
		<ol></ol>
	</section>
	<section class="pp-panel-list" data-cps-sources hidden>
		<h2 class="is-style-eyebrow pp-panel-heading">— <?php echo esc_html__('Sources on this page', 'provenance-paper'); ?></h2>
		<ol></ol>
	</section>
</aside>
<!-- /wp:html -->
