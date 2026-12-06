<?php
/**
 * Customiser module.
 *
 * @package RowdyCrowd
 */

namespace RowdyCrowd\Modules\Customiser;

use RowdyCrowd\Core\Module as Base_Module;

defined( 'ABSPATH' ) || exit;

/**
 * [rowdy_crowd_customiser]: pick glassware, add a one-colour design or a message,
 * preview it on each glass and review the order.
 */
final class Module extends Base_Module {

	public function get_id(): string {
		return 'customiser';
	}

	/**
	 * Prices and minimums come from WooCommerce products.
	 */
	public function is_enabled(): bool {
		return class_exists( 'WooCommerce' );
	}

	public function register(): void {
		( new Settings() )->register();
		( new Designs() )->register();
		( new Print_Prices() )->register();
		( new Rest_Controller() )->register();
		( new Cart() )->register();
		( new Orders() )->register();
		( new Approvals() )->register();
		( new Shortcode( $this->url( 'assets/' ), $this->path( 'templates/customiser.php' ) ) )->register();
	}
}
