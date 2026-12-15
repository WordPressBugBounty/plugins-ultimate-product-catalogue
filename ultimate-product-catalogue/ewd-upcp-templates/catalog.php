<div id='<?php echo esc_attr( $this->instance_id ); ?>' <?php echo ewd_format_classes( $this->classes ); ?> aria-busy='false'>

	<?php $this->maybe_print_cart_form(); ?>

	<?php $this->maybe_print_product_comparison_form(); ?>

	<?php $this->maybe_print_lightbox(); ?>

	<?php $this->print_shortcode_attributes(); ?>

	<?php $this->maybe_print_catalog_information(); ?>

	<?php $this->print_catalog_header(); ?>

	<?php $this->maybe_print_pagination( 'top' ); ?>

	<?php $this->maybe_print_sidebar(); ?>

	<?php $responsive_style = $this->get_responsive_style(); ?>
	<div class='ewd-upcp-catalog-display<?php echo $responsive_style ? ' ewd-upcp-responsive-display' : ''; ?>'<?php if ( $responsive_style ) { echo ' style="' . esc_attr( $responsive_style ) . '"'; } ?>>

		<div class='ewd-upcp-catalog-update-status' role='status' aria-live='polite' aria-atomic='true'></div>

		<?php $this->maybe_print_thumbnail_display(); ?>

		<?php $this->maybe_print_list_display(); ?>

		<?php $this->maybe_print_detail_display(); ?>

	</div>

	<?php $this->maybe_print_pagination( 'bottom' ); ?>

</div>
