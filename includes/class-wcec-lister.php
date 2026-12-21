<?php
/**
 * Creates, revises and ends eBay listings through the Inventory API.
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Listing engine.
 */
class WCEC_Lister {

	/**
	 * Check that the account-level settings needed to list are present.
	 *
	 * @return true|WP_Error
	 */
	public static function check_config() {
		if ( ! WCEC_Auth::is_connected() ) {
			return new WP_Error( 'wcec_not_connected', __( 'The store is not connected to eBay (WooCommerce > Export to eBay > Connection).', 'wc-ebay-connector' ) );
		}
		$labels  = array(
			'fulfillment_policy' => __( 'shipping policy', 'wc-ebay-connector' ),
			'payment_policy'     => __( 'payment policy', 'wc-ebay-connector' ),
			'return_policy'      => __( 'return policy', 'wc-ebay-connector' ),
			'location_key'       => __( 'inventory location', 'wc-ebay-connector' ),
		);
		$missing = array();
		foreach ( $labels as $key => $label ) {
			if ( '' === (string) WCEC_Settings::get( $key ) ) {
				$missing[] = $label;
			}
		}
		if ( $missing ) {
			/* translators: %s: list of missing settings. */
			return new WP_Error( 'wcec_config', sprintf( __( 'Incomplete eBay settings: %s (WooCommerce > Export to eBay > Listings).', 'wc-ebay-connector' ), implode( ', ', $missing ) ) );
		}
		return true;
	}

	/**
	 * Publish a product (create or update, relist if ended).
	 *
	 * @param int $product_id Product id (a variation id targets its parent).
	 * @return array|WP_Error ['listing_id' => string, 'warnings' => string[], 'message' => string]
	 */
	public static function publish( $product_id ) {
		return self::run( $product_id, true );
	}

	/**
	 * Update an existing listing without relisting it.
	 *
	 * @param int $product_id Product id.
	 * @return array|WP_Error
	 */
	public static function revise( $product_id ) {
		return self::run( $product_id, false );
	}

	/**
	 * Shared publish/revise entry point.
	 *
	 * @param int  $product_id Product id.
	 * @param bool $publish    Publish when not live.
	 * @return array|WP_Error
	 */
	private static function run( $product_id, $publish ) {
		$product = self::resolve( $product_id );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$config = self::check_config();
		if ( is_wp_error( $config ) ) {
			return self::fail( $product->get_id(), $config );
		}

		WCEC_Debug::log( sprintf( 'Product #%d (%s): %s started.', $product->get_id(), $product->get_type(), $publish ? 'publish' : 'revision' ) );
		if ( $product->is_type( 'variable' ) ) {
			$result = self::upsert_variable( $product, $publish );
		} elseif ( $product->is_type( 'simple' ) ) {
			$result = self::upsert_simple( $product, $publish );
		} else {
			$result = new WP_Error( 'wcec_type', __( 'Only simple and variable products can be published on eBay.', 'wc-ebay-connector' ) );
		}

		if ( is_wp_error( $result ) ) {
			return self::fail( $product->get_id(), $result );
		}
		delete_post_meta( $product->get_id(), WCEC_Product_Data::META_ERROR );
		update_post_meta( $product->get_id(), WCEC_Product_Data::META_LAST_SYNC, time() );
		WCEC_Limits::forget();
		if ( ! empty( $result['warnings'] ) ) {
			/* translators: 1: product id, 2: message. */
			WCEC_Log::warning( sprintf( __( 'Product #%1$d: %2$s', 'wc-ebay-connector' ), $product->get_id(), implode( ' | ', $result['warnings'] ) ) );
		}
		/* translators: 1: product id, 2: message. */
		WCEC_Log::info( sprintf( __( 'Product #%1$d: %2$s', 'wc-ebay-connector' ), $product->get_id(), $result['message'] ) );
		return $result;
	}

