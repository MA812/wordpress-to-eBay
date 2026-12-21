<?php
/**
 * Product screens: "eBay" data tab, listing box, list column, bulk actions, category mapping.
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Product admin UI.
 */
class WCEC_Admin_Product {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'add_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'render_panel' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_panel' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( __CLASS__, 'render_variation_fields' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'save_variation_fields' ), 10, 2 );
		add_action( 'add_meta_boxes_product', array( __CLASS__, 'add_meta_box' ) );

		add_filter( 'manage_edit-product_columns', array( __CLASS__, 'add_column' ), 20 );
		add_action( 'manage_product_posts_custom_column', array( __CLASS__, 'render_column' ), 10, 2 );
		add_filter( 'bulk_actions-edit-product', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-product', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'bulk_notice' ) );
		add_action( 'admin_post_wcec_bulk_anyway', array( __CLASS__, 'handle_bulk_anyway' ) );

		add_action( 'product_cat_add_form_fields', array( __CLASS__, 'term_add_field' ) );
		add_action( 'product_cat_edit_form_fields', array( __CLASS__, 'term_edit_field' ) );
		add_action( 'created_product_cat', array( __CLASS__, 'term_save' ) );
		add_action( 'edited_product_cat', array( __CLASS__, 'term_save' ) );
	}

	/**
	 * "eBay" tab in the product data box.
	 *
	 * @param array $tabs Tabs.
	 * @return array
	 */
	public static function add_tab( $tabs ) {
		$tabs['wcec_ebay'] = array(
			'label'    => 'eBay',
			'target'   => 'wcec_ebay_data',
			'class'    => array( 'show_if_simple', 'show_if_variable' ),
			'priority' => 75,
		);
		return $tabs;
	}

	/**
	 * Panel content.
	 */
	public static function render_panel() {
		global $post;
		$id       = $post->ID;
		$product  = wc_get_product( $id );
		$aspects  = get_post_meta( $id, WCEC_Product_Data::META_ASPECTS, true );
		$aspects  = is_array( $aspects ) ? $aspects : array();
		$computed = $product && $product->is_type( 'simple' ) ? WCEC_Product_Data::price( $product ) : '';
		$market   = WCEC_Settings::marketplace();
		$fallback = $product ? WCEC_Product_Data::category( $product ) : '';
		$title    = (string) get_post_meta( $id, WCEC_Product_Data::META_TITLE, true );
		?>
		<div id="wcec_ebay_data" class="panel woocommerce_options_panel hidden wcec-panel">
			<div class="options_group">
				<p class="form-field">
					<label for="wcec_title"><?php esc_html_e( 'eBay title (in English)', 'wc-ebay-connector' ); ?></label>
					<input type="text" class="short wcec-count" id="wcec_title" name="wcec_title" maxlength="80" value="<?php echo esc_attr( $title ); ?>" placeholder="<?php echo esc_attr( $product ? WCEC_Product_Data::plain( $product->get_name(), 80 ) : '' ); ?>" data-max="80">
					<span class="wcec-counter"></span>
					<?php echo wc_help_tip( __( '80 characters max. Use the words buyers type: brand, model, product type, size, colour. Empty = product name.', 'wc-ebay-connector' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</p>
				<p class="form-field wcec-wide">
					<label for="wcec_description"><?php esc_html_e( 'eBay description (in English)', 'wc-ebay-connector' ); ?></label>
					<textarea id="wcec_description" name="wcec_description" rows="8" placeholder="<?php esc_attr_e( 'Empty = product description. HTML allowed. Inserted into the template in place of {description}.', 'wc-ebay-connector' ); ?>"><?php echo esc_textarea( (string) get_post_meta( $id, WCEC_Product_Data::META_DESCRIPTION, true ) ); ?></textarea>
				</p>
			</div>
			<div class="options_group">
				<p class="form-field">
					<label for="wcec_category_id"><?php esc_html_e( 'eBay category', 'wc-ebay-connector' ); ?></label>
					<input type="text" class="short" id="wcec_category_id" name="wcec_category_id" value="<?php echo esc_attr( (string) get_post_meta( $id, WCEC_Product_Data::META_CATEGORY, true ) ); ?>" placeholder="<?php echo esc_attr( $fallback ? sprintf( /* translators: %s: category id. */ __( 'default: %s', 'wc-ebay-connector' ), $fallback ) : __( 'category no.', 'wc-ebay-connector' ) ); ?>">
					<button type="button" class="button wcec-suggest"><?php esc_html_e( 'Suggest', 'wc-ebay-connector' ); ?></button>
				</p>
				<div class="wcec-suggestions"></div>
				<p class="form-field">
					<label for="wcec_condition"><?php esc_html_e( 'Condition', 'wc-ebay-connector' ); ?></label>
					<select id="wcec_condition" name="wcec_condition">
						<option value=""><?php echo esc_html( sprintf( /* translators: %s: condition. */ __( 'Default (%s)', 'wc-ebay-connector' ), WCEC_Settings::conditions()[ WCEC_Settings::get( 'default_condition' ) ] ?? WCEC_Settings::get( 'default_condition' ) ) ); ?></option>
						<?php foreach ( WCEC_Settings::conditions() as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( get_post_meta( $id, WCEC_Product_Data::META_CONDITION, true ), $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<p class="form-field show_if_simple">
					<label for="wcec_price">
						<?php
						/* translators: %s: currency code. */
						echo esc_html( sprintf( __( 'eBay price (%s)', 'wc-ebay-connector' ), $market['currency'] ) );
						?>
					</label>
					<input type="text" class="short wc_input_price" id="wcec_price" name="wcec_price" value="<?php echo esc_attr( (string) get_post_meta( $id, WCEC_Product_Data::META_PRICE, true ) ); ?>" placeholder="<?php echo esc_attr( $computed ? sprintf( /* translators: %s: price. */ __( 'calculated: %s', 'wc-ebay-connector' ), $computed ) : '' ); ?>">
					<?php echo wc_help_tip( __( 'Empty = WooCommerce price converted with the rate and markup from the settings. For a variable product, the eBay price is set on each variation.', 'wc-ebay-connector' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</p>
			</div>
			<div class="options_group wcec-aspects-group">
				<p class="form-field">
					<label><?php esc_html_e( 'Item specifics', 'wc-ebay-connector' ); ?></label>
					<button type="button" class="button wcec-load-aspects"><?php esc_html_e( 'Load the ones the category asks for', 'wc-ebay-connector' ); ?></button>
					<button type="button" class="button-link wcec-add-aspect"><?php esc_html_e( '+ Add', 'wc-ebay-connector' ); ?></button>
				</p>
				<div class="wcec-aspects-help">
					<?php esc_html_e( 'Visible WooCommerce attributes are sent automatically; add what is missing here (Brand, MPN, Type…), in English. Several values: separate them with “|”.', 'wc-ebay-connector' ); ?>
				</div>
				<table class="wcec-aspects">
					<tbody>
					<?php foreach ( $aspects as $name => $value ) : ?>
						<tr>
							<td><input type="text" name="wcec_aspect_name[]" value="<?php echo esc_attr( $name ); ?>" placeholder="Brand"></td>
							<td><input type="text" name="wcec_aspect_value[]" value="<?php echo esc_attr( $value ); ?>" placeholder="Unbranded"></td>
							<td><button type="button" class="button-link wcec-remove-aspect" aria-label="<?php esc_attr_e( 'Remove', 'wc-ebay-connector' ); ?>">×</button></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</div>
		<?php
	}

	/**
	 * Save the panel.
	 *
	 * @param int $post_id Product id.
	 */
	public static function save_panel( $post_id ) {
		// Nonce verified by WooCommerce (woocommerce_meta_nonce) before this hook runs.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST['wcec_title'] ) ) {
			return;
		}
		$title = sanitize_text_field( wp_unslash( $_POST['wcec_title'] ) );
		update_post_meta( $post_id, WCEC_Product_Data::META_TITLE, mb_substr( $title, 0, 80 ) );
		update_post_meta( $post_id, WCEC_Product_Data::META_DESCRIPTION, isset( $_POST['wcec_description'] ) ? wp_kses_post( wp_unslash( $_POST['wcec_description'] ) ) : '' );
		update_post_meta( $post_id, WCEC_Product_Data::META_CATEGORY, isset( $_POST['wcec_category_id'] ) ? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['wcec_category_id'] ) ) ) : '' );
		$condition = isset( $_POST['wcec_condition'] ) ? sanitize_text_field( wp_unslash( $_POST['wcec_condition'] ) ) : '';
		update_post_meta( $post_id, WCEC_Product_Data::META_CONDITION, array_key_exists( $condition, WCEC_Settings::conditions() ) ? $condition : '' );
		$price = isset( $_POST['wcec_price'] ) ? sanitize_text_field( wp_unslash( $_POST['wcec_price'] ) ) : '';
		update_post_meta( $post_id, WCEC_Product_Data::META_PRICE, WCEC_Product_Data::to_float( $price ) > 0 ? (string) WCEC_Product_Data::to_float( $price ) : '' );

		$names   = isset( $_POST['wcec_aspect_name'] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['wcec_aspect_name'] ) ) : array();
		$values  = isset( $_POST['wcec_aspect_value'] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['wcec_aspect_value'] ) ) : array();
		$aspects = array();
		foreach ( $names as $i => $name ) {
			$name  = trim( $name );
			$value = isset( $values[ $i ] ) ? trim( $values[ $i ] ) : '';
			if ( '' !== $name && '' !== $value ) {
				$aspects[ mb_substr( $name, 0, 40 ) ] = $value;
			}
		}
		update_post_meta( $post_id, WCEC_Product_Data::META_ASPECTS, $aspects );
		// phpcs:enable
	}

	/**
	 * eBay price field on each variation.
	 *
	 * @param int     $loop           Index.
	 * @param array   $variation_data Data.
	 * @param WP_Post $variation      Variation post.
	 */
	public static function render_variation_fields( $loop, $variation_data, $variation ) {
		$product  = wc_get_product( $variation->ID );
		$computed = $product ? WCEC_Product_Data::price( $product ) : '';
		woocommerce_wp_text_input(
			array(
				'id'            => 'wcec_variation_price_' . $loop,
				'name'          => 'wcec_variation_price[' . $loop . ']',
				/* translators: %s: currency. */
				'label'         => sprintf( __( 'eBay price (%s)', 'wc-ebay-connector' ), WCEC_Settings::marketplace()['currency'] ),
				'value'         => (string) get_post_meta( $variation->ID, WCEC_Product_Data::META_PRICE, true ),
				/* translators: %s: price. */
				'placeholder'   => $computed ? sprintf( __( 'calculated: %s', 'wc-ebay-connector' ), $computed ) : '',
				'wrapper_class' => 'form-row form-row-first',
				'data_type'     => 'price',
			)
		);
	}

	/**
	 * Save a variation's eBay price.
	 *
	 * @param int $variation_id Variation id.
	 * @param int $loop         Index.
	 */
	public static function save_variation_fields( $variation_id, $loop ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checks the nonce of the variations AJAX save.
		$raw   = isset( $_POST['wcec_variation_price'][ $loop ] ) ? sanitize_text_field( wp_unslash( $_POST['wcec_variation_price'][ $loop ] ) ) : '';
		$price = WCEC_Product_Data::to_float( $raw );
		update_post_meta( $variation_id, WCEC_Product_Data::META_PRICE, $price > 0 ? (string) $price : '' );
	}

	/**
	 * Listing status box in the sidebar.
	 */
	public static function add_meta_box() {
		add_meta_box( 'wcec_listing', 'eBay', array( __CLASS__, 'render_meta_box' ), 'product', 'side', 'high' );
	}

	/**
	 * Human-readable status of a product.
	 *
	 * @param int $id Product id.
	 * @return array{key:string,label:string,url:string,error:string}
	 */
	public static function status( $id ) {
		$status = (string) get_post_meta( $id, WCEC_Product_Data::META_STATUS, true );
		$error  = get_post_meta( $id, WCEC_Product_Data::META_ERROR, true );
		$labels = array(
			'active' => __( 'Live', 'wc-ebay-connector' ),
			'ended'  => __( 'Ended', 'wc-ebay-connector' ),
		);
		return array(
			'key'   => '' !== $status ? $status : 'none',
			'label' => isset( $labels[ $status ] ) ? $labels[ $status ] : __( 'Not on eBay', 'wc-ebay-connector' ),
			'url'   => 'active' === $status ? WCEC_Settings::listing_url( (string) get_post_meta( $id, WCEC_Product_Data::META_LISTING_ID, true ) ) : '',
			'error' => is_array( $error ) && ! empty( $error['message'] ) ? (string) $error['message'] : '',
		);
	}

	/**
	 * Render the sidebar box.
	 *
	 * @param WP_Post $post Product post.
	 */
	public static function render_meta_box( $post ) {
		$st   = self::status( $post->ID );
		$last = (int) get_post_meta( $post->ID, WCEC_Product_Data::META_LAST_SYNC, true );
		echo '<div class="wcec-box" data-product="' . esc_attr( $post->ID ) . '">';
		echo '<p><span class="wcec-badge wcec-badge-' . esc_attr( $st['key'] ) . '">' . esc_html( $st['label'] ) . '</span>';
		if ( $st['url'] ) {
			echo ' <a href="' . esc_url( $st['url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'View on eBay', 'wc-ebay-connector' ) . ' ↗</a>';
		}
		echo '</p>';
		if ( $last ) {
			/* translators: %s: date. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Last sent: %s', 'wc-ebay-connector' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last ) ) ) . '</p>';
		}
		if ( $st['error'] ) {
			echo '<div class="wcec-error"><strong>' . esc_html__( 'Last error:', 'wc-ebay-connector' ) . '</strong> ' . esc_html( $st['error'] ) . '</div>';
		}
		if ( 'publish' !== $post->post_status ) {
			echo '<p class="description">' . esc_html__( 'Publish the product in WooCommerce before listing it on eBay.', 'wc-ebay-connector' ) . '</p>';
		} else {
			$label = 'active' === $st['key'] ? __( 'Update on eBay', 'wc-ebay-connector' ) : ( 'ended' === $st['key'] ? __( 'Relist', 'wc-ebay-connector' ) : __( 'Publish on eBay', 'wc-ebay-connector' ) );
			echo '<p><button type="button" class="button button-primary wcec-action" data-do="publish">' . esc_html( $label ) . '</button> ';
			if ( 'active' === $st['key'] ) {
				echo '<button type="button" class="button-link button-link-delete wcec-action" data-do="end">' . esc_html__( 'End listing', 'wc-ebay-connector' ) . '</button>';
			}
			echo '</p><p class="description">' . esc_html__( 'Save your changes before sending.', 'wc-ebay-connector' ) . '</p>';
			$warning = WCEC_Auth::is_connected() ? WCEC_Limits::warning( array( $post->ID ) ) : '';
			if ( '' !== $warning ) {
				echo '<div class="wcec-error wcec-limit-warning">' . esc_html( $warning ) . '</div>';
			}
		}
		echo '<div class="wcec-result"></div></div>';
	}

	/**
	 * Column in the product list.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function add_column( $columns ) {
		$new = array();
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'price' === $key ) {
				$new['wcec'] = 'eBay';
			}
		}
		if ( ! isset( $new['wcec'] ) ) {
			$new['wcec'] = 'eBay';
		}
		return $new;
	}

	/**
	 * Column content.
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Product id.
	 */
	public static function render_column( $column, $post_id ) {
		if ( 'wcec' !== $column ) {
			return;
		}
		$st = self::status( $post_id );
		if ( 'none' === $st['key'] && ! $st['error'] ) {
			echo '<span class="na">–</span>';
			return;
		}
		$badge = '<span class="wcec-badge wcec-badge-' . esc_attr( $st['key'] ) . '">' . esc_html( $st['label'] ) . '</span>';
		echo $st['url'] ? '<a href="' . esc_url( $st['url'] ) . '" target="_blank" rel="noopener">' . $badge . '</a>' : $badge; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( $st['error'] ) {
			echo ' <span class="wcec-badge wcec-badge-error" title="' . esc_attr( $st['error'] ) . '">' . esc_html__( 'Error', 'wc-ebay-connector' ) . '</span>';
		}
	}

	/**
	 * Bulk actions.
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ) {
		$actions['wcec_publish'] = __( 'Publish / update on eBay', 'wc-ebay-connector' );
		$actions['wcec_end']     = __( 'End eBay listing', 'wc-ebay-connector' );
		return $actions;
	}

	/**
	 * Queue the bulk action.
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Action.
	 * @param int[]  $ids      Product ids.
	 * @return string
	 */
	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( ! in_array( $action, array( 'wcec_publish', 'wcec_end' ), true ) || ! current_user_can( 'edit_products' ) ) {
			return $redirect;
		}
		$config = WCEC_Lister::check_config();
		if ( is_wp_error( $config ) ) {
			WCEC_Notices::add( $config->get_error_message(), 'error' );
			return $redirect;
		}
		$ids = array_values( array_filter( array_map( 'absint', (array) $ids ) ) );

		// Going over the monthly selling limit: ask before sending anything.
		if ( 'wcec_publish' === $action ) {
			$warning = WCEC_Limits::warning( $ids, true );
			if ( '' !== $warning ) {
				$token = wp_generate_password( 16, false );
				set_transient(
					'wcec_bulk_pending_' . get_current_user_id(),
					array(
						'token'   => $token,
						'ids'     => $ids,
						'warning' => $warning,
					),
					HOUR_IN_SECONDS
				);
				return add_query_arg( 'wcec_limit', $token, remove_query_arg( 'wcec_queued', $redirect ) );
			}
		}

		return add_query_arg( 'wcec_queued', self::enqueue_bulk( 'wcec_end' === $action ? 'end' : 'publish', $ids ), $redirect );
	}

	/**
	 * Queue one background job per product.
	 *
	 * @param string $action publish|end.
	 * @param int[]  $ids    Product ids.
	 * @return int Number of jobs.
	 */
	private static function enqueue_bulk( $action, array $ids ) {
		$count = 0;
		foreach ( $ids as $id ) {
			if ( 'end' === $action && 'active' !== get_post_meta( $id, WCEC_Product_Data::META_STATUS, true ) ) {
				continue;
			}
			as_enqueue_async_action(
				'wcec_bulk_action',
				array(
					'product_id' => (int) $id,
					'action'     => $action,
				),
				WCEC_AS_GROUP
			);
			++$count;
		}
		return $count;
	}

	/**
	 * "Publish anyway" after a selling limit warning.
	 */
	public static function handle_bulk_anyway() {
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_die( esc_html__( 'Access denied.', 'wc-ebay-connector' ), 403 );
		}
		check_admin_referer( 'wcec_bulk_anyway' );
		$key     = 'wcec_bulk_pending_' . get_current_user_id();
		$pending = get_transient( $key );
		$token   = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
		$back    = admin_url( 'edit.php?post_type=product' );
		if ( ! is_array( $pending ) || ! hash_equals( (string) $pending['token'], $token ) ) {
			WCEC_Notices::add( __( 'This request has expired: select the products and apply the bulk action again.', 'wc-ebay-connector' ), 'error' );
			wp_safe_redirect( $back );
			exit;
		}
		delete_transient( $key );
		wp_safe_redirect( add_query_arg( 'wcec_queued', self::enqueue_bulk( 'publish', array_map( 'absint', (array) $pending['ids'] ) ), $back ) );
		exit;
	}

	/**
	 * Notice after a bulk action.
	 */
	public static function bulk_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display only.
		if ( isset( $_GET['wcec_limit'] ) ) {
			$token   = sanitize_text_field( wp_unslash( $_GET['wcec_limit'] ) );
			$pending = get_transient( 'wcec_bulk_pending_' . get_current_user_id() );
			if ( is_array( $pending ) && hash_equals( (string) $pending['token'], $token ) ) {
				$url = wp_nonce_url( add_query_arg( array( 'action' => 'wcec_bulk_anyway', 'token' => $token ), admin_url( 'admin-post.php' ) ), 'wcec_bulk_anyway' );
				echo '<div class="notice notice-warning wcec-limit-warning"><p><strong>' . esc_html__( 'Nothing was sent to eBay yet.', 'wc-ebay-connector' ) . '</strong> ' . esc_html( $pending['warning'] ) . '</p>';
				echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html(
					sprintf(
						/* translators: %d: number of products. */
						_n( 'Send the %d product anyway', 'Send the %d products anyway', count( (array) $pending['ids'] ), 'wc-ebay-connector' ),
						count( (array) $pending['ids'] )
					)
				) . '</a></p></div>';
			}
		}
		if ( ! isset( $_GET['wcec_queued'] ) ) {
			return;
		}
		$count = absint( $_GET['wcec_queued'] );
		// phpcs:enable
		echo '<div class="notice notice-info is-dismissible"><p>' . esc_html(
			sprintf(
				/* translators: %d: number of products. */
				_n( '%d product sent to eBay in the background. The status updates in the “eBay” column within a minute or two.', '%d products sent to eBay in the background. The status updates in the “eBay” column within a minute or two.', $count, 'wc-ebay-connector' ),
				$count
			)
		) . '</p></div>';
	}

	/**
	 * eBay category field on "add product category".
	 */
	public static function term_add_field() {
		?>
		<div class="form-field">
			<label for="wcec_term_category"><?php esc_html_e( 'eBay category', 'wc-ebay-connector' ); ?></label>
			<input type="text" name="wcec_term_category" id="wcec_term_category" value="">
			<p><?php esc_html_e( 'eBay category number used by default for the products in this category.', 'wc-ebay-connector' ); ?></p>
		</div>
		<?php
	}

	/**
	 * eBay category field on "edit product category".
	 *
	 * @param WP_Term $term Term.
	 */
	public static function term_edit_field( $term ) {
		?>
		<tr class="form-field">
			<th scope="row"><label for="wcec_term_category"><?php esc_html_e( 'eBay category', 'wc-ebay-connector' ); ?></label></th>
			<td>
				<input type="text" name="wcec_term_category" id="wcec_term_category" value="<?php echo esc_attr( (string) get_term_meta( $term->term_id, WCEC_Product_Data::TERM_CATEGORY, true ) ); ?>">
				<p class="description"><?php esc_html_e( 'eBay category number used by default for the products in this category.', 'wc-ebay-connector' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Save the term field.
	 *
	 * @param int $term_id Term id.
	 */
	public static function term_save( $term_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Term screens verify their own nonce.
		if ( isset( $_POST['wcec_term_category'] ) && current_user_can( 'manage_product_terms' ) ) {
			update_term_meta( $term_id, WCEC_Product_Data::TERM_CATEGORY, preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['wcec_term_category'] ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
	}
}
