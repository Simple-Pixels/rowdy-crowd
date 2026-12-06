<?php
/**
 * Customiser catalogue: the glassware, print colours and fonts on offer.
 *
 * @package RowdyCrowd
 */

namespace RowdyCrowd\Modules\Customiser;

defined( 'ABSPATH' ) || exit;

/**
 * Static choices plus the live prices from WooCommerce.
 *
 * Quantity price tiers and minimums are read from each variation's `_rc_tiers` meta (the
 * "Quantity price tiers" box, one `min|price` per line), so they are edited in one place.
 */
final class Catalogue {

	/**
	 * Glass types. `box` is where the design prints, as fractions of the square photo:
	 * centre x, centre y, maximum width, maximum height.
	 *
	 * White only exists for the wine tumbler and champagne flute. A colour with `placeholder` => true borrows another
	 * colour's photo until its own exists (the wizard says so on the mockup). A colour may have its own `box` when its
	 * photo's glass sits differently.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function definitions(): array {
		$types = array(
			'wine-tumbler'    => array(
				'name'    => __( 'Wine Tumbler', 'rowdy-crowd' ),
				'product' => 1189,
				'box'     => array( 0.5, 0.50, 0.40, 0.36 ),
				'colours' => array(
					'clear' => array( 'variation' => 1190, 'image' => 'wine-tumbler-clear' ),
					'white' => array( 'variation' => 1191, 'image' => 'wine-tumbler-white' ),
				),
			),
			'champagne-flute' => array(
				'name'    => __( 'Champagne Flute', 'rowdy-crowd' ),
				'product' => 1192,
				'box'     => array( 0.5, 0.50, 0.27, 0.32 ),
				'colours' => array(
					'clear' => array( 'variation' => 1193, 'image' => 'champagne-flute-clear', 'box' => array( 0.5, 0.47, 0.22, 0.3 ) ),
					'white' => array( 'variation' => 1194, 'image' => 'champagne-flute-white' ),
				),
			),
			'gin-balloon'     => array(
				'name'    => __( 'Gin Balloon', 'rowdy-crowd' ),
				'product' => 1195,
				'box'     => array( 0.5, 0.52, 0.48, 0.34 ),
				'colours' => array(
					'clear' => array( 'variation' => 1196, 'image' => 'gin-balloon-clear' ),
				),
			),
			'beer-schooner'   => array(
				'name'    => __( 'Beer Schooner', 'rowdy-crowd' ),
				'product' => 1197,
				'box'     => array( 0.5, 0.48, 0.36, 0.36 ),
				'colours' => array(
					'clear' => array( 'variation' => 1198, 'image' => 'beer-schooner-clear' ),
				),
			),
			'tiny-taster'     => array(
				'name'    => __( 'Tiny Taster', 'rowdy-crowd' ),
				'product' => 1200,
				// Sits above the liquid line in the photo.
				'box'     => array( 0.5, 0.33, 0.40, 0.24 ),
				'colours' => array(
					'clear' => array( 'variation' => 1201, 'image' => 'tiny-taster-clear' ),
				),
			),
		);

		/**
		 * Filters the glassware offered in the customiser.
		 *
		 * @param array $types Glass definitions keyed by type.
		 */
		return (array) apply_filters( 'rowdy_crowd_customiser_glasses', $types );
	}

	/**
	 * Glassware ready for the front end.
	 *
	 * @param string $assets_url URL of the module's assets folder (trailing slash).
	 * @return array<int, array<string, mixed>>
	 */
	public static function glasses( string $assets_url ): array {
		$glasses = array();

		foreach ( self::definitions() as $key => $type ) {
			$colours = array();
			$minimum = 0;
			$limits  = array();

			foreach ( $type['colours'] as $colour => $data ) {
				// A printed price list (print included) wins over the blank price plus the print fee.
				$print = self::print_tiers( (int) $data['variation'] );
				$tiers = $print ? $print['tiers'] : self::tiers( (int) $data['variation'] );

				if ( ! $tiers ) {
					continue;
				}

				$minimum = $minimum ? min( $minimum, $tiers[0][0] ) : $tiers[0][0];

				if ( $print && $print['max'] ) {
					$limits[] = $print['max'];
				}

				$colours[ $colour ] = array(
					'label'       => 'white' === $colour ? __( 'White', 'rowdy-crowd' ) : __( 'Clear', 'rowdy-crowd' ),
					'variation'   => (int) $data['variation'],
					'image'       => $data['url'] ?? $assets_url . 'glasses/' . $data['image'] . '.webp?ver=' . ROWDY_CROWD_VERSION,
					'placeholder' => ! empty( $data['placeholder'] ),
					'box'         => $data['box'] ?? null,
					'printed'     => (bool) $print,
					'tiers'       => $tiers,
					// Blank prices: the difference to a printed price is the print cost, which double-sided printing multiplies.
					'blank'       => self::tiers( (int) $data['variation'] ),
				);
			}

			// A glass with no prices can't be ordered, so it isn't offered.
			if ( ! $colours ) {
				continue;
			}

			$glasses[] = array(
				'key'         => $key,
				'name'        => $type['name'],
				'product'     => (int) $type['product'],
				'box'         => $type['box'],
				'min'         => $minimum,
				// Above this quantity of one glass type the order is quoted. A printed price list can set its own.
				'quote_above' => $limits ? min( $limits ) : (int) Settings::get( 'quote_above' ),
				'colours'     => $colours,
			);
		}

		return $glasses;
	}

	/**
	 * One glass type by key, with its tiers (no photo URLs), or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function glass( string $key ): ?array {
		foreach ( self::glasses( '' ) as $glass ) {
			if ( $glass['key'] === $key ) {
				return $glass;
			}
		}

		return null;
	}

	/**
	 * Unit price for a variation at a quantity: the printed price list if there is one, else the blank price.
	 */
	public static function unit_price( int $variation_id, int $quantity ): float {
		$print = self::print_tiers( $variation_id );
		$tiers = $print ? $print['tiers'] : self::tiers( $variation_id );

		if ( ! $tiers ) {
			return 0.0;
		}

		$price = $tiers[0][1];

		foreach ( $tiers as $tier ) {
			if ( $quantity >= $tier[0] ) {
				$price = $tier[1];
			}
		}

		return $price;
	}

	/**
	 * What the printing costs on one glass: the printed price less the blank price at the same quantity. Null when the
	 * variation has no printed price list (its print cost is the print fee instead).
	 */
	public static function print_cost( int $variation_id, int $quantity ): ?float {
		if ( ! self::is_printed( $variation_id ) ) {
			return null;
		}

		$blank = self::tiers( $variation_id );
		$price = 0.0;

		foreach ( $blank as $tier ) {
			if ( $quantity >= $tier[0] ) {
				$price = $tier[1];
			}
		}

		return max( 0.0, self::unit_price( $variation_id, $quantity ) - ( $price ? $price : ( $blank ? $blank[0][1] : 0.0 ) ) );
	}

	/**
	 * Whether a variation has a printed price list (so no separate print fee applies).
	 */
	public static function is_printed( int $variation_id ): bool {
		return null !== self::print_tiers( $variation_id );
	}

	/**
	 * Parses a variation's printed price list (see Print_Prices): tiers, plus the quantity above which orders are quoted.
	 *
	 * @return array{tiers: array<int, array{0: int, 1: float}>, max: int}|null
	 */
	public static function print_tiers( int $variation_id ): ?array {
		$tiers = array();
		$max   = 0;

		foreach ( (array) preg_split( '/\r?\n/', (string) get_post_meta( $variation_id, Print_Prices::META, true ) ) as $line ) {
			$parts = array_map( 'trim', explode( '|', (string) $line ) );

			if ( 2 !== count( $parts ) || ! is_numeric( $parts[0] ) ) {
				continue;
			}

			if ( 'quote' === strtolower( $parts[1] ) ) {
				$max = max( $max, (int) $parts[0] );
			} elseif ( is_numeric( $parts[1] ) ) {
				$tiers[] = array( (int) $parts[0], (float) $parts[1] );
			}
		}

		if ( ! $tiers ) {
			return null;
		}

		usort( $tiers, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );

		return array(
			'tiers' => $tiers,
			'max'   => $max,
		);
	}

	/**
	 * Parses a variation's quantity price tiers.
	 *
	 * @param int $variation_id Variation ID.
	 * @return array<int, array{0: int, 1: float}> Sorted by minimum quantity.
	 */
	public static function tiers( int $variation_id ): array {
		$tiers = array();

		foreach ( (array) preg_split( '/\r?\n/', (string) get_post_meta( $variation_id, '_rc_tiers', true ) ) as $line ) {
			$parts = array_map( 'trim', explode( '|', (string) $line ) );

			if ( 2 === count( $parts ) && is_numeric( $parts[0] ) && is_numeric( $parts[1] ) ) {
				$tiers[] = array( (int) $parts[0], (float) $parts[1] );
			}
		}

		usort( $tiers, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );

		return $tiers;
	}

	/**
	 * Print ink colours, used for both uploaded artwork and typed messages.
	 *
	 * @return array<int, array{name: string, hex: string}>
	 */
	public static function print_colours(): array {
		$colours = array(
			array( 'name' => __( 'Black', 'rowdy-crowd' ), 'hex' => '#000000' ),
			array( 'name' => __( 'White', 'rowdy-crowd' ), 'hex' => '#FFFFFF' ),
			array( 'name' => __( 'Navy', 'rowdy-crowd' ), 'hex' => '#1F2A52' ),
			array( 'name' => __( 'Teal', 'rowdy-crowd' ), 'hex' => '#00BBB4' ),
			array( 'name' => __( 'Pink', 'rowdy-crowd' ), 'hex' => '#E93CAC' ),
			array( 'name' => __( 'Orange', 'rowdy-crowd' ), 'hex' => '#FF6418' ),
			array( 'name' => __( 'Red', 'rowdy-crowd' ), 'hex' => '#C8102E' ),
			array( 'name' => __( 'Gold', 'rowdy-crowd' ), 'hex' => '#B8933F' ),
		);

		return (array) apply_filters( 'rowdy_crowd_customiser_print_colours', $colours );
	}

	/**
	 * Google Fonts offered for typed messages.
	 *
	 * @return array<int, array{name: string, weight: int}>
	 */
	public static function fonts(): array {
		$fonts = array(
			array( 'name' => 'Montserrat', 'weight' => 700 ),
			array( 'name' => 'Poppins', 'weight' => 600 ),
			array( 'name' => 'Roboto', 'weight' => 700 ),
			array( 'name' => 'Open Sans', 'weight' => 700 ),
			array( 'name' => 'Lato', 'weight' => 700 ),
			array( 'name' => 'Oswald', 'weight' => 700 ),
			array( 'name' => 'Raleway', 'weight' => 700 ),
			array( 'name' => 'Nunito', 'weight' => 700 ),
			array( 'name' => 'Fredoka', 'weight' => 600 ),
			array( 'name' => 'Baloo 2', 'weight' => 700 ),
			array( 'name' => 'Bebas Neue', 'weight' => 400 ),
			array( 'name' => 'Anton', 'weight' => 400 ),
			array( 'name' => 'Archivo Black', 'weight' => 400 ),
			array( 'name' => 'Righteous', 'weight' => 400 ),
			array( 'name' => 'Bangers', 'weight' => 400 ),
			array( 'name' => 'Luckiest Guy', 'weight' => 400 ),
			array( 'name' => 'Playfair Display', 'weight' => 700 ),
			array( 'name' => 'Merriweather', 'weight' => 700 ),
			array( 'name' => 'Lora', 'weight' => 700 ),
			array( 'name' => 'Cormorant Garamond', 'weight' => 700 ),
			array( 'name' => 'DM Serif Display', 'weight' => 400 ),
			array( 'name' => 'Abril Fatface', 'weight' => 400 ),
			array( 'name' => 'Cinzel', 'weight' => 700 ),
			array( 'name' => 'Bodoni Moda', 'weight' => 700 ),
			array( 'name' => 'Special Elite', 'weight' => 400 ),
			array( 'name' => 'Pacifico', 'weight' => 400 ),
			array( 'name' => 'Dancing Script', 'weight' => 700 ),
			array( 'name' => 'Lobster', 'weight' => 400 ),
			array( 'name' => 'Great Vibes', 'weight' => 400 ),
			array( 'name' => 'Satisfy', 'weight' => 400 ),
			array( 'name' => 'Sacramento', 'weight' => 400 ),
			array( 'name' => 'Allura', 'weight' => 400 ),
			array( 'name' => 'Parisienne', 'weight' => 400 ),
			array( 'name' => 'Alex Brush', 'weight' => 400 ),
			array( 'name' => 'Cookie', 'weight' => 400 ),
			array( 'name' => 'Italianno', 'weight' => 400 ),
			array( 'name' => 'Tangerine', 'weight' => 700 ),
			array( 'name' => 'Playball', 'weight' => 400 ),
			array( 'name' => 'Yellowtail', 'weight' => 400 ),
			array( 'name' => 'Kaushan Script', 'weight' => 400 ),
			array( 'name' => 'Courgette', 'weight' => 400 ),
			array( 'name' => 'Caveat', 'weight' => 700 ),
			array( 'name' => 'Amatic SC', 'weight' => 700 ),
			array( 'name' => 'Shadows Into Light', 'weight' => 400 ),
			array( 'name' => 'Indie Flower', 'weight' => 400 ),
			array( 'name' => 'Gloria Hallelujah', 'weight' => 400 ),
			array( 'name' => 'Permanent Marker', 'weight' => 400 ),
			array( 'name' => 'Rock Salt', 'weight' => 400 ),
		);

		/**
		 * Filters the Google Fonts offered for messages. Each needs a valid weight for that family.
		 *
		 * @param array $fonts Fonts: name and weight.
		 */
		return (array) apply_filters( 'rowdy_crowd_customiser_fonts', $fonts );
	}

	/**
	 * Google Fonts stylesheet for one font, loaded when the customer picks it.
	 *
	 * @param array{name: string, weight: int} $font Font.
	 */
	public static function font_css_url( array $font ): string {
		return 'https://fonts.googleapis.com/css2?family=' . self::family_query( $font ) . '&display=swap';
	}

	/**
	 * One stylesheet that shows every font name in its own font, using only the letters those names need so it stays small.
	 */
	public static function fonts_preview_url(): string {
		$families = array();
		$letters  = ' ';

		foreach ( self::fonts() as $font ) {
			$families[] = 'family=' . self::family_query( $font );
			$letters   .= $font['name'];
		}

		return 'https://fonts.googleapis.com/css2?' . implode( '&', $families ) . '&display=swap&text=' . rawurlencode( implode( '', array_unique( str_split( $letters ) ) ) );
	}

	/**
	 * Family and weight in Google's query format. Fonts with only one weight must not ask for a weight axis.
	 *
	 * @param array{name: string, weight: int} $font Font.
	 */
	private static function family_query( array $font ): string {
		return str_replace( ' ', '+', $font['name'] ) . ( 400 === (int) $font['weight'] ? '' : ':wght@' . (int) $font['weight'] );
	}
}
