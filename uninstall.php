<?php
/**
 * Uninstall: remove settings and secrets. eBay listings and product data are kept,
 * so reinstalling the plugin finds existing listings again.
 *
 * @package WC_eBay_Connector
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'wcec_settings', 'wcec_credentials', 'wcec_tokens', 'wcec_orders_last_run', 'wcec_import_interval', 'wcec_deletion_token', 'wcec_rate_info', 'wcec_last_check', 'wcec_orders_last_error' ) as $option ) {
	delete_option( $option );
}

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_wcec\_%' OR option_name LIKE '\_transient\_timeout\_wcec\_%'" );

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'wc-ebay-connector' );
}
