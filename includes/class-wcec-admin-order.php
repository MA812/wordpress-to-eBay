<?php
/**
 * Order screen: eBay box with tracking fields (works with and without HPOS).
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order admin UI.
 */
class WCEC_Admin_Order {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ), 30, 2 );
		// Priority 5: tracking is saved before WooCommerce applies a status change (priority 40).
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'save' ), 5, 1 );
	}

	/**
	 * Add the box on eBay orders only.
	 *
	 * @param string           $screen_id     Screen id / post type.
	 * @param WP_Post|WC_Order $post_or_order Object.
	 */
	public static function add_meta_box( $screen_id, $post_or_order = null ) {
		if ( ! in_array( $screen_id, array( 'shop_order', 'woocommerce_page_wc-orders' ), true ) ) {
			return;
		}
		$order = $post_or_order instanceof WC_Order ? $post_or_order : ( $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : null );
		if ( ! WCEC_Orders::is_ebay_order( $order ) ) {
			return;
		}
		add_meta_box( 'wcec_order', 'eBay', array( __CLASS__, 'render' ), $screen_id, 'side', 'high' );
	}

	/**
	 * Render the box.
	 *
	 * @param WP_Post|WC_Order $post_or_order Object.
	 */
	public static function render( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}
		$ebay_id  = (string) $order->get_meta( WCEC_Orders::META_ORDER_ID );
		$tracking = WCEC_Orders::tracking( $order );
		$pushed   = 'yes' === $order->get_meta( WCEC_Orders::META_PUSHED );
		?>
		<p>
			<?php esc_html_e( 'eBay order:', 'wc-ebay-connector' ); ?>
			<a href="<?php echo esc_url( WCEC_Settings::order_url( $ebay_id ) ); ?>" target="_blank" rel="noopener"><code><?php echo esc_html( $ebay_id ); ?></code> ↗</a><br>
			<?php esc_html_e( 'Buyer:', 'wc-ebay-connector' ); ?> <strong><?php echo esc_html( (string) $order->get_meta( WCEC_Orders::META_BUYER ) ); ?></strong>
		</p>
		<?php if ( $pushed ) : ?>
			<p class="wcec-ok"><?php esc_html_e( 'Shipment reported to eBay.', 'wc-ebay-connector' ); ?></p>
		<?php else : ?>
			<p class="description"><?php esc_html_e( 'Enter the tracking details, then set the order to “Completed”: eBay is notified automatically.', 'wc-ebay-connector' ); ?></p>
		<?php endif; ?>
		<p>
			<label for="wcec_tracking_carrier"><?php esc_html_e( 'Carrier', 'wc-ebay-connector' ); ?></label><br>
			<input type="text" id="wcec_tracking_carrier" name="wcec_tracking_carrier" value="<?php echo esc_attr( $tracking['carrier'] ); ?>" list="wcec-carriers" style="width:100%" <?php disabled( $pushed ); ?>>
			<?php WCEC_Admin_Settings::carrier_datalist(); ?>
		</p>
		<p>
			<label for="wcec_tracking_number"><?php esc_html_e( 'Tracking number', 'wc-ebay-connector' ); ?></label><br>
			<input type="text" id="wcec_tracking_number" name="wcec_tracking_number" value="<?php echo esc_attr( $tracking['number'] ); ?>" style="width:100%" <?php disabled( $pushed ); ?>>
		</p>
		<?php
	}

	/**
	 * Save tracking fields.
	 *
	 * @param int $order_id Order id.
	 */
	public static function save( $order_id ) {
		// Nonce checked by WooCommerce before woocommerce_process_shop_order_meta.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST['wcec_tracking_number'] ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! WCEC_Orders::is_ebay_order( $order ) ) {
			return;
		}
		$order->update_meta_data( WCEC_Orders::META_CARRIER, isset( $_POST['wcec_tracking_carrier'] ) ? sanitize_text_field( wp_unslash( $_POST['wcec_tracking_carrier'] ) ) : '' );
		$order->update_meta_data( WCEC_Orders::META_TRACKING, sanitize_text_field( wp_unslash( $_POST['wcec_tracking_number'] ) ) );
		$order->save_meta_data();
		// phpcs:enable
	}
}
