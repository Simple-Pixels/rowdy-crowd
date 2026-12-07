<?php
/**
 * Customiser shortcode.
 *
 * @package RowdyCrowd
 */

namespace RowdyCrowd\Modules\Customiser;

defined( 'ABSPATH' ) || exit;

/**
 * [rowdy_crowd_customiser]
 *
 * Everything the script needs is printed with the markup, so the page can be cached.
 * Only one customiser per page is supported.
 */
final class Shortcode {

	public const TAG        = 'rowdy_crowd_customiser';
	public const UPDATE_TAG = 'rowdy_crowd_artwork_update';

	private const HANDLE = 'rowdy-crowd-customiser';
	private const FONTS  = 'rowdy-crowd-customiser-fonts';

	/**
	 * PDF.js renders uploaded PDFs in the browser. Version 4.2.67 or later is required
	 * (earlier releases can run script from a crafted PDF).
	 */
	private const PDFJS_URL = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/4.10.38/';

	/**
	 * @param string $assets_url    URL of the module's assets folder (trailing slash).
	 * @param string $template_path Absolute path of the markup template.
	 */
	public function __construct( private string $assets_url, private string $template_path ) {}

	public function register(): void {
		add_shortcode( self::TAG, array( $this, 'render' ) );
		add_shortcode( self::UPDATE_TAG, array( $this, 'render_update' ) );
		add_action( 'template_redirect', array( $this, 'no_cache_update_page' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
	}

	/**
	 * Registers the assets. They're only enqueued on pages that use the shortcode.
	 */
	public function register_assets(): void {
		// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Google Fonts breaks with an extra query arg.
		wp_register_style( self::FONTS, Catalogue::fonts_preview_url(), array(), null );
		wp_register_style( self::HANDLE, $this->assets_url . 'customiser.css', array( self::FONTS ), ROWDY_CROWD_VERSION );
		wp_register_script( self::HANDLE . '-artwork', $this->assets_url . 'artwork.js', array(), ROWDY_CROWD_VERSION, true );
		wp_register_script( self::HANDLE, $this->assets_url . 'customiser.js', array( self::HANDLE . '-artwork' ), ROWDY_CROWD_VERSION, true );
	}

	/**
	 * The update page carries a private key in its address, so it must never be cached or shared.
	 */
	public function no_cache_update_page(): void {
		if ( is_page( 'update-artwork' ) ) {
			nocache_headers();

			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true );
			}
		}
	}

	/**
	 * [rowdy_crowd_customiser]
	 */
	public function render(): string {
		return $this->render_wizard( null );
	}

	/**
	 * [rowdy_crowd_artwork_update]: the customer's page for sending new artwork after staff asked for changes.
	 */
	public function render_update(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The design key in the link is the credential.
		$id     = isset( $_GET['design'] ) ? absint( $_GET['design'] ) : 0;
		$key    = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		// phpcs:enable
		$design = Designs::get( $id );
		$page   = get_page_by_path( 'contact' );
		$help   = $page ? ' <a href="' . esc_url( get_permalink( $page ) ) . '">' . esc_html__( 'Contact us', 'rowdy-crowd' ) . '</a>' : '';

		if ( ! $design || ! Designs::key_matches( $id, $key ) ) {
			return '<p class="rc-custom-notice">' . esc_html__( 'This link is not valid. Please use the link in your email, or contact us and we will help.', 'rowdy-crowd' ) . $help . '</p>';
		}

		if ( Designs::CHANGES !== $design['status'] ) {
			return '<p class="rc-custom-notice">' . esc_html__( 'Thanks, there is nothing to update right now. We will email you about your artwork.', 'rowdy-crowd' ) . $help . '</p>';
		}

		return $this->render_wizard(
			array(
				'design' => $id,
				'key'    => $key,
				'note'   => $design['note'],
				'lines'  => array_map(
					static fn( array $line ): array => array(
						'glass'  => $line['glass'],
						'colour' => $line['colour'],
						'qty'    => $line['qty'],
					),
					$design['lines']
				),
				'params' => array(
					'mode'    => $design['params']['mode'],
					'message' => $design['params']['message'],
					'font'    => $design['params']['font'],
					'ink'     => $design['params']['ink'],
					'scale'   => $design['params']['scale'],
					'double_sided' => ! empty( $design['params']['double_sided'] ),
				),
			)
		);
	}

