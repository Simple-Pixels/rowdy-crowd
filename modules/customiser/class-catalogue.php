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
	 * A colour with `placeholder` => true borrows another colour's photo until its own exists (the wizard says so on the
	 * mockup). A colour may have its own `box` when its photo's glass sits differently.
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
					'white' => array( 'variation' => 1196, 'image' => 'gin-balloon-clear', 'placeholder' => true ),
				),
			),
			'beer-schooner'   => array(
				'name'    => __( 'Beer Schooner', 'rowdy-crowd' ),
				'product' => 1197,
				'box'     => array( 0.5, 0.48, 0.36, 0.36 ),
				'colours' => array(
					'clear' => array( 'variation' => 1198, 'image' => 'beer-schooner-clear' ),
					'white' => array( 'variation' => 1198, 'image' => 'beer-schooner-clear', 'placeholder' => true ),
				),
			),
			'tiny-taster'     => array(
				'name'    => __( 'Tiny Taster', 'rowdy-crowd' ),
				'product' => 1200,
				// Sits above the liquid line in the photo.
				'box'     => array( 0.5, 0.33, 0.40, 0.24 ),
				'colours' => array(
					'clear' => array( 'variation' => 1201, 'image' => 'tiny-taster-clear' ),
					'white' => array( 'variation' => 1201, 'image' => 'tiny-taster-clear', 'placeholder' => true ),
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

			foreach ( $type['colours'] as $colour => $data ) {
				$tiers = self::tiers( (int) $data['variation'] );

				if ( ! $tiers ) {
					continue;
				}

				$minimum = $minimum ? min( $minimum, $tiers[0][0] ) : $tiers[0][0];

				$colours[ $colour ] = array(
					'label'       => 'white' === $colour ? __( 'White', 'rowdy-crowd' ) : __( 'Clear', 'rowdy-crowd' ),
					'variation'   => (int) $data['variation'],
					'image'       => $data['url'] ?? $assets_url . 'glasses/' . $data['image'] . '.webp?ver=' . ROWDY_CROWD_VERSION,
					'placeholder' => ! empty( $data['placeholder'] ),
					'box'         => $data['box'] ?? null,
					'tiers'       => $tiers,
				);
			}

			// A glass with no prices can't be ordered, so it isn't offered.
			if ( ! $colours ) {
				continue;
			}

			$glasses[] = array(
				'key'     => $key,
				'name'    => $type['name'],
				'product' => (int) $type['product'],
				'box'     => $type['box'],
				'min'     => $minimum,
				'colours' => $colours,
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
	 * Unit price for a variation at a quantity (the highest tier the quantity reaches).
	 */
	public static function unit_price( int $variation_id, int $quantity ): float {
		$tiers = self::tiers( $variation_id );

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
			array( 'name' => 'Playfair Display', 'weight' => 700 ),
			array( 'name' => 'Bebas Neue', 'weight' => 400 ),
			array( 'name' => 'Pacifico', 'weight' => 400 ),
			array( 'name' => 'Dancing Script', 'weight' => 700 ),
			array( 'name' => 'Permanent Marker', 'weight' => 400 ),
		);

		return (array) apply_filters( 'rowdy_crowd_customiser_fonts', $fonts );
	}

	/**
	 * Stylesheet URL that loads every message font.
	 */
	public static function fonts_url(): string {
		$families = array();

		foreach ( self::fonts() as $font ) {
			// Google rejects a weight axis on single-weight fonts, so only ask for it above 400.
			$families[] = 'family=' . str_replace( ' ', '+', $font['name'] ) . ( 400 === (int) $font['weight'] ? '' : ':wght@' . (int) $font['weight'] );
		}

		return 'https://fonts.googleapis.com/css2?' . implode( '&', $families ) . '&display=swap';
	}
}