	/**
	 * Load a product; variations resolve to their parent.
	 *
	 * @param int $product_id Product id.
	 * @return WC_Product|WP_Error
	 */
	private static function resolve( $product_id ) {
		$product = wc_get_product( $product_id );
		if ( $product && $product->is_type( 'variation' ) ) {
			$product = wc_get_product( $product->get_parent_id() );
		}
		if ( ! $product ) {
			return new WP_Error( 'wcec_no_product', __( 'Product not found.', 'wc-ebay-connector' ) );
		}
		return $product;
	}

	/**
	 * Store an error on the product and return it.
	 *
	 * @param int      $product_id Product id.
	 * @param WP_Error $error      Error.
	 * @return WP_Error
	 */
	private static function fail( $product_id, WP_Error $error ) {
		update_post_meta(
			$product_id,
			WCEC_Product_Data::META_ERROR,
			array(
				'message' => $error->get_error_message(),
				'time'    => time(),
			)
		);
		/* translators: 1: product id, 2: message. */
		WCEC_Log::error( sprintf( __( 'Product #%1$d: %2$s', 'wc-ebay-connector' ), $product_id, $error->get_error_message() ) );
		return $error;
	}

	/**
	 * Listing policies block of an offer.
	 *
	 * @return array
	 */
	private static function policies() {
		return array(
			'fulfillmentPolicyId' => (string) WCEC_Settings::get( 'fulfillment_policy' ),
			'paymentPolicyId'     => (string) WCEC_Settings::get( 'payment_policy' ),
			'returnPolicyId'      => (string) WCEC_Settings::get( 'return_policy' ),
		);
	}

	/**
	 * Inventory item payload.
	 *
	 * @param WC_Product $product     Product or variation.
	 * @param WC_Product $content_src Product giving title/condition (parent for variations).
	 * @param array      $aspects     Item specifics.
	 * @param string[]   $images      Image URLs.
	 * @param int        $qty         Quantity.
	 * @param string     $description Description (max 4000 chars).
	 * @return array
	 */
	private static function inventory_item_payload( WC_Product $product, WC_Product $content_src, array $aspects, array $images, $qty, $description ) {
		$data = array(
			'title'       => WCEC_Product_Data::title( $content_src ),
			'description' => $description,
			'imageUrls'   => array_values( $images ),
		);
		// Option: the WooCommerce SKU is the manufacturer part number. Added only when
		// no part number was entered, under the name the eBay category uses for it.
		if ( WCEC_Settings::is_yes( 'mpn_from_sku' ) && '' === WCEC_Product_Data::find_aspect( $aspects, 'mpn' ) ) {
			$own_sku = WCEC_Product_Data::plain( (string) $product->get_sku(), 65 );
			if ( '' !== $own_sku ) {
				$aspects[ WCEC_Product_Data::mpn_aspect_name( WCEC_Product_Data::category( $content_src ) ) ] = array( $own_sku );
			}
		}
		if ( $aspects ) {
			$brand_key = WCEC_Product_Data::find_aspect( $aspects, 'brand' );
			$mpn_key   = WCEC_Product_Data::find_aspect( $aspects, 'mpn' );
			$brand     = '' !== $brand_key ? (string) reset( $aspects[ $brand_key ] ) : '';
			$mpn       = '' !== $mpn_key ? (string) reset( $aspects[ $mpn_key ] ) : '';
			if ( '' !== $brand ) {
				// eBay treats brand and MPN as a pair: a brand sent alone makes the
				// publish call fail with error 25002 (0=BrandMPN). On English-language
				// sites a product without a part number uses eBay's "Does Not Apply".
				// Elsewhere the brand stays in the item specifics only.
				$market = WCEC_Settings::marketplace();
				if ( '' === $mpn && 0 === strpos( $market['lang'], 'en-' ) ) {
					$mpn            = (string) apply_filters( 'wcec_default_mpn', 'Does Not Apply', $product );
					$aspects['MPN'] = array( $mpn );
				}
				if ( '' !== $mpn ) {
					$data['brand'] = $brand;
					$data['mpn']   = $mpn;
				}
			} elseif ( '' !== $mpn ) {
				$data['mpn'] = $mpn;
			}
			$data['aspects'] = $aspects;
		}
		$data += WCEC_Product_Data::identifiers( $product );

		$payload = array(
			'availability' => array(
				'shipToLocationAvailability' => array( 'quantity' => (int) $qty ),
			),
			'condition'    => WCEC_Product_Data::condition( $content_src ),
			'product'      => $data,
		);
		$package = WCEC_Product_Data::package( $product );
		if ( $package ) {
			$payload['packageWeightAndSize'] = $package;
		}
		return apply_filters( 'wcec_inventory_item_payload', $payload, $product );
	}

