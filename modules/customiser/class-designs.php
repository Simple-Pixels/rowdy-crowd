<?php
/**
 * Customer designs: storage model and status workflow.
 *
 * @package RowdyCrowd
 */

namespace RowdyCrowd\Modules\Customiser;

defined( 'ABSPATH' ) || exit;

/**
 * One design = one customer's artwork or message plus the glassware lines it prints on.
 * Stored as a private (non-public) post type, with one entry per revision.
 */
final class Designs {

	public const POST_TYPE = 'rc_design';

	public const DRAFT     = 'draft';
	public const AWAITING  = 'awaiting_approval';
	public const CHANGES   = 'changes_requested';
	public const APPROVED  = 'approved';
	public const CANCELLED = 'cancelled';

	public function register(): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'rowdy_crowd_customiser_cleanup', array( self::class, 'delete_stale_drafts' ) );

		if ( ! wp_next_scheduled( 'rowdy_crowd_customiser_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'rowdy_crowd_customiser_cleanup' );
		}
	}

	public function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'label'               => __( 'Customiser designs', 'rowdy-crowd' ),
				'public'              => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'rewrite'             => false,
				'query_var'           => false,
				'supports'            => array( 'title' ),
			)
		);
	}

	/**
	 * Status labels.
	 *
	 * @return array<string, string>
	 */
	public static function statuses(): array {
		return array(
			self::DRAFT     => __( 'Not ordered', 'rowdy-crowd' ),
			self::AWAITING  => __( 'Awaiting approval', 'rowdy-crowd' ),
			self::CHANGES   => __( 'Changes requested', 'rowdy-crowd' ),
			self::APPROVED  => __( 'Approved', 'rowdy-crowd' ),
			self::CANCELLED => __( 'Cancelled', 'rowdy-crowd' ),
		);
	}

	/**
	 * Creates a draft design. Files are saved separately, then added as revision 1.
	 *
	 * @param array<string, mixed> $lines  Normalised glass lines.
	 * @param array<string, mixed> $params Design parameters (see Request).
	 * @return int|\WP_Error Design ID.
	 */
	public static function create( array $lines, array $params ) {
		$token = bin2hex( random_bytes( 16 ) );
		$id    = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => __( 'Design', 'rowdy-crowd' ),
			),
			true
		);

		if ( is_wp_error( $id ) ) {
			return $id;
		}

		wp_update_post(
			array(
				'ID'         => $id,
				/* translators: %d: design number. */
				'post_title' => sprintf( __( 'Design #%d', 'rowdy-crowd' ), $id ),
			)
		);

		update_post_meta( $id, '_rc_token', $token );
		update_post_meta( $id, '_rc_status', self::DRAFT );
		update_post_meta( $id, '_rc_lines', $lines );
		update_post_meta( $id, '_rc_params', $params );
		update_post_meta( $id, '_rc_revisions', array() );
		update_post_meta( $id, '_rc_history', array() );

		return (int) $id;
	}

	/**
	 * A design as an array, or null when it doesn't exist.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		$post = $id ? get_post( $id ) : null;

		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return null;
		}

		return array(
			'id'        => $id,
			'created'   => $post->post_date_gmt,
			'token'     => (string) get_post_meta( $id, '_rc_token', true ),
			'status'    => (string) get_post_meta( $id, '_rc_status', true ),
			'order_id'  => (int) get_post_meta( $id, '_rc_order_id', true ),
			'lines'     => (array) get_post_meta( $id, '_rc_lines', true ),
			'params'    => (array) get_post_meta( $id, '_rc_params', true ),
			'revisions' => (array) get_post_meta( $id, '_rc_revisions', true ),
			'history'   => (array) get_post_meta( $id, '_rc_history', true ),
			'note'      => (string) get_post_meta( $id, '_rc_change_note', true ),
		);
	}

	/**
	 * Whether a customer link key matches the design.
	 */
	public static function key_matches( int $id, string $key ): bool {
		$token = (string) get_post_meta( $id, '_rc_token', true );

		return '' !== $token && '' !== $key && hash_equals( $token, $key );
	}

	/**
	 * Latest revision of a design, or an empty array.
	 *
	 * @param array<string, mixed> $design A design from get().
	 * @return array<string, mixed>
	 */
	public static function latest( array $design ): array {
		return $design['revisions'] ? (array) end( $design['revisions'] ) : array();
	}

	/**
	 * Appends a revision and returns its number.
	 *
	 * @param int                  $id       Design ID.
	 * @param array<string, mixed> $revision Revision data (files, params).
	 */
	public static function add_revision( int $id, array $revision ): int {
		$revisions = (array) get_post_meta( $id, '_rc_revisions', true );
		$number    = count( $revisions ) + 1;

		$revision['n']       = $number;
		$revision['created'] = time();
		$revisions[]         = $revision;

		update_post_meta( $id, '_rc_revisions', $revisions );

		return $number;
	}

	public static function set_status( int $id, string $status ): void {
		update_post_meta( $id, '_rc_status', $status );
	}

	public static function set_order( int $id, int $order_id ): void {
		update_post_meta( $id, '_rc_order_id', $order_id );
	}

	/**
	 * Adds a line to the design's history.
	 *
	 * @param int    $id     Design ID.
	 * @param string $actor  Who did it ("Customer", "System" or a staff name).
	 * @param string $action Short description.
	 * @param string $note   Optional longer text.
	 */
	public static function log( int $id, string $actor, string $action, string $note = '' ): void {
		$history   = (array) get_post_meta( $id, '_rc_history', true );
		$history[] = array(
			'time'   => time(),
			'actor'  => $actor,
			'action' => $action,
			'note'   => $note,
		);

		update_post_meta( $id, '_rc_history', $history );
	}

	/**
	 * Number of designs waiting for staff.
	 */
	public static function awaiting_count(): int {
		$query = new \WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => false,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Small, admin-only.
					array(
						'key'   => '_rc_status',
						'value' => self::AWAITING,
					),
				),
			)
		);

		return (int) $query->found_posts;
	}

	/**
	 * Designs on an order's items.
	 *
	 * @return int[] Design IDs.
	 */
	public static function ids_for_order( \WC_Order $order ): array {
		$ids = array();

		foreach ( $order->get_items() as $item ) {
			$id = (int) $item->get_meta( '_rc_design_id' );

			if ( $id ) {
				$ids[ $id ] = $id;
			}
		}

		return array_values( $ids );
	}

	/**
	 * Daily clean-up: designs that were never ordered are removed after 30 days.
	 */
	public static function delete_stale_drafts(): void {
		$stale = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'fields'         => 'ids',
				'date_query'     => array( array( 'before' => '30 days ago' ) ),
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Daily job.
					array(
						'key'   => '_rc_status',
						'value' => self::DRAFT,
					),
				),
			)
		);

		foreach ( $stale as $id ) {
			// A design that reached an order is kept even if payment never finished.
			if ( get_post_meta( $id, '_rc_order_id', true ) ) {
				continue;
			}

			Storage::delete_design_files( (int) $id, (string) get_post_meta( $id, '_rc_token', true ) );
			wp_delete_post( $id, true );
		}
	}
}
