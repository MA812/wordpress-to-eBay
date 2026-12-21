<?php
/**
 * Main plugin loader.
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Boots every component once WooCommerce is available.
 */
class WCEC_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var WCEC_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get (and boot) the plugin.
	 *
	 * @return WCEC_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'notice_missing_woocommerce' ) );
			return;
		}

		add_action( 'init', array( __CLASS__, 'load_textdomain' ), 1 );
		WCEC_Auth::init();
		WCEC_Account_Deletion::init();
		WCEC_Sync::init();
		WCEC_Orders::init();
		WCEC_Rates::init();

		if ( is_admin() ) {
			WCEC_Admin_Settings::init();
			WCEC_Admin_Product::init();
			WCEC_Admin_Order::init();
			WCEC_Ajax::init();
			WCEC_Notices::init();
		}

		add_action( 'admin_init', array( __CLASS__, 'maybe_schedule_import' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WCEC_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Load translations: wp-content/languages/plugins first, then the plugin's own files.
	 * Regional variants fall back to the main language (fr_CA → fr_FR, de_CH → de_DE…).
	 */
	public static function load_textdomain() {
		load_plugin_textdomain( 'wc-ebay-connector', false, dirname( plugin_basename( WCEC_FILE ) ) . '/languages' );
		if ( is_textdomain_loaded( 'wc-ebay-connector' ) ) {
			return;
		}
		$locale = determine_locale();
		$files  = array(
			'fr' => 'fr_FR',
			'es' => 'es_ES',
			'de' => 'de_DE',
			'it' => 'it_IT',
		);
		$lang   = strtolower( substr( $locale, 0, 2 ) );
		if ( isset( $files[ $lang ] ) ) {
			load_textdomain( 'wc-ebay-connector', WCEC_DIR . 'languages/wc-ebay-connector-' . $files[ $lang ] . '.mo', $locale );
		}
	}

	/**
	 * Admin notice shown when WooCommerce is not active.
	 */
	public function notice_missing_woocommerce() {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Export to eBay requires WooCommerce. Activate WooCommerce to use the plugin.', 'wc-ebay-connector' ) . '</p></div>';
	}

	/**
	 * "Réglages" link on the plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( WCEC_Admin_Settings::url() ) . '">' . esc_html__( 'Settings', 'wc-ebay-connector' ) . '</a>' );
		return $links;
	}

	/**
	 * Make sure the recurring order import job exists (or not) according to the settings.
	 *
	 * @param bool $force Skip the hourly throttle.
	 */
	public static function maybe_schedule_import( $force = false ) {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		if ( ! $force && get_transient( 'wcec_schedule_checked' ) ) {
			return;
		}
		set_transient( 'wcec_schedule_checked', 1, HOUR_IN_SECONDS );
		WCEC_Rates::maybe_schedule();

		$wanted   = WCEC_Settings::is_yes( 'orders_import' ) && WCEC_Auth::is_connected();
		$interval = max( 5, (int) WCEC_Settings::get( 'orders_interval' ) ) * MINUTE_IN_SECONDS;
		$existing = as_next_scheduled_action( 'wcec_import_orders', array(), WCEC_AS_GROUP );

		if ( ! $wanted ) {
			if ( $existing ) {
				as_unschedule_all_actions( 'wcec_import_orders' );
			}
			return;
		}

		$stored_interval = (int) get_option( 'wcec_import_interval', 0 );
		if ( $existing && $stored_interval !== $interval ) {
			as_unschedule_all_actions( 'wcec_import_orders' );
			$existing = false;
		}
		if ( ! $existing ) {
			as_schedule_recurring_action( time() + 60, $interval, 'wcec_import_orders', array(), WCEC_AS_GROUP );
			update_option( 'wcec_import_interval', $interval, false );
		}
	}

	/**
	 * Activation: store defaults.
	 */
	public static function activate() {
		if ( false === get_option( WCEC_Settings::OPTION, false ) ) {
			add_option( WCEC_Settings::OPTION, WCEC_Settings::defaults() );
		}
		delete_transient( 'wcec_schedule_checked' );
	}

	/**
	 * Deactivation: remove scheduled jobs. Listings on eBay are left untouched.
	 */
	public static function deactivate() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			// Cancels every pending job of this plugin (they all share one group).
			as_unschedule_all_actions( '', array(), WCEC_AS_GROUP );
		}
		delete_transient( 'wcec_schedule_checked' );
	}
}
