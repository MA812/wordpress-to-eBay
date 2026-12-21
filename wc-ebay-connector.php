<?php
/**
 * Plugin Name:          Export to eBay
 * Description:          Publish your WooCommerce products on eBay, keep stock and prices in sync, and import eBay orders into WooCommerce.
 * Version:              1.4.0
 * Requires at least:    6.4
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.0
 * WC tested up to:      11.4
 * Tested up to:         7.2
 * Author:               Export to eBay
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          wc-ebay-connector
 * Domain Path:          /languages
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

define( 'WCEC_VERSION', '1.4.0' );
define( 'WCEC_FILE', __FILE__ );
define( 'WCEC_DIR', plugin_dir_path( __FILE__ ) );
define( 'WCEC_URL', plugin_dir_url( __FILE__ ) );
define( 'WCEC_LOG_SOURCE', 'wc-ebay-connector' );
define( 'WCEC_AS_GROUP', 'wc-ebay-connector' );

/**
 * Autoloader: WCEC_Foo_Bar => includes/class-wcec-foo-bar.php
 */
spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'WCEC_' ) ) {
			return;
		}
		$file = WCEC_DIR . 'includes/class-' . strtolower( str_replace( '_', '-', $class ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

// Declare compatibility with WooCommerce High-Performance Order Storage.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WCEC_FILE, true );
		}
	}
);

register_activation_hook( __FILE__, array( 'WCEC_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WCEC_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'WCEC_Plugin', 'instance' ), 20 );