	/**
	 * Prints the wizard.
	 *
	 * @param array<string, mixed>|null $revise Details when the customer is sending new artwork.
	 */
	private function render_wizard( ?array $revise ): string {
		$glasses = Catalogue::glasses( $this->assets_url );

		// When revising, only the glasses on the order are shown.
		if ( $revise ) {
			$ordered = wp_list_pluck( $revise['lines'], 'glass' );
			$glasses = array_values( array_filter( $glasses, static fn( array $glass ): bool => in_array( $glass['key'], $ordered, true ) ) );
		}

		if ( ! $glasses ) {
			return '';
		}

		wp_enqueue_style( self::HANDLE );
		wp_enqueue_script( self::HANDLE );

		$contact = get_page_by_path( 'contact' );
		$config  = array(
			'glasses'     => $glasses,
			'colours'     => Catalogue::print_colours(),
			'fonts'       => array_map(
				static fn( array $font ): array => $font + array( 'css' => Catalogue::font_css_url( $font ) ),
				Catalogue::fonts()
			),
			'printFee'    => (float) Settings::get( 'print_fee' ),
			'feePerUnit'  => 'unit' === Settings::get( 'fee_basis' ),
			'doubleMultiplier' => (float) Settings::get( 'double_multiplier' ),
			'quoteAbove'  => (int) Settings::get( 'quote_above' ),
			'leadDays'    => (int) Settings::get( 'lead_days' ),
			'minLeadDays' => (int) Settings::get( 'min_lead_days' ),
			'minPixels'   => (int) Settings::get( 'min_pixels' ),
			'maxUploadMb' => Settings::max_upload_mb(),
			'api'         => Rest_Controller::base_url(),
			'nonce'       => wp_create_nonce( 'wp_rest' ),
			'revise'      => $revise,
			'quoteUrl'    => $contact ? get_permalink( $contact ) : home_url( '/' ),
			'shopUrl'     => function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' ),
			'pdfjs'       => self::PDFJS_URL,
			'text'        => $this->strings(),
		);

		ob_start();
		include $this->template_path;

		return (string) ob_get_clean();
	}

