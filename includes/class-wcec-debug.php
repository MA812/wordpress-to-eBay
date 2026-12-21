<?php
/**
 * Debug mode: detailed (redacted) logs of every exchange, and a diagnostic report.
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Debug logging and diagnostics.
 */
class WCEC_Debug {

	const SOURCE   = 'wc-ebay-connector-debug';
	const MAX_BODY = 6000;

	/**
	 * Keys whose values are never written to the log.
	 *
	 * @var string[]
	 */
	private static $secret_keys = array( 'access_token', 'refresh_token', 'client_secret', 'authorization', 'code', 'password', 'token', 'signature', 'x-ebay-signature', 'challenge_code' );

	/**
	 * Keys holding buyers' personal data (masked in the log).
	 *
	 * @var string[]
	 */
	private static $personal_keys = array( 'email', 'phonenumber', 'fullname', 'addressline1', 'addressline2', 'firstname', 'lastname', 'companyname', 'eiastoken', 'userid' );

	/**
	 * Durations offered in the settings (seconds; 0 = no limit).
	 *
	 * @return array
	 */
	public static function durations() {
		return array(
			(string) HOUR_IN_SECONDS => __( '1 hour', 'wc-ebay-connector' ),
			(string) DAY_IN_SECONDS  => __( '24 hours', 'wc-ebay-connector' ),
			(string) WEEK_IN_SECONDS => __( '7 days', 'wc-ebay-connector' ),
			'0'                      => __( 'Until I turn it off', 'wc-ebay-connector' ),
		);
	}

	/**
	 * Is debug mode on? Turns it off once its time is up.
	 *
	 * @return bool
	 */
	public static function is_on() {
		if ( ! WCEC_Settings::is_yes( 'debug_mode' ) ) {
			return false;
		}
		$until = (int) WCEC_Settings::get( 'debug_until' );
		if ( $until > 0 && $until <= time() ) {
			WCEC_Settings::update(
				array(
					'debug_mode'  => 'no',
					'debug_until' => '0',
				)
			);
			WCEC_Log::info( __( 'Debug mode turned off automatically (time limit reached).', 'wc-ebay-connector' ) );
			return false;
		}
		return true;
	}

