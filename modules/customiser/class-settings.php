<?php
/**
 * Customiser settings.
 *
 * @package RowdyCrowd
 */

namespace RowdyCrowd\Modules\Customiser;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce → Customiser: pricing and ordering rules, artwork rules, and email (who receives
 * the admin emails, which emails are sent, and the opening wording of the customer emails).
 */
final class Settings {

	public const PAGE = 'rowdy-crowd-customiser';

	private const OPTION = 'rowdy_crowd_customiser';
	private const GROUP  = 'rowdy_crowd_customiser_group';

	private const DEFAULTS = array(
		'print_fee'                => '1.00',
		'double_multiplier'        => '1.5',
		'fee_basis'                => 'unit',
		'quote_above'              => '2520',
		'lead_days'                => '14',
		'min_lead_days'            => '3',
		'min_pixels'               => '700',
		'max_upload_mb'            => '25',
		'notify_email'             => '',
		'send_customer_submitted'  => '1',
		'send_customer_approved'   => '1',
		'send_customer_changes'    => '1',
		'send_customer_revised'    => '1',
		'send_admin_new'           => '1',
		'send_admin_revised'       => '1',
		'text_submitted'           => '',
		'text_approved'            => '',
		'text_changes'             => '',
		'text_revised'             => '',
	);

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
	}

	public static function get( string $key ): string {
		$options = get_option( self::OPTION, array() );
		$value   = is_array( $options ) && isset( $options[ $key ] ) ? (string) $options[ $key ] : '';

		// Checkboxes save "0" for off, so only an empty value falls back to the default.
		return '' !== $value ? $value : ( self::DEFAULTS[ $key ] ?? '' );
	}

	/**
	 * Largest upload in MB: the setting, capped by what the server accepts.
	 */
	public static function max_upload_mb(): int {
		$server = (int) floor( self::server_post_limit() / MB_IN_BYTES );

		return max( 1, min( (int) self::get( 'max_upload_mb' ), $server ) );
	}

	/**
	 * What a file can weigh once sent as base64 inside a form post: PHP's post_max_size, less room
	 * for the preview images and text sent with it, less a third for the base64 overhead.
	 * (upload_max_filesize doesn't apply, because files are not sent as uploads.)
	 */
	private static function server_post_limit(): int {
		$post = (int) wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );

		return $post ? (int) floor( max( 0, $post - 2 * MB_IN_BYTES ) * 3 / 4 ) : PHP_INT_MAX;
	}

	/**
	 * Where admin emails go: one or more addresses, or the site admin address if none are valid.
	 */
	public static function notify_email(): string {
		$valid = array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', self::get( 'notify_email' ) ) ) ), 'is_email' );

		return $valid ? implode( ',', $valid ) : (string) get_option( 'admin_email' );
	}

	/**
	 * Whether one email is switched on. Keys: customer_submitted, customer_approved, customer_changes,
	 * customer_revised, admin_new, admin_revised.
	 */
	public static function email_enabled( string $key ): bool {
		return '0' !== self::get( 'send_' . $key );
	}

	/**
	 * Opening paragraph of a customer email: the saved wording, or the default.
	 *
	 * @param string $key submitted, approved, changes or revised.
	 */
	public static function email_text( string $key ): string {
		$saved = trim( self::get( 'text_' . $key ) );

		return '' !== $saved ? $saved : self::email_defaults()[ $key ];
	}

	/**
	 * Default wording of the customer emails.
	 *
	 * @return array<string, string>
	 */
	public static function email_defaults(): array {
		return array(
			'submitted' => __( 'Thanks for your order. Our team will check your artwork before anything is printed, and we will email you as soon as it is approved. If we need anything changed we will let you know.', 'rowdy-crowd' ),
			'approved'  => __( 'Good news, your artwork has been approved and your order is moving on to printing. We will be in touch if we need anything else.', 'rowdy-crowd' ),
			'changes'   => __( 'Thanks for your order. Before we can print, we need a small change to your artwork:', 'rowdy-crowd' ),
			'revised'   => __( 'Thanks for sending your updated artwork. Our team will check it and email you as soon as it is approved.', 'rowdy-crowd' ),
		);
	}

	/**
	 * Sections, each a list of fields: key => label, input type, help text.
	 *
	 * @return array<string, array{title: string, intro: string, fields: array<string, array{0: string, 1: string, 2: string}>}>
	 */
	private function sections(): array {
		return array(
			'pricing' => array(
				'title'  => __( 'Pricing and ordering', 'rowdy-crowd' ),
				'intro'  => __( 'Prices and minimums come from each product variation: Printed quantity price tiers where set (print included), otherwise Quantity price tiers plus the print fee below.', 'rowdy-crowd' ),
				'fields' => array(
					'print_fee'     => array( __( 'Print fee ($, ex GST)', 'rowdy-crowd' ), 'number', __( 'Only for glass types without a printed price list (set per variation, under Printed quantity price tiers). Added to the order as its own line.', 'rowdy-crowd' ) ),
					'fee_basis'     => array( __( 'Print fee is charged', 'rowdy-crowd' ), 'select', '' ),
					'double_multiplier' => array( __( 'Double-sided printing costs', 'rowdy-crowd' ), 'number', __( 'A multiple of the print cost (the printed price less the blank price, or the print fee). 1.5 means the back adds half as much again. Shown as its own line.', 'rowdy-crowd' ) ),
					'quote_above'   => array( __( 'Quote above (quantity per glass type)', 'rowdy-crowd' ), 'number', __( 'Larger quantities are sent to a quote request instead of the cart.', 'rowdy-crowd' ) ),
					'min_lead_days' => array( __( 'Minimum lead time (days)', 'rowdy-crowd' ), 'number', __( 'Customers cannot choose an event date closer than this.', 'rowdy-crowd' ) ),
					'lead_days'     => array( __( 'Lead time warning (days)', 'rowdy-crowd' ), 'number', __( 'Customers are warned when their event is closer than this.', 'rowdy-crowd' ) ),
				),
			),
			'artwork' => array(
				'title'  => __( 'Artwork', 'rowdy-crowd' ),
				'intro'  => '',
				'fields' => array(
					'min_pixels'    => array( __( 'Minimum artwork size (pixels, longest side)', 'rowdy-crowd' ), 'number', __( 'Smaller PNG files are rejected. 700 px is about 300 dpi across a 60 mm print.', 'rowdy-crowd' ) ),
					'max_upload_mb' => array( __( 'Maximum file size (MB)', 'rowdy-crowd' ), 'number', __( 'The server also limits what a form can send (PHP post_max_size, about 3/4 of it after allowing for previews), and the lower limit wins.', 'rowdy-crowd' ) ),
				),
			),
			'emails'  => array(
				'title'  => __( 'Emails', 'rowdy-crowd' ),
				'intro'  => __( 'Sent with the store\'s email header, footer and sender address (WooCommerce → Settings → Emails).', 'rowdy-crowd' ),
				'fields' => array(
					'notify_email'            => array( __( 'Admin notifications go to', 'rowdy-crowd' ), 'text', __( 'One or more addresses, separated by commas. Blank uses the site admin email.', 'rowdy-crowd' ) ),
					'send_admin_new'          => array( __( 'Tell the team when an order needs approval', 'rowdy-crowd' ), 'checkbox', '' ),
					'send_admin_revised'      => array( __( 'Tell the team when a customer sends new artwork', 'rowdy-crowd' ), 'checkbox', '' ),
					'send_customer_submitted' => array( __( 'Email the customer when we receive their artwork', 'rowdy-crowd' ), 'checkbox', '' ),
					'send_customer_approved'  => array( __( 'Email the customer when artwork is approved', 'rowdy-crowd' ), 'checkbox', '' ),
					'send_customer_changes'   => array( __( 'Email the customer when changes are requested', 'rowdy-crowd' ), 'checkbox', __( 'This email carries the link to send new artwork. Turning it off means customers are never told.', 'rowdy-crowd' ) ),
					'send_customer_revised'   => array( __( 'Email the customer when we receive new artwork', 'rowdy-crowd' ), 'checkbox', '' ),
					'text_submitted'          => array( __( 'Wording: artwork received', 'rowdy-crowd' ), 'textarea', __( 'Opening paragraph. Leave blank for the default.', 'rowdy-crowd' ) ),
					'text_approved'           => array( __( 'Wording: artwork approved', 'rowdy-crowd' ), 'textarea', '' ),
					'text_changes'            => array( __( 'Wording: changes requested', 'rowdy-crowd' ), 'textarea', __( 'Your message to the customer is shown straight after this.', 'rowdy-crowd' ) ),
					'text_revised'            => array( __( 'Wording: new artwork received', 'rowdy-crowd' ), 'textarea', '' ),
				),
			),
		);
	}

	/**
	 * Every field, flat.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	private function fields(): array {
		$all = array();

		foreach ( $this->sections() as $section ) {
			$all += $section['fields'];
		}

		return $all;
	}

	public function add_page(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Customiser settings', 'rowdy-crowd' ),
			__( 'Customiser', 'rowdy-crowd' ),
			'manage_woocommerce',
			self::PAGE,
			array( $this, 'render_page' )
		);
	}

	public function register_settings(): void {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => array(),
			)
		);

		// Shop managers can open the page, so they must be able to save it.
		add_filter( 'option_page_capability_' . self::GROUP, static fn(): string => 'manage_woocommerce' );

		foreach ( $this->sections() as $id => $section ) {
			add_settings_section(
				$id,
				$section['title'],
				static function () use ( $section ): void {
					if ( '' !== $section['intro'] ) {
						echo '<p>' . esc_html( $section['intro'] ) . '</p>';
					}
				},
				self::PAGE
			);

			foreach ( $section['fields'] as $key => $field ) {
				add_settings_field(
					$key,
					$field[0],
					array( $this, 'render_field' ),
					self::PAGE,
					$id,
					array(
						'key'       => $key,
						'label_for' => 'rowdy-crowd-customiser-' . $key,
					)
				);
			}
		}
	}

	/**
	 * @param mixed $input Submitted values.
	 * @return array<string, string>
	 */
	public function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();

		// Saved from code rather than the settings form (no marker field): keep what is stored and only apply the keys given,
		// otherwise every missing checkbox would read as switched off.
		if ( empty( $input['_form'] ) ) {
			$current = get_option( self::OPTION, array() );

			return array_merge( is_array( $current ) ? $current : array(), array_intersect_key( $input, self::DEFAULTS ) );
		}

		$clean = array(
			'print_fee' => (string) max( 0, round( (float) ( $input['print_fee'] ?? 0 ), 2 ) ),
			'fee_basis' => 'order' === ( $input['fee_basis'] ?? '' ) ? 'order' : 'unit',
			'double_multiplier' => (string) max( 1, min( 5, round( (float) ( $input['double_multiplier'] ?? 1.5 ), 2 ) ) ),
		);

		foreach ( array( 'quote_above', 'min_lead_days', 'lead_days', 'min_pixels', 'max_upload_mb' ) as $key ) {
			$value         = absint( $input[ $key ] ?? 0 );
			$clean[ $key ] = $value ? (string) $value : self::DEFAULTS[ $key ];
		}

		// Keep only addresses that are valid.
		$clean['notify_email'] = implode( ', ', array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', (string) ( $input['notify_email'] ?? '' ) ) ) ), 'is_email' ) );

		// An unticked checkbox isn't submitted at all, so each is saved as on or off.
		foreach ( array_keys( self::DEFAULTS ) as $key ) {
			if ( str_starts_with( $key, 'send_' ) ) {
				$clean[ $key ] = empty( $input[ $key ] ) ? '0' : '1';
			} elseif ( str_starts_with( $key, 'text_' ) ) {
				$clean[ $key ] = mb_substr( sanitize_textarea_field( (string) ( $input[ $key ] ?? '' ) ), 0, 600 );
			}
		}

		return $clean;
	}

	/**
	 * @param array{key: string} $args Field arguments.
	 */
	public function render_field( array $args ): void {
		$key   = $args['key'];
		$field = $this->fields()[ $key ];
		$id    = 'rowdy-crowd-customiser-' . $key;
		$name  = self::OPTION . '[' . $key . ']';
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();

		if ( 'select' === $field[1] ) {
			printf( '<select id="%1$s" name="%2$s">', esc_attr( $id ), esc_attr( $name ) );
			printf( '<option value="unit"%1$s>%2$s</option>', selected( self::get( $key ), 'unit', false ), esc_html__( 'Per glass', 'rowdy-crowd' ) );
			printf( '<option value="order"%1$s>%2$s</option>', selected( self::get( $key ), 'order', false ), esc_html__( 'Once per order', 'rowdy-crowd' ) );
			echo '</select>';
		} elseif ( 'checkbox' === $field[1] ) {
			printf( '<input type="checkbox" id="%1$s" name="%2$s" value="1"%3$s />', esc_attr( $id ), esc_attr( $name ), checked( '0' !== self::get( $key ), true, false ) );
		} elseif ( 'textarea' === $field[1] ) {
			printf(
				'<textarea id="%1$s" name="%2$s" rows="3" class="large-text" maxlength="600" placeholder="%4$s">%3$s</textarea>',
				esc_attr( $id ),
				esc_attr( $name ),
				esc_textarea( (string) ( $saved[ $key ] ?? '' ) ),
				esc_attr( self::email_defaults()[ substr( $key, 5 ) ] ?? '' )
			);
		} else {
			printf(
				'<input type="%1$s" id="%2$s" name="%3$s" value="%4$s" class="regular-text"%5$s />',
				esc_attr( $field[1] ),
				esc_attr( $id ),
				esc_attr( $name ),
				esc_attr( 'notify_email' === $key ? (string) ( $saved[ $key ] ?? '' ) : self::get( $key ) ),
				'print_fee' === $key ? ' step="0.01" min="0"' : ( 'double_multiplier' === $key ? ' step="0.05" min="1" max="5"' : '' )
			);
		}

		if ( '' !== $field[2] ) {
			echo '<p class="description">' . esc_html( $field[2] ) . '</p>';
		}
	}

	/**
	 * Link to this screen.
	 */
	public static function url(): string {
		return add_query_arg( 'page', self::PAGE, admin_url( 'admin.php' ) );
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Customiser settings', 'rowdy-crowd' ); ?></h1>
			<p>
				<?php esc_html_e( 'Show the customiser with the [rowdy_crowd_customiser] shortcode. Approve artwork under', 'rowdy-crowd' ); ?>
				<a href="<?php echo esc_url( Approvals::list_url() ); ?>"><?php esc_html_e( 'Print approvals', 'rowdy-crowd' ); ?></a>.
			</p>

			<form method="post" action="options.php">
				<input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>[_form]" value="1">
				<?php
				settings_fields( self::GROUP );
				do_settings_sections( self::PAGE );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}
}
