<?php
/**
 * Customiser artwork approvals (dashboard).
 *
 * @package RowdyCrowd
 */

namespace RowdyCrowd\Modules\Customiser;

defined( 'ABSPATH' ) || exit;

/**
 * "Print approvals" in the dashboard: paid designs waiting for staff, with the artwork,
 * mockups and order details, and the Approve / Request changes actions.
 */
final class Approvals {

	private const PAGE       = 'rowdy-crowd-approvals';
	private const CAPABILITY = 'manage_woocommerce';
	private const PER_PAGE   = 20;

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_rowdy_crowd_design_action', array( $this, 'handle_action' ) );
		add_action( 'admin_post_rowdy_crowd_design_file', array( $this, 'serve_file' ) );
	}

	/**
	 * Link to the list of designs.
	 */
	public static function list_url(): string {
		return add_query_arg( 'page', self::PAGE, admin_url( 'admin.php' ) );
	}

	/**
	 * Link to one design in the dashboard.
	 */
	public static function design_url( int $design_id ): string {
		return add_query_arg(
			array(
				'page'   => self::PAGE,
				'design' => $design_id,
			),
			admin_url( 'admin.php' )
		);
	}

	public function add_menu(): void {
		$count  = Designs::awaiting_count();
		$bubble = $count ? ' <span class="awaiting-mod">' . (int) $count . '</span>' : '';

		add_menu_page(
			__( 'Print approvals', 'rowdy-crowd' ),
			__( 'Print approvals', 'rowdy-crowd' ) . $bubble,
			self::CAPABILITY,
			self::PAGE,
			array( $this, 'render_page' ),
			'dashicons-art',
			56
		);
	}

	public function render_page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		echo '<div class="wrap rc-approvals">';
		$this->styles();
		$this->notice();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen selection.
		$design = isset( $_GET['design'] ) ? Designs::get( absint( $_GET['design'] ) ) : null;

		if ( $design ) {
			$this->render_design( $design );
		} else {
			$this->render_list();
		}

		echo '</div>';
	}

	/* ---------- List ---------- */

	private function render_list(): void {
		$tabs = array(
			Designs::AWAITING => __( 'Awaiting approval', 'rowdy-crowd' ),
			Designs::CHANGES  => __( 'Changes requested', 'rowdy-crowd' ),
			Designs::APPROVED => __( 'Approved', 'rowdy-crowd' ),
			'all'             => __( 'All', 'rowdy-crowd' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		$current = isset( $_GET['status'] ) && isset( $tabs[ sanitize_key( $_GET['status'] ) ] ) ? sanitize_key( $_GET['status'] ) : Designs::AWAITING;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.
		$paged  = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 );
		$meta   = array(
			array(
				'key'     => '_rc_order_id',
				'value'   => 0,
				'compare' => '>',
				'type'    => 'NUMERIC',
			),
		);

		if ( 'all' !== $current ) {
			$meta[] = array(
				'key'   => '_rc_status',
				'value' => $current,
			);
		}

		$query = new \WP_Query(
			array(
				'post_type'      => Designs::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => self::PER_PAGE,
				'paged'          => $paged,
				'orderby'        => 'date',
				'order'          => Designs::AWAITING === $current ? 'ASC' : 'DESC',
				'meta_query'     => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin list, small.
			)
		);

		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Print approvals', 'rowdy-crowd' ) . '</h1> <a class="page-title-action" href="' . esc_url( Settings::url() ) . '">' . esc_html__( 'Settings', 'rowdy-crowd' ) . '</a><hr class="wp-header-end">';
		echo '<ul class="subsubsub">';

		$links = array();

		foreach ( $tabs as $key => $label ) {
			$links[] = sprintf(
				'<li><a href="%1$s"%2$s>%3$s</a></li>',
				esc_url( add_query_arg( array( 'page' => self::PAGE, 'status' => $key ), admin_url( 'admin.php' ) ) ),
				$key === $current ? ' class="current" aria-current="page"' : '',
				esc_html( $label )
			);
		}

		echo wp_kses_post( implode( ' | ', $links ) ) . '</ul>';
		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';

		foreach ( array( __( 'Preview', 'rowdy-crowd' ), __( 'Design', 'rowdy-crowd' ), __( 'Customer', 'rowdy-crowd' ), __( 'Glassware', 'rowdy-crowd' ), __( 'Event date', 'rowdy-crowd' ), __( 'Status', 'rowdy-crowd' ), __( 'Submitted', 'rowdy-crowd' ) ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}

		echo '</tr></thead><tbody>';

		if ( ! $query->have_posts() ) {
			echo '<tr><td colspan="7">' . esc_html__( 'Nothing here yet.', 'rowdy-crowd' ) . '</td></tr>';
		}

		$labels = Designs::statuses();

		foreach ( $query->posts as $post ) {
			$design = Designs::get( $post->ID );
			$order  = $design ? wc_get_order( $design['order_id'] ) : null;

			if ( ! $design || ! $order ) {
				continue;
			}

			$first = $design['lines'][0] ?? array();
			$thumb = $first ? Cart::mockup_url( $design, $first['glass'], $first['colour'] ) : '';
			$lines = array_map( static fn( array $line ): string => number_format_i18n( (int) $line['qty'] ) . ' × ' . $line['label'] . ' ' . $line['name'], $design['lines'] );
			$url   = self::design_url( $design['id'] );

			echo '<tr>';
			echo '<td>' . ( $thumb ? '<a href="' . esc_url( $url ) . '"><img src="' . esc_url( $thumb ) . '" width="64" height="64" alt=""></a>' : '' ) . '</td>';
			/* translators: 1: design number, 2: order number. */
			echo '<td><strong><a href="' . esc_url( $url ) . '">' . esc_html( sprintf( __( 'Design #%1$d', 'rowdy-crowd' ), $design['id'] ) ) . '</a></strong>' . ( ! empty( $design['params']['double_sided'] ) ? ' <span class="rc-status">' . esc_html__( 'Double-sided', 'rowdy-crowd' ) . '</span>' : '' ) . ( ! empty( $design['params']['multi_colour'] ) ? ' <span class="rc-status rc-status--changes_requested">' . esc_html__( 'Multi-colour', 'rowdy-crowd' ) . '</span>' : '' ) . '<br><a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html( sprintf( __( 'Order #%s', 'rowdy-crowd' ), $order->get_order_number() ) ) . '</a></td>';
			echo '<td>' . esc_html( $order->get_formatted_billing_full_name() ) . '<br><a href="mailto:' . esc_attr( $order->get_billing_email() ) . '">' . esc_html( $order->get_billing_email() ) . '</a></td>';
			echo '<td>' . wp_kses( implode( '<br>', array_map( 'esc_html', $lines ) ), array( 'br' => array() ) ) . '</td>';
			echo '<td>' . wp_kses_post( self::event_date_html( (string) ( $design['params']['event_date'] ?? '' ) ) ) . '</td>';
			echo '<td><span class="rc-status rc-status--' . esc_attr( $design['status'] ) . '">' . esc_html( $labels[ $design['status'] ] ?? $design['status'] ) . '</span></td>';
			echo '<td>' . esc_html( wp_date( 'j M Y, g:i a', strtotime( $design['created'] . ' UTC' ) ) ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';

		$pages = (int) $query->max_num_pages;

		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				)
			) . '</div></div>';
		}
	}

	/**
	 * The event date, with days left (red inside a week).
	 */
	private static function event_date_html( string $date ): string {
		if ( '' === $date ) {
			return '';
		}

		$days  = (int) floor( ( strtotime( $date . ' 12:00:00' ) - time() ) / DAY_IN_SECONDS );
		$class = $days < 7 ? ' class="rc-soon"' : '';
		/* translators: %d: days until the event. */
		$left  = $days >= 0 ? sprintf( _n( '%d day to go', '%d days to go', $days, 'rowdy-crowd' ), $days ) : __( 'Past', 'rowdy-crowd' );

		return '<span' . $class . '>' . esc_html( wp_date( 'j M Y', strtotime( $date . ' 12:00:00' ) ) ) . '<br><small>' . esc_html( $left ) . '</small></span>';
	}

	/* ---------- One design ---------- */

	/**
	 * @param array<string, mixed> $design Design.
	 */
	private function render_design( array $design ): void {
		$order     = $design['order_id'] ? wc_get_order( $design['order_id'] ) : null;
		$labels    = Designs::statuses();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only revision selection.
		$wanted    = isset( $_GET['rev'] ) ? absint( $_GET['rev'] ) : 0;
		$revision  = array();

		foreach ( $design['revisions'] as $candidate ) {
			if ( ! $wanted || (int) $candidate['n'] === $wanted ) {
				$revision = $candidate;
			}
		}

		$params   = $design['params'];
		$ink      = $params['ink'];
		$number   = (int) ( $revision['n'] ?? 1 );
		$files    = static fn( string $which ): string => wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'rowdy_crowd_design_file',
					'design' => $design['id'],
					'rev'    => $number,
					'file'   => $which,
				),
				admin_url( 'admin-post.php' )
			),
			'rowdy_crowd_design_file_' . $design['id']
		);

		/* translators: %d: design number. */
		echo '<h1 class="wp-heading-inline">' . esc_html( sprintf( __( 'Design #%d', 'rowdy-crowd' ), $design['id'] ) ) . '</h1> ';
		echo '<span class="rc-status rc-status--' . esc_attr( $design['status'] ) . '">' . esc_html( $labels[ $design['status'] ] ?? $design['status'] ) . '</span>';
		echo ' <a class="page-title-action" href="' . esc_url( add_query_arg( 'page', self::PAGE, admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'All designs', 'rowdy-crowd' ) . '</a><hr class="wp-header-end">';

		echo '<div class="rc-approvals__grid"><div>';

		// Mockups.
		echo '<div class="rc-card"><h2>' . esc_html__( 'Mockups', 'rowdy-crowd' ) . '</h2><div class="rc-mockups">';

		foreach ( $design['lines'] as $line ) {
			$name = $revision['mockups'][ $line['glass'] . ':' . $line['colour'] ] ?? '';
			$url  = $name ? Storage::mockup_dir( $design['token'] )['url'] . '/' . $name : '';

			echo '<figure>' . ( $url ? '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener"><img src="' . esc_url( $url ) . '" alt=""></a>' : '' ) . '<figcaption>' . esc_html( $line['label'] . ' ' . $line['name'] ) . '<br><strong>' . esc_html( number_format_i18n( (int) $line['qty'] ) ) . '</strong></figcaption></figure>';
		}

		echo '</div></div>';

		// Print file.
		echo '<div class="rc-card"><h2>' . esc_html__( 'Print file', 'rowdy-crowd' ) . '</h2>';

		if ( ! empty( $params['double_sided'] ) ) {
			echo '<div class="notice notice-info inline"><p><strong>' . esc_html__( 'Double-sided.', 'rowdy-crowd' ) . '</strong> ' . esc_html__( 'Print the design on the back as well as the front.', 'rowdy-crowd' ) . '</p></div>';
		}

		if ( ! empty( $params['multi_colour'] ) ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'More than one colour.', 'rowdy-crowd' ) . '</strong> ' . esc_html( sprintf( /* translators: %s: print colour. */ __( 'The customer was told we will recreate this logo in %s and check it before printing.', 'rowdy-crowd' ), Cart::ink_label( $ink ) ) ) . '</p></div>';
		}

		if ( 'text' === $params['mode'] ) {
			echo '<p class="rc-message">' . nl2br( esc_html( (string) $params['message'] ) ) . '</p>';
			/* translators: %s: font name. */
			echo '<p>' . esc_html( sprintf( __( 'Font: %s', 'rowdy-crowd' ), $params['font'] ) ) . '</p>';
		} else {
			echo '<p><a class="button button-primary" href="' . esc_url( $files( 'original' ) ) . '">' . esc_html__( 'Download original', 'rowdy-crowd' ) . '</a> ' . esc_html( (string) ( $revision['original_name'] ?? '' ) ) . '</p>';
		}

		if ( ! empty( $revision['preview'] ) ) {
			echo '<div class="rc-preview"><img src="' . esc_url( $files( 'preview' ) ) . '" alt=""></div>';
			echo '<p class="description">' . esc_html__( 'Preview of the artwork in the chosen print colour (transparent background).', 'rowdy-crowd' ) . '</p>';
		}

		echo '<p><span class="rc-swatch" style="background:' . esc_attr( $ink['hex'] ) . '"></span> <strong>' . esc_html( Cart::ink_label( $ink ) ) . '</strong>';
		/* translators: %d: design size percentage. */
		echo ' &middot; ' . esc_html( sprintf( __( 'Size %d%%', 'rowdy-crowd' ), (int) round( $params['scale'] * 100 ) ) ) . '</p></div>';

		// History.
		echo '<div class="rc-card"><h2>' . esc_html__( 'History', 'rowdy-crowd' ) . '</h2><ul class="rc-history">';

		foreach ( array_reverse( $design['history'] ) as $entry ) {
			echo '<li><strong>' . esc_html( $entry['action'] ) . '</strong> <span>' . esc_html( $entry['actor'] . ', ' . wp_date( 'j M Y, g:i a', (int) $entry['time'] ) ) . '</span>' . ( $entry['note'] ? '<br>' . nl2br( esc_html( $entry['note'] ) ) : '' ) . '</li>';
		}

		echo '</ul>';

		if ( count( $design['revisions'] ) > 1 ) {
			echo '<p>' . esc_html__( 'Versions:', 'rowdy-crowd' ) . ' ';

			foreach ( $design['revisions'] as $candidate ) {
				$class = (int) $candidate['n'] === $number ? ' class="button button-small button-primary"' : ' class="button button-small"';
				echo '<a' . wp_kses_post( $class ) . ' href="' . esc_url( add_query_arg( 'rev', $candidate['n'], self::design_url( $design['id'] ) ) ) . '">' . (int) $candidate['n'] . '</a> ';
			}

			echo '</p>';
		}

		echo '</div></div><div>';

		// Order and customer.
		echo '<div class="rc-card"><h2>' . esc_html__( 'Order', 'rowdy-crowd' ) . '</h2>';

		if ( $order ) {
			/* translators: %s: order number. */
			echo '<p><a href="' . esc_url( $order->get_edit_order_url() ) . '"><strong>' . esc_html( sprintf( __( 'Order #%s', 'rowdy-crowd' ), $order->get_order_number() ) ) . '</strong></a> (' . esc_html( wc_get_order_status_name( $order->get_status() ) ) . ')</p>';
			echo '<p>' . esc_html( $order->get_formatted_billing_full_name() ) . '<br><a href="mailto:' . esc_attr( $order->get_billing_email() ) . '">' . esc_html( $order->get_billing_email() ) . '</a>' . ( $order->get_billing_phone() ? '<br>' . esc_html( $order->get_billing_phone() ) : '' ) . '</p>';
		}

		echo '<table class="widefat striped"><tbody>';

		foreach ( $design['lines'] as $line ) {
			echo '<tr><td>' . esc_html( $line['label'] . ' ' . $line['name'] ) . '</td><td><strong>' . esc_html( number_format_i18n( (int) $line['qty'] ) ) . '</strong></td></tr>';
		}

		echo '<tr><td>' . esc_html__( 'Event date', 'rowdy-crowd' ) . '</td><td>' . wp_kses_post( self::event_date_html( (string) ( $params['event_date'] ?? '' ) ) ) . '</td></tr>';
		echo '<tr><td>' . esc_html__( 'Customer notes', 'rowdy-crowd' ) . '</td><td>' . nl2br( esc_html( (string) ( $params['notes'] ?? '' ) ) ) . '</td></tr></tbody></table></div>';

		// Actions.
		if ( in_array( $design['status'], array( Designs::AWAITING, Designs::APPROVED, Designs::CHANGES ), true ) ) {
			echo '<div class="rc-card"><h2>' . esc_html__( 'Decision', 'rowdy-crowd' ) . '</h2>';

			if ( Designs::CHANGES === $design['status'] ) {
				echo '<p>' . esc_html__( 'Waiting for the customer to send new artwork. Your message:', 'rowdy-crowd' ) . '</p><blockquote>' . nl2br( esc_html( $design['note'] ) ) . '</blockquote>';
			}

			if ( Designs::AWAITING === $design['status'] ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				wp_nonce_field( 'rowdy_crowd_design_' . $design['id'] );
				echo '<input type="hidden" name="action" value="rowdy_crowd_design_action"><input type="hidden" name="design" value="' . (int) $design['id'] . '"><input type="hidden" name="decision" value="approve">';
				echo '<p><button class="button button-primary button-hero" type="submit">' . esc_html__( 'Approve artwork', 'rowdy-crowd' ) . '</button></p>';
				echo '<p class="description">' . esc_html__( 'Emails the customer that printing is going ahead.', 'rowdy-crowd' ) . '</p></form><hr>';
			}

			if ( Designs::CHANGES !== $design['status'] ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				wp_nonce_field( 'rowdy_crowd_design_' . $design['id'] );
				echo '<input type="hidden" name="action" value="rowdy_crowd_design_action"><input type="hidden" name="design" value="' . (int) $design['id'] . '"><input type="hidden" name="decision" value="changes">';
				echo '<p><label for="rc-note"><strong>' . esc_html__( 'Request changes', 'rowdy-crowd' ) . '</strong></label></p>';
				echo '<p><textarea id="rc-note" name="note" rows="5" class="large-text" required placeholder="' . esc_attr__( 'Tell the customer what to fix, for example: the logo has fine lines that will not print. Please send a bolder version.', 'rowdy-crowd' ) . '"></textarea></p>';
				echo '<p><button class="button" type="submit">' . esc_html__( 'Email the customer', 'rowdy-crowd' ) . '</button></p></form>';
			}

			echo '</div>';
		}

		echo '</div></div>';
	}

	/* ---------- Actions ---------- */

	public function handle_action(): void {
		$id = isset( $_POST['design'] ) ? absint( $_POST['design'] ) : 0;

		check_admin_referer( 'rowdy_crowd_design_' . $id );

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'rowdy-crowd' ), 403 );
		}

		$design   = Designs::get( $id );
		$order    = $design ? wc_get_order( $design['order_id'] ) : null;
		$decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		$actor    = wp_get_current_user()->display_name;
		$notice   = 'nothing';

		if ( $design && $order && 'approve' === $decision && Designs::AWAITING === $design['status'] ) {
			Designs::set_status( $id, Designs::APPROVED );
			Designs::log( $id, $actor, __( 'Approved the artwork', 'rowdy-crowd' ) );
			/* translators: 1: design number, 2: staff name. */
			$order->add_order_note( sprintf( __( 'Custom print: design #%1$d approved by %2$s.', 'rowdy-crowd' ), $id, $actor ) );
			Emails::approved( Designs::get( $id ), $order );
			$notice = 'approved';
		} elseif ( $design && $order && 'changes' === $decision && in_array( $design['status'], array( Designs::AWAITING, Designs::APPROVED ), true ) ) {
			$note = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';

			if ( '' === trim( $note ) ) {
				$notice = 'note-needed';
			} else {
				Designs::set_status( $id, Designs::CHANGES );
				update_post_meta( $id, '_rc_change_note', $note );
				Designs::log( $id, $actor, __( 'Requested changes', 'rowdy-crowd' ), $note );
				/* translators: 1: design number, 2: staff name. */
				$order->add_order_note( sprintf( __( 'Custom print: changes requested on design #%1$d by %2$s.', 'rowdy-crowd' ), $id, $actor ) );
				Emails::changes_requested( Designs::get( $id ), $order, $note );
				$notice = 'changes';
			}
		}

		wp_safe_redirect( add_query_arg( 'rc_notice', $notice, self::design_url( $id ) ) );
		exit;
	}

	/**
	 * Sends a private file to staff.
	 */
	public function serve_file(): void {
		$id = isset( $_GET['design'] ) ? absint( $_GET['design'] ) : 0;

		check_admin_referer( 'rowdy_crowd_design_file_' . $id );

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'rowdy-crowd' ), 403 );
		}

		$design = Designs::get( $id );
		$which  = isset( $_GET['file'] ) && 'original' === $_GET['file'] ? 'original' : 'preview';
		$number = isset( $_GET['rev'] ) ? absint( $_GET['rev'] ) : 0;
		$found  = null;

		foreach ( $design ? $design['revisions'] : array() as $revision ) {
			if ( (int) $revision['n'] === $number ) {
				$found = $revision;
			}
		}

		$name = $found ? basename( (string) $found[ $which ] ) : '';
		$path = $name ? Storage::design_dir( $id, $design['token'] ) . '/' . $name : '';

		if ( '' === $name || ! is_file( $path ) ) {
			wp_die( esc_html__( 'File not found.', 'rowdy-crowd' ), 404 );
		}

		$mime = 'original' === $which ? (string) $found['original_mime'] : 'image/png';

		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox" );
		// Downloads for anything that isn't a plain image or PDF, so a file is never run as a page.
		header( 'Content-Disposition: ' . ( 'image/svg+xml' === $mime ? 'attachment' : 'inline' ) . '; filename="' . sanitize_file_name( 'original' === $which ? (string) $found['original_name'] : 'preview.png' ) . '"' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	/* ---------- Bits ---------- */

	private function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$notice   = isset( $_GET['rc_notice'] ) ? sanitize_key( $_GET['rc_notice'] ) : '';
		$messages = array(
			'approved'    => array( 'success', __( 'Artwork approved. The customer has been emailed.', 'rowdy-crowd' ) ),
			'changes'     => array( 'success', __( 'Changes requested. The customer has been emailed a link to update their artwork.', 'rowdy-crowd' ) ),
			'note-needed' => array( 'error', __( 'Please write a message for the customer.', 'rowdy-crowd' ) ),
			'nothing'     => array( 'warning', __( 'Nothing changed. The design may already have been handled.', 'rowdy-crowd' ) ),
		);

		if ( isset( $messages[ $notice ] ) ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $messages[ $notice ][0] ), esc_html( $messages[ $notice ][1] ) );
		}
	}

	private function styles(): void {
		echo '<style>
			.rc-approvals__grid { display: grid; grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); gap: 20px; align-items: start; margin-top: 16px; }
			@media (max-width: 960px) { .rc-approvals__grid { grid-template-columns: 1fr; } }
			.rc-card { background: #fff; border: 1px solid #c3c4c7; border-radius: 4px; padding: 4px 20px 16px; margin-bottom: 20px; }
			.rc-card h2 { font-size: 15px; }
			.rc-mockups { display: flex; flex-wrap: wrap; gap: 12px; }
			.rc-mockups figure { margin: 0; width: 160px; text-align: center; }
			.rc-mockups img { width: 160px; height: 160px; border: 1px solid #dcdcde; border-radius: 4px; background: #fff; }
			.rc-preview { padding: 16px; margin-bottom: 8px; background: #8c8f94 repeating-conic-gradient(#9a9da2 0% 25%, #8c8f94 0% 50%) 50% / 20px 20px; text-align: center; border-radius: 4px; }
			.rc-preview img { max-width: 100%; max-height: 260px; }
			.rc-message { font-size: 18px; font-weight: 600; }
			.rc-swatch { display: inline-block; width: 18px; height: 18px; border: 1px solid #50575e; border-radius: 50%; vertical-align: middle; }
			.rc-history { margin: 0; } .rc-history li { padding: 6px 0; border-bottom: 1px solid #f0f0f1; } .rc-history span { color: #646970; }
			.rc-status { display: inline-block; padding: 2px 10px; border-radius: 12px; background: #f0f0f1; font-size: 12px; font-weight: 600; vertical-align: middle; }
			.rc-status--awaiting_approval { background: #fcf0d1; color: #6e3b00; } .rc-status--changes_requested { background: #fde7e7; color: #8a0b20; } .rc-status--approved { background: #d7f0dc; color: #0a5a1d; }
			.rc-soon { color: #b32d2e; font-weight: 600; }
		</style>';
	}
}
