<?php
/**
 * Customiser emails.
 *
 * @package RowdyCrowd
 */

namespace RowdyCrowd\Modules\Customiser;

defined( 'ABSPATH' ) || exit;

/**
 * Customer and admin notifications, sent through WooCommerce's mailer so they use the store's
 * email header, footer and colours.
 */
final class Emails {

	/**
	 * Order paid, artwork waiting: tell the customer and staff.
	 *
	 * @param array<string, mixed> $design Design.
	 */
	public static function submitted( array $design, \WC_Order $order ): void {
		$number = $order->get_order_number();

		self::send(
			'customer_submitted',
			$order->get_billing_email(),
			/* translators: %s: order number. */
			sprintf( __( 'We have your artwork for order #%s', 'rowdy-crowd' ), $number ),
			__( 'Thanks, we have your artwork', 'rowdy-crowd' ),
			self::intro( $order, Settings::email_text( 'submitted' ) )
				. ( ! empty( $design['params']['multi_colour'] ) ? '<p style="margin:0 0 20px;">' . esc_html__( 'Your logo has more than one colour. We print in one colour, so our team will recreate it in the colour you chose and check it before anything is printed.', 'rowdy-crowd' ) . '</p>' : '' )
				. self::mockups( $design ) . self::details( $design, $order )
		);

		self::send(
			'admin_new',
			Settings::notify_email(),
			/* translators: %s: order number. */
			sprintf( __( 'New custom print order #%s needs artwork approval', 'rowdy-crowd' ), $number ),
			__( 'Artwork waiting for approval', 'rowdy-crowd' ),
			self::admin_body( $design, $order, __( 'A paid order is waiting for you to check its artwork.', 'rowdy-crowd' ) )
		);
	}

	/**
	 * Staff approved the artwork.
	 *
	 * @param array<string, mixed> $design Design.
	 */
	public static function approved( array $design, \WC_Order $order ): void {
		self::send(
			'customer_approved',
			$order->get_billing_email(),
			/* translators: %s: order number. */
			sprintf( __( 'Your artwork is approved (order #%s)', 'rowdy-crowd' ), $order->get_order_number() ),
			__( 'Your artwork is approved', 'rowdy-crowd' ),
			self::intro( $order, Settings::email_text( 'approved' ) ) . self::mockups( $design ) . self::details( $design, $order )
		);
	}

	/**
	 * Staff asked for changes.
	 *
	 * @param array<string, mixed> $design Design.
	 * @param string               $note   Message from staff.
	 */
	public static function changes_requested( array $design, \WC_Order $order, string $note ): void {
		$url = self::update_url( $design );

		self::send(
			'customer_changes',
			$order->get_billing_email(),
			/* translators: %s: order number. */
			sprintf( __( 'We need a change to your artwork (order #%s)', 'rowdy-crowd' ), $order->get_order_number() ),
			__( 'We need a change to your artwork', 'rowdy-crowd' ),
			self::intro( $order, Settings::email_text( 'changes' ) )
				. '<blockquote style="margin:0 0 20px;padding:12px 16px;background:#f7f7f7;border-left:0;border-radius:8px;">' . nl2br( esc_html( $note ) ) . '</blockquote>'
				. '<p style="margin:0 0 20px;"><a href="' . esc_url( $url ) . '" style="display:inline-block;padding:12px 24px;background:#E93CAC;color:#ffffff;border-radius:50px;text-decoration:none;font-weight:bold;">' . esc_html__( 'Update your artwork', 'rowdy-crowd' ) . '</a></p>'
				. '<p style="margin:0 0 20px;">' . esc_html__( 'Your order is safe and nothing will be printed until the new artwork is approved.', 'rowdy-crowd' ) . '</p>'
				. self::mockups( $design )
		);
	}

	/**
	 * The customer sent new artwork: confirm to them and alert staff.
	 *
	 * @param array<string, mixed> $design Design.
	 */
	public static function revised( array $design, \WC_Order $order ): void {
		self::send(
			'customer_revised',
			$order->get_billing_email(),
			/* translators: %s: order number. */
			sprintf( __( 'We have your updated artwork (order #%s)', 'rowdy-crowd' ), $order->get_order_number() ),
			__( 'Thanks, we have your updated artwork', 'rowdy-crowd' ),
			self::intro( $order, Settings::email_text( 'revised' ) ) . self::mockups( $design )
		);

		self::send(
			'admin_revised',
			Settings::notify_email(),
			/* translators: %s: order number. */
			sprintf( __( 'Updated artwork for order #%s needs approval', 'rowdy-crowd' ), $order->get_order_number() ),
			__( 'Updated artwork waiting for approval', 'rowdy-crowd' ),
			self::admin_body( $design, $order, __( 'The customer sent new artwork after changes were requested.', 'rowdy-crowd' ) )
		);
	}

	/**
	 * Link to the page where a customer sends new artwork.
	 *
	 * @param array<string, mixed> $design Design.
	 */
	public static function update_url( array $design ): string {
		$page = get_page_by_path( 'update-artwork' );
		$base = $page ? get_permalink( $page ) : home_url( '/update-artwork/' );

		return add_query_arg(
			array(
				'design' => $design['id'],
				'key'    => $design['token'],
			),
			$base
		);
	}

