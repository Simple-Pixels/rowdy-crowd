<?php
/**
 * Customiser file storage.
 *
 * @package RowdyCrowd
 */

namespace RowdyCrowd\Modules\Customiser;

defined( 'ABSPATH' ) || exit;

/**
 * Where design files live.
 *
 * - Originals and print previews are kept outside the web root when PHP is allowed to write
 *   there, and are only ever shown to staff through an authenticated handler. Kinsta's
 *   open_basedir does NOT allow its `private` folder, so there they fall back to the uploads
 *   folder: still behind a 128-bit random folder name (like an "anyone with the link" share),
 *   but reachable by anyone who has the exact address. Staff downloads never reveal it.
 * - Mockup images are public by design (the cart, checkout and emails show them) and also sit
 *   in an unguessable folder.
 *
 * Set ROWDY_CROWD_PRIVATE_DIR in wp-config.php to a writable folder outside the web root to
 * keep originals fully private.
 */
final class Storage {

	/**
	 * Absolute path of the private folder, created if needed. No trailing slash.
	 */
	public static function private_dir(): string {
		foreach ( self::candidates() as $dir ) {
			$dir = untrailingslashit( $dir );

			// open_basedir makes these calls warn on folders PHP may not use; the warning is expected.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ( @is_dir( $dir ) || @wp_mkdir_p( $dir ) ) && @is_writable( $dir ) ) {
				self::protect( $dir );

				return $dir;
			}
		}

		return '';
	}

	/**
	 * Folders that may hold private files, best first. WP-CLI and web requests can be allowed different
	 * folders (open_basedir), so clean-up looks in all of them.
	 *
	 * @return string[]
	 */
	private static function candidates(): array {
		if ( defined( 'ROWDY_CROWD_PRIVATE_DIR' ) ) {
			return array( (string) ROWDY_CROWD_PRIVATE_DIR );
		}

		return array(
			dirname( untrailingslashit( ABSPATH ) ) . '/private/rowdy-crowd-designs',
			trailingslashit( wp_upload_dir()['basedir'] ) . 'rowdy-crowd-private',
		);
	}

	/**
	 * Path and URL of a design's public mockup folder, created if needed.
	 *
	 * @param string $token The design's token.
	 * @return array{path: string, url: string}
	 */
	public static function mockup_dir( string $token ): array {
		$uploads = wp_upload_dir();
		$path    = trailingslashit( $uploads['basedir'] ) . 'rowdy-crowd-designs/' . $token;

		if ( ! is_dir( $path ) ) {
			wp_mkdir_p( $path );
			self::protect( $path, false );
		}

		return array(
			'path' => $path,
			'url'  => trailingslashit( $uploads['baseurl'] ) . 'rowdy-crowd-designs/' . $token,
		);
	}

	/**
	 * Folder holding one design's private files.
	 *
	 * @param int    $design_id Design ID.
	 * @param string $token     The design's token (keeps the folder name unguessable).
	 */
	public static function design_dir( int $design_id, string $token ): string {
		$base = self::private_dir();

		if ( '' === $base ) {
			return '';
		}

		$dir = $base . '/' . $design_id . '-' . $token;

		return ( is_dir( $dir ) || wp_mkdir_p( $dir ) ) ? $dir : '';
	}

	/**
	 * Deletes a design's private and public files.
	 */
	public static function delete_design_files( int $design_id, string $token ): void {
		$dirs = array( trailingslashit( wp_upload_dir()['basedir'] ) . 'rowdy-crowd-designs/' . $token );

		foreach ( self::candidates() as $base ) {
			$dirs[] = untrailingslashit( $base ) . '/' . $design_id . '-' . $token;
		}

		foreach ( $dirs as $dir ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir warns for folders PHP may not use.
			if ( ! @is_dir( $dir ) ) {
				continue;
			}

			foreach ( (array) glob( $dir . '/*' ) as $file ) {
				if ( is_file( $file ) ) {
					wp_delete_file( $file );
				}
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes our own empty folder.
			@rmdir( $dir );
		}
	}

	/**
	 * Blocks directory listing and, for private folders, direct access on Apache hosts.
	 */
	private static function protect( string $dir, bool $deny = true ): void {
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		// Public mockup folders must stay readable.
		if ( $deny && ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}
}
