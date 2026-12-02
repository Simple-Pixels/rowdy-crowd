<?php
/**
 * Customiser REST endpoints.
 *
 * @package RowdyCrowd
 */

namespace RowdyCrowd\Modules\Customiser;

defined( 'ABSPATH' ) || exit;

/**
 * Two public endpoints, used by the wizard:
 *
 * - POST /rowdy-crowd/v1/customiser/orders: stores a design and adds its glasses to the cart.
 * - POST /rowdy-crowd/v1/customiser/revisions: sends new artwork after staff asked for changes
 *   (needs the design's key from the email link).
 *
 * They are public because customers are guests, and the page that calls them is cached, so no
 * nonce can be relied on. Abuse is limited by validation, a per-visitor rate limit, and the fact
 * that nothing here reaches staff until an order is paid.
 */
final class Rest_Controller {

	private const NAMESPACE  = 'rowdy-crowd/v1';
	private const HOURLY_MAX = 40;

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public static function base_url(): string {
		return rest_url( self::NAMESPACE . '/customiser/' );
	}

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/customiser/cart',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'handle_cart' ),
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'handle_cart_clear' ),
					'permission_callback' => '__return_true',
				),
			)
		);

		foreach ( array(
			'orders'    => 'handle_order',
			'revisions' => 'handle_revision',
		) as $route => $callback ) {
			register_rest_route(
				self::NAMESPACE,
				'/customiser/' . $route,
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, $callback ),
					'permission_callback' => '__return_true',
				)
			);
		}
	}

	/**
	 * New design: validate, store, add to cart.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_order( \WP_REST_Request $request ) {
		$limited = $this->rate_limit();

		if ( is_wp_error( $limited ) ) {
			return $limited;
		}

		// The printer takes one design at a time. The wizard shows this up front; this is the check that counts.
		if ( Cart::design_in_cart() ) {
			return Intake::fail( 'cart_has_design', __( 'You already have a custom design in your cart. Please check out or remove it before starting another.', 'rowdy-crowd' ), 409 );
		}

		$data   = Intake::payload( $request );
		$params = is_wp_error( $data ) ? $data : Intake::params( $data );
		$lines  = is_wp_error( $params ) ? $params : Intake::lines( $data['lines'] ?? null, $params['ink']['hex'] );
		$extra  = is_wp_error( $lines ) ? $lines : Intake::details( $data );

		foreach ( array( $data, $params, $lines, $extra ) as $result ) {
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		$params = array_merge( $params, $extra );

		$id = Designs::create( $lines, $params );

		if ( is_wp_error( $id ) ) {
			return Intake::fail( 'no_design', __( 'We could not save your design. Please try again.', 'rowdy-crowd' ), 500 );
		}

		$design   = Designs::get( $id );
		$revision = Intake::store_revision( $request, $id, $design, $params, $lines );

		if ( is_wp_error( $revision ) ) {
			$this->discard( $design );

			return $revision;
		}

		$design = Designs::get( $id );
		$added  = Cart::add_design( $design );

		if ( is_wp_error( $added ) ) {
			$this->discard( $design );

			return $added;
		}

		Designs::log( $id, __( 'Customer', 'rowdy-crowd' ), __( 'Created the design and added it to the cart', 'rowdy-crowd' ) );

		return rest_ensure_response(
			array(
				'design'       => $id,
				'cart_url'     => wc_get_cart_url(),
				'checkout_url' => wc_get_checkout_url(),
			)
		);
	}

	/**
	 * Whether the visitor's cart already holds a custom design, and where to go next.
	 *
	 * @return \WP_REST_Response
	 */
	public function handle_cart() {
		$response = rest_ensure_response(
			array(
				'design'       => Cart::design_in_cart(),
				'checkout_url' => wc_get_checkout_url(),
				'cart_url'     => wc_get_cart_url(),
			)
		);
		$response->header( 'Cache-Control', 'private, no-store' );

		return $response;
	}

	/**
	 * Removes the custom design (all its lines) from the visitor's cart. Other products stay.
	 *
	 * @return \WP_REST_Response
	 */
	public function handle_cart_clear() {
		$id = Cart::design_in_cart();

		if ( $id ) {
			Cart::remove_design( $id );
			Designs::log( $id, __( 'Customer', 'rowdy-crowd' ), __( 'Removed the design from the cart', 'rowdy-crowd' ) );
		}

		$response = rest_ensure_response( array( 'design' => Cart::design_in_cart() ) );
		$response->header( 'Cache-Control', 'private, no-store' );

		return $response;
	}

	/**
	 * New artwork for a design staff asked changes on.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_revision( \WP_REST_Request $request ) {
		$limited = $this->rate_limit();

		if ( is_wp_error( $limited ) ) {
			return $limited;
		}

		$id     = absint( $request->get_param( 'design' ) );
		$design = Designs::get( $id );

		if ( ! $design || ! Designs::key_matches( $id, (string) $request->get_param( 'key' ) ) || Designs::CHANGES !== $design['status'] ) {
			return Intake::fail( 'bad_link', __( 'This link is not valid any more. Please contact us and we will help.', 'rowdy-crowd' ), 403 );
		}

		$data   = Intake::payload( $request );
		$params = is_wp_error( $data ) ? $data : Intake::params( $data );

		if ( is_wp_error( $params ) ) {
			return $params;
		}

		// The glasses can't change: only the artwork, colour and size.
		$ordered = Intake::lines( $design['lines'], $params['ink']['hex'] );

		if ( is_wp_error( $ordered ) ) {
			return $ordered;
		}

		$params = array_merge( $design['params'], $params );
		$stored = Intake::store_revision( $request, $id, $design, $params, $design['lines'] );

		if ( is_wp_error( $stored ) ) {
			return $stored;
		}

		update_post_meta( $id, '_rc_params', $params );
		Designs::set_status( $id, Designs::AWAITING );
		Designs::log( $id, __( 'Customer', 'rowdy-crowd' ), __( 'Sent new artwork', 'rowdy-crowd' ) );

		$design = Designs::get( $id );
		$order  = wc_get_order( $design['order_id'] );

		if ( $order ) {
			/* translators: %d: design number. */
			$order->add_order_note( sprintf( __( 'Custom print: the customer sent new artwork for design #%d.', 'rowdy-crowd' ), $id ) );
			Emails::revised( $design, $order );
		}

		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * Removes a design that failed part way, with its files.
	 *
	 * @param array<string, mixed> $design Design.
	 */
	private function discard( array $design ): void {
		Storage::delete_design_files( (int) $design['id'], $design['token'] );
		wp_delete_post( (int) $design['id'], true );
	}

	/**
	 * A simple per-visitor limit on how often the endpoints can be used.
	 *
	 * @return true|\WP_Error
	 */
	private function rate_limit() {
		$key   = 'rc_cust_rl_' . md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Hashed.
		$count = (int) get_transient( $key );

		if ( $count >= self::HOURLY_MAX ) {
			return Intake::fail( 'rate_limited', __( 'You have tried that a lot. Please wait a little while and try again, or contact us.', 'rowdy-crowd' ), 429 );
		}

		set_transient( $key, $count + 1, HOUR_IN_SECONDS );

		return true;
	}
}
