<?php
/**
 * One-shot admin notices stored per user.
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Flash notices that survive a redirect.
 */
class WCEC_Notices {

	/**
	 * Hook display.
	 */
	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'display' ) );
	}

	/**
	 * Queue a notice for the current user.
	 *
	 * @param string $message Message (plain text).
	 * @param string $type    success|error|warning|info.
	 */
	public static function add( $message, $type = 'success' ) {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return;
		}
		$key       = 'wcec_notices_' . $user_id;
		$notices   = (array) get_transient( $key );
		$notices[] = array(
			'type'    => $type,
			'message' => (string) $message,
		);
		set_transient( $key, array_filter( $notices ), 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * eBay authorizations last about 18 months: remind the admin a month before they expire.
	 */
	private static function authorization_reminder() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$status = WCEC_Auth::status();
		if ( ! $status['connected'] || ! $status['refresh_expires_at'] || $status['refresh_expires_at'] > time() + 30 * DAY_IN_SECONDS ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p><strong>%4$s</strong> %1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %s: date. */
					__( 'the authorization given by your eBay account expires on %s. Reconnect the store so that syncing continues.', 'wc-ebay-connector' ),
					wp_date( get_option( 'date_format' ), $status['refresh_expires_at'] )
				)
			),
			esc_url( WCEC_Admin_Settings::url( 'connection' ) ),
			esc_html__( 'Reconnect', 'wc-ebay-connector' ),
			esc_html__( 'eBay:', 'wc-ebay-connector' )
		);
	}

	/**
	 * Warn when the automatic order import has been failing for more than an hour
	 * (a single failure, such as a short eBay outage, is only shown in the Sync tab).
	 */
	private static function import_failure_warning() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! WCEC_Auth::is_connected() || ! WCEC_Settings::is_yes( 'orders_import' ) ) {
			return;
		}
		$error = WCEC_Orders::last_error();
		if ( ! $error || $error['since'] > time() - HOUR_IN_SECONDS ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p><strong>%4$s</strong> %1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: 1: date and time, 2: eBay error message. */
					__( 'the automatic import of eBay orders has been failing since %1$s: %2$s', 'wc-ebay-connector' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $error['since'] ),
					$error['message']
				)
			),
			esc_url( WCEC_Admin_Settings::url( 'sync' ) ),
			esc_html__( 'See details', 'wc-ebay-connector' ),
			esc_html__( 'eBay:', 'wc-ebay-connector' )
		);
	}

	/**
	 * Print and clear queued notices.
	 */
	public static function display() {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return;
		}
		self::authorization_reminder();
		self::import_failure_warning();
		$key     = 'wcec_notices_' . $user_id;
		$notices = get_transient( $key );
		if ( empty( $notices ) || ! is_array( $notices ) ) {
			return;
		}
		delete_transient( $key );
		foreach ( $notices as $notice ) {
			if ( empty( $notice['message'] ) ) {
				continue;
			}
			$type = in_array( $notice['type'], array( 'success', 'error', 'warning', 'info' ), true ) ? $notice['type'] : 'info';
			printf(
				'<div class="notice notice-%1$s is-dismissible"><p><strong>%3$s</strong> %2$s</p></div>',
				esc_attr( $type ),
				wp_kses_post( nl2br( esc_html( $notice['message'] ) ) ),
				esc_html__( 'eBay:', 'wc-ebay-connector' )
			);
		}
	}
}
