<?php
/**
 * Title: Publication log (dark)
 * Slug: provenance-paper/log
 * Categories: provenance-paper, query
 * Block Types: core/query
 * Description: Latest posts as a build log on ink: date, title, category.
 */
?>
<!-- wp:group {"align":"full","className":"pp-dark","style":{"spacing":{"padding":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|60"}}},"backgroundColor":"ink","textColor":"paper","layout":{"type":"constrained","contentSize":"1200px"}} -->
<div class="wp-block-group alignfull pp-dark has-paper-color has-ink-background-color has-text-color has-background" style="padding-top:var(--wp--preset--spacing--60);padding-bottom:var(--wp--preset--spacing--60)">
	<!-- wp:columns {"style":{"spacing":{"blockGap":{"left":"var:preset|spacing|60"}}}} -->
	<div class="wp-block-columns">
		<!-- wp:column {"width":"33%"} -->
		<div class="wp-block-column" style="flex-basis:33%">
			<!-- wp:paragraph {"className":"is-style-eyebrow"} -->
			<p class="is-style-eyebrow">— <?php echo esc_html__('Log', 'provenance-paper'); ?></p>
			<!-- /wp:paragraph -->
			<!-- wp:heading {"style":{"typography":{"lineHeight":"1.05"}}} -->
			<h2 class="wp-block-heading" style="line-height:1.05"><?php echo wp_kses(__('What was published.<br><em>And when.</em>', 'provenance-paper'), ['em' => [], 'br' => []]); ?></h2>
			<!-- /wp:heading -->
		</div>
		<!-- /wp:column -->

		<!-- wp:column {"width":"67%"} -->
		<div class="wp-block-column" style="flex-basis:67%">
			<!-- wp:query {"queryId":11,"query":{"perPage":12,"pages":0,"offset":0,"postType":"post","order":"desc","orderBy":"date","inherit":true}} -->
			<div class="wp-block-query">
				<!-- wp:post-template {"className":"is-style-log"} -->
					<!-- wp:group {"className":"pp-log-row","layout":{"type":"default"}} -->
					<div class="wp-block-group pp-log-row">
						<!-- wp:post-date {"format":"M Y","style":{"color":{"text":"rgba(244,241,234,0.55)"}}} /-->
						<!-- wp:post-title {"level":3,"isLink":true} /-->
						<!-- wp:post-terms {"term":"category"} /-->
					</div>
					<!-- /wp:group -->
				<!-- /wp:post-template -->

				<!-- wp:query-pagination {"style":{"spacing":{"margin":{"top":"var:preset|spacing|40"}},"typography":{"fontFamily":"var:preset|font-family|mono"}},"fontSize":"eyebrow","layout":{"type":"flex","justifyContent":"space-between"}} -->
					<!-- wp:query-pagination-previous /-->
					<!-- wp:query-pagination-next /-->
				<!-- /wp:query-pagination -->

				<!-- wp:query-no-results -->
					<!-- wp:paragraph -->
					<p><?php echo esc_html__('Nothing published yet.', 'provenance-paper'); ?></p>
					<!-- /wp:paragraph -->
				<!-- /wp:query-no-results -->
			</div>
			<!-- /wp:query -->
		</div>
		<!-- /wp:column -->
	</div>
	<!-- /wp:columns -->
</div>
<!-- /wp:group -->
