<?php
/**
 * Logging through the WooCommerce logger (WooCommerce > État > Journaux).
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper around wc_get_logger().
 */
class WCEC_Log {

	/**
	 * Write a log entry.
	 *
	 * @param string $level   Log level.
	 * @param string $message Message.
	 */
	public static function log( $level, $message ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => WCEC_LOG_SOURCE ) );
		}
	}

	/**
	 * Info entry.
	 *
	 * @param string $message Message.
	 */
	public static function info( $message ) {
		self::log( 'info', $message );
	}

	/**
	 * Error entry.
	 *
	 * @param string $message Message.
	 */
	public static function error( $message ) {
		self::log( 'error', $message );
	}

	/**
	 * Warning entry.
	 *
	 * @param string $message Message.
	 */
	public static function warning( $message ) {
		self::log( 'warning', $message );
	}

	/**
	 * URL of the log viewer filtered on this plugin.
	 *
	 * @return string
	 */
	public static function viewer_url() {
		return admin_url( 'admin.php?page=wc-status&tab=logs&source=' . WCEC_LOG_SOURCE );
	}
}
