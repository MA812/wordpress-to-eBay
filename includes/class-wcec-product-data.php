<?php
/**
 * Turns WooCommerce product data into eBay listing data.
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Product field resolution (overrides, defaults, conversions).
 */
class WCEC_Product_Data {

	// Per-product settings edited in the "eBay" product tab.
	const META_TITLE       = '_wcec_title';
	const META_DESCRIPTION = '_wcec_description';
	const META_CATEGORY    = '_wcec_category_id';
	const META_CONDITION   = '_wcec_condition';
	const META_PRICE       = '_wcec_price';
	const META_ASPECTS     = '_wcec_aspects';

	// Listing state written by the plugin.
	const META_SKU          = '_wcec_sku';
	const META_OFFER_ID     = '_wcec_offer_id';
	const META_LISTING_ID   = '_wcec_listing_id';
	const META_STATUS       = '_wcec_status';
	const META_ERROR        = '_wcec_error';
	const META_LAST_SYNC    = '_wcec_last_sync';
	const META_GROUP_KEY    = '_wcec_group_key';
	const META_VARIANT_SKUS = '_wcec_variant_skus';
	const META_SKIPPED      = '_wcec_skipped';
	const META_QTY          = '_wcec_qty';

	const TERM_CATEGORY = 'wcec_category_id';

	/**
	 * Read a meta value.
	 *
	 * @param int    $id  Post id.
	 * @param string $key Meta key.
	 * @return mixed
	 */
	public static function meta( $id, $key ) {
		return get_post_meta( $id, $key, true );
	}

	/**
	 * eBay SKU of a product or variation (stable once listed).
	 *
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public static function sku( WC_Product $product ) {
		$stored = (string) self::meta( $product->get_id(), self::META_SKU );
		if ( '' !== $stored ) {
			return $stored;
		}
		$sku = trim( (string) $product->get_sku( 'edit' ) );
		if ( '' === $sku || strlen( $sku ) > 50 ) {
			$sku = 'WC-' . $product->get_id();
		}
		return $sku;
	}

	/**
	 * Inventory item group key of a variable product.
	 *
	 * @param WC_Product $product Variable product.
	 * @return string
	 */
	public static function group_key( WC_Product $product ) {
		$stored = (string) self::meta( $product->get_id(), self::META_GROUP_KEY );
		return '' !== $stored ? $stored : 'WCG-' . $product->get_id();
	}

