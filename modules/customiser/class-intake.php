<?php
/**
 * Customiser intake: validates what the wizard sends and stores the files.
 *
 * @package RowdyCrowd
 */

namespace RowdyCrowd\Modules\Customiser;

defined( 'ABSPATH' ) || exit;

/**
 * Everything the browser sends is checked again here. The browser checks (colour, size) only
 * help customers; these are the checks that count.
 */
final class Intake {

	private const MAX_MESSAGE = 60;
	private const MAX_NOTES   = 500;
	private const MAX_PIXELS  = 100000000;
	private const MAX_PREVIEW = 3 * MB_IN_BYTES;

	/**
	 * Decodes the JSON "payload" field.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function payload( \WP_REST_Request $request ) {
		$data = json_decode( (string) $request->get_param( 'payload' ), true );

		return is_array( $data ) ? $data : self::fail( 'bad_payload', __( 'Something went wrong with your order. Please refresh the page and try again.', 'rowdy-crowd' ) );
	}

	/**
	 * Checks the glass lines and returns them with product and variation IDs.
	 *
	 * @param mixed $input Lines from the browser.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public static function lines( $input, string $ink_hex ) {
		if ( ! is_array( $input ) || ! $input ) {
			return self::fail( 'no_lines', __( 'Add at least one glass to continue.', 'rowdy-crowd' ) );
		}

		$lines  = array();
		$totals = array();
		$seen   = array();

		foreach ( $input as $row ) {
			$glass  = is_array( $row ) ? Catalogue::glass( sanitize_key( (string) ( $row['glass'] ?? '' ) ) ) : null;
			$colour = is_array( $row ) ? sanitize_key( (string) ( $row['colour'] ?? '' ) ) : '';
			$qty    = is_array( $row ) ? (int) ( $row['qty'] ?? 0 ) : 0;

			if ( ! $glass || ! isset( $glass['colours'][ $colour ] ) || $qty < 1 || $qty > 1000000 || isset( $seen[ $glass['key'] . ':' . $colour ] ) ) {
				return self::fail( 'bad_line', __( 'One of the glasses in your order is not valid. Please refresh the page and try again.', 'rowdy-crowd' ) );
			}

			if ( 'white' === $colour && '#FFFFFF' === $ink_hex ) {
				return self::fail( 'white_on_white', __( 'White print will not show on white glassware. Choose another colour, or remove the white glasses.', 'rowdy-crowd' ) );
			}

			$seen[ $glass['key'] . ':' . $colour ]  = true;
			$totals[ $glass['key'] ]                = ( $totals[ $glass['key'] ] ?? 0 ) + $qty;
			$lines[]                                = array(
				'glass'      => $glass['key'],
				'name'       => $glass['name'],
				'colour'     => $colour,
				'label'      => $glass['colours'][ $colour ]['label'],
				'qty'        => $qty,
				'product_id' => $glass['product'],
				'variation'  => $glass['colours'][ $colour ]['variation'],
			);
		}

		foreach ( $totals as $key => $total ) {
			$glass = Catalogue::glass( $key );

			if ( $total < $glass['min'] ) {
				/* translators: 1: glass name, 2: minimum quantity. */
				return self::fail( 'below_min', sprintf( __( 'The minimum order for %1$s is %2$d.', 'rowdy-crowd' ), $glass['name'], $glass['min'] ) );
			}

			if ( $total > $glass['quote_above'] ) {
				/* translators: %s: glass name. */
				return self::fail( 'quote_only', sprintf( __( 'Orders this large (%s) are quoted individually. Please contact us.', 'rowdy-crowd' ), $glass['name'] ) );
			}
		}

		return $lines;
	}

	/**
	 * Checks the design settings (message, colour, size) and returns clean values.
	 *
	 * @param array<string, mixed> $data Payload.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function params( array $data ) {
		$mode = 'text' === ( $data['mode'] ?? '' ) ? 'text' : 'upload';
		$ink  = is_array( $data['ink'] ?? null ) ? $data['ink'] : array();
		$hex  = strtoupper( (string) ( $ink['hex'] ?? '' ) );

		if ( ! preg_match( '/^#[0-9A-F]{6}$/', $hex ) ) {
			return self::fail( 'bad_colour', __( 'Please choose a print colour.', 'rowdy-crowd' ) );
		}

		$cmyk = null;

		if ( is_array( $ink['cmyk'] ?? null ) && 4 === count( $ink['cmyk'] ) ) {
			$cmyk = array_map( static fn( $value ): int => max( 0, min( 100, (int) $value ) ), array_values( $ink['cmyk'] ) );
		}

		$scale = round( (float) ( $data['scale'] ?? 1 ), 2 );

		if ( $scale < 0.7 || $scale > 1.25 ) {
			$scale = 1.0;
		}

		$params = array(
			'mode'    => $mode,
			// The browser noticed more than one colour in an uploaded logo: staff recreate it in the chosen colour.
			'multi_colour' => 'upload' === $mode && ! empty( $data['multiColour'] ),
			// Printed on the back as well; priced as its own line in the cart.
			'double_sided' => ! empty( $data['doubleSided'] ),
			'ink'     => array(
				'name' => mb_substr( sanitize_text_field( (string) ( $ink['name'] ?? '' ) ), 0, 40 ),
				'hex'  => $hex,
				'cmyk' => $cmyk,
			),
			'scale'   => $scale,
			'message' => '',
			'font'    => '',
		);

		if ( 'text' === $mode ) {
			$message = trim( (string) preg_replace( '/[^\P{C}\n]+/u', '', wp_unslash( (string) ( $data['message'] ?? '' ) ) ) );
			$lines   = array_values( array_filter( array_map( 'trim', explode( "\n", sanitize_textarea_field( $message ) ) ) ) );
			$fonts   = wp_list_pluck( Catalogue::fonts(), 'name' );
			$font    = (string) ( $data['font'] ?? '' );

			if ( ! $lines || count( $lines ) > 3 || mb_strlen( implode( ' ', $lines ) ) > self::MAX_MESSAGE ) {
				return self::fail( 'bad_message', __( 'Please type a message of up to 3 lines and 60 characters.', 'rowdy-crowd' ) );
			}

			if ( ! in_array( $font, $fonts, true ) ) {
				return self::fail( 'bad_font', __( 'Please choose a font for your message.', 'rowdy-crowd' ) );
			}

			$params['message'] = implode( "\n", $lines );
			$params['font']    = $font;
		}

		return $params;
	}

	/**
	 * Checks the event date and notes (orders only).
	 *
	 * @param array<string, mixed> $data Payload.
	 * @return array{event_date: string, notes: string}|\WP_Error
	 */
	public static function details( array $data ) {
		$date    = (string) ( $data['eventDate'] ?? '' );
		$earliest = wp_date( 'Y-m-d', time() + ( (int) Settings::get( 'min_lead_days' ) * DAY_IN_SECONDS ) );

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! wp_checkdate( (int) substr( $date, 5, 2 ), (int) substr( $date, 8, 2 ), (int) substr( $date, 0, 4 ), $date ) ) {
			return self::fail( 'bad_date', __( 'Choose your event date to continue.', 'rowdy-crowd' ) );
		}

		if ( $date < $earliest ) {
			/* translators: %d: number of days. */
			return self::fail( 'date_soon', sprintf( __( 'Your event date needs to be at least %d days away.', 'rowdy-crowd' ), (int) Settings::get( 'min_lead_days' ) ) );
		}

		if ( empty( $data['approved'] ) ) {
			return self::fail( 'not_approved', __( 'Tick the box to confirm artwork approval.', 'rowdy-crowd' ) );
		}

		return array(
			'event_date' => $date,
			'notes'      => mb_substr( sanitize_textarea_field( wp_unslash( (string) ( $data['notes'] ?? '' ) ) ), 0, self::MAX_NOTES ),
		);
	}

	/**
	 * Validates and stores the uploaded files as the next revision of a design.
	 *
	 * @param int                  $design_id Design ID.
	 * @param array<string, mixed> $design    The design from Designs::get().
	 * @param array<string, mixed> $params    Clean design parameters.
	 * @param array<int, array>    $lines     Clean glass lines (for the mockup names).
	 * @return int|\WP_Error Revision number.
	 */
	public static function store_revision( \WP_REST_Request $request, int $design_id, array $design, array $params, array $lines ) {
		$files = array(
			'artwork' => self::decode( $request, 'artwork', Settings::max_upload_mb() * MB_IN_BYTES ),
			'preview' => self::decode( $request, 'preview', self::MAX_PREVIEW ),
		);
		$dir   = Storage::design_dir( $design_id, $design['token'] );
		$next  = count( $design['revisions'] ) + 1;

		if ( '' === $dir ) {
			return self::fail( 'no_storage', __( 'We could not save your files. Please try again, or contact us.', 'rowdy-crowd' ), 500 );
		}

		$revision = array(
			'params'        => $params,
			'original'      => '',
			'original_name' => '',
			'original_mime' => '',
			'preview'       => '',
			'mockups'       => array(),
		);

		if ( 'upload' === $params['mode'] ) {
			$stored = self::store_artwork( $files['artwork'] ?? array(), $dir, 'r' . $next . '-original' );

			if ( is_wp_error( $stored ) ) {
				return $stored;
			}

			$revision = array_merge( $revision, $stored );
		}

		$preview = self::store_png( $files['preview'] ?? array(), $dir . '/r' . $next . '-preview.png', 2400 );

		if ( is_wp_error( $preview ) ) {
			return $preview;
		}

		$revision['preview'] = 'r' . $next . '-preview.png';

		$public = Storage::mockup_dir( $design['token'] );

		foreach ( $lines as $line ) {
			$key   = $line['glass'] . ':' . $line['colour'];
			$field = 'mockup_' . $line['glass'] . '_' . $line['colour'];
			$name  = 'r' . $next . '-' . $line['glass'] . '-' . $line['colour'] . '.png';

			$files[ $field ] = self::decode( $request, $field, self::MAX_PREVIEW );

			if ( empty( $files[ $field ] ) ) {
				continue;
			}

			// A missing or bad mockup is not worth failing the order for: the cart falls back to the product photo.
			if ( ! is_wp_error( self::store_png( $files[ $field ], $public['path'] . '/' . $name, 1200 ) ) ) {
				$revision['mockups'][ $key ] = $name;
			}
		}

		return Designs::add_revision( $design_id, $revision );
	}

	/**
	 * Reads a file the browser sent as base64 text (`<field>_b64`, with an optional `<field>_name`)
	 * and writes it to a temporary file, in the shape of a $_FILES entry.
	 *
	 * Files are sent as text because the host's firewall (Cloudflare) blocks random binary uploads
	 * as attacks. Costs a third more bandwidth, which is fine at these sizes.
	 *
	 * @return array<string, mixed> Empty when the field was not sent.
	 */
	private static function decode( \WP_REST_Request $request, string $field, int $max_bytes ): array {
		$encoded = $request->get_param( $field . '_b64' );

		if ( ! is_string( $encoded ) || '' === $encoded ) {
			return array();
		}

		// Reject before decoding what can't fit, so a huge field never reaches memory twice.
		if ( strlen( $encoded ) > (int) ceil( $max_bytes * 4 / 3 ) + 8 ) {
			return array( 'error' => UPLOAD_ERR_FORM_SIZE );
		}

		$binary = base64_decode( $encoded, true );

		if ( false === $binary || '' === $binary ) {
			return array( 'error' => UPLOAD_ERR_PARTIAL );
		}

		$tmp = wp_tempnam( $field );

		if ( ! $tmp || false === file_put_contents( $tmp, $binary ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return array( 'error' => UPLOAD_ERR_CANT_WRITE );
		}

		register_shutdown_function( 'wp_delete_file', $tmp );

		return array(
			'error'    => UPLOAD_ERR_OK,
			'tmp_name' => $tmp,
			'size'     => strlen( $binary ),
			'name'     => (string) $request->get_param( $field . '_name' ),
		);
	}

	/**
	 * Validates an artwork upload (PDF, PNG or SVG) and moves it into the private folder.
	 *
	 * @param array<string, mixed> $file Decoded file (see decode()).
	 * @return array<string, string>|\WP_Error original, original_name, original_mime.
	 */
	private static function store_artwork( array $file, string $dir, string $base ) {
		$error = self::check_upload( $file, Settings::max_upload_mb() * MB_IN_BYTES );

		if ( is_wp_error( $error ) ) {
			return $error;
		}

		$tmp  = (string) $file['tmp_name'];
		$head = (string) file_get_contents( $tmp, false, null, 0, 16 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$ext  = strtolower( (string) pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		$bad  = self::fail( 'bad_artwork', __( 'We could not accept that file. Please upload a PDF, PNG, JPG or SVG.', 'rowdy-crowd' ) );

		if ( in_array( $ext, array( 'png', 'jpg', 'jpeg' ), true ) ) {
			$info = @getimagesize( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$kind = 'png' === $ext ? IMAGETYPE_PNG : IMAGETYPE_JPEG;

			if ( ! $info || $kind !== $info[2] || str_contains( $head, '<' ) ) {
				return $bad;
			}

			if ( $info[0] * $info[1] > self::MAX_PIXELS ) {
				return self::fail( 'huge_artwork', __( 'That image is too large to process. Please upload a smaller version.', 'rowdy-crowd' ) );
			}

			if ( max( $info[0], $info[1] ) < (int) Settings::get( 'min_pixels' ) ) {
				/* translators: %d: minimum size in pixels. */
				return self::fail( 'low_res', sprintf( __( 'This artwork is too small to print sharply. We need at least %d pixels on its longest side.', 'rowdy-crowd' ), (int) Settings::get( 'min_pixels' ) ) );
			}

			$mime = IMAGETYPE_PNG === $kind ? 'image/png' : 'image/jpeg';
			$ext  = IMAGETYPE_PNG === $kind ? 'png' : 'jpg';
		} elseif ( 'pdf' === $ext ) {
			$body = (string) file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

			if ( ! str_starts_with( $head, '%PDF-' ) || preg_match( '#/(JavaScript|JS|Launch|EmbeddedFile|OpenAction)\b#', $body ) ) {
				return $bad;
			}

			$mime = 'application/pdf';
		} elseif ( 'svg' === $ext ) {
			if ( ! self::svg_is_safe( (string) file_get_contents( $tmp ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				return self::fail( 'bad_svg', __( 'We could not accept that SVG. Please supply plain vector shapes (no pictures, scripts or links), or upload a PDF, PNG or JPG.', 'rowdy-crowd' ) );
			}

			$mime = 'image/svg+xml';
		} else {
			return $bad;
		}

		$name = $base . '.' . $ext;

		if ( ! copy( $tmp, $dir . '/' . $name ) ) {
			return self::fail( 'no_storage', __( 'We could not save your files. Please try again, or contact us.', 'rowdy-crowd' ), 500 );
		}

		return array(
			'original'      => $name,
			'original_name' => sanitize_file_name( (string) $file['name'] ),
			'original_mime' => $mime,
		);
	}

	/**
	 * Checks an upload arrived intact and is not too big.
	 *
	 * @param array<string, mixed> $file $_FILES entry.
	 * @return true|\WP_Error
	 */
	private static function check_upload( array $file, int $max_bytes ) {
		$code = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );

		if ( UPLOAD_ERR_NO_FILE === $code ) {
			return self::fail( 'no_file', __( 'Please upload your artwork to continue.', 'rowdy-crowd' ) );
		}

		if ( UPLOAD_ERR_INI_SIZE === $code || UPLOAD_ERR_FORM_SIZE === $code ) {
			/* translators: %d: size in MB. */
			return self::fail( 'too_big', sprintf( __( 'That file is larger than %d MB.', 'rowdy-crowd' ), Settings::max_upload_mb() ) );
		}

		if ( UPLOAD_ERR_OK !== $code || empty( $file['tmp_name'] ) || ! is_file( (string) $file['tmp_name'] ) ) {
			return self::fail( 'upload_failed', __( 'Your file did not upload. Please try again.', 'rowdy-crowd' ) );
		}

		if ( (int) $file['size'] > $max_bytes ) {
			/* translators: %d: size in MB. */
			return self::fail( 'too_big', sprintf( __( 'That file is larger than %d MB.', 'rowdy-crowd' ), Settings::max_upload_mb() ) );
		}

		return true;
	}

	/**
	 * Re-encodes a PNG with GD, which drops any hidden data, and saves it.
	 *
	 * @param array<string, mixed> $file $_FILES entry.
	 * @return true|\WP_Error
	 */
	private static function store_png( array $file, string $destination, int $max_side ) {
		$error = self::check_upload( $file, self::MAX_PREVIEW );

		if ( is_wp_error( $error ) ) {
			return $error;
		}

		$info = @getimagesize( (string) $file['tmp_name'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( ! $info || IMAGETYPE_PNG !== $info[2] || max( $info[0], $info[1] ) > $max_side ) {
			return self::fail( 'bad_preview', __( 'Something went wrong with your design preview. Please refresh the page and try again.', 'rowdy-crowd' ) );
		}

		$image = @imagecreatefrompng( (string) $file['tmp_name'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( ! $image ) {
			return self::fail( 'bad_preview', __( 'Something went wrong with your design preview. Please refresh the page and try again.', 'rowdy-crowd' ) );
		}

		imagealphablending( $image, false );
		imagesavealpha( $image, true );
		$saved = imagepng( $image, $destination, 6 );
		imagedestroy( $image );

		return $saved ? true : self::fail( 'no_storage', __( 'We could not save your files. Please try again, or contact us.', 'rowdy-crowd' ), 500 );
	}

	/**
	 * Accepts plain vector SVGs only: no scripts, pictures, links, styles that fetch, or entities.
	 */
	private static function svg_is_safe( string $svg ): bool {
		$svg = trim( $svg );

		if ( '' === $svg || ! preg_match( '/^(<\?xml[^>]*\?>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE svg[^>\[]*>\s*)?<svg[\s>]/is', $svg ) || preg_match( '/<!ENTITY|<!DOCTYPE[^>]*\[/i', $svg ) ) {
			return false;
		}

		$previous = libxml_use_internal_errors( true );
		$doc      = new \DOMDocument();
		$loaded   = $doc->loadXML( $svg, LIBXML_NONET | LIBXML_NOBLANKS );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded || ! $doc->documentElement || 'svg' !== strtolower( $doc->documentElement->localName ) ) {
			return false;
		}

		$blocked = array( 'script', 'foreignobject', 'image', 'iframe', 'object', 'embed', 'audio', 'video', 'a', 'animate', 'set', 'link' );

		foreach ( $doc->getElementsByTagName( '*' ) as $node ) {
			$tag = strtolower( $node->localName );

			if ( in_array( $tag, $blocked, true ) ) {
				return false;
			}

			// Exported SVGs often keep their colours in a style block; it just may not fetch anything.
			if ( 'style' === $tag && preg_match( '/@import|url\(\s*[\'"]?(?!#)|javascript:|expression\(/i', $node->textContent ) ) {
				return false;
			}

			foreach ( $node->attributes as $attribute ) {
				$name  = strtolower( $attribute->name );
				$value = strtolower( trim( $attribute->value ) );

				if ( str_starts_with( $name, 'on' ) || str_contains( $value, 'javascript:' ) || str_contains( $value, 'data:' ) ) {
					return false;
				}

				// Links may only point inside the file (#shape); url() likewise.
				if ( in_array( $name, array( 'href', 'xlink:href' ), true ) && ! str_starts_with( $value, '#' ) ) {
					return false;
				}

				if ( preg_match( '/url\(\s*[\'"]?(?!#)/', $value ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * A WP_Error that the REST API turns into a JSON error with the message the customer sees.
	 */
	public static function fail( string $code, string $message, int $status = 400 ): \WP_Error {
		return new \WP_Error( 'rowdy_crowd_' . $code, $message, array( 'status' => $status ) );
	}
}