	/**
	 * Strings the script writes into the page. %s placeholders are filled in the browser.
	 *
	 * @return array<string, string>
	 */
	private function strings(): array {
		return array(
			'add'           => __( 'Add', 'rowdy-crowd' ),
			'remove'        => __( 'Remove', 'rowdy-crowd' ),
			/* translators: %s: minimum quantity. */
			'from'          => __( 'Minimum %s', 'rowdy-crowd' ),
			/* translators: %s: quantity. */
			'needMore'      => __( 'Add %s more to reach the minimum', 'rowdy-crowd' ),
			/* translators: %s: price. */
			'each'          => __( '%s each', 'rowdy-crowd' ),
			/* translators: %s: quantity. */
			'tooMany'       => __( 'More than %s of one glass is quoted individually.', 'rowdy-crowd' ),
			'quantity'      => __( 'quantity', 'rowdy-crowd' ),
			'fewer'         => __( 'Fewer', 'rowdy-crowd' ),
			'more'          => __( 'More', 'rowdy-crowd' ),
			'bulkPricing'   => __( 'See bulk pricing', 'rowdy-crowd' ),
			/* translators: %s: glass name. */
			'pricesFor'     => __( '%s bulk pricing', 'rowdy-crowd' ),
			'qtyColumn'     => __( 'Quantity', 'rowdy-crowd' ),
			/* translators: %s: quantity. */
			'overQty'       => __( 'Over %s', 'rowdy-crowd' ),
			/* translators: %s: print fee. */
			'noteUnit'      => __( 'Prices are per glass, ex GST and freight. A %s print fee per glass is added. Clear and white count together.', 'rowdy-crowd' ),
			/* translators: %s: print fee. */
			'noteOrder'     => __( 'Prices are per glass, ex GST and freight. A %s print fee per order is added. Clear and white count together.', 'rowdy-crowd' ),
			'custom'        => __( 'Custom', 'rowdy-crowd' ),
			'customColour'  => __( 'Custom colour', 'rowdy-crowd' ),
			'size'          => __( 'Design size', 'rowdy-crowd' ),
			'checking'      => __( 'Checking your file…', 'rowdy-crowd' ),
			/* translators: %s: file name. */
			'fileOk'        => __( '%s passed our checks.', 'rowdy-crowd' ),
			'badType'       => __( 'Please upload a PDF, PNG, JPG or SVG file.', 'rowdy-crowd' ),
			/* translators: %s: size in MB. */
			'tooBig'        => __( 'That file is larger than %s MB.', 'rowdy-crowd' ),
			/* translators: 1: artwork size, 2: minimum size. */
			'lowRes'        => __( 'This artwork is too small to print sharply: %1$s pixels on its longest side, and we need at least %2$s. Please upload a larger version.', 'rowdy-crowd' ),
			'multiColour'   => __( 'This logo has more than one colour. We print in one colour, so the preview shows it as one. Our team will recreate it in the colour you choose and check it before anything is printed.', 'rowdy-crowd' ),
			'multiColourShort' => __( 'more than one colour, we will recreate it in your chosen colour', 'rowdy-crowd' ),
			'searchFonts'   => __( 'Search fonts', 'rowdy-crowd' ),
			'noFonts'       => __( 'No fonts match that search.', 'rowdy-crowd' ),
			'doubleSidedRow' => __( 'Double-sided printing', 'rowdy-crowd' ),
			'doubleBack'    => __( 'Printed on the back too', 'rowdy-crowd' ),
			'printing'      => __( 'Printing', 'rowdy-crowd' ),
			'bothSides'     => __( 'Both sides', 'rowdy-crowd' ),
			'inclPrint'     => __( 'including printing', 'rowdy-crowd' ),
			'notePrinted'   => __( 'Prices are per glass including printing, ex GST and freight. Clear and white count together.', 'rowdy-crowd' ),
			'blank'         => __( 'We could not see any artwork. Supply it in a dark colour on a white or transparent background, then choose your print colour.', 'rowdy-crowd' ),
			'svgRaster'     => __( 'This SVG contains an embedded picture. Please supply vector shapes only, or upload a high resolution PNG.', 'rowdy-crowd' ),
			'unreadable'    => __( 'We could not open that file. Please try another copy.', 'rowdy-crowd' ),
			'pdfPages'      => __( 'Only the first page of your PDF will be printed.', 'rowdy-crowd' ),
			'needGlass'     => __( 'Add at least one glass to continue.', 'rowdy-crowd' ),
			'needMinimum'   => __( 'Each glass type needs to reach its minimum quantity.', 'rowdy-crowd' ),
			'needDesign'    => __( 'Upload your artwork or type a message to continue.', 'rowdy-crowd' ),
			'whiteOnWhite'  => __( 'White print will not show on white glassware. Choose another colour, or remove the white glasses.', 'rowdy-crowd' ),
			/* translators: %s: number of days. */
			'rush'          => __( 'Your event is less than %s days away. Printing usually takes 3 to 10 days after artwork approval, so please contact us to confirm we can make it.', 'rowdy-crowd' ),
			'needDate'      => __( 'Choose your event date to continue.', 'rowdy-crowd' ),
			/* translators: %s: number of days. */
			'tooSoon'       => __( 'Your event date needs to be at least %s days away.', 'rowdy-crowd' ),
			'next'          => __( 'Next', 'rowdy-crowd' ),
			'adding'        => __( 'Taking you to checkout…', 'rowdy-crowd' ),
			'sending'       => __( 'Sending…', 'rowdy-crowd' ),
			'sendRevision'  => __( 'Send new artwork', 'rowdy-crowd' ),
			'revisionDone'  => __( 'Thanks, we have your new artwork. We will check it and email you as soon as it is approved.', 'rowdy-crowd' ),
			'networkError'  => __( 'We could not reach the server. Please check your connection and try again.', 'rowdy-crowd' ),
			'serverError'   => __( 'Something went wrong. Please try again, or contact us.', 'rowdy-crowd' ),
			'staffNote'     => __( 'Message from our team', 'rowdy-crowd' ),
			'missingGlass'  => __( 'You don’t have any of these in your cart. Would you like to add some?', 'rowdy-crowd' ),
			'missingGlassYes' => __( 'Yes, add some', 'rowdy-crowd' ),
			/* translators: 1: glass name, 2: colours already chosen (for example "clear"), 3: the colour being previewed (for example "white"). */
			'missingColour' => __( 'Your %1$s order is %2$s only. Would you like to add %3$s too?', 'rowdy-crowd' ),
			/* translators: %s: colour, for example "white". */
			'missingColourYes' => __( 'Yes, add %s', 'rowdy-crowd' ),
			/* translators: %s: colour already in the order, for example clear. */
			'missingColourNo' => __( 'No, preview %s', 'rowdy-crowd' ),
			'noMockup'      => __( 'Sorry, we don’t have a mockup for this one yet.', 'rowdy-crowd' ),
			'lockTitle'     => __( 'You already have a custom design in your cart', 'rowdy-crowd' ),
			'lockBody'      => __( 'Because of how our printer works, we can only process one custom design at a time. Please continue to checkout, or remove your design from the cart to start a new one.', 'rowdy-crowd' ),
			'lockCheckout'  => __( 'Continue to checkout', 'rowdy-crowd' ),
			'lockRemove'    => __( 'Remove from cart and start again', 'rowdy-crowd' ),
			'lockRemoving'  => __( 'Removing…', 'rowdy-crowd' ),
			'removeLine'    => __( 'Remove', 'rowdy-crowd' ),
			'addToCart'     => __( 'Proceed to checkout', 'rowdy-crowd' ),
			'requestQuote'  => __( 'Request a quote', 'rowdy-crowd' ),
			'needApproval'  => __( 'Tick the box to confirm artwork approval.', 'rowdy-crowd' ),
			'printFee'      => __( 'Custom print fee', 'rowdy-crowd' ),
			'total'         => __( 'Total ex GST and freight', 'rowdy-crowd' ),
			'design'        => __( 'Design', 'rowdy-crowd' ),
			'artwork'       => __( 'Uploaded artwork', 'rowdy-crowd' ),
			'message'       => __( 'Message', 'rowdy-crowd' ),
			'printColour'   => __( 'Print colour', 'rowdy-crowd' ),
			'eventDate'     => __( 'Event date', 'rowdy-crowd' ),
			'notGiven'      => __( 'Not given', 'rowdy-crowd' ),
			'notes'         => __( 'Notes', 'rowdy-crowd' ),
			/* translators: %s: glass name. */
			'previewOf'     => __( 'Preview of your design on the %s', 'rowdy-crowd' ),
		);
	}
}
