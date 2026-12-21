<?php
/**
 * eBay monthly selling limits: how many items and how much value the seller can
 * still list, and whether a publication would go over.
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads the limits from eBay (Account API for the totals, Trading API for what is
 * left) and estimates what a publication adds.
 */
class WCEC_Limits {

	/**
	 * How long fetched limits are reused.
	 */
	const TTL = 900;

	/**
	 * Transient key for the current environment and eBay site.
	 *
	 * @return string
	 */
	private static function key() {
		return 'wcec_limits_' . ( WCEC_Settings::is_sandbox() ? 'sandbox' : 'production' ) . '_' . WCEC_Settings::marketplace()['id'];
	}

	/**
	 * Limits fetched in the last 15 minutes, without calling eBay.
	 *
	 * @return array|null
	 */
	public static function cached() {
		$cached = get_transient( self::key() );
		return is_array( $cached ) ? $cached : null;
	}

	/**
	 * Forget the stored limits (after a listing changed on eBay).
	 */
	public static function forget() {
		delete_transient( self::key() );
	}

	/**
	 * Current limits.
	 *
	 * @param bool $refresh Ask eBay even when recent values are stored.
	 * @return array|WP_Error {
	 *     @type int|null   $qty_limit    Items per month (null: not reported).
	 *     @type float|null $amount_limit Value per month.
	 *     @type int|null   $qty_left     Items that can still be listed this month.
	 *     @type float|null $amount_left  Value that can still be listed this month.
	 *     @type string     $currency     Currency of the amounts.
	 *     @type int        $time         When eBay was asked.
	 *     @type string     $error        Partial failure (one of the two calls).
	 * }
	 */
	public static function get( $refresh = false ) {
		if ( ! WCEC_Auth::is_connected() ) {
			return new WP_Error( 'wcec_not_connected', __( 'The store is not connected to eBay.', 'wc-ebay-connector' ) );
		}
		if ( ! $refresh ) {
			$cached = self::cached();
			if ( null !== $cached ) {
				return $cached;
			}
		}

		$out    = array(
			'qty_limit'    => null,
			'amount_limit' => null,
			'qty_left'     => null,
			'amount_left'  => null,
			'currency'     => '',
			'time'         => time(),
			'error'        => '',
		);
		$errors = array();

		$privilege = WCEC_API::get( 'account', '/privilege' );
		if ( is_wp_error( $privilege ) ) {
			$errors[] = $privilege->get_error_message();
		} else {
			$limit = isset( $privilege['data']['sellingLimit'] ) ? (array) $privilege['data']['sellingLimit'] : array();
			if ( isset( $limit['quantity'] ) && '' !== (string) $limit['quantity'] ) {
				$out['qty_limit'] = (int) $limit['quantity'];
			}
			if ( isset( $limit['amount']['value'] ) && '' !== (string) $limit['amount']['value'] ) {
				$out['amount_limit'] = (float) $limit['amount']['value'];
				$out['currency']     = isset( $limit['amount']['currency'] ) ? (string) $limit['amount']['currency'] : '';
			}
		}

		$selling = WCEC_API::trading( 'GetMyeBaySelling', '<SellingSummary><Include>true</Include></SellingSummary>' );
		if ( is_wp_error( $selling ) ) {
			$errors[] = $selling->get_error_message();
		} elseif ( isset( $selling->Summary ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$summary = $selling->Summary; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			if ( isset( $summary->QuantityLimitRemaining ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$out['qty_left'] = max( 0, (int) $summary->QuantityLimitRemaining ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			}
			if ( isset( $summary->AmountLimitRemaining ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$out['amount_left'] = max( 0.0, (float) $summary->AmountLimitRemaining ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				if ( '' === $out['currency'] ) {
					$out['currency'] = (string) $summary->AmountLimitRemaining['currencyID']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				}
			}
		}

		if ( 2 === count( $errors ) ) {
			return new WP_Error( 'wcec_limits', implode( ' | ', array_unique( $errors ) ) );
		}
		if ( '' === $out['currency'] ) {
			$out['currency'] = WCEC_Settings::marketplace()['currency'];
		}
		$out['error'] = implode( ' | ', $errors );
		set_transient( self::key(), $out, self::TTL );
		return $out;
	}

	/**
	 * Does eBay report any limit at all?
	 *
	 * @param array $limits Output of get().
	 * @return bool
	 */
	public static function has_limit( array $limits ) {
		return null !== $limits['qty_left'] || null !== $limits['amount_left'] || null !== $limits['qty_limit'] || null !== $limits['amount_limit'];
	}

	/**
	 * Amount with its currency, in the admin's number format.
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency code.
	 * @return string
	 */
	public static function money( $amount, $currency ) {
		return number_format_i18n( (float) $amount, 2 ) . ' ' . $currency;
	}

	/**
	 * One sentence describing what is left this month.
	 *
	 * @param array $limits Output of get().
	 * @return string
	 */
	public static function describe( array $limits ) {
		if ( ! self::has_limit( $limits ) ) {
			return __( 'eBay reports no monthly selling limit for this account.', 'wc-ebay-connector' );
		}
		$and = ' ' . __( 'and', 'wc-ebay-connector' ) . ' ';
		if ( null === $limits['qty_left'] && null === $limits['amount_left'] ) {
			// Totals known, remaining unknown (Trading API unavailable).
			$totals = array();
			if ( null !== $limits['qty_limit'] ) {
				/* translators: %s: number of items. */
				$totals[] = sprintf( _n( '%s item', '%s items', (int) $limits['qty_limit'], 'wc-ebay-connector' ), number_format_i18n( $limits['qty_limit'] ) );
			}
			if ( null !== $limits['amount_limit'] ) {
				$totals[] = self::money( $limits['amount_limit'], $limits['currency'] );
			}
			/* translators: %s: monthly limit, e.g. "100 items and 3,000.00 EUR". */
			return sprintf( __( 'Your monthly selling limit on eBay is %s; what is left this month could not be read.', 'wc-ebay-connector' ), implode( $and, $totals ) );
		}
		$parts = array();
		if ( null !== $limits['qty_left'] ) {
			$parts[] = null !== $limits['qty_limit']
				/* translators: 1: items left, 2: monthly item limit. */
				? sprintf( _n( '%1$s item out of %2$s', '%1$s items out of %2$s', (int) $limits['qty_left'], 'wc-ebay-connector' ), number_format_i18n( $limits['qty_left'] ), number_format_i18n( $limits['qty_limit'] ) )
				/* translators: %s: items left. */
				: sprintf( _n( '%s item', '%s items', (int) $limits['qty_left'], 'wc-ebay-connector' ), number_format_i18n( $limits['qty_left'] ) );
		}
		if ( null !== $limits['amount_left'] ) {
			$parts[] = null !== $limits['amount_limit']
				/* translators: 1: value left, 2: monthly value limit. */
				? sprintf( __( '%1$s out of %2$s', 'wc-ebay-connector' ), self::money( $limits['amount_left'], $limits['currency'] ), self::money( $limits['amount_limit'], $limits['currency'] ) )
				: self::money( $limits['amount_left'], $limits['currency'] );
		}
		/* translators: %s: what is left, e.g. "17 items out of 100 and 158.73 EUR out of 3,000.00 EUR". */
		return sprintf( __( 'You can still list %s on eBay this month.', 'wc-ebay-connector' ), implode( $and, $parts ) );
	}

	/**
	 * Items of a product that end up on its eBay listing: the product itself, or the
	 * published variations that have a price.
	 *
	 * @param WC_Product $product Simple or variable product.
	 * @return WC_Product[]
	 */
	private static function listed_items( WC_Product $product ) {
		if ( ! $product->is_type( 'variable' ) ) {
			return array( $product );
		}
		$items = array();
		foreach ( $product->get_children() as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( $variation && 'publish' === $variation->get_status() && '' !== WCEC_Product_Data::price( $variation ) ) {
				$items[] = $variation;
			}
		}
		return $items;
	}

	/**
	 * Quantity a product's listing has on eBay once sent.
	 *
	 * @param WC_Product $product Simple or variable product.
	 * @return int
	 */
	public static function listing_quantity( WC_Product $product ) {
		$total = 0;
		foreach ( self::listed_items( $product ) as $item ) {
			$total += WCEC_Product_Data::quantity( $item );
		}
		return $total;
	}

	/**
	 * What sending these products to eBay adds to the month's listed items and value.
	 * A new listing counts in full; a live listing counts only the units added since
	 * it was last sent.
	 *
	 * @param int[] $ids Product ids.
	 * @return array{qty:int,amount:float}
	 */
	public static function need( array $ids ) {
		$qty    = 0;
		$amount = 0.0;
		foreach ( array_unique( array_map( 'absint', $ids ) ) as $id ) {
			$product = wc_get_product( $id );
			if ( $product && $product->is_type( 'variation' ) ) {
				$product = wc_get_product( $product->get_parent_id() );
			}
			if ( ! $product || ! ( $product->is_type( 'simple' ) || $product->is_type( 'variable' ) ) ) {
				continue;
			}
			$target = 0;
			$value  = 0.0;
			foreach ( self::listed_items( $product ) as $item ) {
				$q       = WCEC_Product_Data::quantity( $item );
				$target += $q;
				$value  += $q * WCEC_Product_Data::to_float( WCEC_Product_Data::price( $item ) );
			}
			$pid  = $product->get_id();
			$live = 'active' === get_post_meta( $pid, WCEC_Product_Data::META_STATUS, true );
			if ( $live ) {
				// Listings sent before 1.4.0 have no stored quantity: assume unchanged.
				$before = metadata_exists( 'post', $pid, WCEC_Product_Data::META_QTY ) ? (int) get_post_meta( $pid, WCEC_Product_Data::META_QTY, true ) : $target;
			} else {
				$before = 0;
			}
			$added = max( 0, $target - $before );
			if ( $added > 0 && $target > 0 ) {
				$qty    += $added;
				$amount += $value * $added / $target;
			}
		}
		return array(
			'qty'    => $qty,
			'amount' => round( $amount, 2 ),
		);
	}

	/**
	 * Would sending these products go over what is left this month?
	 *
	 * @param int[] $ids     Product ids.
	 * @param bool  $refresh Ask eBay instead of using values from the last 15 minutes.
	 * @return string Warning to show, '' when fine or unknown.
	 */
	public static function warning( array $ids, $refresh = false ) {
		$need = self::need( $ids );
		if ( $need['qty'] < 1 ) {
			return '';
		}
		$limits = self::get( $refresh );
		if ( is_wp_error( $limits ) ) {
			return '';
		}
		$over_qty    = null !== $limits['qty_left'] && $need['qty'] > $limits['qty_left'];
		$over_amount = null !== $limits['amount_left'] && $need['amount'] > $limits['amount_left'];
		if ( ! $over_qty && ! $over_amount ) {
			return '';
		}
		$left = array();
		if ( null !== $limits['qty_left'] ) {
			/* translators: %s: number of items. */
			$left[] = sprintf( _n( '%s item', '%s items', (int) $limits['qty_left'], 'wc-ebay-connector' ), number_format_i18n( $limits['qty_left'] ) );
		}
		if ( null !== $limits['amount_left'] ) {
			$left[] = self::money( $limits['amount_left'], $limits['currency'] );
		}
		return sprintf(
			/* translators: 1: number of items, 2: their value, 3: what is left this month. */
			_n(
				'This adds %1$s item (%2$s) to your eBay listings, but your selling limit only allows %3$s more this month. eBay will refuse what goes over: lower the “Maximum quantity shown” (Export to eBay > Listings) or ask eBay for higher selling limits (My eBay > Selling > Overview).',
				'This adds %1$s items (%2$s) to your eBay listings, but your selling limit only allows %3$s more this month. eBay will refuse what goes over: lower the “Maximum quantity shown” (Export to eBay > Listings) or ask eBay for higher selling limits (My eBay > Selling > Overview).',
				$need['qty'],
				'wc-ebay-connector'
			),
			number_format_i18n( $need['qty'] ),
			self::money( $need['amount'], $limits['currency'] ),
			implode( ' ' . __( 'and', 'wc-ebay-connector' ) . ' ', $left )
		);
	}
}
