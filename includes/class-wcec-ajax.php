<?php
/**
 * AJAX endpoints used on the product screen.
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Category suggestions, item specifics and publish/end buttons.
 */
class WCEC_Ajax {

	/**
	 * Register endpoints.
	 */
	public static function init() {
		add_action( 'wp_ajax_wcec_category_suggest', array( __CLASS__, 'category_suggest' ) );
		add_action( 'wp_ajax_wcec_category_aspects', array( __CLASS__, 'category_aspects' ) );
		add_action( 'wp_ajax_wcec_product_action', array( __CLASS__, 'product_action' ) );
	}

	/**
	 * Nonce + capability check.
	 *
	 * @param int $product_id Product being edited (0 = any).
	 */
	private static function guard( $product_id = 0 ) {
		check_ajax_referer( 'wcec_ajax', 'nonce' );
		$allowed = $product_id ? current_user_can( 'edit_post', $product_id ) : current_user_can( 'edit_products' );
		if ( ! $allowed ) {
			wp_send_json_error( array( 'message' => __( 'Access denied.', 'wc-ebay-connector' ) ), 403 );
		}
	}

	/**
	 * Suggest eBay categories from the product title.
	 */
	public static function category_suggest() {
		self::guard();
		$q = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( '' === $q ) {
			wp_send_json_error( array( 'message' => __( 'Enter a product title.', 'wc-ebay-connector' ) ) );
		}
		$result = WCEC_Account::category_suggestions( $q );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( array_slice( $result, 0, 10 ) );
	}

	/**
	 * Required/recommended item specifics of a category.
	 */
	public static function category_aspects() {
		self::guard();
		$category = isset( $_POST['category_id'] ) ? sanitize_text_field( wp_unslash( $_POST['category_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$result   = WCEC_Account::category_aspects( $category );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Publish / update / end from the product sidebar.
	 */
	public static function product_action() {
		$product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::guard( $product_id );
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : 'publish'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( 'end' !== $do && empty( $_POST['anyway'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$warning = WCEC_Limits::warning( array( $product_id ), true );
			if ( '' !== $warning ) {
				wp_send_json_error(
					array(
						'message' => __( 'Nothing was sent to eBay yet.', 'wc-ebay-connector' ) . ' ' . $warning,
						'limit'   => true,
					)
				);
			}
		}
		$result = 'end' === $do ? WCEC_Lister::end( $product_id ) : WCEC_Lister::publish( $product_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success(
			array(
				'message'  => ucfirst( $result['message'] ),
				'warnings' => $result['warnings'],
				'url'      => WCEC_Settings::listing_url( $result['listing_id'] ),
			)
		);
	}
}