	/**
	 * Write a debug entry (only when debug mode is on).
	 *
	 * @param string $message Message.
	 * @param mixed  $data    Optional data, redacted and JSON-encoded.
	 */
	public static function log( $message, $data = null ) {
		if ( ! self::is_on() || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		if ( null !== $data ) {
			$message .= "\n" . self::encode( $data );
		}
		wc_get_logger()->log( 'info', $message, array( 'source' => self::SOURCE ) );
	}

	/**
	 * Redact and encode a value for the log.
	 *
	 * @param mixed $data Data (array or JSON/text string).
	 * @return string
	 */
	public static function encode( $data ) {
		if ( is_string( $data ) ) {
			$decoded = json_decode( $data, true );
			if ( is_array( $decoded ) ) {
				$data = $decoded;
			} else {
				return self::truncate( self::redact_text( $data ) );
			}
		}
		$json = wp_json_encode( self::redact( $data ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
		return self::truncate( (string) $json );
	}

	/**
	 * Cut long payloads.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function truncate( $text ) {
		if ( strlen( $text ) <= self::MAX_BODY ) {
			return $text;
		}
		/* translators: %d: number of characters left out. */
		return substr( $text, 0, self::MAX_BODY ) . "\n… " . sprintf( __( '(%d more characters)', 'wc-ebay-connector' ), strlen( $text ) - self::MAX_BODY );
	}

	/**
	 * Mask secrets and personal data, recursively.
	 *
	 * @param mixed $data Data.
	 * @return mixed
	 */
	public static function redact( $data ) {
		if ( is_object( $data ) ) {
			$data = get_object_vars( $data );
		}
		if ( ! is_array( $data ) ) {
			return $data;
		}
		foreach ( $data as $key => $value ) {
			$k = strtolower( (string) $key );
			if ( in_array( $k, self::$secret_keys, true ) ) {
				$data[ $key ] = '[secret]';
			} elseif ( in_array( $k, self::$personal_keys, true ) && is_scalar( $value ) && '' !== (string) $value ) {
				$data[ $key ] = '[masked]';
			} elseif ( is_array( $value ) || is_object( $value ) ) {
				$data[ $key ] = self::redact( $value );
			}
		}
		return $data;
	}

	/**
	 * Mask secrets in plain text (form bodies, URLs).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function redact_text( $text ) {
		$text = preg_replace( '/(?<![A-Za-z])((?:access_token|refresh_token|client_secret|code|token|challenge_code)=)[^&\s"]+/i', '$1[secret]', (string) $text );
		return preg_replace( '/(Bearer|Basic)\s+[A-Za-z0-9._~+\/=^#:-]+/', '$1 [secret]', $text );
	}

	/**
	 * Remaining time, for display.
	 *
	 * @return string
	 */
	public static function status_text() {
		if ( ! self::is_on() ) {
			return __( 'Debug mode is off.', 'wc-ebay-connector' );
		}
		$until = (int) WCEC_Settings::get( 'debug_until' );
		if ( $until <= 0 ) {
			return __( 'Debug mode is on, with no time limit.', 'wc-ebay-connector' );
		}
		/* translators: %s: date and time. */
		return sprintf( __( 'Debug mode is on until %s.', 'wc-ebay-connector' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $until ) );
	}

	/**
	 * URL of the debug log in WooCommerce > Status > Logs.
	 *
	 * @return string
	 */
	public static function viewer_url() {
		return admin_url( 'admin.php?page=wc-status&tab=logs&source=' . self::SOURCE );
	}

	/**
	 * Last lines logged for a source (file or database log handler).
	 *
	 * @param string $source Log source.
	 * @param int    $lines  Number of lines.
	 * @return string
	 */
	public static function tail( $source, $lines = 100 ) {
		global $wpdb;
		$handler = defined( 'WC_LOG_HANDLER' ) ? WC_LOG_HANDLER : '';
		if ( 'WC_Log_Handler_DB' === $handler ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT timestamp, level, message FROM {$wpdb->prefix}woocommerce_log WHERE source = %s ORDER BY log_id DESC LIMIT %d", $source, $lines ) );
			$out  = array();
			foreach ( array_reverse( (array) $rows ) as $row ) {
				$out[] = $row->timestamp . ' ' . strtoupper( (string) WC_Log_Levels::get_severity_level( (int) $row->level ) ) . ' ' . $row->message;
			}
			return implode( "\n", $out );
		}
		if ( ! defined( 'WC_LOG_DIR' ) ) {
			return '';
		}
		$files = glob( trailingslashit( WC_LOG_DIR ) . $source . '-*.log' );
		$files = array_values(
			array_filter(
				(array) $files,
				static function ( $file ) use ( $source ) {
					// "wc-ebay-connector-2026-…" but not "wc-ebay-connector-debug-2026-…" when reading the main log.
					return (bool) preg_match( '/^' . preg_quote( $source, '/' ) . '-\d{4}-\d{2}-\d{2}/', basename( $file ) );
				}
			)
		);
		if ( empty( $files ) ) {
			return '';
		}
		usort(
			$files,
			static function ( $a, $b ) {
				return filemtime( $a ) <=> filemtime( $b );
			}
		);
		$collected = array();
		foreach ( array_reverse( $files ) as $file ) {
			$content   = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$collected = array_merge( preg_split( '/\r\n|\n/', rtrim( $content ) ), $collected );
			if ( count( $collected ) >= $lines ) {
				break;
			}
		}
		return implode( "\n", array_slice( $collected, -$lines ) );
	}

	/**
	 * Diagnostic report (plain text, no secrets, personal data masked).
	 *
	 * @return string
	 */
	public static function report() {
		global $wp_version;
		$s      = WCEC_Settings::get();
		$creds  = WCEC_Settings::credentials();
		$status = WCEC_Auth::status();
		$rate   = WCEC_Rates::info();
		$market = WCEC_Settings::marketplace();
		$hpos   = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$date   = static function ( $ts ) {
			return $ts ? gmdate( 'Y-m-d H:i:s', (int) $ts ) . ' UTC' : '-';
		};
		$next   = static function ( $hook ) use ( $date ) {
			$t = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( $hook ) : false;
			return is_int( $t ) ? $date( $t ) : ( true === $t ? 'running' : '-' );
		};

		$lines   = array();
		$lines[] = 'Export to eBay – diagnostic report';
		$lines[] = 'Generated: ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC';
		$lines[] = '';
		$lines[] = '== Environment';
		$lines[] = 'Plugin: ' . WCEC_VERSION;
		$lines[] = 'WordPress: ' . $wp_version . ' | WooCommerce: ' . ( defined( 'WC_VERSION' ) ? WC_VERSION : '?' ) . ' | PHP: ' . PHP_VERSION;
		$lines[] = 'Site language: ' . get_locale() . ' | User language: ' . determine_locale() . ' | Timezone: ' . wp_timezone_string();
		$lines[] = 'Site URL: ' . home_url() . ' | HTTPS: ' . ( is_ssl() || 0 === strpos( home_url(), 'https://' ) ? 'yes' : 'NO' ) . ' | Permalinks: ' . ( get_option( 'permalink_structure' ) ? 'pretty' : 'PLAIN' );
		$lines[] = 'Order storage: ' . ( $hpos ? 'HPOS' : 'posts' ) . ' | Store currency: ' . get_woocommerce_currency() . ' | WP-Cron: ' . ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'disabled (system cron expected)' : 'enabled' );
		$lines[] = 'Extensions: openssl=' . ( function_exists( 'openssl_verify' ) ? 'yes' : 'no' ) . ' sodium=' . ( function_exists( 'sodium_crypto_secretbox' ) ? 'yes' : 'no' ) . ' curl=' . ( function_exists( 'curl_init' ) ? 'yes' : 'no' );
		$lines[] = '';
		$lines[] = '== eBay connection';
		$lines[] = 'Environment: ' . $s['environment'] . ' | Connected: ' . ( $status['connected'] ? 'yes' : 'NO' ) . ' | Since: ' . $date( $status['connected_at'] ) . ' | Authorization expires: ' . $date( $status['refresh_expires_at'] );
		$lines[] = 'App ID: ' . ( '' !== $creds['client_id'] ? substr( $creds['client_id'], 0, 6 ) . '…' : 'MISSING' ) . ' | Cert ID: ' . ( '' !== $creds['client_secret'] ? 'set' : 'MISSING' ) . ' | RuName: ' . ( '' !== $creds['ru_name'] ? 'set' : 'MISSING' );
		$check   = WCEC_Auth::last_check();
		$lines[] = 'Last connection check: ' . ( $check ? $date( $check['time'] ) . ' (' . $check['source'] . ') ' . ( $check['ok'] ? 'OK' : 'FAILED – ' . $check['message'] ) : '-' );
		$limits  = WCEC_Limits::cached();
		$show    = static function ( $value ) {
			return null === $value ? '?' : (string) $value;
		};
		$lines[] = 'Selling limits: ' . ( $limits ? sprintf( '%s/%s items left, %s/%s %s left (read %s)', $show( $limits['qty_left'] ), $show( $limits['qty_limit'] ), $show( $limits['amount_left'] ), $show( $limits['amount_limit'] ), $limits['currency'], $date( $limits['time'] ) ) . ( '' !== $limits['error'] ? ' – ' . $limits['error'] : '' ) : 'not read in the last 15 minutes' );
		$lines[] = 'Callback URL: ' . WCEC_Auth::callback_url();
		$lines[] = 'Account deletion endpoint: ' . WCEC_Account_Deletion::endpoint_url();
		$lines[] = '';
		$lines[] = '== Settings';
		$hidden  = array( 'description_template', 'aspect_mapping' );
		foreach ( $s as $key => $value ) {
			if ( in_array( $key, $hidden, true ) ) {
				$value = strlen( (string) $value ) . ' characters';
			}
			$lines[] = $key . ': ' . ( is_scalar( $value ) ? (string) $value : wp_json_encode( $value ) );
		}
		$lines[] = 'Marketplace: ' . $market['id'] . ' (' . $market['currency'] . ', ' . $market['lang'] . ')';
		$lines[] = 'Config check: ' . ( true === WCEC_Lister::check_config() ? 'OK' : WCEC_Lister::check_config()->get_error_message() );
		$lines[] = '';
		$lines[] = '== Exchange rate';
		$lines[] = 'Source: ' . WCEC_Rates::source_url();
		$lines[] = 'Last ECB rate: ' . $rate['rate'] . ' ' . $rate['from'] . '→' . $rate['to'] . ' of ' . ( $rate['date'] ? $rate['date'] : '-' ) . ' (downloaded ' . $date( $rate['fetched_at'] ) . ')';
		$lines[] = 'Last error: ' . ( $rate['error'] ? $rate['error'] . ' (' . $date( $rate['error_at'] ) . ')' : '-' );
		$lines[] = '';
		$lines[] = '== Scheduled jobs';
		$lines[] = 'Next order import: ' . $next( 'wcec_import_orders' ) . ' | Last import: ' . $date( get_option( WCEC_Orders::LAST_RUN, 0 ) );
		$ierr    = WCEC_Orders::last_error();
		$lines[] = 'Import failing: ' . ( $ierr ? 'since ' . $date( $ierr['since'] ) . ', last attempt ' . $date( $ierr['time'] ) . ' – ' . $ierr['message'] : 'no' );
		$lines[] = 'Next rate update: ' . $next( WCEC_Rates::HOOK );
		if ( function_exists( 'as_get_scheduled_actions' ) ) {
			$pending = as_get_scheduled_actions(
				array(
					'group'    => WCEC_AS_GROUP,
					'status'   => ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 500,
				),
				'ids'
			);
			$failed  = as_get_scheduled_actions(
				array(
					'group'    => WCEC_AS_GROUP,
					'status'   => ActionScheduler_Store::STATUS_FAILED,
					'per_page' => 10,
					'orderby'  => 'date',
					'order'    => 'DESC',
				),
				'ids'
			);
			$lines[] = 'Pending jobs: ' . count( $pending ) . ' | Recent failed jobs: ' . count( $failed );
			foreach ( $failed as $id ) {
				$action = ActionScheduler::store()->fetch_action( $id );
				$logs   = ActionScheduler::logger()->get_logs( $id );
				$last   = $logs ? end( $logs )->get_message() : '';
				$lines[] = '  #' . $id . ' ' . $action->get_hook() . ' ' . wp_json_encode( $action->get_args() ) . ' – ' . $last;
			}
		}
		$lines[] = '';
		$lines[] = '== Products';
		$count   = static function ( $key, $value = null ) {
			$args = array(
				'post_type'        => array( 'product' ),
				'post_status'      => 'any',
				'posts_per_page'   => 1,
				'fields'           => 'ids',
				'meta_key'         => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'suppress_filters' => true,
			);
			if ( null !== $value ) {
				$args['meta_value'] = $value; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			}
			$q = new WP_Query( $args );
			return (int) $q->found_posts;
		};
		$lines[] = 'Live listings: ' . $count( WCEC_Product_Data::META_STATUS, 'active' ) . ' | Ended: ' . $count( WCEC_Product_Data::META_STATUS, 'ended' ) . ' | Products with an error: ' . $count( WCEC_Product_Data::META_ERROR );
		$lines[] = '';
		$lines[] = '== Plugin log (last 60 lines)';
		$lines[] = self::redact_text( self::tail( WCEC_LOG_SOURCE, 60 ) );
		$lines[] = '';
		$lines[] = '== Debug log (last 150 lines)';
		$lines[] = self::redact_text( self::tail( self::SOURCE, 150 ) );
		return implode( "\n", $lines ) . "\n";
	}
}
