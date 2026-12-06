<?php
/**
 * Customiser cart integration.
 *
 * @package RowdyCrowd
 */

namespace RowdyCrowd\Modules\Customiser;

defined( 'ABSPATH' ) || exit;

/**
 * Puts a design's glass lines in the WooCommerce cart and keeps them priced correctly:
 *
 * - Unit price comes from the glass type's total quantity across colours (a 30 white plus 50
 *   clear order prices both at the 80 tier), so it is set here after the bulk pricing mu-plugin.
 * - The print fee is a cart fee, taxed like a product.
 * - Quantity can't be edited in the cart (it would break the tier and the approved design).
 */
final class Cart {

	/**
	 * True while we add lines, so the per-line minimum from the bulk pricing mu-plugin is skipped.
	 */
	private static bool $adding = false;

	public function register(): void {
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'skip_line_minimum' ), 99 );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'price' ), 30 );
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'fee' ) );
		add_action( 'woocommerce_check_cart_items', array( $this, 'drop_missing_designs' ), 5 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'item_data' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_thumbnail', array( $this, 'classic_thumbnail' ), 10, 2 );
		add_filter( 'woocommerce_store_api_cart_item_images', array( $this, 'store_api_images' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_quantity', array( $this, 'classic_quantity' ), 10, 3 );

		// After the bulk pricing mu-plugin (priority 10): custom lines have no per-line minimum and a fixed quantity.
		add_filter( 'woocommerce_store_api_product_quantity_minimum', array( $this, 'limit_minimum' ), 20, 3 );
		add_filter( 'woocommerce_store_api_product_quantity_editable', array( $this, 'limit_editable' ), 20, 3 );
	}

	/**
	 * Adds every line of a design to the cart.
	 *
	 * @param array<string, mixed> $design A design from Designs::get().
	 * @return true|\WP_Error
	 */
	public static function add_design( array $design ) {
		wc_load_cart();

		$added = array();

		foreach ( $design['lines'] as $line ) {
			$variation = wc_get_product( (int) $line['variation'] );

			if ( ! $variation instanceof \WC_Product_Variation ) {
				self::remove( $added );

				return Intake::fail( 'bad_product', __( 'One of those glasses is not available right now. Please contact us.', 'rowdy-crowd' ) );
			}

			self::$adding = true;
			$key          = \WC()->cart->add_to_cart(
				(int) $line['product_id'],
				(int) $line['qty'],
				(int) $line['variation'],
				$variation->get_variation_attributes(),
				array(
					'rc_design' => (int) $design['id'],
					'rc_glass'  => (string) $line['glass'],
					'rc_colour' => (string) $line['colour'],
				)
			);
			self::$adding = false;

			if ( ! $key ) {
				self::remove( $added );
				wc_clear_notices();

				return Intake::fail( 'cart_failed', __( 'We could not add that to your cart. Please try again, or contact us.', 'rowdy-crowd' ), 500 );
			}

			$added[] = $key;
		}

		wc_clear_notices();
		\WC()->session->set_customer_session_cookie( true );
		\WC()->cart->set_session();

		return true;
	}

	/**
	 * @param string[] $keys Cart item keys to remove again.
	 */
	private static function remove( array $keys ): void {
		foreach ( $keys as $key ) {
			\WC()->cart->remove_cart_item( $key );
		}
	}

	/**
	 * The bulk pricing mu-plugin rejects a line below its own minimum. A design's minimum applies to the glass
	 * type as a whole (already checked in Intake), so a 30 white line beside a 50 clear line is fine.
	 *
	 * @param bool $passed Result so far.
	 */
	public function skip_line_minimum( $passed ) {
		if ( self::$adding ) {
			return true;
		}

		return $passed;
	}

	/**
	 * Sets each custom line's price from the glass type's combined quantity.
	 *
	 * @param \WC_Cart $cart The cart.
	 */
	public function price( $cart ): void {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}

		$totals = self::type_totals( $cart );

		foreach ( $cart->get_cart() as $item ) {
			if ( empty( $item['rc_design'] ) ) {
				continue;
			}

			$variation = (int) $item['variation_id'];
			$price     = Catalogue::unit_price( $variation, $totals[ $item['rc_design'] . ':' . $item['product_id'] ] );

			if ( $price > 0 ) {
				$item['data']->set_price( $price );

				// Same cart display as other bulk lines: first-tier price struck through.
				if ( $price < (float) $item['data']->get_regular_price() ) {
					$item['data']->set_sale_price( $price );
				}
			}
		}
	}

	/**
	 * Quantity of each glass type in a design, colours added together: the tier follows this, not the single line.
	 *
	 * @param \WC_Cart $cart The cart.
	 * @return array<string, int> Keyed "design:product".
	 */
	private static function type_totals( $cart ): array {
		$totals = array();

		foreach ( $cart->get_cart() as $item ) {
			if ( ! empty( $item['rc_design'] ) ) {
				$group            = $item['rc_design'] . ':' . $item['product_id'];
				$totals[ $group ] = ( $totals[ $group ] ?? 0 ) + (int) $item['quantity'];
			}
		}

		return $totals;
	}

	/**
	 * Adds the print fee for lines that have no printed price list, and the extra for printing on both sides.
	 *
	 * @param \WC_Cart $cart The cart.
	 */
	public function fee( $cart ): void {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}

		$totals     = self::type_totals( $cart );
		$multiplier = max( 1.0, (float) Settings::get( 'double_multiplier' ) );
		$print_fee  = (float) Settings::get( 'print_fee' );
		$per_unit   = 'unit' === Settings::get( 'fee_basis' );
		$fee_units  = 0;
		$fee_double = 0;
		$extra      = 0.0;

		foreach ( $cart->get_cart() as $item ) {
			if ( empty( $item['rc_design'] ) ) {
				continue;
			}

			$design   = Designs::get( (int) $item['rc_design'] );
			$two      = $design && ! empty( $design['params']['double_sided'] );
			$quantity = (int) $item['quantity'];
			$cost     = Catalogue::print_cost( (int) $item['variation_id'], $totals[ $item['rc_design'] . ':' . $item['product_id'] ] );

			if ( null === $cost ) {
				// No printed price list: the print fee covers the printing.
				$fee_units += $quantity;
				$fee_double += $two ? $quantity : 0;
			} elseif ( $two ) {
				// The printed price already includes one side; the other side costs the multiplier on that print cost.
				$extra += $quantity * $cost * ( $multiplier - 1 );
			}
		}

		$amount = $print_fee * ( $per_unit ? $fee_units : 1 );

		if ( $fee_units && $amount > 0 ) {
			$cart->add_fee( __( 'Custom print fee', 'rowdy-crowd' ), $amount, true );
		}

		if ( $fee_double ) {
			$extra += $print_fee * ( $multiplier - 1 ) * ( $per_unit ? $fee_double : 1 );
		}

		if ( $extra > 0 ) {
			$cart->add_fee( __( 'Double-sided printing', 'rowdy-crowd' ), round( $extra, 2 ), true );
		}
	}

	/**
	 * Removes custom lines whose design no longer exists (for example after clean-up).
	 */
	public function drop_missing_designs(): void {
		$cart = \WC()->cart;

		if ( ! $cart ) {
			return;
		}

		foreach ( $cart->get_cart() as $key => $item ) {
			if ( ! empty( $item['rc_design'] ) && ! Designs::get( (int) $item['rc_design'] ) ) {
				$cart->remove_cart_item( $key );
				wc_add_notice( __( 'A custom print item was removed from your cart because its design is no longer available.', 'rowdy-crowd' ), 'notice' );
			}
		}
	}

	/**
	 * Design details under the item name in the cart, checkout and emails.
	 *
	 * @param array<int, array<string, string>> $data Existing item data.
	 * @param array<string, mixed>              $item Cart item.
	 * @return array<int, array<string, string>>
	 */
	public function item_data( $data, $item ) {
		$design = empty( $item['rc_design'] ) ? null : Designs::get( (int) $item['rc_design'] );

		if ( ! $design ) {
			return $data;
		}

		foreach ( self::summary( $design, (string) ( $item['rc_colour'] ?? '' ), isset( $item['data'] ) ? $item['data'] : null ) as $key => $value ) {
			$data[] = array(
				'key'   => $key,
				'value' => $value,
			);
		}

		return $data;
	}

	/**
	 * The design in the visitor's cart (0 if none). The printer takes one design at a time, so a cart holds at most one.
	 */
	public static function design_in_cart(): int {
		wc_load_cart();

		foreach ( \WC()->cart->get_cart() as $item ) {
			if ( ! empty( $item['rc_design'] ) ) {
				return (int) $item['rc_design'];
			}
		}

		return 0;
	}

	/**
	 * Removes every cart line of a design.
	 */
	public static function remove_design( int $design_id ): void {
		wc_load_cart();

		foreach ( \WC()->cart->get_cart() as $key => $item ) {
			if ( (int) ( $item['rc_design'] ?? 0 ) === $design_id ) {
				\WC()->cart->remove_cart_item( $key );
			}
		}
	}

	/**
	 * Human readable details of a design for one line.
	 *
	 * @param array<string, mixed> $design Design.
	 * @param string               $colour Glass colour key of the line.
	 * @param mixed                $product Cart product (to avoid repeating a colour the variation already names).
	 * @return array<string, string>
	 */
	public static function summary( array $design, string $colour, $product = null ): array {
		$params   = $design['params'];
		$revision = Designs::latest( $design );
		$rows     = array();

		if ( $product instanceof \WC_Product_Variation && $colour ) {
			$named = strtolower( implode( ' ', $product->get_variation_attributes() ) );

			if ( ! str_contains( $named, $colour ) ) {
				$rows[ __( 'Glass colour', 'rowdy-crowd' ) ] = ucfirst( $colour );
			}
		}

		$rows[ __( 'Design', 'rowdy-crowd' ) ] = 'text' === $params['mode']
			? str_replace( "\n", ' / ', (string) $params['message'] )
			: ( $revision['original_name'] ?? __( 'Uploaded artwork', 'rowdy-crowd' ) );

		$rows[ __( 'Print colour', 'rowdy-crowd' ) ] = self::ink_label( $params['ink'] );

		if ( ! empty( $params['double_sided'] ) ) {
			$rows[ __( 'Printing', 'rowdy-crowd' ) ] = __( 'Both sides', 'rowdy-crowd' );
		}

		if ( ! empty( $params['multi_colour'] ) ) {
			$rows[ __( 'Artwork note', 'rowdy-crowd' ) ] = __( 'More than one colour: we will recreate it in your chosen colour', 'rowdy-crowd' );
		}

		if ( ! empty( $params['event_date'] ) ) {
			$rows[ __( 'Event date', 'rowdy-crowd' ) ] = wp_date( get_option( 'date_format' ), strtotime( $params['event_date'] . ' 12:00:00' ) );
		}

		return $rows;
	}

	/**
	 * "Pink (C 0, M 74, Y 26, K 9)".
	 *
	 * @param array<string, mixed> $ink Ink from the design params.
	 */
	public static function ink_label( array $ink ): string {
		$cmyk = $ink['cmyk'] ?? null;

		return $ink['name'] . ( is_array( $cmyk ) && '#FFFFFF' !== $ink['hex'] ? sprintf( ' (C %d, M %d, Y %d, K %d)', $cmyk[0], $cmyk[1], $cmyk[2], $cmyk[3] ) : '' );
	}

	/**
	 * URL of a line's mockup image, or an empty string.
	 *
	 * @param array<string, mixed> $design Design.
	 */
	public static function mockup_url( array $design, string $glass, string $colour ): string {
		$revision = Designs::latest( $design );
		$name     = $revision['mockups'][ $glass . ':' . $colour ] ?? '';

		return $name ? Storage::mockup_dir( $design['token'] )['url'] . '/' . $name : '';
	}

	/**
	 * Mockup in place of the product photo (classic cart and mini cart).
	 *
	 * @param string               $image Image HTML.
	 * @param array<string, mixed> $item  Cart item.
	 */
	public function classic_thumbnail( $image, $item ) {
		$design = empty( $item['rc_design'] ) ? null : Designs::get( (int) $item['rc_design'] );
		$url    = $design ? self::mockup_url( $design, (string) ( $item['rc_glass'] ?? '' ), (string) ( $item['rc_colour'] ?? '' ) ) : '';

		return $url ? '<img src="' . esc_url( $url ) . '" alt="' . esc_attr__( 'Your design on the glass', 'rowdy-crowd' ) . '" class="attachment-woocommerce_thumbnail" width="300" height="300" />' : $image;
	}

	/**
	 * Mockup in place of the product photo (cart and checkout blocks).
	 *
	 * @param array<int, object>   $images Image objects.
	 * @param array<string, mixed> $item   Cart item.
	 * @return array<int, object>
	 */
	public function store_api_images( $images, $item ) {
		$design = empty( $item['rc_design'] ) ? null : Designs::get( (int) $item['rc_design'] );
		$url    = $design ? self::mockup_url( $design, (string) ( $item['rc_glass'] ?? '' ), (string) ( $item['rc_colour'] ?? '' ) ) : '';

		if ( ! $url ) {
			return $images;
		}

		return array(
			(object) array(
				'id'        => 0,
				'src'       => $url,
				'thumbnail' => $url,
				'srcset'    => '',
				'sizes'     => '',
				'name'      => __( 'Your design on the glass', 'rowdy-crowd' ),
				'alt'       => __( 'Your design on the glass', 'rowdy-crowd' ),
			),
		);
	}

	/**
	 * Plain quantity in the classic cart.
	 *
	 * @param string               $html     Quantity input HTML.
	 * @param string               $key      Cart item key.
	 * @param array<string, mixed> $item     Cart item.
	 */
	public function classic_quantity( $html, $key, $item = array() ) {
		return empty( $item['rc_design'] ) ? $html : '<span class="rc-fixed-qty">' . esc_html( number_format_i18n( (int) $item['quantity'] ) ) . '</span>';
	}

	/**
	 * @param mixed                     $minimum  Minimum so far.
	 * @param mixed                     $product  Product.
	 * @param array<string, mixed>|null $cart_item Cart item, when known.
	 */
	public function limit_minimum( $minimum, $product, $cart_item = null ) {
		return is_array( $cart_item ) && ! empty( $cart_item['rc_design'] ) ? 1 : $minimum;
	}

	/**
	 * @param mixed                     $editable  Whether the quantity can change.
	 * @param mixed                     $product   Product.
	 * @param array<string, mixed>|null $cart_item Cart item, when known.
	 */
	public function limit_editable( $editable, $product, $cart_item = null ) {
		return is_array( $cart_item ) && ! empty( $cart_item['rc_design'] ) ? false : $editable;
	}
}
