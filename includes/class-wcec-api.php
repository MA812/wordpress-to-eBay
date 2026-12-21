<?php
/**
 * HTTP client for eBay's REST APIs.
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends authenticated JSON requests and turns eBay errors into WP_Error objects.
 */
class WCEC_API {

	/**
	 * Base URL of an API for the current environment.
	 *
	 * @param string $api inventory|account|fulfillment|taxonomy|metadata.
	 * @return string
	 */
	public static function base( $api ) {
		$sandbox = WCEC_Settings::is_sandbox();
		$hosts   = array(
			'api' => $sandbox ? 'https://api.sandbox.ebay.com' : 'https://api.ebay.com',
		);
		// Every Sell API used here lives on api(.sandbox).ebay.com. The Fulfillment API
		// must not use apiz: apiz.sandbox.ebay.com answers 404 [2002].
		$map     = array(
			'inventory'   => array( 'api', '/sell/inventory/v1' ),
			'account'     => array( 'api', '/sell/account/v1' ),
			'fulfillment' => array( 'api', '/sell/fulfillment/v1' ),
			'taxonomy'    => array( 'api', '/commerce/taxonomy/v1' ),
			'metadata'    => array( 'api', '/sell/metadata/v1' ),
			'notification' => array( 'api', '/commerce/notification/v1' ),
		);
		$entry   = isset( $map[ $api ] ) ? $map[ $api ] : $map['inventory'];
		return $hosts[ $entry[0] ] . $entry[1];
	}

