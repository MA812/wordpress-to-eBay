<?php
/**
 * Imports eBay orders into WooCommerce and sends shipment tracking back to eBay.
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order import and fulfillment.
 */
class WCEC_Orders {

	const META_ORDER_ID     = '_wcec_ebay_order_id';
	const META_BUYER        = '_wcec_ebay_buyer';
	const META_SALES_RECORD = '_wcec_ebay_sales_record';
	const META_LINE_ITEM    = '_wcec_line_item_id';
	const META_PUSHED       = '_wcec_fulfillment_pushed';
	const META_CARRIER      = '_wcec_tracking_carrier';
	const META_TRACKING     = '_wcec_tracking_number';
	const LAST_RUN          = 'wcec_orders_last_run';
	const LAST_ERROR        = 'wcec_orders_last_error';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wcec_import_orders', array( __CLASS__, 'import' ) );
		add_action( 'wcec_push_fulfillment', array( __CLASS__, 'push_fulfillment' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_completed' ), 20, 1 );

		foreach ( array( 'customer_processing_order', 'customer_completed_order', 'customer_on_hold_order', 'customer_refunded_order', 'customer_invoice', 'customer_note' ) as $email_id ) {
			add_filter( 'woocommerce_email_enabled_' . $email_id, array( __CLASS__, 'maybe_disable_customer_email' ), 20, 2 );
		}
	}

	/**
	 * Is this a WooCommerce order imported from eBay?
	 *
	 * @param WC_Order|mixed $order Order.
	 * @return bool
	 */
	public static function is_ebay_order( $order ) {
		return $order instanceof WC_Order && '' !== (string) $order->get_meta( self::META_ORDER_ID );
	}

	/**
	 * eBay already emails the buyer: don't send WooCommerce customer emails unless asked to.
	 *
	 * @param bool          $enabled Enabled.
	 * @param WC_Order|null $order   Order.
	 * @return bool
	 */
	public static function maybe_disable_customer_email( $enabled, $order = null ) {
		if ( $enabled && self::is_ebay_order( $order ) && ! WCEC_Settings::is_yes( 'orders_customer_emails' ) ) {
			return false;
		}
		return $enabled;
	}

	/**
	 * Find the WooCommerce order of an eBay order.
	 *
	 * @param string $ebay_order_id eBay order id.
	 * @return WC_Order|null
	 */
	public static function find_order( $ebay_order_id ) {
		$ebay_order_id = (string) $ebay_order_id;
		// The eBay order id is stored as transaction id: a native query var in both the
		// legacy (posts) and HPOS order stores.
		$ids = wc_get_orders(
			array(
				'limit'          => 5,
				'return'         => 'ids',
				'type'           => 'shop_order',
				'status'         => array_keys( wc_get_order_statuses() ),
				'transaction_id' => $ebay_order_id,
			)
		);
		// Fallback on the plugin's own meta (the transaction id may have been erased, e.g. by
		// WooCommerce's personal data eraser).
		if ( empty( $ids ) ) {
			$ids = self::ids_by_meta( self::META_ORDER_ID, $ebay_order_id, 5 );
		}
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( $order && (string) $order->get_meta( self::META_ORDER_ID ) === $ebay_order_id ) {
				return $order;
			}
		}
		return null;
	}

