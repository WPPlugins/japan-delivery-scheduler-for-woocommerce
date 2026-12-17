<?php
/**
 * Plugin Name:          Japan Delivery Scheduler for WooCommerce
 * Description:          Manage shipping holidays on a calendar and let customers choose a preferred delivery date and time at checkout, calculated from your shipping schedule and Japanese holidays.
 * Version:              1.0.0
 * Requires at least:    6.6
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 9.9
 * WC tested up to:      11.1
 * Author:               PNH Inc
 * Author URI:           https://pnh.co.jp/
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          japan-delivery-scheduler
 * Domain Path:          /languages
 *
 * @package JapanDeliveryScheduler
 */

defined( 'ABSPATH' ) || exit;

define( 'JPDS_VERSION', '1.0.0' );
define( 'JPDS_FILE', __FILE__ );
define( 'JPDS_PATH', plugin_dir_path( __FILE__ ) );
define( 'JPDS_URL', plugin_dir_url( __FILE__ ) );

/**
 * Autoloads JPDS_* classes from includes/ and its subfolders.
 *
 * JPDS_Foo_Bar is looked up as class-jpds-foo-bar.php.
 *
 * @param string $class_name Class being loaded.
 */
function jpds_autoload( $class_name ) {
	if ( 0 !== strpos( $class_name, 'JPDS_' ) ) {
		return;
	}
	$file = 'class-' . str_replace( '_', '-', strtolower( $class_name ) ) . '.php';
	foreach ( array( '', 'admin/', 'checkout/' ) as $dir ) {
		$path = JPDS_PATH . 'includes/' . $dir . $file;
		if ( is_readable( $path ) ) {
			require_once $path;
			return;
		}
	}
}
spl_autoload_register( 'jpds_autoload' );

register_activation_hook( __FILE__, array( 'JPDS_Plugin', 'activate' ) );

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action( 'plugins_loaded', array( 'JPDS_Plugin', 'instance' ) );