	/**
	 * Clean a plain-text string.
	 *
	 * @param string $text Text.
	 * @param int    $max  Max characters (0 = no limit).
	 * @return string
	 */
	public static function plain( $text, $max = 0 ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) );
		if ( $max > 0 && mb_strlen( $text ) > $max ) {
			$text = rtrim( mb_substr( $text, 0, $max ) );
		}
		return $text;
	}

	/**
	 * Listing title (max 80 characters).
	 *
	 * @param WC_Product $product Product (parent for variations).
	 * @return string
	 */
	public static function title( WC_Product $product ) {
		$title = (string) self::meta( $product->get_id(), self::META_TITLE );
		if ( '' === trim( $title ) ) {
			$title = $product->get_name();
		}
		return self::plain( $title, 80 );
	}

	/**
	 * Description body before templating: eBay override, else product description.
	 *
	 * @param WC_Product $product Product.
	 * @return string HTML.
	 */
	public static function raw_description( WC_Product $product ) {
		foreach ( array( (string) self::meta( $product->get_id(), self::META_DESCRIPTION ), $product->get_description(), $product->get_short_description() ) as $candidate ) {
			if ( '' !== trim( wp_strip_all_tags( $candidate ) ) ) {
				return $candidate;
			}
		}
		return esc_html( self::title( $product ) );
	}

	/**
	 * Short description for an inventory item record (eBay limit: 4000 characters).
	 *
	 * @param string $html Full listing HTML.
	 * @return string
	 */
	public static function short_description( $html ) {
		if ( strlen( $html ) <= 4000 ) {
			return $html;
		}
		return self::plain( $html, 3990 );
	}

	/**
	 * Image URLs (HTTPS, at least 500 px, max 24).
	 *
	 * @param WC_Product      $product  Product or variation.
	 * @param WC_Product|null $parent   Parent of a variation.
	 * @param array           $warnings Collected warnings.
	 * @return string[]
	 */
	public static function images( WC_Product $product, $parent = null, array &$warnings = array() ) {
		$ids = array();
		if ( $product->get_image_id() ) {
			$ids[] = (int) $product->get_image_id();
		}
		$source = $parent instanceof WC_Product ? $parent : $product;
		if ( $parent instanceof WC_Product && $parent->get_image_id() ) {
			$ids[] = (int) $parent->get_image_id();
		}
		foreach ( $source->get_gallery_image_ids() as $gid ) {
			$ids[] = (int) $gid;
		}
		$ids  = array_values( array_unique( array_filter( $ids ) ) );
		$urls = array();
		foreach ( $ids as $id ) {
			$url = wp_get_attachment_image_url( $id, 'full' );
			if ( ! $url ) {
				continue;
			}
			$meta = wp_get_attachment_metadata( $id );
			if ( is_array( $meta ) && ! empty( $meta['width'] ) && ! empty( $meta['height'] ) && max( (int) $meta['width'], (int) $meta['height'] ) < 500 ) {
				/* translators: %s: image file name. */
				$warnings[] = sprintf( __( 'Photo skipped because it is too small (under 500 px): %s', 'wc-ebay-connector' ), wp_basename( $url ) );
				continue;
			}
			if ( 0 === strpos( $url, 'http://' ) ) {
				$url = 'https://' . substr( $url, 7 );
			}
			$urls[] = $url;
			if ( count( $urls ) >= 24 ) {
				break;
			}
		}
		return $urls;
	}

	/**
	 * Convert a decimal string that may use a comma.
	 *
	 * @param mixed $value Value.
	 * @return float
	 */
	public static function to_float( $value ) {
		return (float) str_replace( array( ' ', ',' ), array( '', '.' ), (string) $value );
	}

	/**
	 * eBay price in the marketplace currency ('' when the product has no price).
	 *
	 * @param WC_Product $product Product or variation.
	 * @return string
	 */
	public static function price( WC_Product $product ) {
		$override = trim( (string) self::meta( $product->get_id(), self::META_PRICE ) );
		if ( '' !== $override && self::to_float( $override ) > 0 ) {
			return number_format( self::to_float( $override ), 2, '.', '' );
		}
		$base = $product->get_price();
		if ( '' === $base || null === $base ) {
			return '';
		}
		$multiplier = self::to_float( WCEC_Settings::get( 'price_multiplier' ) );
		if ( $multiplier <= 0 ) {
			$multiplier = 1;
		}
		$markup = self::to_float( WCEC_Settings::get( 'price_markup' ) );
		$value  = (float) $base * $multiplier * ( 1 + $markup / 100 );
		if ( 'up99' === WCEC_Settings::get( 'price_rounding' ) && $value >= 1 ) {
			$value = floor( $value ) + 0.99;
		}
		$value = apply_filters( 'wcec_price', round( $value, 2 ), $product );
		return $value > 0 ? number_format( (float) $value, 2, '.', '' ) : '';
	}

	/**
	 * Quantity to offer on eBay.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return int
	 */
	public static function quantity( WC_Product $product ) {
		if ( ! $product->is_purchasable() ) {
			$qty = 0;
		} elseif ( $product->managing_stock() ) {
			$qty = max( 0, (int) $product->get_stock_quantity() );
		} elseif ( ! $product->is_in_stock() ) {
			$qty = 0;
		} else {
			$qty = max( 1, (int) WCEC_Settings::get( 'qty_unmanaged' ) );
		}
		$max = (int) WCEC_Settings::get( 'qty_max' );
		if ( $max > 0 ) {
			$qty = min( $qty, $max );
		}
		return (int) apply_filters( 'wcec_quantity', $qty, $product );
	}

	/**
	 * eBay category: product setting, else product category mapping, else default.
	 *
	 * @param WC_Product $product Product (parent for variations).
	 * @return string
	 */
	public static function category( WC_Product $product ) {
		$cat = preg_replace( '/\D/', '', (string) self::meta( $product->get_id(), self::META_CATEGORY ) );
		if ( '' !== $cat ) {
			return $cat;
		}
		foreach ( $product->get_category_ids() as $term_id ) {
			$mapped = preg_replace( '/\D/', '', (string) get_term_meta( $term_id, self::TERM_CATEGORY, true ) );
			if ( '' !== $mapped ) {
				return $mapped;
			}
		}
		return preg_replace( '/\D/', '', (string) WCEC_Settings::get( 'default_category' ) );
	}

	/**
	 * Item condition enum.
	 *
	 * @param WC_Product $product Product (parent for variations).
	 * @return string
	 */
	public static function condition( WC_Product $product ) {
		$value = (string) self::meta( $product->get_id(), self::META_CONDITION );
		if ( '' === $value || ! array_key_exists( $value, WCEC_Settings::conditions() ) ) {
			$value = (string) WCEC_Settings::get( 'default_condition' );
		}
		return '' !== $value ? $value : 'NEW';
	}

	/**
	 * Parsed "WooCommerce = eBay" translation table (lower-cased keys).
	 *
	 * @return array
	 */
	public static function mapping_table() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$cache = array();
		$lines = preg_split( '/\r\n|\r|\n/', (string) WCEC_Settings::get( 'aspect_mapping' ) );
		foreach ( $lines as $line ) {
			if ( false === strpos( $line, '=' ) ) {
				continue;
			}
			list( $from, $to ) = array_map( 'trim', explode( '=', $line, 2 ) );
			if ( '' !== $from && '' !== $to ) {
				$cache[ mb_strtolower( $from ) ] = $to;
			}
		}
		return $cache;
	}

	/**
	 * Translate an attribute name or value through the mapping table.
	 *
	 * @param string $text Text.
	 * @param int    $max  Max length.
	 * @return string
	 */
	public static function map_text( $text, $max ) {
		$text  = self::plain( $text );
		$table = self::mapping_table();
		$key   = mb_strtolower( $text );
		if ( isset( $table[ $key ] ) ) {
			$text = $table[ $key ];
		}
		return self::plain( $text, $max );
	}

	/**
	 * Display values of a product attribute.
	 *
	 * @param WC_Product_Attribute $attribute Attribute.
	 * @param WC_Product           $product   Product.
	 * @return string[]
	 */
	public static function attribute_values( $attribute, WC_Product $product ) {
		if ( $attribute->is_taxonomy() ) {
			$names = wc_get_product_terms( $product->get_id(), $attribute->get_name(), array( 'fields' => 'names' ) );
			return array_values( array_filter( array_map( 'strval', (array) $names ) ) );
		}
		return array_values( array_filter( array_map( 'trim', $attribute->get_options() ) ) );
	}

	/**
	 * Item specifics of a product: WooCommerce attributes + brand + per-product overrides.
	 *
	 * @param WC_Product $product                   Product.
	 * @param bool       $skip_variation_attributes Leave out attributes used for variations.
	 * @return array name => string[]
	 */
	public static function aspects( WC_Product $product, $skip_variation_attributes = false ) {
		$aspects = array();

		foreach ( $product->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute ) {
				continue;
			}
			if ( $skip_variation_attributes && $attribute->get_variation() ) {
				continue;
			}
			if ( ! $attribute->get_visible() && ! $attribute->get_variation() ) {
				continue;
			}
			$name = self::map_text( wc_attribute_label( $attribute->get_name(), $product ), 40 );
			if ( '' === $name ) {
				continue;
			}
			$values = array();
			foreach ( self::attribute_values( $attribute, $product ) as $value ) {
				$values[] = self::map_text( $value, 65 );
			}
			$values = array_values( array_unique( array_filter( $values ) ) );
			if ( $values ) {
				$aspects[ $name ] = $values;
			}
		}

		// Per-product overrides win.
		foreach ( self::saved_aspects( $product->get_id() ) as $name => $values ) {
			$aspects[ $name ] = $values;
		}

		// WooCommerce Brands (core since WooCommerce 9.6), under the eBay site's own
		// name for the brand item specific (Brand, Marque, Marke, Marca).
		if ( taxonomy_exists( 'product_brand' ) && '' === self::find_aspect( $aspects, 'brand' ) ) {
			$brands = wp_get_post_terms( $product->get_id(), 'product_brand', array( 'fields' => 'names' ) );
			if ( ! is_wp_error( $brands ) && ! empty( $brands ) ) {
				$market                      = WCEC_Settings::marketplace();
				$aspects[ $market['brand'] ] = array( self::plain( $brands[0], 65 ) );
			}
		}

		return apply_filters( 'wcec_aspects', $aspects, $product );
	}

	/**
	 * Name of the brand or manufacturer part number item specific, in any of the
	 * languages of the supported eBay sites ('' when absent).
	 *
	 * @param array  $aspects Item specifics, name => values.
	 * @param string $which   brand|mpn.
	 * @return string
	 */
	public static function find_aspect( array $aspects, $which ) {
		$pattern = 'brand' === $which
			? '/^(brand|marque|marke|marca)$/iu'
			: '/^(mpn|manufacturer part number|num[ée]ro de pi[èe]ce (du )?fabricant|herstellernummer|numero (di )?parte (del )?produttore|codice (del )?produttore|n[úu]mero de pieza (del )?fabricante|referencia del fabricante)$/iu';
		foreach ( $aspects as $name => $values ) {
			if ( preg_match( $pattern, trim( (string) $name ) ) && ! empty( $values ) && '' !== trim( (string) ( is_array( $values ) ? reset( $values ) : $values ) ) ) {
				return (string) $name;
			}
		}
		return '';
	}

	/**
	 * Name of the manufacturer part number item specific: the one the eBay category
	 * lists when it has one, otherwise the eBay site's usual name.
	 *
	 * @param string $category_id eBay category id ('' if unknown).
	 * @return string
	 */
	public static function mpn_aspect_name( $category_id ) {
		if ( '' !== (string) $category_id ) {
			$list = WCEC_Account::category_aspects( $category_id );
			if ( is_array( $list ) ) {
				foreach ( $list as $aspect ) {
					if ( '' !== self::find_aspect( array( $aspect['name'] => array( 'x' ) ), 'mpn' ) ) {
						return (string) $aspect['name'];
					}
				}
			}
		}
		return WCEC_Settings::marketplace()['mpn'];
	}

	/**
	 * Item specifics typed in the product's eBay tab.
	 *
	 * @param int $product_id Product id.
	 * @return array name => string[]
	 */
	public static function saved_aspects( $product_id ) {
		$saved = self::meta( $product_id, self::META_ASPECTS );
		$out   = array();
		foreach ( is_array( $saved ) ? $saved : array() as $name => $value ) {
			$name = self::plain( $name, 40 );
			if ( '' === $name ) {
				continue;
			}
			$values = array_values( array_filter( array_map( static function ( $v ) {
				return WCEC_Product_Data::plain( $v, 65 );
			}, explode( '|', (string) $value ) ) ) );
			if ( $values ) {
				$out[ $name ] = $values;
			}
		}
		return $out;
	}

	/**
	 * Names of a variable product's variation attributes (WooCommerce key => eBay name).
	 *
	 * @param WC_Product $parent Variable product.
	 * @return array
	 */
	public static function variation_attribute_names( WC_Product $parent ) {
		$names = array();
		foreach ( $parent->get_attributes() as $key => $attribute ) {
			if ( $attribute instanceof WC_Product_Attribute && $attribute->get_variation() ) {
				$names[ sanitize_title( $key ) ] = self::map_text( wc_attribute_label( $attribute->get_name(), $parent ), 40 );
			}
		}
		return $names;
	}

	/**
	 * Attribute values that define one variation (eBay name => value).
	 *
	 * @param WC_Product $variation Variation.
	 * @param WC_Product $parent    Parent.
	 * @param array      $names     Output of variation_attribute_names().
	 * @return array|WP_Error
	 */
	public static function variation_aspects( WC_Product $variation, WC_Product $parent, array $names ) {
		$out = array();
		foreach ( $names as $key => $name ) {
			$raw = (string) $variation->get_attribute( $key );
			if ( '' === trim( $raw ) ) {
				return new WP_Error(
					'wcec_any_attribute',
					/* translators: 1: variation id, 2: attribute name. */
					sprintf( __( 'Variation #%1$d uses “Any %2$s”: eBay requires a precise value for each variation.', 'wc-ebay-connector' ), $variation->get_id(), $name )
				);
			}
			$out[ $name ] = self::map_text( $raw, 65 );
		}
		return $out;
	}

	/**
	 * Product identifiers (GTIN field of WooCommerce 9.2+).
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	public static function identifiers( WC_Product $product ) {
		if ( ! method_exists( $product, 'get_global_unique_id' ) ) {
			return array();
		}
		$gtin = preg_replace( '/\D/', '', (string) $product->get_global_unique_id() );
		if ( '' === $gtin ) {
			return array();
		}
		$len = strlen( $gtin );
		if ( 12 === $len ) {
			return array( 'upc' => array( $gtin ) );
		}
		if ( 10 === $len ) {
			return array( 'isbn' => array( $gtin ) );
		}
		if ( 8 === $len || 13 === $len || 14 === $len ) {
			return array( 'ean' => array( $gtin ) );
		}
		return array();
	}

	/**
	 * Package weight and dimensions (used by calculated shipping).
	 *
	 * @param WC_Product $product Product or variation.
	 * @return array|null
	 */
	public static function package( WC_Product $product ) {
		$out    = array();
		$weight = self::to_float( $product->get_weight() );
		if ( $weight > 0 ) {
			$units = array(
				'kg'  => 'KILOGRAM',
				'g'   => 'GRAM',
				'lbs' => 'POUND',
				'oz'  => 'OUNCE',
			);
			$unit  = get_option( 'woocommerce_weight_unit', 'kg' );
			if ( isset( $units[ $unit ] ) ) {
				$out['weight'] = array(
					'value' => $weight,
					'unit'  => $units[ $unit ],
				);
			}
		}
		$l = self::to_float( $product->get_length() );
		$w = self::to_float( $product->get_width() );
		$h = self::to_float( $product->get_height() );
		if ( $l > 0 && $w > 0 && $h > 0 ) {
			$unit    = get_option( 'woocommerce_dimension_unit', 'cm' );
			$factors = array(
				'cm' => array( 1, 'CENTIMETER' ),
				'm'  => array( 100, 'CENTIMETER' ),
				'mm' => array( 0.1, 'CENTIMETER' ),
				'in' => array( 1, 'INCH' ),
				'yd' => array( 36, 'INCH' ),
			);
			if ( isset( $factors[ $unit ] ) ) {
				list( $factor, $ebay_unit ) = $factors[ $unit ];
				$out['dimensions']          = array(
					'length' => round( $l * $factor, 2 ),
					'width'  => round( $w * $factor, 2 ),
					'height' => round( $h * $factor, 2 ),
					'unit'   => $ebay_unit,
				);
			}
		}
		return $out ? $out : null;
	}
}