	/**
	 * Perform a request.
	 *
	 * @param string $method HTTP verb.
	 * @param string $api    API key (see base()).
	 * @param string $path   Path, already URL-encoded where needed.
	 * @param array  $args {
	 *     @type array      $query     Query string parameters.
	 *     @type array|null $body      JSON body.
	 *     @type bool       $app_token Use an application token instead of the seller token.
	 * }
	 * @return array|WP_Error ['code' => int, 'data' => array, 'headers' => array]
	 */
	public static function request( $method, $api, $path, array $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'query'     => array(),
				'body'      => null,
				'app_token' => false,
				'_retry'    => false,
			)
		);

		$token = $args['app_token'] ? WCEC_Auth::get_application_token() : WCEC_Auth::get_access_token( $args['_retry'] );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$market = WCEC_Settings::marketplace();
		$url    = self::base( $api ) . $path;
		if ( ! empty( $args['query'] ) ) {
			$url .= '?' . http_build_query( $args['query'], '', '&', PHP_QUERY_RFC3986 );
		}

		$headers = array(
			'Authorization'           => 'Bearer ' . $token,
			'Accept'                  => 'application/json',
			'Content-Language'        => $market['lang'],
			'Accept-Language'         => $market['lang'],
			'X-EBAY-C-MARKETPLACE-ID' => $market['id'],
		);
		$request = array(
			'method'  => strtoupper( $method ),
			'timeout' => 45,
			'headers' => $headers,
		);
		if ( null !== $args['body'] ) {
			$request['headers']['Content-Type'] = 'application/json';
			$request['body']                    = wp_json_encode( $args['body'] );
		}

		$started  = microtime( true );
		$response = wp_remote_request( $url, $request );
		$elapsed  = (int) round( ( microtime( true ) - $started ) * 1000 );
		if ( is_wp_error( $response ) ) {
			WCEC_Log::error( sprintf( '%s %s : %s', $request['method'], $path, $response->get_error_message() ) );
			WCEC_Debug::log( sprintf( '%s %s → %s (%d ms)', $request['method'], WCEC_Debug::redact_text( $url ), $response->get_error_message(), $elapsed ), null !== $args['body'] ? $args['body'] : null );
			if ( ! $args['app_token'] ) {
				WCEC_Auth::record_check( false, $response->get_error_message() );
			}
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		if ( WCEC_Debug::is_on() ) {
			WCEC_Debug::log(
				sprintf( '%s %s → HTTP %d (%d ms)', $request['method'], WCEC_Debug::redact_text( $url ), $code, $elapsed )
				. ( null !== $args['body'] ? "\n>>> " . WCEC_Debug::encode( $args['body'] ) : '' )
				. ( '' !== $raw ? "\n<<< " . WCEC_Debug::encode( $raw ) : '' )
			);
		}
		$data = '' === $raw ? array() : json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		// Expired or revoked access token: refresh once and retry.
		if ( 401 === $code && ! $args['_retry'] && ! $args['app_token'] ) {
			$args['_retry'] = true;
			return self::request( $method, $api, $path, $args );
		}

		// Any answer to the seller token tells whether the connection works:
		// refused token (401) or eBay unavailable (5xx) = failed, anything else = OK.
		if ( ! $args['app_token'] ) {
			if ( 401 === $code || $code >= 500 ) {
				WCEC_Auth::record_check( false, 'HTTP ' . $code . ( ! empty( $data['errors'] ) ? ' – ' . self::messages( $data['errors'] ) : '' ) );
			} else {
				WCEC_Auth::record_check( true );
			}
		}

		if ( $code >= 400 ) {
			return self::to_error( $code, $data, $raw, $request['method'], $path );
		}

		if ( ! empty( $data['warnings'] ) ) {
			/* translators: 1: HTTP method, 2: API path, 3: warnings. */
			WCEC_Log::warning( sprintf( __( '%1$s %2$s – eBay warnings: %3$s', 'wc-ebay-connector' ), $request['method'], $path, self::messages( $data['warnings'] ) ) );
		}

		return array(
			'code'    => $code,
			'data'    => $data,
			'headers' => wp_remote_retrieve_headers( $response ),
		);
	}

	/**
	 * Shortcut: GET.
	 *
	 * @param string $api   API.
	 * @param string $path  Path.
	 * @param array  $query Query.
	 * @param bool   $app   Application token.
	 * @return array|WP_Error
	 */
	public static function get( $api, $path, array $query = array(), $app = false ) {
		return self::request(
			'GET',
			$api,
			$path,
			array(
				'query'     => $query,
				'app_token' => $app,
			)
		);
	}

	/**
	 * Call eBay's Trading API (XML) with the seller's OAuth token. Used only where the
	 * REST APIs have no equivalent (remaining monthly selling limits).
	 *
	 * @param string $call   Call name, e.g. GetMyeBaySelling.
	 * @param string $inner  XML placed inside the request element (already escaped).
	 * @param bool   $_retry Internal: second attempt after refreshing the token.
	 * @return SimpleXMLElement|WP_Error Response root element.
	 */
	public static function trading( $call, $inner, $_retry = false ) {
		if ( ! function_exists( 'simplexml_load_string' ) ) {
			return new WP_Error( 'wcec_xml', __( 'The PHP SimpleXML extension is missing.', 'wc-ebay-connector' ) );
		}
		$token = WCEC_Auth::get_access_token( $_retry );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$call    = preg_replace( '/[^A-Za-z]/', '', (string) $call );
		$url     = ( WCEC_Settings::is_sandbox() ? 'https://api.sandbox.ebay.com' : 'https://api.ebay.com' ) . '/ws/api.dll';
		$body    = '<?xml version="1.0" encoding="utf-8"?>' . "\n"
			. '<' . $call . 'Request xmlns="urn:ebay:apis:eBLBaseComponents"><ErrorLanguage>en_US</ErrorLanguage><WarningLevel>Low</WarningLevel>'
			. $inner . '</' . $call . 'Request>';
		$request = array(
			'method'  => 'POST',
			'timeout' => 45,
			'headers' => array(
				'Content-Type'                   => 'text/xml; charset=utf-8',
				'X-EBAY-API-CALL-NAME'           => $call,
				'X-EBAY-API-SITEID'              => (string) WCEC_Settings::marketplace()['site_id'],
				'X-EBAY-API-COMPATIBILITY-LEVEL' => '1423',
				'X-EBAY-API-IAF-TOKEN'           => $token,
			),
			'body'    => $body,
		);

		$started  = microtime( true );
		$response = wp_remote_request( $url, $request );
		$elapsed  = (int) round( ( microtime( true ) - $started ) * 1000 );
		if ( is_wp_error( $response ) ) {
			WCEC_Log::error( sprintf( 'Trading %s : %s', $call, $response->get_error_message() ) );
			WCEC_Debug::log( sprintf( 'Trading %s → %s (%d ms)', $call, $response->get_error_message(), $elapsed ) );
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		WCEC_Debug::log( sprintf( 'Trading %s → HTTP %d (%d ms)', $call, $code, $elapsed ) . ( '' !== $raw ? "\n<<< " . WCEC_Debug::encode( $raw ) : '' ) );

		$previous = libxml_use_internal_errors( true );
		$xml      = simplexml_load_string( $raw, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( false === $xml ) {
			$message = 'HTTP ' . $code . ( '' !== $raw ? ' – ' . wp_html_excerpt( wp_strip_all_tags( $raw ), 200, '…' ) : '' );
			WCEC_Log::error( sprintf( 'Trading %s → %s', $call, $message ) );
			return new WP_Error( 'wcec_api_error', $message, array( 'status' => $code ) );
		}

		$ack = (string) $xml->Ack; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		if ( 'Success' !== $ack && 'Warning' !== $ack ) {
			$messages = array();
			$ids      = array();
			foreach ( $xml->Errors as $error ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				if ( 'Error' !== (string) $error->SeverityCode ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					continue;
				}
				$ids[]      = (int) $error->ErrorCode; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$text       = '' !== (string) $error->LongMessage ? (string) $error->LongMessage : (string) $error->ShortMessage; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$messages[] = '[' . (int) $error->ErrorCode . '] ' . trim( wp_strip_all_tags( $text ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			}
			// Expired or refused token (IAF token errors): refresh once and retry.
			if ( ! $_retry && array_intersect( $ids, array( 931, 932, 21916984, 21917053 ) ) ) {
				return self::trading( $call, $inner, true );
			}
			$message = $messages ? implode( ' | ', array_unique( $messages ) ) : 'HTTP ' . $code;
			WCEC_Log::error( sprintf( 'Trading %s → %s', $call, $message ) );
			return new WP_Error( 'wcec_api_error', $message, array( 'status' => $code ) );
		}
		return $xml;
	}

	/**
	 * Flatten eBay error/warning entries into readable text.
	 *
	 * @param array $entries errors[] or warnings[].
	 * @return string
	 */
	public static function messages( $entries ) {
		$out = array();
		foreach ( (array) $entries as $e ) {
			if ( ! is_array( $e ) ) {
				continue;
			}
			$msg = isset( $e['longMessage'] ) && '' !== $e['longMessage'] ? $e['longMessage'] : ( isset( $e['message'] ) ? $e['message'] : '' );
			if ( ! empty( $e['parameters'] ) && is_array( $e['parameters'] ) ) {
				$params = array();
				foreach ( $e['parameters'] as $p ) {
					if ( isset( $p['name'], $p['value'] ) && '' !== (string) $p['value'] ) {
						$params[] = $p['name'] . '=' . $p['value'];
					}
				}
				if ( $params ) {
					$msg .= ' (' . implode( ', ', $params ) . ')';
				}
			}
			if ( isset( $e['errorId'] ) ) {
				$msg = '[' . $e['errorId'] . '] ' . $msg;
			}
			$out[] = trim( wp_strip_all_tags( $msg ) );
		}
		return implode( ' | ', array_unique( array_filter( $out ) ) );
	}

	/**
	 * Build a WP_Error from an eBay error response.
	 *
	 * @param int    $code   HTTP status.
	 * @param array  $data   Decoded body.
	 * @param string $raw    Raw body.
	 * @param string $method HTTP verb.
	 * @param string $path   Path.
	 * @return WP_Error
	 */
	private static function to_error( $code, array $data, $raw, $method, $path ) {
		$message = ! empty( $data['errors'] ) ? self::messages( $data['errors'] ) : '';
		if ( '' === $message ) {
			$message = 'HTTP ' . $code . ( '' !== $raw ? ' – ' . wp_html_excerpt( $raw, 300, '…' ) : '' );
		}
		WCEC_Log::error( sprintf( '%s %s → %d : %s', $method, $path, $code, $message ) );
		return new WP_Error(
			'wcec_api_error',
			$message,
			array(
				'status' => $code,
				'errors' => isset( $data['errors'] ) ? $data['errors'] : array(),
			)
		);
	}

	/**
	 * Does a WP_Error carry the given eBay errorId?
	 *
	 * @param WP_Error $error    Error.
	 * @param int[]    $error_ids eBay error ids.
	 * @return bool
	 */
	public static function has_error_id( $error, array $error_ids ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}
		$data = $error->get_error_data();
		foreach ( isset( $data['errors'] ) ? (array) $data['errors'] : array() as $e ) {
			if ( isset( $e['errorId'] ) && in_array( (int) $e['errorId'], $error_ids, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * HTTP status carried by a WP_Error (0 if none).
	 *
	 * @param WP_Error $error Error.
	 * @return int
	 */
	public static function status_of( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return 0;
		}
		$data = $error->get_error_data();
		return isset( $data['status'] ) ? (int) $data['status'] : 0;
	}
}
