<?php
/**
 * Customiser order integration.
 *
 * @package RowdyCrowd
 */

namespace RowdyCrowd\Modules\Customiser;

defined( 'ABSPATH' ) || exit;

/**
 * Carries a design from the cart onto the order, and starts the approval process once the
 * order is paid. Payment comes first; staff approve the artwork afterwards.
 */
final class Orders {

	public function register(): void {
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'copy_to_item' ), 10, 3 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'paid' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'paid' ) );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'cancelled' ) );
		add_action( 'woocommerce_order_status_refunded', array( $this, 'cancelled' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
	}

	/**
	 * Copies the design onto the order line: a hidden link, and visible details for emails and the dashboard.
	 *
	 * @param \WC_Order_Item_Product $item          Order item.
	 * @param string                 $cart_item_key Cart item key.
	 * @param array<string, mixed>   $values        Cart item.
	 */
	public function copy_to_item( $item, $cart_item_key, $values ): void {
		$design = empty( $values['rc_design'] ) ? null : Designs::get( (int) $values['rc_design'] );

		if ( ! $design ) {
			return;
		}

		$item->add_meta_data( '_rc_design_id', $design['id'], true );

		foreach ( Cart::summary( $design, (string) ( $values['rc_colour'] ?? '' ), $item->get_product() ) as $key => $value ) {
			$item->add_meta_data( $key, $value, true );
		}
	}

	/**
	 * The order is paid: link its designs and hand them to staff.
	 *
	 * @param int $order_id Order ID.
	 */
	public function paid( $order_id ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		foreach ( Designs::ids_for_order( $order ) as $design_id ) {
			$design = Designs::get( $design_id );

			// Only a design that has not been handed over yet moves on (so a status change back and forth doesn't repeat emails).
			if ( ! $design || Designs::DRAFT !== $design['status'] ) {
				continue;
			}

			Designs::set_order( $design_id, (int) $order->get_id() );
			Designs::set_status( $design_id, Designs::AWAITING );
			/* translators: %d: order number. */
			Designs::log( $design_id, __( 'System', 'rowdy-crowd' ), sprintf( __( 'Order #%d paid. Awaiting artwork approval.', 'rowdy-crowd' ), $order->get_order_number() ) );
			/* translators: %d: design number. */
			$order->add_order_note( sprintf( __( 'Custom print: design #%d is awaiting artwork approval.', 'rowdy-crowd' ), $design_id ) );

			Emails::submitted( Designs::get( $design_id ), $order );
		}
	}

	/**
	 * A cancelled or refunded order no longer needs its pending designs approved.
	 *
	 * @param int $order_id Order ID.
	 */
	public function cancelled( $order_id ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		foreach ( Designs::ids_for_order( $order ) as $design_id ) {
			$design = Designs::get( $design_id );

			if ( $design && in_array( $design['status'], array( Designs::AWAITING, Designs::CHANGES ), true ) ) {
				Designs::set_status( $design_id, Designs::CANCELLED );
				Designs::log( $design_id, __( 'System', 'rowdy-crowd' ), __( 'Order cancelled or refunded.', 'rowdy-crowd' ) );
			}
		}
	}

	public function add_meta_box(): void {
		add_meta_box(
			'rowdy-crowd-artwork',
			__( 'Custom print artwork', 'rowdy-crowd' ),
			array( $this, 'render_meta_box' ),
			wc_get_page_screen_id( 'shop-order' ),
			'side'
		);
	}

	/**
	 * @param \WC_Order|\WP_Post $object Order being edited.
	 */
	public function render_meta_box( $object ): void {
		$order = $object instanceof \WC_Order ? $object : wc_get_order( $object->ID );
		$ids   = $order ? Designs::ids_for_order( $order ) : array();

		if ( ! $ids ) {
			echo '<p>' . esc_html__( 'No custom print designs on this order.', 'rowdy-crowd' ) . '</p>';

			return;
		}

		$labels = Designs::statuses();

		foreach ( $ids as $design_id ) {
			$design = Designs::get( $design_id );

			if ( $design ) {
				printf(
					'<p><a href="%1$s"><strong>%2$s</strong></a><br>%3$s</p>',
					esc_url( Approvals::design_url( $design_id ) ),
					/* translators: %d: design number. */
					esc_html( sprintf( __( 'Design #%d', 'rowdy-crowd' ), $design_id ) ),
					esc_html( $labels[ $design['status'] ] ?? $design['status'] )
				);
			}
		}
	}
}