	/**
	 * Order ids having a meta value, in both the HPOS and the legacy (posts) order stores.
	 *
	 * @param string $key   Meta key.
	 * @param string $value Meta value.
	 * @param int    $limit Max results.
	 * @return int[]
	 */
	public static function ids_by_meta( $key, $value, $limit = 20 ) {
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		if ( $hpos ) {
			return array_map(
				'intval',
				wc_get_orders(
					array(
						'limit'      => $limit,
						'return'     => 'ids',
						'type'       => 'shop_order',
						'status'     => array_keys( wc_get_order_statuses() ),
						'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
							array(
								'key'   => $key,
								'value' => $value,
							),
						),
					)
				)
			);
		}
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'        => 'shop_order',
					'post_status'      => 'any',
					'posts_per_page'   => $limit,
					'fields'           => 'ids',
					'meta_key'         => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'       => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'suppress_filters' => true,
				)
			)
		);
	}

	/**
	 * Find the product (or variation) sold under an eBay SKU.
	 *
	 * @param string $sku eBay SKU.
	 * @return WC_Product|null
	 */
	public static function find_product( $sku ) {
		$sku = (string) $sku;
		if ( '' === $sku ) {
			return null;
		}
		$posts = get_posts(
			array(
				'post_type'        => array( 'product', 'product_variation' ),
				'post_status'      => 'any',
				'posts_per_page'   => 1,
				'fields'           => 'ids',
				'meta_key'         => WCEC_Product_Data::META_SKU, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => $sku, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'suppress_filters' => true,
			)
		);
		$id = $posts ? (int) $posts[0] : (int) wc_get_product_id_by_sku( $sku );
		if ( ! $id && preg_match( '/^WC-(\d+)$/', $sku, $m ) ) {
			$id = (int) $m[1];
		}
		$product = $id ? wc_get_product( $id ) : null;
		return $product ? $product : null;
	}

	/**
	 * Remember a failed import. The scheduled job cannot report it (Action Scheduler
	 * shows it as complete), so the Sync tab and an admin notice display it instead.
	 *
	 * @param string $message eBay error.
	 */
	private static function record_error( $message ) {
		$prev = get_option( self::LAST_ERROR, array() );
		update_option(
			self::LAST_ERROR,
			array(
				'since'   => ( is_array( $prev ) && ! empty( $prev['since'] ) ) ? (int) $prev['since'] : time(),
				'time'    => time(),
				'message' => wp_html_excerpt( (string) $message, 300, '…' ),
			),
			false
		);
	}

	/**
	 * Current import failure, cleared by the next successful import.
	 *
	 * @return array Empty when the last import worked: ['since' => int, 'time' => int, 'message' => string].
	 */
	public static function last_error() {
		$error = get_option( self::LAST_ERROR, array() );
		if ( ! is_array( $error ) || empty( $error['time'] ) ) {
			return array();
		}
		return array(
			'since'   => isset( $error['since'] ) ? (int) $error['since'] : (int) $error['time'],
			'time'    => (int) $error['time'],
			'message' => isset( $error['message'] ) ? (string) $error['message'] : '',
		);
	}

	/**
	 * Import new and updated eBay orders.
	 *
	 * @param int|null $since Optional Unix time to start from (manual import).
	 * @return array|WP_Error Counters.
	 */
	public static function import( $since = null ) {
		if ( ! WCEC_Auth::is_connected() ) {
			return new WP_Error( 'wcec_not_connected', __( 'The store is not connected to eBay.', 'wc-ebay-connector' ) );
		}
		if ( get_transient( 'wcec_import_lock' ) ) {
			return new WP_Error( 'wcec_locked', __( 'An import is already running.', 'wc-ebay-connector' ) );
		}
		set_transient( 'wcec_import_lock', 1, 10 * MINUTE_IN_SECONDS );

		$started = time();
		if ( null === $since ) {
			$last  = (int) get_option( self::LAST_RUN, 0 );
			$floor = self::orders_since();
			// Re-read the last 15 minutes each time: orders modified during the previous run are not missed.
			$since = $last ? max( $floor, $last - 15 * MINUTE_IN_SECONDS ) : $floor;
		}
		$since = max( (int) $since, time() - 89 * DAY_IN_SECONDS );
		WCEC_Debug::log( 'Order import: orders modified since ' . gmdate( 'Y-m-d H:i:s', $since ) . ' UTC (orders created before ' . gmdate( 'Y-m-d H:i:s', self::orders_since() ) . ' UTC are ignored).' );

		$counts = array(
			'created' => 0,
			'updated' => 0,
			'skipped' => 0,
			'errors'  => 0,
		);
		$offset = 0;
		$limit  = 100;
		$pages  = 0;
		do {
			$result = WCEC_API::get(
				'fulfillment',
				'/order',
				array(
					'filter' => 'lastmodifieddate:[' . gmdate( 'Y-m-d\TH:i:s.000\Z', $since ) . '..]',
					'limit'  => $limit,
					'offset' => $offset,
				)
			);
			if ( is_wp_error( $result ) ) {
				delete_transient( 'wcec_import_lock' );
				self::record_error( $result->get_error_message() );
				return $result;
			}
			$orders = isset( $result['data']['orders'] ) ? (array) $result['data']['orders'] : array();
			foreach ( $orders as $ebay_order ) {
				$outcome = self::upsert( $ebay_order );
				if ( is_wp_error( $outcome ) ) {
					++$counts['errors'];
					/* translators: 1: eBay order id, 2: error message. */
					WCEC_Log::error( sprintf( __( 'eBay order %1$s: %2$s', 'wc-ebay-connector' ), isset( $ebay_order['orderId'] ) ? $ebay_order['orderId'] : '?', $outcome->get_error_message() ) );
				} else {
					++$counts[ $outcome ];
				}
			}
			$total   = isset( $result['data']['total'] ) ? (int) $result['data']['total'] : 0;
			$offset += $limit;
			++$pages;
		} while ( $offset < $total && $pages < 20 );

		update_option( self::LAST_RUN, $started, false );
		delete_option( self::LAST_ERROR );
		delete_transient( 'wcec_import_lock' );

		if ( $counts['created'] || $counts['updated'] || $counts['errors'] ) {
			/* translators: 1: created orders, 2: updated orders, 3: errors. */
			WCEC_Log::info( sprintf( __( 'eBay order import: %1$d created, %2$d updated, %3$d error(s).', 'wc-ebay-connector' ), $counts['created'], $counts['updated'], $counts['errors'] ) );
		}
		return $counts;
	}

	/**
	 * Orders created before this time are never imported.
	 *
	 * @return int
	 */
	public static function orders_since() {
		$since = (string) WCEC_Settings::get( 'orders_since' );
		$time  = '' !== $since ? strtotime( $since . ' 00:00:00 UTC' ) : false;
		if ( ! $time ) {
			$status = WCEC_Auth::status();
			$time   = $status['connected_at'] ? $status['connected_at'] : time();
		}
		return (int) $time;
	}

	/**
	 * Create or update the WooCommerce order of one eBay order.
	 *
	 * @param array $data eBay order.
	 * @return string|WP_Error created|updated|skipped
	 */
	public static function upsert( array $data ) {
		if ( empty( $data['orderId'] ) ) {
			return 'skipped';
		}
		$order = self::find_order( $data['orderId'] );
		if ( $order ) {
			$changed = self::update_status( $order, $data );
			WCEC_Debug::log( sprintf( 'Order %s: already imported as #%d, %s.', $data['orderId'], $order->get_id(), $changed ? 'status updated to ' . $order->get_status() : 'nothing to change' ) );
			return $changed ? 'updated' : 'skipped';
		}

		$created_at = isset( $data['creationDate'] ) ? strtotime( $data['creationDate'] ) : time();
		$payment    = isset( $data['orderPaymentStatus'] ) ? $data['orderPaymentStatus'] : '';
		$cancelled  = isset( $data['cancelStatus']['cancelState'] ) && 'CANCELED' === $data['cancelStatus']['cancelState'];
		if ( $created_at < self::orders_since() || $cancelled || ! in_array( $payment, array( 'PAID', 'PARTIALLY_REFUNDED' ), true ) ) {
			$reason = $created_at < self::orders_since() ? 'created before the import start date' : ( $cancelled ? 'cancelled' : 'payment status ' . $payment );
			WCEC_Debug::log( sprintf( 'Order %s: skipped (%s).', $data['orderId'], $reason ) );
			return 'skipped';
		}
		$result = self::create( $data );
		WCEC_Debug::log( sprintf( 'Order %s: %s', $data['orderId'], is_wp_error( $result ) ? 'creation failed – ' . $result->get_error_message() : 'created as #' . $result->get_id() . ' (' . $result->get_status() . ', total ' . $result->get_total() . ' ' . $result->get_currency() . ').' ) );
		return is_wp_error( $result ) ? $result : 'created';
	}

	/**
	 * Money amount of an eBay Amount object.
	 *
	 * @param mixed $amount Amount.
	 * @return float
	 */
	private static function amount( $amount ) {
		return is_array( $amount ) && isset( $amount['value'] ) ? (float) $amount['value'] : 0.0;
	}

	/**
	 * WooCommerce address array from an eBay contact.
	 *
	 * @param array $contact eBay shipTo / buyerRegistrationAddress.
	 * @return array
	 */
	private static function address( array $contact ) {
		$name  = isset( $contact['fullName'] ) ? trim( $contact['fullName'] ) : '';
		$parts = preg_split( '/\s+/', $name, 2 );
		$addr  = isset( $contact['contactAddress'] ) ? (array) $contact['contactAddress'] : array();
		return array(
			'first_name' => isset( $parts[0] ) ? $parts[0] : '',
			'last_name'  => isset( $parts[1] ) ? $parts[1] : '',
			'company'    => isset( $contact['companyName'] ) ? $contact['companyName'] : '',
			'address_1'  => isset( $addr['addressLine1'] ) ? $addr['addressLine1'] : '',
			'address_2'  => isset( $addr['addressLine2'] ) ? $addr['addressLine2'] : '',
			'city'       => isset( $addr['city'] ) ? $addr['city'] : '',
			'state'      => isset( $addr['stateOrProvince'] ) ? $addr['stateOrProvince'] : '',
			'postcode'   => isset( $addr['postalCode'] ) ? $addr['postalCode'] : '',
			'country'    => isset( $addr['countryCode'] ) ? $addr['countryCode'] : '',
			'phone'      => isset( $contact['primaryPhone']['phoneNumber'] ) ? $contact['primaryPhone']['phoneNumber'] : '',
			'email'      => isset( $contact['email'] ) ? $contact['email'] : '',
		);
	}

	/**
	 * Create a WooCommerce order.
	 *
	 * @param array $data eBay order.
	 * @return WC_Order|WP_Error
	 */
	private static function create( array $data ) {
		$order_id = (string) $data['orderId'];
		$currency = isset( $data['pricingSummary']['total']['currency'] ) ? $data['pricingSummary']['total']['currency'] : WCEC_Settings::marketplace()['currency'];

		$order = wc_create_order(
			array(
				'status'      => 'pending',
				'created_via' => 'ebay',
			)
		);
		if ( is_wp_error( $order ) ) {
			return $order;
		}

		try {
			$order->set_currency( $currency );
			$order->set_prices_include_tax( false );

			// Addresses.
			$ship_to  = isset( $data['fulfillmentStartInstructions'][0]['shippingStep']['shipTo'] ) ? (array) $data['fulfillmentStartInstructions'][0]['shippingStep']['shipTo'] : array();
			$buyer    = isset( $data['buyer']['buyerRegistrationAddress'] ) ? (array) $data['buyer']['buyerRegistrationAddress'] : array();
			$shipping = self::address( $ship_to );
			$billing  = $buyer ? self::address( $buyer ) : $shipping;
			if ( '' === $billing['email'] ) {
				$billing['email'] = $shipping['email'];
			}
			if ( '' === $billing['address_1'] ) {
				$billing = array_merge( $shipping, array_filter( $billing ) );
			}
			$billing['email'] = is_email( $billing['email'] ) ? $billing['email'] : '';
			unset( $shipping['email'] );
			$order->set_address( $billing, 'billing' );
			$order->set_address( $shipping, 'shipping' );

			// Line items.
			$missing = array();
			foreach ( isset( $data['lineItems'] ) ? (array) $data['lineItems'] : array() as $line ) {
				$qty     = max( 1, (int) ( isset( $line['quantity'] ) ? $line['quantity'] : 1 ) );
				$total   = self::amount( isset( $line['lineItemCost'] ) ? $line['lineItemCost'] : null );
				$sku     = isset( $line['sku'] ) ? (string) $line['sku'] : '';
				$product = self::find_product( $sku );
				$item    = new WC_Order_Item_Product();
				if ( $product ) {
					$item->set_product( $product );
				} else {
					$missing[] = $sku ? $sku : ( isset( $line['legacyItemId'] ) ? $line['legacyItemId'] : '?' );
				}
				$item->set_name( isset( $line['title'] ) ? $line['title'] : ( $product ? $product->get_name() : __( 'eBay item', 'wc-ebay-connector' ) ) );
				$item->set_quantity( $qty );
				$item->set_subtotal( $total );
				$item->set_total( $total );
				$item->add_meta_data( self::META_LINE_ITEM, isset( $line['lineItemId'] ) ? (string) $line['lineItemId'] : '', true );
				if ( ! empty( $line['legacyItemId'] ) ) {
					$item->add_meta_data( __( 'eBay item number', 'wc-ebay-connector' ), $line['legacyItemId'], true );
				}
				foreach ( isset( $line['variationAspects'] ) ? (array) $line['variationAspects'] : array() as $aspect ) {
					if ( isset( $aspect['name'], $aspect['value'] ) ) {
						$item->add_meta_data( $aspect['name'], $aspect['value'], true );
					}
				}
				$order->add_item( $item );
			}

			// Shipping.
			$pricing  = isset( $data['pricingSummary'] ) ? (array) $data['pricingSummary'] : array();
			$delivery = self::amount( isset( $pricing['deliveryCost'] ) ? $pricing['deliveryCost'] : null ) + self::amount( isset( $pricing['deliveryDiscount'] ) ? $pricing['deliveryDiscount'] : null );
			$service  = isset( $data['fulfillmentStartInstructions'][0]['shippingStep']['shippingServiceCode'] ) ? $data['fulfillmentStartInstructions'][0]['shippingStep']['shippingServiceCode'] : '';
			$ship     = new WC_Order_Item_Shipping();
			$ship->set_method_title( 'eBay' . ( $service ? ' – ' . $service : '' ) );
			$ship->set_method_id( 'ebay' );
			$ship->set_total( max( 0, $delivery ) );
			$order->add_item( $ship );

			// Item discounts.
			$discount = self::amount( isset( $pricing['priceDiscount'] ) ? $pricing['priceDiscount'] : null );
			if ( $discount < 0 ) {
				self::add_fee( $order, __( 'eBay discount', 'wc-ebay-connector' ), $discount );
			}

			// Meta and payment.
			$created_at = isset( $data['creationDate'] ) ? strtotime( $data['creationDate'] ) : time();
			$order->set_date_created( $created_at );
			$order->set_date_paid( $created_at );
			$order->set_payment_method( 'ebay' );
			$order->set_payment_method_title( 'eBay' );
			$order->set_transaction_id( $order_id );
			if ( ! empty( $data['buyerCheckoutNotes'] ) ) {
				$order->set_customer_note( $data['buyerCheckoutNotes'] );
			}
			$order->update_meta_data( self::META_ORDER_ID, $order_id );
			$order->update_meta_data( self::META_BUYER, isset( $data['buyer']['username'] ) ? $data['buyer']['username'] : '' );
			$order->update_meta_data( self::META_SALES_RECORD, isset( $data['salesRecordReference'] ) ? $data['salesRecordReference'] : '' );
			$order->update_meta_data( '_wcec_ebay_marketplace', isset( $data['lineItems'][0]['listingMarketplaceId'] ) ? $data['lineItems'][0]['listingMarketplaceId'] : WCEC_Settings::marketplace()['id'] );

			$order->calculate_totals( false );

			// Make the WooCommerce total match what eBay reports (seller-collected tax, adjustments...).
			$ebay_total = self::amount( isset( $pricing['total'] ) ? $pricing['total'] : null );
			if ( $ebay_total > 0 && abs( $ebay_total - (float) $order->get_total() ) >= 0.01 ) {
				self::add_fee( $order, __( 'eBay adjustment (taxes/fees)', 'wc-ebay-connector' ), $ebay_total - (float) $order->get_total() );
				$order->calculate_totals( false );
			}

			$fulfilled = isset( $data['orderFulfillmentStatus'] ) && 'FULFILLED' === $data['orderFulfillmentStatus'];
			if ( $fulfilled ) {
				$order->update_meta_data( self::META_PUSHED, 'yes' );
			}
			$order->save();

			$note = sprintf(
				/* translators: 1: eBay order id, 2: buyer username. */
				__( 'Order imported from eBay (no. %1$s, buyer: %2$s).', 'wc-ebay-connector' ),
				$order_id,
				isset( $data['buyer']['username'] ) ? $data['buyer']['username'] : '?'
			);
			if ( $missing ) {
				/* translators: %s: SKUs. */
				$note .= ' ' . sprintf( __( 'Products not found in the store (stock not reduced): %s.', 'wc-ebay-connector' ), implode( ', ', $missing ) );
			}
			$status = $fulfilled ? 'completed' : WCEC_Settings::get( 'orders_status_new' );
			if ( ! in_array( $status, array( 'processing', 'on-hold', 'completed' ), true ) ) {
				$status = 'processing';
			}
			// The status change reduces stock levels, which triggers the eBay stock sync.
			$order->update_status( $status, $note );
		} catch ( Exception $e ) {
			$order->delete( true );
			return new WP_Error( 'wcec_order', $e->getMessage() );
		}

		return $order;
	}

	/**
	 * Add a fee line.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $label  Label.
	 * @param float    $amount Amount (negative for a discount).
	 */
	private static function add_fee( WC_Order $order, $label, $amount ) {
		$fee = new WC_Order_Item_Fee();
		$fee->set_name( $label );
		$fee->set_amount( (string) round( $amount, 2 ) );
		$fee->set_total( (string) round( $amount, 2 ) );
		$fee->set_tax_status( 'none' );
		$order->add_item( $fee );
	}

	/**
	 * Mirror eBay cancellations, refunds and shipments on an existing order.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $data  eBay order.
	 * @return bool Changed?
	 */
	private static function update_status( WC_Order $order, array $data ) {
		$current = $order->get_status();
		if ( isset( $data['cancelStatus']['cancelState'] ) && 'CANCELED' === $data['cancelStatus']['cancelState'] ) {
			if ( ! in_array( $current, array( 'cancelled', 'refunded' ), true ) ) {
				$order->update_status( 'cancelled', __( 'Order cancelled on eBay.', 'wc-ebay-connector' ) );
				return true;
			}
			return false;
		}
		if ( isset( $data['orderPaymentStatus'] ) && 'FULLY_REFUNDED' === $data['orderPaymentStatus'] ) {
			if ( ! in_array( $current, array( 'cancelled', 'refunded' ), true ) ) {
				$order->update_status( 'refunded', __( 'Order refunded on eBay.', 'wc-ebay-connector' ) );
				return true;
			}
			return false;
		}
		if ( isset( $data['orderFulfillmentStatus'] ) && 'FULFILLED' === $data['orderFulfillmentStatus'] && in_array( $current, array( 'processing', 'on-hold', 'pending' ), true ) ) {
			// Shipped from eBay: don't send the shipment back.
			$order->update_meta_data( self::META_PUSHED, 'yes' );
			$order->save();
			$order->update_status( 'completed', __( 'Order marked as shipped on eBay.', 'wc-ebay-connector' ) );
			return true;
		}
		return false;
	}

	/**
	 * Order completed in WooCommerce: send the shipment to eBay (in the background).
	 *
	 * @param int $order_id Order id.
	 */
	public static function on_completed( $order_id ) {
		if ( ! WCEC_Settings::is_yes( 'orders_push_tracking' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! self::is_ebay_order( $order ) || 'yes' === $order->get_meta( self::META_PUSHED ) ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'wcec_push_fulfillment', array( 'order_id' => (int) $order_id ), WCEC_AS_GROUP );
		}
	}

	/**
	 * Tracking info: this plugin's fields, else the WooCommerce Shipment Tracking extensions.
	 *
	 * @param WC_Order $order Order.
	 * @return array{carrier:string,number:string}
	 */
	public static function tracking( WC_Order $order ) {
		$carrier = trim( (string) $order->get_meta( self::META_CARRIER ) );
		$number  = trim( (string) $order->get_meta( self::META_TRACKING ) );
		if ( '' === $number ) {
			$items = $order->get_meta( '_wc_shipment_tracking_items' );
			if ( is_array( $items ) && ! empty( $items ) ) {
				$last    = end( $items );
				$number  = isset( $last['tracking_number'] ) ? trim( (string) $last['tracking_number'] ) : '';
				$carrier = ! empty( $last['custom_tracking_provider'] ) ? $last['custom_tracking_provider'] : ( isset( $last['tracking_provider'] ) ? $last['tracking_provider'] : '' );
			}
		}
		if ( '' !== $number && '' === $carrier ) {
			$carrier = (string) WCEC_Settings::get( 'default_carrier' );
		}
		return array(
			'carrier' => $carrier,
			'number'  => $number,
		);
	}

	/**
	 * Action Scheduler: create the shipping fulfillment on eBay.
	 *
	 * @param int $order_id Order id.
	 * @throws Exception When eBay refuses (job marked failed).
	 */
	public static function push_fulfillment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! self::is_ebay_order( $order ) || 'yes' === $order->get_meta( self::META_PUSHED ) ) {
			return;
		}
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$line_id = (string) $item->get_meta( self::META_LINE_ITEM );
			if ( '' !== $line_id ) {
				$lines[] = array(
					'lineItemId' => $line_id,
					'quantity'   => (int) $item->get_quantity(),
				);
			}
		}
		if ( empty( $lines ) ) {
			return;
		}
		$body     = array(
			'lineItems'   => $lines,
			'shippedDate' => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
		);
		$tracking = self::tracking( $order );
		if ( '' !== $tracking['number'] && '' !== $tracking['carrier'] ) {
			$body['trackingNumber']      = $tracking['number'];
			$body['shippingCarrierCode'] = $tracking['carrier'];
		}

		$result = WCEC_API::request(
			'POST',
			'fulfillment',
			'/order/' . rawurlencode( $order->get_meta( self::META_ORDER_ID ) ) . '/shipping_fulfillment',
			array( 'body' => $body )
		);
		if ( is_wp_error( $result ) ) {
			/* translators: %s: eBay error. */
			$order->add_order_note( sprintf( __( 'eBay: the shipment could not be sent – %s', 'wc-ebay-connector' ), $result->get_error_message() ) );
			throw new Exception( esc_html( $result->get_error_message() ) );
		}

		$order->update_meta_data( self::META_PUSHED, 'yes' );
		$order->save();
		$order->add_order_note(
			isset( $body['trackingNumber'] )
				/* translators: 1: carrier, 2: tracking number. */
				? sprintf( __( 'eBay: order marked as shipped (%1$s %2$s).', 'wc-ebay-connector' ), $tracking['carrier'], $tracking['number'] )
				: __( 'eBay: order marked as shipped (no tracking number).', 'wc-ebay-connector' )
		);
	}
}