	/**
	 * Offer payload.
	 *
	 * @param WC_Product  $product     Product or variation.
	 * @param string      $sku         SKU.
	 * @param int         $qty         Quantity.
	 * @param string      $price       Price.
	 * @param string      $category    Category id.
	 * @param string|null $description Listing description (null for variation offers).
	 * @return array
	 */
	private static function offer_payload( WC_Product $product, $sku, $qty, $price, $category, $description ) {
		$market  = WCEC_Settings::marketplace();
		$payload = array(
			'sku'                          => $sku,
			'marketplaceId'                => $market['id'],
			'format'                       => 'FIXED_PRICE',
			'availableQuantity'            => (int) $qty,
			'categoryId'                   => (string) $category,
			'listingDuration'              => 'GTC',
			'listingPolicies'              => self::policies(),
			'merchantLocationKey'          => (string) WCEC_Settings::get( 'location_key' ),
			'pricingSummary'               => array(
				'price' => array(
					'value'    => $price,
					'currency' => $market['currency'],
				),
			),
			'includeCatalogProductDetails' => true,
		);
		if ( null !== $description ) {
			$payload['listingDescription'] = $description;
		}
		return apply_filters( 'wcec_offer_payload', $payload, $product );
	}

	/**
	 * PUT an inventory item.
	 *
	 * @param string $sku     SKU.
	 * @param array  $payload Payload.
	 * @return true|WP_Error
	 */
	private static function put_inventory_item( $sku, array $payload ) {
		$result = WCEC_API::request( 'PUT', 'inventory', '/inventory_item/' . rawurlencode( $sku ), array( 'body' => $payload ) );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Find an existing fixed-price offer of a SKU on the current marketplace.
	 *
	 * @param string $sku SKU.
	 * @return array|null|WP_Error Offer or null.
	 */
	private static function find_offer( $sku ) {
		$result = WCEC_API::get(
			'inventory',
			'/offer',
			array(
				'sku'            => $sku,
				'marketplace_id' => WCEC_Settings::marketplace()['id'],
				'format'         => 'FIXED_PRICE',
			)
		);
		if ( is_wp_error( $result ) ) {
			return 404 === WCEC_API::status_of( $result ) || WCEC_API::has_error_id( $result, array( 25713 ) ) ? null : $result;
		}
		$offers = isset( $result['data']['offers'] ) ? (array) $result['data']['offers'] : array();
		return $offers ? $offers[0] : null;
	}

	/**
	 * Create or update the offer of a product/variation; returns the offer id.
	 *
	 * @param int   $post_id Product or variation id (stores the offer id).
	 * @param array $payload Offer payload (createOffer format).
	 * @return string|WP_Error
	 */
	private static function save_offer( $post_id, array $payload ) {
		$offer_id = (string) WCEC_Product_Data::meta( $post_id, WCEC_Product_Data::META_OFFER_ID );
		if ( '' === $offer_id ) {
			$found = self::find_offer( $payload['sku'] );
			if ( is_wp_error( $found ) ) {
				return $found;
			}
			$offer_id = $found ? (string) $found['offerId'] : '';
		}

		if ( '' !== $offer_id ) {
			$update = $payload;
			unset( $update['sku'], $update['marketplaceId'], $update['format'] );
			$result = WCEC_API::request( 'PUT', 'inventory', '/offer/' . rawurlencode( $offer_id ), array( 'body' => $update ) );
			if ( is_wp_error( $result ) ) {
				if ( 404 !== WCEC_API::status_of( $result ) ) {
					return $result;
				}
				$offer_id = ''; // Deleted on eBay: create a new one below.
			}
		}

		if ( '' === $offer_id ) {
			$result = WCEC_API::request( 'POST', 'inventory', '/offer', array( 'body' => $payload ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$offer_id = isset( $result['data']['offerId'] ) ? (string) $result['data']['offerId'] : '';
			if ( '' === $offer_id ) {
				return new WP_Error( 'wcec_offer', __( 'eBay did not return an offer ID.', 'wc-ebay-connector' ) );
			}
		}

		update_post_meta( $post_id, WCEC_Product_Data::META_OFFER_ID, $offer_id );
		return $offer_id;
	}

	/**
	 * Create/update a single-variation listing.
	 *
	 * @param WC_Product $product Simple product.
	 * @param bool       $publish Publish when not live.
	 * @return array|WP_Error
	 */
	private static function upsert_simple( WC_Product $product, $publish ) {
		$id       = $product->get_id();
		$warnings = array();
		$sku      = WCEC_Product_Data::sku( $product );
		$price    = WCEC_Product_Data::price( $product );
		$qty      = WCEC_Product_Data::quantity( $product );
		$category = WCEC_Product_Data::category( $product );
		$images   = WCEC_Product_Data::images( $product, null, $warnings );
		$active   = 'active' === WCEC_Product_Data::meta( $id, WCEC_Product_Data::META_STATUS );

		if ( '' === $price ) {
			return new WP_Error( 'wcec_price', __( 'The product has no price.', 'wc-ebay-connector' ) );
		}
		if ( '' === $category ) {
			return new WP_Error( 'wcec_category', __( 'No eBay category: set it in the product’s eBay tab, on the WooCommerce category or in the settings.', 'wc-ebay-connector' ) );
		}
		if ( empty( $images ) ) {
			return new WP_Error( 'wcec_images', __( 'eBay requires at least one photo of at least 500 px (product image or gallery).', 'wc-ebay-connector' ) );
		}
		if ( $publish && ! $active && $qty < 1 ) {
			return new WP_Error( 'wcec_stock', __( 'Available quantity is 0: the product must be published, in stock and purchasable to be listed.', 'wc-ebay-connector' ) );
		}

		$html = WCEC_Template::render( $product );
		$item = self::inventory_item_payload( $product, $product, WCEC_Product_Data::aspects( $product ), $images, $qty, WCEC_Product_Data::short_description( $html ) );
		$put  = self::put_inventory_item( $sku, $item );
		if ( is_wp_error( $put ) ) {
			return $put;
		}
		update_post_meta( $id, WCEC_Product_Data::META_SKU, $sku );

		$offer_id = self::save_offer( $id, self::offer_payload( $product, $sku, $qty, $price, $category, $html ) );
		if ( is_wp_error( $offer_id ) ) {
			return $offer_id;
		}

		$offer = WCEC_API::get( 'inventory', '/offer/' . rawurlencode( $offer_id ) );
		if ( is_wp_error( $offer ) ) {
			return $offer;
		}
		$is_live    = isset( $offer['data']['status'] ) && 'PUBLISHED' === $offer['data']['status'];
		$listing_id = isset( $offer['data']['listing']['listingId'] ) ? (string) $offer['data']['listing']['listingId'] : '';
		$message    = __( 'eBay listing updated.', 'wc-ebay-connector' );

		if ( ! $is_live && $publish ) {
			$pub = WCEC_API::request( 'POST', 'inventory', '/offer/' . rawurlencode( $offer_id ) . '/publish', array( 'body' => new stdClass() ) );
			if ( is_wp_error( $pub ) ) {
				return $pub;
			}
			$listing_id = isset( $pub['data']['listingId'] ) ? (string) $pub['data']['listingId'] : $listing_id;
			$is_live    = true;
			$message    = __( 'published on eBay.', 'wc-ebay-connector' );
		} elseif ( ! $is_live ) {
			$message = __( 'data sent to eBay (listing not live).', 'wc-ebay-connector' );
		}

		if ( $is_live ) {
			update_post_meta( $id, WCEC_Product_Data::META_STATUS, 'active' );
			update_post_meta( $id, WCEC_Product_Data::META_LISTING_ID, $listing_id );
			update_post_meta( $id, WCEC_Product_Data::META_QTY, (int) $qty );
		}

		return array(
			'listing_id' => $listing_id,
			'warnings'   => $warnings,
			'message'    => $message,
		);
	}

	/**
	 * Create/update a multiple-variation listing.
	 *
	 * @param WC_Product $parent  Variable product.
	 * @param bool       $publish Publish when not live.
	 * @return array|WP_Error
	 */
	private static function upsert_variable( WC_Product $parent, $publish ) {
		$id        = $parent->get_id();
		$warnings  = array();
		$category  = WCEC_Product_Data::category( $parent );
		$images    = WCEC_Product_Data::images( $parent, null, $warnings );
		$names     = WCEC_Product_Data::variation_attribute_names( $parent );
		$group_key = WCEC_Product_Data::group_key( $parent );
		$active    = 'active' === WCEC_Product_Data::meta( $id, WCEC_Product_Data::META_STATUS );

		if ( '' === $category ) {
			return new WP_Error( 'wcec_category', __( 'No eBay category: set it in the product’s eBay tab, on the WooCommerce category or in the settings.', 'wc-ebay-connector' ) );
		}
		if ( empty( $images ) ) {
			return new WP_Error( 'wcec_images', __( 'eBay requires at least one photo of at least 500 px (product image or gallery).', 'wc-ebay-connector' ) );
		}
		if ( empty( $names ) ) {
			return new WP_Error( 'wcec_variations', __( 'This variable product has no attribute “Used for variations”.', 'wc-ebay-connector' ) );
		}

		// Collect sellable variations.
		$variants = array();
		$specs    = array();
		$seen     = array();
		foreach ( $parent->get_children() as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation || 'publish' !== $variation->get_status() ) {
				continue;
			}
			$price = WCEC_Product_Data::price( $variation );
			if ( '' === $price ) {
				/* translators: %d: variation id. */
				$warnings[] = sprintf( __( 'Variation #%d skipped: no price.', 'wc-ebay-connector' ), $variation_id );
				update_post_meta( $variation_id, WCEC_Product_Data::META_SKIPPED, 1 );
				continue;
			}
			$aspects = WCEC_Product_Data::variation_aspects( $variation, $parent, $names );
			if ( is_wp_error( $aspects ) ) {
				$warnings[] = $aspects->get_error_message();
				update_post_meta( $variation_id, WCEC_Product_Data::META_SKIPPED, 1 );
				continue;
			}
			$combo = wp_json_encode( $aspects );
			if ( isset( $seen[ $combo ] ) ) {
				/* translators: %d: variation id. */
				$warnings[] = sprintf( __( 'Variation #%d skipped: same attribute combination as another variation.', 'wc-ebay-connector' ), $variation_id );
				update_post_meta( $variation_id, WCEC_Product_Data::META_SKIPPED, 1 );
				continue;
			}
			$seen[ $combo ] = true;
			delete_post_meta( $variation_id, WCEC_Product_Data::META_SKIPPED );
			$sku            = WCEC_Product_Data::sku( $variation );
			if ( $sku === $group_key || isset( $variants[ $sku ] ) ) {
				$sku = 'WC-' . $variation_id;
			}
			$variants[ $sku ] = array(
				'product' => $variation,
				'price'   => $price,
				'qty'     => WCEC_Product_Data::quantity( $variation ),
				'aspects' => $aspects,
			);
			foreach ( $aspects as $name => $value ) {
				$specs[ $name ][ $value ] = true;
			}
		}

		if ( empty( $variants ) ) {
			return new WP_Error( 'wcec_variations', __( 'No variation can be listed (a price and a precise attribute value are required).', 'wc-ebay-connector' ) . ( $warnings ? ' ' . implode( ' ', $warnings ) : '' ) );
		}
		if ( $publish && ! $active && array_sum( wp_list_pluck( $variants, 'qty' ) ) < 1 ) {
			return new WP_Error( 'wcec_stock', __( 'All variations are out of stock: nothing to list.', 'wc-ebay-connector' ) );
		}

		$html   = WCEC_Template::render( $parent );
		$short  = WCEC_Product_Data::short_description( $html );
		$common = WCEC_Product_Data::aspects( $parent, true );

		// eBay requires one aspect that drives the variation pictures: prefer the colour.
		$image_aspect = array_values( $names )[0];
		foreach ( $names as $name ) {
			if ( in_array( strtolower( $name ), array( 'color', 'colour', 'couleur', 'farbe', 'colore' ), true ) ) {
				$image_aspect = $name;
				break;
			}
		}

		// 1. One inventory item per variation.
		foreach ( $variants as $sku => $v ) {
			$var_images = WCEC_Product_Data::images( $v['product'], $parent );
			$aspects    = $common;
			foreach ( $v['aspects'] as $name => $value ) {
				$aspects[ $name ] = array( $value );
			}
			$put = self::put_inventory_item( $sku, self::inventory_item_payload( $v['product'], $parent, $aspects, $var_images ? $var_images : $images, $v['qty'], $short ) );
			if ( is_wp_error( $put ) ) {
				/* translators: 1: SKU, 2: error. */
				return new WP_Error( 'wcec_variation', sprintf( __( 'Variation %1$s: %2$s', 'wc-ebay-connector' ), $sku, $put->get_error_message() ) );
			}
			update_post_meta( $v['product']->get_id(), WCEC_Product_Data::META_SKU, $sku );
		}

		// 2. The group that ties variations together.
		$specifications = array();
		foreach ( $specs as $name => $values ) {
			$specifications[] = array(
				'name'   => $name,
				'values' => array_map( 'strval', array_keys( $values ) ),
			);
		}
		$group = array(
			'title'       => WCEC_Product_Data::title( $parent ),
			'description' => $html,
			'imageUrls'   => $images,
			'variantSKUs' => array_map( 'strval', array_keys( $variants ) ),
			'variesBy'    => array(
				'aspectsImageVariesBy' => array( $image_aspect ),
				'specifications'       => $specifications,
			),
		);
		if ( $common ) {
			$group['aspects'] = $common;
		}
		$group  = apply_filters( 'wcec_inventory_item_group_payload', $group, $parent );
		$result = WCEC_API::request( 'PUT', 'inventory', '/inventory_item_group/' . rawurlencode( $group_key ), array( 'body' => $group ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		update_post_meta( $id, WCEC_Product_Data::META_GROUP_KEY, $group_key );

		// 3. One offer per variation (the group description is used for the listing).
		foreach ( $variants as $sku => $v ) {
			$offer_id = self::save_offer( $v['product']->get_id(), self::offer_payload( $v['product'], $sku, $v['qty'], $v['price'], $category, null ) );
			if ( is_wp_error( $offer_id ) ) {
				/* translators: 1: SKU, 2: error. */
				return new WP_Error( 'wcec_variation', sprintf( __( 'Variation %1$s: %2$s', 'wc-ebay-connector' ), $sku, $offer_id->get_error_message() ) );
			}
		}

		// 4. Variations removed since the last sync leave the listing.
		$previous = (array) WCEC_Product_Data::meta( $id, WCEC_Product_Data::META_VARIANT_SKUS );
		foreach ( array_diff( array_filter( $previous ), array_keys( $variants ) ) as $old_sku ) {
			$deleted = WCEC_API::request( 'DELETE', 'inventory', '/inventory_item/' . rawurlencode( $old_sku ) );
			if ( is_wp_error( $deleted ) && 404 !== WCEC_API::status_of( $deleted ) ) {
				/* translators: 1: SKU, 2: error. */
				$warnings[] = sprintf( __( 'Could not remove variation %1$s from eBay: %2$s', 'wc-ebay-connector' ), $old_sku, $deleted->get_error_message() );
			}
		}
		update_post_meta( $id, WCEC_Product_Data::META_VARIANT_SKUS, array_map( 'strval', array_keys( $variants ) ) );

		// 5. Publish (or push changes to the live listing).
		$listing_id = (string) WCEC_Product_Data::meta( $id, WCEC_Product_Data::META_LISTING_ID );
		$message    = __( 'data sent to eBay (listing not live).', 'wc-ebay-connector' );
		if ( $publish || $active ) {
			$pub = WCEC_API::request(
				'POST',
				'inventory',
				'/offer/publish_by_inventory_item_group',
				array(
					'body' => array(
						'inventoryItemGroupKey' => $group_key,
						'marketplaceId'         => WCEC_Settings::marketplace()['id'],
					),
				)
			);
			if ( is_wp_error( $pub ) ) {
				return $pub;
			}
			if ( ! empty( $pub['data']['listingId'] ) ) {
				$listing_id = (string) $pub['data']['listingId'];
			}
			update_post_meta( $id, WCEC_Product_Data::META_STATUS, 'active' );
			update_post_meta( $id, WCEC_Product_Data::META_LISTING_ID, $listing_id );
			update_post_meta( $id, WCEC_Product_Data::META_QTY, (int) array_sum( wp_list_pluck( $variants, 'qty' ) ) );
			$message = $active ? __( 'eBay listing updated.', 'wc-ebay-connector' ) : __( 'published on eBay.', 'wc-ebay-connector' );
		}

		return array(
			'listing_id' => $listing_id,
			'warnings'   => $warnings,
			/* translators: 1: result, 2: number of variations. */
			'message'    => sprintf( __( '%1$s (%2$d variations)', 'wc-ebay-connector' ), $message, count( $variants ) ),
		);
	}

	/**
	 * End a listing (it can be published again later).
	 *
	 * @param int $product_id Product id.
	 * @return array|WP_Error
	 */
	public static function end( $product_id ) {
		$product = self::resolve( $product_id );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$id     = $product->get_id();
		$result = self::end_by_data( self::listing_data( $product ) );
		if ( is_wp_error( $result ) ) {
			return self::fail( $id, $result );
		}
		update_post_meta( $id, WCEC_Product_Data::META_STATUS, 'ended' );
		update_post_meta( $id, WCEC_Product_Data::META_LAST_SYNC, time() );
		delete_post_meta( $id, WCEC_Product_Data::META_ERROR );
		delete_post_meta( $id, WCEC_Product_Data::META_QTY );
		WCEC_Limits::forget();
		/* translators: %d: product id. */
		WCEC_Log::info( sprintf( __( 'Product #%d: eBay listing ended.', 'wc-ebay-connector' ), $id ) );
		return array(
			'listing_id' => (string) WCEC_Product_Data::meta( $id, WCEC_Product_Data::META_LISTING_ID ),
			'warnings'   => array(),
			'message'    => __( 'eBay listing ended.', 'wc-ebay-connector' ),
		);
	}

	/**
	 * Identifiers needed to end a listing, readable even after the product is deleted.
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	public static function listing_data( WC_Product $product ) {
		if ( $product->is_type( 'variable' ) ) {
			return array(
				'type'      => 'group',
				'group_key' => (string) WCEC_Product_Data::meta( $product->get_id(), WCEC_Product_Data::META_GROUP_KEY ),
			);
		}
		return array(
			'type'     => 'offer',
			'offer_id' => (string) WCEC_Product_Data::meta( $product->get_id(), WCEC_Product_Data::META_OFFER_ID ),
		);
	}

	/**
	 * Withdraw an offer or a variation group.
	 *
	 * @param array $data Output of listing_data().
	 * @return true|WP_Error
	 */
	public static function end_by_data( array $data ) {
		if ( isset( $data['type'] ) && 'group' === $data['type'] && ! empty( $data['group_key'] ) ) {
			$result = WCEC_API::request(
				'POST',
				'inventory',
				'/offer/withdraw_by_inventory_item_group',
				array(
					'body' => array(
						'inventoryItemGroupKey' => $data['group_key'],
						'marketplaceId'         => WCEC_Settings::marketplace()['id'],
					),
				)
			);
		} elseif ( ! empty( $data['offer_id'] ) ) {
			$result = WCEC_API::request( 'POST', 'inventory', '/offer/' . rawurlencode( $data['offer_id'] ) . '/withdraw', array( 'body' => new stdClass() ) );
		} else {
			return new WP_Error( 'wcec_not_listed', __( 'This product has no eBay listing.', 'wc-ebay-connector' ) );
		}
		if ( is_wp_error( $result ) && 404 !== WCEC_API::status_of( $result ) ) {
			return $result;
		}
		return true;
	}

	/**
	 * Push price and quantity only (fast path used by automatic sync).
	 *
	 * @param int $product_id Product or variation id.
	 * @return true|WP_Error
	 */
	public static function sync_price_quantity( $product_id ) {
		$product = self::resolve( $product_id );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$id = $product->get_id();
		if ( 'active' !== WCEC_Product_Data::meta( $id, WCEC_Product_Data::META_STATUS ) ) {
			return true;
		}

		$targets = array();
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $variation_id ) {
				$variation = wc_get_product( $variation_id );
				if ( ! $variation ) {
					continue;
				}
				$offer_id = (string) WCEC_Product_Data::meta( $variation_id, WCEC_Product_Data::META_OFFER_ID );
				if ( '' === $offer_id ) {
					// A new variation was added: it needs a full revision to join the listing.
					// Variations the last revision had to leave out are flagged and ignored here.
					if ( 'publish' === $variation->get_status() && '' !== WCEC_Product_Data::price( $variation ) && ! WCEC_Product_Data::meta( $variation_id, WCEC_Product_Data::META_SKIPPED ) ) {
						$revised = self::revise( $id );
						return is_wp_error( $revised ) ? $revised : true;
					}
					continue;
				}
				$targets[] = array( $variation, $offer_id );
			}
		} else {
			$offer_id = (string) WCEC_Product_Data::meta( $id, WCEC_Product_Data::META_OFFER_ID );
			if ( '' !== $offer_id ) {
				$targets[] = array( $product, $offer_id );
			}
		}
		if ( empty( $targets ) ) {
			return true;
		}

		$currency = WCEC_Settings::marketplace()['currency'];
		$requests = array();
		$total    = 0;
		foreach ( $targets as $target ) {
			list( $item, $offer_id ) = $target;
			$qty                     = WCEC_Product_Data::quantity( $item );
			$total                  += $qty;
			$offer                   = array(
				'offerId'           => $offer_id,
				'availableQuantity' => $qty,
			);
			$price                   = WCEC_Product_Data::price( $item );
			if ( '' !== $price ) {
				$offer['price'] = array(
					'value'    => $price,
					'currency' => $currency,
				);
			}
			$requests[] = array(
				'sku'                        => WCEC_Product_Data::sku( $item ),
				'shipToLocationAvailability' => array( 'quantity' => $qty ),
				'offers'                     => array( $offer ),
			);
		}

		$errors = array();
		foreach ( array_chunk( $requests, 25 ) as $chunk ) {
			$result = WCEC_API::request( 'POST', 'inventory', '/bulk_update_price_quantity', array( 'body' => array( 'requests' => $chunk ) ) );
			if ( is_wp_error( $result ) ) {
				$errors[] = $result->get_error_message();
				continue;
			}
			foreach ( isset( $result['data']['responses'] ) ? (array) $result['data']['responses'] : array() as $response ) {
				if ( isset( $response['statusCode'] ) && (int) $response['statusCode'] >= 400 ) {
					$errors[] = ( isset( $response['sku'] ) ? $response['sku'] . ' : ' : '' ) . WCEC_API::messages( isset( $response['errors'] ) ? $response['errors'] : array() );
				}
			}
		}

		if ( $errors ) {
			return self::fail( $id, new WP_Error( 'wcec_sync', implode( ' | ', $errors ) ) );
		}
		update_post_meta( $id, WCEC_Product_Data::META_LAST_SYNC, time() );
		update_post_meta( $id, WCEC_Product_Data::META_QTY, $total );
		delete_post_meta( $id, WCEC_Product_Data::META_ERROR );
		WCEC_Limits::forget();
		/* translators: %d: product id. */
		WCEC_Log::info( sprintf( __( 'Product #%d: price and stock synced to eBay.', 'wc-ebay-connector' ), $id ) );
		return true;
	}
}
