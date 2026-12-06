<?php
/**
 * Printed price tiers on product variations.
 *
 * @package RowdyCrowd
 */

namespace RowdyCrowd\Modules\Customiser;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a "Printed quantity price tiers" box beside the existing quantity tiers on each variation.
 *
 * A printed price is the whole price of a printed glass (glass and print together, ex GST), the way
 * the live site lists it. Where a variation has one, the customiser uses it and adds no print fee;
 * where it doesn't, the customiser uses the blank price plus the print fee from its settings.
 *
 * Format, one per line: `minimum quantity|unit price` (for example `50|5.98`). An optional last
 * line such as `2520|quote` means orders above that quantity are quoted, not added to the cart.
 */
final class Print_Prices {

	public const META = '_rc_print_tiers';

	public function register(): void {
		add_action( 'woocommerce_variation_options_pricing', array( $this, 'render_box' ), 11, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save' ), 10, 2 );
	}

	/**
	 * @param int      $loop           Position of the variation in the list.
	 * @param array    $variation_data Variation data.
	 * @param \WP_Post $variation      Variation post.
	 */
	public function render_box( $loop, $variation_data, $variation ): void {
		woocommerce_wp_textarea_input(
			array(
				'id'            => self::META . '[' . $loop . ']',
				'label'         => __( 'Printed quantity price tiers (ex GST, print included)', 'rowdy-crowd' ),
				'description'   => __( 'Used by the customiser. One per line: minimum quantity|price of a printed glass, for example 50|5.98. Optional last line 2520|quote sends larger orders to a quote request. Leave blank to use the blank price plus the print fee.', 'rowdy-crowd' ),
				'value'         => get_post_meta( $variation->ID, self::META, true ),
				'rows'          => 6,
				'wrapper_class' => 'form-row form-row-full',
			)
		);
	}

	/**
	 * @param int $variation_id Variation ID.
	 * @param int $index        Position of the variation in the submitted form.
	 */
	public function save( $variation_id, $index ): void {
		// WooCommerce has already checked the nonce and the user's capability for this save.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST[ self::META ][ $index ] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			update_post_meta( $variation_id, self::META, sanitize_textarea_field( wp_unslash( $_POST[ self::META ][ $index ] ) ) );
		}
	}
}