	/**
	 * Sends one email in the store's template, unless it is switched off in the settings.
	 *
	 * @param string $key     Which email (see Settings::email_enabled()).
	 * @param string $to      One address, or several separated by commas.
	 */
	private static function send( string $key, string $to, string $subject, string $heading, string $body ): void {
		$valid = array_filter( array_map( 'trim', explode( ',', $to ) ), 'is_email' );

		if ( ! $valid || ! Settings::email_enabled( $key ) ) {
			return;
		}

		$mailer = \WC()->mailer();
		$mailer->send( implode( ',', $valid ), wp_specialchars_decode( $subject ), $mailer->wrap_message( $heading, $body ) );
	}

	private static function intro( \WC_Order $order, string $text ): string {
		/* translators: %s: customer first name. */
		$hello = $order->get_billing_first_name() ? sprintf( __( 'Hi %s,', 'rowdy-crowd' ), $order->get_billing_first_name() ) : __( 'Hi,', 'rowdy-crowd' );

		return '<p style="margin:0 0 16px;">' . esc_html( $hello ) . '</p><p style="margin:0 0 20px;">' . esc_html( $text ) . '</p>';
	}

	/**
	 * Mockup images for every line of the design.
	 *
	 * @param array<string, mixed> $design Design.
	 */
	private static function mockups( array $design ): string {
		$html = '';

		foreach ( $design['lines'] as $line ) {
			$url = Cart::mockup_url( $design, $line['glass'], $line['colour'] );

			if ( $url ) {
				$html .= '<div style="display:inline-block;width:150px;margin:0 10px 10px 0;text-align:center;font-size:13px;"><img src="' . esc_url( $url ) . '" width="150" height="150" alt="" style="display:block;width:150px;height:auto;border:1px solid #eeeeee;border-radius:8px;"><span>' . esc_html( $line['label'] . ' ' . $line['name'] ) . '</span></div>';
			}
		}

		return $html ? '<div style="margin:0 0 20px;">' . $html . '</div>' : '';
	}

	/**
	 * Order summary table for the customer.
	 *
	 * @param array<string, mixed> $design Design.
	 */
	private static function details( array $design, \WC_Order $order ): string {
		$rows = array();

		foreach ( $design['lines'] as $line ) {
			$rows[ $line['label'] . ' ' . $line['name'] ] = number_format_i18n( (int) $line['qty'] );
		}

		foreach ( Cart::summary( $design, '' ) as $key => $value ) {
			$rows[ $key ] = $value;
		}

		/* translators: %s: order number. */
		$rows[ __( 'Order', 'rowdy-crowd' ) ] = '#' . $order->get_order_number();

		return self::table( $rows );
	}

	/**
	 * Body of the admin emails.
	 *
	 * @param array<string, mixed> $design Design.
	 */
	private static function admin_body( array $design, \WC_Order $order, string $lead ): string {
		$rows = array(
			__( 'Order', 'rowdy-crowd' )    => '#' . $order->get_order_number(),
			__( 'Customer', 'rowdy-crowd' ) => trim( $order->get_formatted_billing_full_name() . ' <' . $order->get_billing_email() . '>' ),
		);

		foreach ( $design['lines'] as $line ) {
			$rows[ $line['label'] . ' ' . $line['name'] ] = number_format_i18n( (int) $line['qty'] );
		}

		foreach ( Cart::summary( $design, '' ) as $key => $value ) {
			$rows[ $key ] = $value;
		}

		if ( ! empty( $design['params']['notes'] ) ) {
			$rows[ __( 'Customer notes', 'rowdy-crowd' ) ] = $design['params']['notes'];
		}

		if ( ! empty( $design['params']['multi_colour'] ) ) {
			$rows[ __( 'Logo', 'rowdy-crowd' ) ] = __( 'More than one colour: recreate it in the chosen colour before printing', 'rowdy-crowd' );
		}

		return '<p style="margin:0 0 20px;">' . esc_html( $lead ) . '</p>'
			. self::mockups( $design )
			. self::table( $rows )
			. '<p style="margin:20px 0;"><a href="' . esc_url( Approvals::design_url( (int) $design['id'] ) ) . '" style="display:inline-block;padding:12px 24px;background:#E93CAC;color:#ffffff;border-radius:50px;text-decoration:none;font-weight:bold;">' . esc_html__( 'Review artwork', 'rowdy-crowd' ) . '</a></p>';
	}

	/**
	 * A two column table.
	 *
	 * @param array<string, string> $rows Label => value.
	 */
	private static function table( array $rows ): string {
		$html = '';

		foreach ( $rows as $label => $value ) {
			$html .= '<tr><th style="padding:8px 12px 8px 0;text-align:left;vertical-align:top;border-bottom:1px solid #eeeeee;">' . esc_html( (string) $label ) . '</th><td style="padding:8px 0;border-bottom:1px solid #eeeeee;">' . nl2br( esc_html( (string) $value ) ) . '</td></tr>';
		}

		return '<table style="width:100%;border-collapse:collapse;margin:0 0 20px;">' . $html . '</table>';
	}
}
