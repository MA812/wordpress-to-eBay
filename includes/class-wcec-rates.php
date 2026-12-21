<?php
/**
 * Exchange rate from the European Central Bank reference rates (eurofxref-daily.xml).
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Downloads the ECB daily XML file and keeps the store → eBay conversion rate up to date.
 */
class WCEC_Rates {

	const SOURCE_URL = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml';
	const INFO       = 'wcec_rate_info';
	const HOOK       = 'wcec_update_rate';

	/**
	 * eBay prices are recalculated when the rate moves by at least this much (1 %).
	 */
	const RESYNC_THRESHOLD = 0.01;

	/**
	 * A new rate further than this from the previous ECB rate is rejected as suspicious (25 %).
	 */
	const MAX_JUMP = 0.25;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'scheduled_update' ) );
		add_action( 'wcec_resync_prices', array( __CLASS__, 'resync_prices' ) );
	}

	/**
	 * Store and eBay currencies.
	 *
	 * @return array{from:string,to:string}
	 */
	public static function currencies() {
		return array(
			'from' => strtoupper( (string) get_woocommerce_currency() ),
			'to'   => strtoupper( (string) WCEC_Settings::marketplace()['currency'] ),
		);
	}

	/**
	 * Automatic mode selected?
	 *
	 * @return bool
	 */
	public static function is_auto() {
		return 'auto' === WCEC_Settings::get( 'rate_mode' );
	}

	/**
	 * Does the store currency differ from the eBay currency?
	 *
	 * @return bool
	 */
	public static function needed() {
		$c = self::currencies();
		return $c['from'] !== $c['to'];
	}

	/**
	 * Last download result.
	 *
	 * @return array
	 */
	public static function info() {
		return wp_parse_args(
			(array) get_option( self::INFO, array() ),
			array(
				'rate'       => 0,
				'date'       => '',
				'from'       => '',
				'to'         => '',
				'fetched_at' => 0,
				'error'      => '',
				'error_at'   => 0,
			)
		);
	}

	/**
	 * Address of the ECB daily file (filter "wcec_rate_source_url" to use a mirror).
	 *
	 * @return string
	 */
	public static function source_url() {
		return (string) apply_filters( 'wcec_rate_source_url', self::SOURCE_URL );
	}

	/**
	 * Download and parse the ECB file.
	 *
	 * @return array|WP_Error ['date' => 'Y-m-d', 'rates' => [currency => float]]
	 */
	public static function download() {
		$response = wp_remote_get(
			self::source_url(),
			array(
				'timeout' => 20,
				'headers' => array( 'Accept' => 'application/xml, text/xml' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			WCEC_Debug::log( 'GET ' . self::source_url() . ' → ' . $response->get_error_message() );
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		WCEC_Debug::log( sprintf( 'GET %s → HTTP %d (%d bytes)', self::source_url(), $code, strlen( (string) wp_remote_retrieve_body( $response ) ) ) );
		if ( 200 !== $code ) {
			/* translators: %d: HTTP status code. */
			return new WP_Error( 'wcec_rate_http', sprintf( __( 'The ECB server answered with HTTP status %d.', 'wc-ebay-connector' ), $code ) );
		}
		return self::parse( (string) wp_remote_retrieve_body( $response ) );
	}

	/**
	 * Parse eurofxref-daily.xml. Plain regular expressions: no XML extension needed and
	 * no external entity is ever resolved.
	 *
	 * @param string $xml File content.
	 * @return array|WP_Error
	 */
	public static function parse( $xml ) {
		$rates = array();
		$date  = '';
		if ( preg_match_all( '/<Cube\b([^>]*)>/i', $xml, $tags ) ) {
			foreach ( $tags[1] as $attributes ) {
				if ( '' === $date && preg_match( '/\btime\s*=\s*["\'](\d{4}-\d{2}-\d{2})["\']/', $attributes, $m ) ) {
					$date = $m[1];
				}
				if ( preg_match( '/\bcurrency\s*=\s*["\']([A-Z]{3})["\']/', $attributes, $c ) && preg_match( '/\brate\s*=\s*["\']([0-9]+(?:\.[0-9]+)?)["\']/', $attributes, $r ) ) {
					$value = (float) $r[1];
					if ( $value > 0 ) {
						$rates[ $c[1] ] = $value;
					}
				}
			}
		}
		if ( empty( $rates ) || '' === $date ) {
			return new WP_Error( 'wcec_rate_parse', __( 'The ECB file could not be read (unexpected format).', 'wc-ebay-connector' ) );
		}
		$rates['EUR'] = 1.0;
		return array(
			'date'  => $date,
			'rates' => $rates,
		);
	}

	/**
	 * Cross rate: how many units of $to for one unit of $from.
	 *
	 * @param array  $rates Rates against the euro.
	 * @param string $from  Currency code.
	 * @param string $to    Currency code.
	 * @return float|WP_Error
	 */
	public static function cross( array $rates, $from, $to ) {
		foreach ( array( $from, $to ) as $currency ) {
			if ( empty( $rates[ $currency ] ) ) {
				/* translators: %s: currency code. */
				return new WP_Error( 'wcec_rate_currency', sprintf( __( 'The ECB does not publish a rate for %s: enter the rate manually.', 'wc-ebay-connector' ), $currency ) );
			}
		}
		return $rates[ $to ] / $rates[ $from ];
	}

	/**
	 * Download today's rate and (optionally) use it as the price conversion rate.
	 *
	 * @param bool $apply Write it into the "price conversion" setting.
	 * @return array|WP_Error Stored info, with 'resync' => bool.
	 */
	public static function update( $apply = true ) {
		$c = self::currencies();
		if ( $c['from'] === $c['to'] ) {
			return new WP_Error( 'wcec_rate_same', __( 'Your store and eBay use the same currency: no conversion is needed.', 'wc-ebay-connector' ) );
		}

		$data = self::download();
		$rate = is_wp_error( $data ) ? $data : self::cross( $data['rates'], $c['from'], $c['to'] );
		$prev = self::info();
		if ( ! is_wp_error( $rate ) && $prev['rate'] > 0 && $prev['from'] === $c['from'] && $prev['to'] === $c['to'] && abs( $rate / $prev['rate'] - 1 ) > self::MAX_JUMP ) {
			/* translators: 1: new rate, 2: previous rate. */
			$rate = new WP_Error( 'wcec_rate_jump', sprintf( __( 'Rate ignored because it is too far from the previous one (%1$s instead of %2$s).', 'wc-ebay-connector' ), $rate, $prev['rate'] ) );
		}

		if ( is_wp_error( $rate ) ) {
			$prev['error']    = $rate->get_error_message();
			$prev['error_at'] = time();
			update_option( self::INFO, $prev, false );
			/* translators: %s: error message. */
			WCEC_Log::error( sprintf( __( 'ECB exchange rate: %s', 'wc-ebay-connector' ), $rate->get_error_message() ) );
			return $rate;
		}

		$rate = round( $rate, 6 );
		WCEC_Debug::log(
			sprintf( 'ECB %s: %d currencies, %s→%s = %s', $data['date'], count( $data['rates'] ), $c['from'], $c['to'], $rate ),
			array(
				$c['from'] => isset( $data['rates'][ $c['from'] ] ) ? $data['rates'][ $c['from'] ] : null,
				$c['to']   => isset( $data['rates'][ $c['to'] ] ) ? $data['rates'][ $c['to'] ] : null,
			)
		);
		$info = array(
			'rate'       => $rate,
			'date'       => $data['date'],
			'from'       => $c['from'],
			'to'         => $c['to'],
			'fetched_at' => time(),
			'error'      => '',
			'error_at'   => 0,
			'resync'     => false,
		);

		if ( $apply ) {
			$old      = WCEC_Product_Data::to_float( WCEC_Settings::get( 'price_multiplier' ) );
			$new      = round( $rate, 4 );
			$changed  = $old <= 0 || abs( $new / $old - 1 ) >= self::RESYNC_THRESHOLD;
			WCEC_Settings::update( array( 'price_multiplier' => (string) $new ) );
			if ( $changed && $old > 0 && WCEC_Sync::queue_resync( 'rate' ) ) {
				$info['resync'] = true;
			}
		}

		update_option( self::INFO, $info, false );
		/* translators: 1: date, 2: from currency, 3: rate, 4: to currency. */
		WCEC_Log::info( sprintf( __( 'ECB exchange rate of %1$s: 1 %2$s = %3$s %4$s.', 'wc-ebay-connector' ), $data['date'], $c['from'], $rate, $c['to'] ) );
		return $info;
	}

	/**
	 * Daily job.
	 */
	public static function scheduled_update() {
		if ( self::is_auto() && self::needed() ) {
			self::update( true );
		}
	}

	/**
	 * Queue a price and quantity update for every live listing (after a rate change,
	 * or after the price and quantity settings changed).
	 *
	 * @param string $reason rate|settings.
	 */
	public static function resync_prices( $reason = 'rate' ) {
		$ids = WCEC_Sync::live_ids();
		foreach ( $ids as $id ) {
			WCEC_Sync::queue( $id, 'price_qty' );
		}
		if ( $ids ) {
			WCEC_Log::info(
				'settings' === $reason
					/* translators: %d: number of listings. */
					? sprintf( __( 'Price and quantity settings changed: update queued for %d listing(s).', 'wc-ebay-connector' ), count( $ids ) )
					/* translators: %d: number of listings. */
					: sprintf( __( 'New exchange rate: price update queued for %d listing(s).', 'wc-ebay-connector' ), count( $ids ) )
			);
		}
	}

	/**
	 * Next run time: every day at 15:30 UTC, after the ECB publishes (around 16:00 CET).
	 *
	 * @return int
	 */
	public static function next_run_time() {
		$next = strtotime( gmdate( 'Y-m-d' ) . ' 15:30:00 UTC' );
		return $next <= time() ? $next + DAY_IN_SECONDS : $next;
	}

	/**
	 * Create or remove the daily job according to the settings.
	 */
	public static function maybe_schedule() {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return;
		}
		$wanted   = self::is_auto() && self::needed();
		$existing = as_next_scheduled_action( self::HOOK, array(), WCEC_AS_GROUP );
		if ( $wanted && ! $existing ) {
			as_schedule_recurring_action( self::next_run_time(), DAY_IN_SECONDS, self::HOOK, array(), WCEC_AS_GROUP );
		} elseif ( ! $wanted && $existing ) {
			as_unschedule_all_actions( self::HOOK );
		}
	}
}
