<?php
/**
 * Automatic synchronisation: stock and price changes, bulk jobs, product deletion.
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queues eBay updates in Action Scheduler so the admin never waits for eBay.
 */
class WCEC_Sync {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'on_stock_change' ) );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'on_stock_change' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'on_product_update' ), 20, 1 );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'on_product_update' ), 20, 1 );

		add_action( 'wp_trash_post', array( __CLASS__, 'on_trash' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ) );

		add_action( 'wcec_sync_product', array( __CLASS__, 'run_sync' ), 10, 2 );
		add_action( 'wcec_bulk_action', array( __CLASS__, 'run_bulk' ), 10, 2 );
		add_action( 'wcec_end_listing_data', array( __CLASS__, 'run_end_data' ), 10, 2 );
	}

	/**
	 * Parent id of a product or variation.
	 *
	 * @param int $product_id Product id.
	 * @return int
	 */
	private static function main_id( $product_id ) {
		$parent = wp_get_post_parent_id( $product_id );
		return ( $parent && 'product_variation' === get_post_type( $product_id ) ) ? (int) $parent : (int) $product_id;
	}

	/**
	 * Is the product currently listed on eBay?
	 *
	 * @param int $product_id Product id (parent).
	 * @return bool
	 */
	public static function is_listed( $product_id ) {
		return 'active' === get_post_meta( $product_id, WCEC_Product_Data::META_STATUS, true );
	}

	/**
	 * Queue a sync job unless an equivalent one is already pending.
	 *
	 * @param int    $product_id Product id.
	 * @param string $mode       price_qty|full.
	 */
	public static function queue( $product_id, $mode ) {
		$product_id = self::main_id( $product_id );
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! self::is_listed( $product_id ) || ! WCEC_Auth::is_connected() ) {
			return;
		}
		$args = array(
			'product_id' => $product_id,
			'mode'       => $mode,
		);
		if ( as_has_scheduled_action( 'wcec_sync_product', $args, WCEC_AS_GROUP ) ) {
			return;
		}
		// A pending full revision already covers price and quantity.
		if ( 'price_qty' === $mode && as_has_scheduled_action( 'wcec_sync_product', array( 'product_id' => $product_id, 'mode' => 'full' ), WCEC_AS_GROUP ) ) {
			return;
		}
		as_enqueue_async_action( 'wcec_sync_product', $args, WCEC_AS_GROUP );
		WCEC_Debug::log( sprintf( 'Product #%d: %s sync queued.', $product_id, $mode ) );
	}

	/**
	 * Products with a live eBay listing.
	 *
	 * @return int[]
	 */
	public static function live_ids() {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'        => 'product',
					'post_status'      => 'any',
					'posts_per_page'   => -1,
					'fields'           => 'ids',
					'meta_key'         => WCEC_Product_Data::META_STATUS, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'       => 'active', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'suppress_filters' => true,
				)
			)
		);
	}

	/**
	 * Queue a price and quantity update of every live listing, once.
	 *
	 * @param string $reason rate (new exchange rate) or settings (price/quantity settings changed).
	 * @return bool Queued (or already pending).
	 */
	public static function queue_resync( $reason ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return false;
		}
		// Any pending run does the same work: it reads the settings when it runs.
		if ( ! as_has_scheduled_action( 'wcec_resync_prices', null, WCEC_AS_GROUP ) ) {
			as_enqueue_async_action( 'wcec_resync_prices', array( 'reason' => 'settings' === $reason ? 'settings' : 'rate' ), WCEC_AS_GROUP );
		}
		return true;
	}

	/**
	 * Stock changed (manual edit, order, refund, eBay order import...).
	 *
	 * @param WC_Product $product Product or variation.
	 */
	public static function on_stock_change( $product ) {
		if ( $product instanceof WC_Product && WCEC_Settings::is_yes( 'sync_stock_price' ) ) {
			self::queue( $product->get_id(), 'price_qty' );
		}
	}

	/**
	 * Product saved.
	 *
	 * @param int $product_id Product id.
	 */
	public static function on_product_update( $product_id ) {
		// An edited variation gets another chance to join its eBay listing.
		delete_post_meta( $product_id, WCEC_Product_Data::META_SKIPPED );
		if ( WCEC_Settings::is_yes( 'sync_full_on_save' ) ) {
			self::queue( $product_id, 'full' );
		} elseif ( WCEC_Settings::is_yes( 'sync_stock_price' ) ) {
			self::queue( $product_id, 'price_qty' );
		}
	}

	/**
	 * Product moved to the trash: end its listing.
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_trash( $post_id ) {
		if ( 'product' !== get_post_type( $post_id ) || ! WCEC_Settings::is_yes( 'end_on_trash' ) || ! self::is_listed( $post_id ) ) {
			return;
		}
		$product = wc_get_product( $post_id );
		if ( $product ) {
			self::queue_end( $post_id, WCEC_Lister::listing_data( $product ) );
		}
	}

	/**
	 * Product permanently deleted while still listed (e.g. trash bypassed).
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_delete( $post_id ) {
		if ( 'product' !== get_post_type( $post_id ) || ! WCEC_Settings::is_yes( 'end_on_trash' ) || ! self::is_listed( $post_id ) ) {
			return;
		}
		$product = wc_get_product( $post_id );
		if ( $product ) {
			self::queue_end( $post_id, WCEC_Lister::listing_data( $product ) );
		}
	}

	/**
	 * Queue the end of a listing with everything needed to do it later.
	 *
	 * @param int   $post_id Product id.
	 * @param array $data    Listing data.
	 */
	private static function queue_end( $post_id, array $data ) {
		update_post_meta( $post_id, WCEC_Product_Data::META_STATUS, 'ended' );
		delete_post_meta( $post_id, WCEC_Product_Data::META_QTY );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action(
				'wcec_end_listing_data',
				array(
					'product_id' => (int) $post_id,
					'data'       => $data,
				),
				WCEC_AS_GROUP
			);
		}
	}

	/**
	 * Action Scheduler: sync one product.
	 *
	 * @param int    $product_id Product id.
	 * @param string $mode       price_qty|full.
	 */
	public static function run_sync( $product_id, $mode = 'price_qty' ) {
		$result = 'full' === $mode ? WCEC_Lister::revise( $product_id ) : WCEC_Lister::sync_price_quantity( $product_id );
		if ( is_wp_error( $result ) ) {
			// Let Action Scheduler mark the job as failed (visible in Tools > Scheduled Actions).
			throw new Exception( esc_html( $result->get_error_message() ) );
		}
	}

	/**
	 * Action Scheduler: bulk action from the product list.
	 *
	 * @param int    $product_id Product id.
	 * @param string $action     publish|end.
	 */
	public static function run_bulk( $product_id, $action ) {
		$result = 'end' === $action ? WCEC_Lister::end( $product_id ) : WCEC_Lister::publish( $product_id );
		if ( is_wp_error( $result ) ) {
			throw new Exception( esc_html( $result->get_error_message() ) );
		}
	}

	/**
	 * Action Scheduler: end a listing of a trashed/deleted product.
	 *
	 * @param int   $product_id Product id.
	 * @param array $data       Listing data.
	 */
	public static function run_end_data( $product_id, $data ) {
		$result = WCEC_Lister::end_by_data( (array) $data );
		if ( is_wp_error( $result ) ) {
			throw new Exception( esc_html( $result->get_error_message() ) );
		}
		/* translators: %d: product id. */
		WCEC_Log::info( sprintf( __( 'Product #%d deleted: eBay listing ended.', 'wc-ebay-connector' ), $product_id ) );
	}
}
