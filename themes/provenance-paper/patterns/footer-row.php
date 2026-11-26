<?php
/**
 * Title: Footer row
 * Slug: provenance-paper/footer-row
 * Categories: provenance-paper
 * Inserter: no
 */
$endpoint = home_url('/.well-known/content-provenance');
?>
<!-- wp:group {"layout":{"type":"flex","flexWrap":"wrap","justifyContent":"space-between"}} -->
<div class="wp-block-group">
	<!-- wp:paragraph -->
	<p><?php echo esc_html(get_bloginfo('name')); ?> · <?php echo esc_html__('Content with verifiable provenance', 'provenance-paper'); ?> · <a href="https://cms-provenance.org">cms-provenance.org</a></p>
	<!-- /wp:paragraph -->
	<!-- wp:group {"style":{"spacing":{"blockGap":"1.6rem"}},"layout":{"type":"flex","flexWrap":"wrap"}} -->
	<div class="wp-block-group">
		<!-- wp:paragraph -->
		<p><a href="<?php echo esc_url($endpoint); ?>"><?php echo esc_html__('Audit endpoint', 'provenance-paper'); ?></a></p>
		<!-- /wp:paragraph -->
		<!-- wp:paragraph -->
		<p><a href="<?php echo esc_url($endpoint . '/keys'); ?>"><?php echo esc_html__('Public keys', 'provenance-paper'); ?></a></p>
		<!-- /wp:paragraph -->
		<!-- wp:paragraph -->
		<p><a href="<?php echo esc_url(get_privacy_policy_url() ?: home_url('/')); ?>"><?php echo esc_html__('Privacy', 'provenance-paper'); ?></a></p>
		<!-- /wp:paragraph -->
	</div>
	<!-- /wp:group -->
</div>
<!-- /wp:group -->
