<?php
/**
 * eBay "Marketplace Account Deletion" notification endpoint.
 *
 * eBay keeps production keysets disabled until the application answers this endpoint's
 * challenge. Notifications tell us an eBay member closed their account: we anonymise the
 * WooCommerce orders imported for that buyer.
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Challenge + notification handling.
 */
class WCEC_Account_Deletion {

	const TOKEN_OPTION = 'wcec_deletion_token';

	/**
	 * Register the REST route.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Routes (public: eBay calls them without WordPress credentials).
	 */
	public static function register_routes() {
		register_rest_route(
			'wcec/v1',
			'/account-deletion',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'challenge' ),
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'notification' ),
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * Endpoint URL to register on developer.ebay.com.
	 *
	 * @return string
	 */
	public static function endpoint_url() {
		return rest_url( 'wcec/v1/account-deletion' );
	}

	/**
	 * Verification token (32–80 characters, generated once).
	 *
	 * @return string
	 */
	public static function token() {
		$token = (string) get_option( self::TOKEN_OPTION, '' );
		if ( ! preg_match( '/^[A-Za-z0-9_\-]{32,80}$/', $token ) ) {
			$token = wp_generate_password( 64, false, false );
			update_option( self::TOKEN_OPTION, $token, false );
		}
		return $token;
	}

	/**
	 * GET ?challenge_code=… → {"challengeResponse": sha256(code + token + endpoint)}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function challenge( WP_REST_Request $request ) {
		$code = (string) $request->get_param( 'challenge_code' );
		if ( '' === $code ) {
			return new WP_REST_Response( array( 'message' => 'challenge_code missing' ), 400 );
		}
		return new WP_REST_Response( array( 'challengeResponse' => hash( 'sha256', $code . self::token() . self::endpoint_url() ) ), 200 );
	}

	/**
	 * POST notification: verify eBay's signature, anonymise matching orders, acknowledge.
	 * Always answers 204 so eBay does not retry notifications we cannot use.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function notification( WP_REST_Request $request ) {
		$body      = (string) $request->get_body();
		$signature = (string) $request->get_header( 'x-ebay-signature' );
		$result    = self::process( $body, $signature );
		WCEC_Debug::log( 'Account deletion notification received: ' . ( is_wp_error( $result ) ? 'ignored – ' . $result->get_error_message() : $result . ' order(s) anonymised.' ), $body );
		if ( is_wp_error( $result ) ) {
			/* translators: %s: reason. */
			WCEC_Log::warning( sprintf( __( 'eBay account deletion notification ignored: %s', 'wc-ebay-connector' ), $result->get_error_message() ) );
		}
		return new WP_REST_Response( null, 204 );
	}

	/**
	 * Verify and apply one notification.
	 *
	 * @param string $body      Raw JSON body.
	 * @param string $signature X-EBAY-SIGNATURE header.
	 * @return int|WP_Error Number of anonymised orders.
	 */
	public static function process( $body, $signature ) {
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || ! isset( $data['metadata']['topic'] ) || 'MARKETPLACE_ACCOUNT_DELETION' !== $data['metadata']['topic'] ) {
			return new WP_Error( 'wcec_deletion', __( 'unexpected content', 'wc-ebay-connector' ) );
		}
		$verified = self::verify( $body, $data, $signature );
		if ( is_wp_error( $verified ) ) {
			return $verified;
		}
		$username = isset( $data['notification']['data']['username'] ) ? (string) $data['notification']['data']['username'] : '';
		if ( '' === $username ) {
			return 0;
		}
		$count = 0;
		foreach ( self::orders_of( $username ) as $order ) {
			if ( class_exists( 'WC_Privacy_Erasers' ) ) {
				WC_Privacy_Erasers::remove_order_personal_data( $order );
			}
			$order->delete_meta_data( WCEC_Orders::META_BUYER );
			$order->save();
			$order->add_order_note( __( 'Buyer’s personal data removed: their eBay account was closed (eBay notification).', 'wc-ebay-connector' ) );
			++$count;
		}
		if ( $count ) {
			/* translators: %d: number of orders. */
			WCEC_Log::info( sprintf( __( 'eBay account closed: %d order(s) anonymised.', 'wc-ebay-connector' ), $count ) );
		}
		return $count;
	}

	/**
	 * Check the ECDSA signature eBay puts on every notification.
	 *
	 * @param string $body      Raw body.
	 * @param array  $data      Decoded body.
	 * @param string $signature Header value.
	 * @return true|WP_Error
	 */
	private static function verify( $body, array $data, $signature ) {
		$header = json_decode( (string) base64_decode( $signature, true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( ! is_array( $header ) || empty( $header['kid'] ) || empty( $header['signature'] ) ) {
			return new WP_Error( 'wcec_deletion', __( 'missing or unreadable signature', 'wc-ebay-connector' ) );
		}
		$key = self::public_key( (string) $header['kid'] );
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		$raw_sig = base64_decode( (string) $header['signature'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw_sig || ! function_exists( 'openssl_verify' ) ) {
			return new WP_Error( 'wcec_deletion', __( 'the signature cannot be verified', 'wc-ebay-connector' ) );
		}
		$algo = ( isset( $key['digest'] ) && 'SHA256' === strtoupper( $key['digest'] ) ) ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1;
		// eBay signs the compact JSON message; try the raw body first, then a re-encoded copy.
		$candidates = array_unique( array( $body, (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) );
		foreach ( $candidates as $message ) {
			if ( 1 === openssl_verify( $message, $raw_sig, $key['pem'], $algo ) ) {
				return true;
			}
		}
		return new WP_Error( 'wcec_deletion', __( 'invalid signature', 'wc-ebay-connector' ) );
	}

	/**
	 * eBay public key for a key id (cached one hour, as eBay recommends).
	 *
	 * @param string $kid Key id.
	 * @return array|WP_Error ['pem' => string, 'digest' => string]
	 */
	private static function public_key( $kid ) {
		$cache_key = 'wcec_pubkey_' . md5( $kid . WCEC_Settings::get( 'environment' ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) && ! empty( $cached['pem'] ) ) {
			return $cached;
		}
		$result = WCEC_API::get( 'notification', '/public_key/' . rawurlencode( $kid ), array(), true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$key = isset( $result['data']['key'] ) ? (string) $result['data']['key'] : '';
		if ( '' === $key ) {
			return new WP_Error( 'wcec_deletion', __( 'public key not found', 'wc-ebay-connector' ) );
		}
		// eBay returns the PEM on one line: put the armour lines on their own lines.
		$pem = trim( $key );
		$pem = str_replace( array( '-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----' ), array( "-----BEGIN PUBLIC KEY-----\n", "\n-----END PUBLIC KEY-----" ), $pem );
		$pem = preg_replace( "/\n+/", "\n", $pem ) . "\n";
		$out = array(
			'pem'    => $pem,
			'digest' => isset( $result['data']['digest'] ) ? (string) $result['data']['digest'] : 'SHA1',
		);
		set_transient( $cache_key, $out, HOUR_IN_SECONDS );
		return $out;
	}

	/**
	 * Imported orders of an eBay buyer.
	 *
	 * @param string $username eBay username.
	 * @return WC_Order[]
	 */
	private static function orders_of( $username ) {
		$ids    = WCEC_Orders::ids_by_meta( WCEC_Orders::META_BUYER, $username, 200 );
		$orders = array();
		foreach ( (array) $ids as $id ) {
			$order = wc_get_order( $id );
			if ( $order && (string) $order->get_meta( WCEC_Orders::META_BUYER ) === $username ) {
				$orders[] = $order;
			}
		}
		return $orders;
	}
}
