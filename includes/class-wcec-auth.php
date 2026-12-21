<?php
/**
 * eBay OAuth 2.0 (authorization code grant + refresh, and client credentials for public APIs).
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles the seller's connection to eBay.
 */
class WCEC_Auth {

	const TOKENS          = 'wcec_tokens';
	const STATE_TRANSIENT = 'wcec_oauth_state';
	const APP_TOKEN       = 'wcec_app_token';
	const LAST_CHECK      = 'wcec_last_check';

	/**
	 * Scopes requested from the seller.
	 *
	 * @return string[]
	 */
	public static function scopes() {
		return array(
			'https://api.ebay.com/oauth/api_scope',
			'https://api.ebay.com/oauth/api_scope/sell.inventory',
			'https://api.ebay.com/oauth/api_scope/sell.account',
			'https://api.ebay.com/oauth/api_scope/sell.fulfillment',
		);
	}

	/**
	 * Register the OAuth callback route.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * REST route eBay redirects to after the seller grants access ("auth accepted URL").
	 */
	public static function register_routes() {
		register_rest_route(
			'wcec/v1',
			'/oauth/callback',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle_callback' ),
				// The request comes from eBay's redirect, without a WordPress nonce. It is
				// authenticated by the single-use random "state" generated for the admin.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * URL to register as "auth accepted URL" in the eBay developer portal.
	 *
	 * @return string
	 */
	public static function callback_url() {
		return rest_url( 'wcec/v1/oauth/callback' );
	}

	/**
	 * eBay hosts for the current environment.
	 *
	 * @param string $which auth|token.
	 * @return string
	 */
	private static function endpoint( $which ) {
		$sandbox = WCEC_Settings::is_sandbox();
		if ( 'auth' === $which ) {
			return $sandbox ? 'https://auth.sandbox.ebay.com/oauth2/authorize' : 'https://auth.ebay.com/oauth2/authorize';
		}
		return $sandbox ? 'https://api.sandbox.ebay.com/identity/v1/oauth2/token' : 'https://api.ebay.com/identity/v1/oauth2/token';
	}

	/**
	 * Build the consent URL and remember the state for the current admin.
	 *
	 * @return string|WP_Error
	 */
	public static function authorize_url() {
		if ( ! WCEC_Settings::has_credentials() ) {
			return new WP_Error( 'wcec_no_credentials', __( 'First enter the App ID, the Cert ID and the RuName.', 'wc-ebay-connector' ) );
		}
		$creds = WCEC_Settings::credentials();
		$state = wp_generate_password( 32, false, false );
		set_transient(
			self::STATE_TRANSIENT,
			array(
				'state' => $state,
				'user'  => get_current_user_id(),
			),
			20 * MINUTE_IN_SECONDS
		);
		$params = array(
			'client_id'     => $creds['client_id'],
			'redirect_uri'  => $creds['ru_name'],
			'response_type' => 'code',
			'scope'         => implode( ' ', self::scopes() ),
			'state'         => $state,
			'prompt'        => 'login',
		);
		return self::endpoint( 'auth' ) . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Handle eBay's redirect: validate state, exchange the code, go back to the settings page.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function handle_callback( WP_REST_Request $request ) {
		$stored = get_transient( self::STATE_TRANSIENT );
		$state  = (string) $request->get_param( 'state' );
		$code   = trim( (string) $request->get_param( 'code' ) );
		$target = WCEC_Admin_Settings::url( 'connection' );

		if ( empty( $stored['state'] ) || '' === $state || ! hash_equals( (string) $stored['state'], $state ) ) {
			wp_safe_redirect( add_query_arg( 'wcec_oauth', 'bad_state', $target ) );
			exit;
		}
		delete_transient( self::STATE_TRANSIENT );

		if ( '' === $code ) {
			wp_safe_redirect( add_query_arg( 'wcec_oauth', 'declined', $target ) );
			exit;
		}

		$result = self::exchange_code( $code );
		if ( is_wp_error( $result ) ) {
			set_transient( 'wcec_oauth_error', $result->get_error_message(), 10 * MINUTE_IN_SECONDS );
			wp_safe_redirect( add_query_arg( 'wcec_oauth', 'error', $target ) );
			exit;
		}

		delete_transient( 'wcec_schedule_checked' );
		/* translators: %s: sandbox or production. */
		WCEC_Log::info( sprintf( __( 'eBay connection established (%s).', 'wc-ebay-connector' ), WCEC_Settings::is_sandbox() ? 'sandbox' : 'production' ) );
		wp_safe_redirect( add_query_arg( 'wcec_oauth', 'connected', $target ) );
		exit;
	}

	/**
	 * POST to the token endpoint.
	 *
	 * @param array $body Form fields.
	 * @return array|WP_Error Decoded response.
	 */
	private static function token_request( array $body ) {
		$creds    = WCEC_Settings::credentials();
		$response = wp_remote_post(
			self::endpoint( 'token' ),
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( $creds['client_id'] . ':' . $creds['client_secret'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					'Content-Type'  => 'application/x-www-form-urlencoded',
					'Accept'        => 'application/json',
				),
				'body'    => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			WCEC_Debug::log( 'OAuth → ' . $response->get_error_message() );
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		WCEC_Debug::log( sprintf( 'OAuth %s → HTTP %d', isset( $body['grant_type'] ) ? $body['grant_type'] : '?', $code ), is_array( $data ) ? $data : null );
		if ( $code >= 400 || ! is_array( $data ) || empty( $data['access_token'] ) ) {
			$message = is_array( $data ) && ! empty( $data['error_description'] ) ? $data['error_description'] : ( is_array( $data ) && ! empty( $data['error'] ) ? $data['error'] : 'HTTP ' . $code );
			/* translators: %s: error message. */
			WCEC_Log::error( sprintf( __( 'eBay OAuth error: %s', 'wc-ebay-connector' ), $message ) );
			return new WP_Error( 'wcec_oauth', sprintf( /* translators: %s: eBay error. */ __( 'eBay refused the token request: %s', 'wc-ebay-connector' ), $message ) );
		}
		return $data;
	}

	/**
	 * Exchange an authorization code for tokens and store them.
	 *
	 * @param string $code Authorization code.
	 * @return true|WP_Error
	 */
	public static function exchange_code( $code ) {
		$creds = WCEC_Settings::credentials();
		$data  = self::token_request(
			array(
				'grant_type'   => 'authorization_code',
				'code'         => $code,
				'redirect_uri' => $creds['ru_name'],
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		self::store_tokens( $data );
		self::record_check( true, '', 'connect' );
		return true;
	}

	/**
	 * Persist tokens (encrypted).
	 *
	 * @param array $data Token response.
	 */
	private static function store_tokens( array $data ) {
		$current = self::raw_tokens();
		$tokens  = array(
			'env'                => WCEC_Settings::get( 'environment' ),
			'access_token'       => WCEC_Crypto::encrypt( $data['access_token'] ),
			'expires_at'         => time() + (int) ( isset( $data['expires_in'] ) ? $data['expires_in'] : 7200 ),
			'refresh_token'      => isset( $data['refresh_token'] ) ? WCEC_Crypto::encrypt( $data['refresh_token'] ) : ( isset( $current['refresh_token'] ) ? $current['refresh_token'] : '' ),
			'refresh_expires_at' => isset( $data['refresh_token_expires_in'] ) ? time() + (int) $data['refresh_token_expires_in'] : ( isset( $current['refresh_expires_at'] ) ? $current['refresh_expires_at'] : 0 ),
			// A refresh response has no new refresh token: keep the original connection date.
			'connected_at'       => ( empty( $data['refresh_token'] ) && ! empty( $current['connected_at'] ) ) ? $current['connected_at'] : time(),
		);
		update_option( self::TOKENS, $tokens, false );
	}

	/**
	 * Stored token record.
	 *
	 * @return array
	 */
	private static function raw_tokens() {
		return (array) get_option( self::TOKENS, array() );
	}

	/**
	 * Is a usable refresh token stored for the current environment?
	 *
	 * @return bool
	 */
	public static function is_connected() {
		$t = self::raw_tokens();
		return ! empty( $t['refresh_token'] )
			&& ( empty( $t['env'] ) || WCEC_Settings::get( 'environment' ) === $t['env'] )
			&& ( empty( $t['refresh_expires_at'] ) || $t['refresh_expires_at'] > time() );
	}

	/**
	 * Connection details for display.
	 *
	 * @return array
	 */
	public static function status() {
		$t = self::raw_tokens();
		return array(
			'connected'          => self::is_connected(),
			'env'                => isset( $t['env'] ) ? $t['env'] : '',
			'connected_at'       => isset( $t['connected_at'] ) ? (int) $t['connected_at'] : 0,
			'refresh_expires_at' => isset( $t['refresh_expires_at'] ) ? (int) $t['refresh_expires_at'] : 0,
		);
	}

	/**
	 * Forget tokens.
	 */
	public static function disconnect() {
		delete_option( self::TOKENS );
		delete_option( self::LAST_CHECK );
		delete_transient( self::APP_TOKEN );
		delete_transient( 'wcec_schedule_checked' );
	}

	/**
	 * Remember the result of a connection check.
	 *
	 * Every call made with the seller token counts as a check, so the date stays
	 * current while orders are imported or listings updated in the background.
	 *
	 * @param bool   $ok      Did eBay accept the seller token?
	 * @param string $message Reason when the check failed.
	 * @param string $source  manual (Test connection button), connect (OAuth) or auto.
	 */
	public static function record_check( $ok, $message = '', $source = 'auto' ) {
		$env    = (string) WCEC_Settings::get( 'environment' );
		$source = in_array( $source, array( 'manual', 'connect' ), true ) ? $source : 'auto';
		$last   = get_option( self::LAST_CHECK, array() );
		// Background successes are frequent: write at most every 5 minutes.
		if ( $ok && 'auto' === $source && is_array( $last ) && ! empty( $last['ok'] )
			&& isset( $last['env'], $last['time'] ) && $env === $last['env']
			&& ( time() - (int) $last['time'] ) < 5 * MINUTE_IN_SECONDS ) {
			return;
		}
		update_option(
			self::LAST_CHECK,
			array(
				'time'    => time(),
				'ok'      => (bool) $ok,
				'message' => $ok ? '' : wp_html_excerpt( WCEC_Debug::redact_text( (string) $message ), 300, '…' ),
				'source'  => $source,
				'env'     => $env,
			),
			false
		);
	}

	/**
	 * Last connection check for the current environment.
	 *
	 * @return array Empty when none: ['time' => int, 'ok' => bool, 'message' => string, 'source' => string].
	 */
	public static function last_check() {
		$last = get_option( self::LAST_CHECK, array() );
		if ( ! is_array( $last ) || empty( $last['time'] )
			|| ( isset( $last['env'] ) && (string) WCEC_Settings::get( 'environment' ) !== $last['env'] ) ) {
			return array();
		}
		return array(
			'time'    => (int) $last['time'],
			'ok'      => ! empty( $last['ok'] ),
			'message' => isset( $last['message'] ) ? (string) $last['message'] : '',
			'source'  => isset( $last['source'] ) ? (string) $last['source'] : 'auto',
		);
	}

	/**
	 * A valid user access token, refreshed when needed.
	 *
	 * @param bool $force_refresh Ignore the cached token.
	 * @return string|WP_Error
	 */
	public static function get_access_token( $force_refresh = false ) {
		if ( ! self::is_connected() ) {
			return new WP_Error( 'wcec_not_connected', __( 'The store is not connected to eBay (WooCommerce > Export to eBay > Connection).', 'wc-ebay-connector' ) );
		}
		$t      = self::raw_tokens();
		$access = WCEC_Crypto::decrypt( isset( $t['access_token'] ) ? $t['access_token'] : '' );
		if ( ! $force_refresh && '' !== $access && ! empty( $t['expires_at'] ) && $t['expires_at'] > time() + 300 ) {
			return $access;
		}
		$refresh = WCEC_Crypto::decrypt( $t['refresh_token'] );
		if ( '' === $refresh ) {
			return new WP_Error( 'wcec_not_connected', __( 'The eBay token cannot be read. Reconnect the store to eBay.', 'wc-ebay-connector' ) );
		}
		$data = self::token_request(
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh,
				'scope'         => implode( ' ', self::scopes() ),
			)
		);
		if ( is_wp_error( $data ) ) {
			self::record_check( false, $data->get_error_message() );
			return $data;
		}
		self::store_tokens( $data );
		return $data['access_token'];
	}

	/**
	 * Application token (client credentials) for public APIs such as Taxonomy.
	 *
	 * @return string|WP_Error
	 */
	public static function get_application_token() {
		$cached = get_transient( self::APP_TOKEN );
		if ( is_array( $cached ) && isset( $cached['env'], $cached['token'] ) && WCEC_Settings::get( 'environment' ) === $cached['env'] ) {
			$token = WCEC_Crypto::decrypt( $cached['token'] );
			if ( '' !== $token ) {
				return $token;
			}
		}
		if ( ! WCEC_Settings::has_credentials() ) {
			return new WP_Error( 'wcec_no_credentials', __( 'eBay credentials missing.', 'wc-ebay-connector' ) );
		}
		$data = self::token_request(
			array(
				'grant_type' => 'client_credentials',
				'scope'      => 'https://api.ebay.com/oauth/api_scope',
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$ttl = max( 60, (int) ( isset( $data['expires_in'] ) ? $data['expires_in'] : 7200 ) - 300 );
		set_transient(
			self::APP_TOKEN,
			array(
				'env'   => WCEC_Settings::get( 'environment' ),
				'token' => WCEC_Crypto::encrypt( $data['access_token'] ),
			),
			$ttl
		);
		return $data['access_token'];
	}
}
