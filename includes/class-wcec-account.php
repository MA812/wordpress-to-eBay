<?php
/**
 * Seller account data: business policies, inventory locations, categories and item specifics.
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wraps the Account, Inventory (location) and Taxonomy APIs.
 */
class WCEC_Account {

	/**
	 * Business policies of one type for the current marketplace.
	 *
	 * @param string $type    fulfillment|payment|return.
	 * @param bool   $refresh Bypass the cache.
	 * @return array|WP_Error id => name
	 */
	public static function policies( $type, $refresh = false ) {
		$market    = WCEC_Settings::marketplace()['id'];
		$cache_key = 'wcec_policies_' . $type . '_' . $market . '_' . WCEC_Settings::get( 'environment' );
		if ( ! $refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$result = WCEC_API::get( 'account', '/' . $type . '_policy', array( 'marketplace_id' => $market ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$list_key = $type . 'Policies';
		$id_key   = $type . 'PolicyId';
		$out      = array();
		foreach ( isset( $result['data'][ $list_key ] ) ? (array) $result['data'][ $list_key ] : array() as $policy ) {
			if ( isset( $policy[ $id_key ] ) ) {
				$out[ (string) $policy[ $id_key ] ] = isset( $policy['name'] ) ? $policy['name'] : $policy[ $id_key ];
			}
		}
		set_transient( $cache_key, $out, HOUR_IN_SECONDS );
		return $out;
	}

	/**
	 * Clear cached policies and locations.
	 */
	public static function clear_cache() {
		$market = WCEC_Settings::marketplace()['id'];
		$env    = WCEC_Settings::get( 'environment' );
		foreach ( array( 'fulfillment', 'payment', 'return' ) as $type ) {
			delete_transient( 'wcec_policies_' . $type . '_' . $market . '_' . $env );
		}
		delete_transient( 'wcec_locations_' . $env );
	}

	/**
	 * Opt the seller in to business policies (needed by the Inventory API).
	 *
	 * @return true|WP_Error
	 */
	public static function opt_in_business_policies() {
		$result = WCEC_API::request(
			'POST',
			'account',
			'/program/opt_in',
			array( 'body' => array( 'programType' => 'SELLING_POLICY_MANAGEMENT' ) )
		);
		if ( is_wp_error( $result ) ) {
			// eBay answers with an error when the seller is already opted in: double-check.
			$programs = self::opted_in_programs();
			if ( is_array( $programs ) && in_array( 'SELLING_POLICY_MANAGEMENT', $programs, true ) ) {
				return true;
			}
			return $result;
		}
		return true;
	}

	/**
	 * Programs the seller is opted in to.
	 *
	 * @return string[]|WP_Error
	 */
	public static function opted_in_programs() {
		$result = WCEC_API::get( 'account', '/program/get_opted_in_programs' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$out = array();
		foreach ( isset( $result['data']['programs'] ) ? (array) $result['data']['programs'] : array() as $p ) {
			if ( isset( $p['programType'] ) ) {
				$out[] = $p['programType'];
			}
		}
		return $out;
	}

	/**
	 * Inventory locations.
	 *
	 * @param bool $refresh Bypass cache.
	 * @return array|WP_Error key => label
	 */
	public static function locations( $refresh = false ) {
		$cache_key = 'wcec_locations_' . WCEC_Settings::get( 'environment' );
		if ( ! $refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$result = WCEC_API::get( 'inventory', '/location', array( 'limit' => 100 ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$out = array();
		foreach ( isset( $result['data']['locations'] ) ? (array) $result['data']['locations'] : array() as $loc ) {
			if ( empty( $loc['merchantLocationKey'] ) ) {
				continue;
			}
			$addr  = isset( $loc['location']['address'] ) ? $loc['location']['address'] : array();
			$parts = array_filter(
				array(
					isset( $loc['name'] ) ? $loc['name'] : '',
					isset( $addr['city'] ) ? $addr['city'] : '',
					isset( $addr['postalCode'] ) ? $addr['postalCode'] : '',
					isset( $addr['country'] ) ? $addr['country'] : '',
				)
			);
			$out[ $loc['merchantLocationKey'] ] = $loc['merchantLocationKey'] . ( $parts ? ' – ' . implode( ', ', $parts ) : '' );
		}
		set_transient( $cache_key, $out, HOUR_IN_SECONDS );
		return $out;
	}

	/**
	 * Create a warehouse inventory location.
	 *
	 * @param string $key  merchantLocationKey (letters, digits, - and _).
	 * @param array  $data name, address_line1, city, state, postal_code, country.
	 * @return true|WP_Error
	 */
	public static function create_location( $key, array $data ) {
		$key = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $key );
		if ( '' === $key ) {
			return new WP_Error( 'wcec_location', __( 'Invalid location ID (letters, digits, - and _ only).', 'wc-ebay-connector' ) );
		}
		$address = array_filter(
			array(
				'addressLine1'    => isset( $data['address_line1'] ) ? $data['address_line1'] : '',
				'city'            => isset( $data['city'] ) ? $data['city'] : '',
				'stateOrProvince' => isset( $data['state'] ) ? $data['state'] : '',
				'postalCode'      => isset( $data['postal_code'] ) ? $data['postal_code'] : '',
				'country'         => isset( $data['country'] ) ? strtoupper( $data['country'] ) : '',
			)
		);
		if ( empty( $address['country'] ) || ( empty( $address['postalCode'] ) && empty( $address['city'] ) ) ) {
			return new WP_Error( 'wcec_location', __( 'Enter at least the country and the postcode (or the city).', 'wc-ebay-connector' ) );
		}
		$result = WCEC_API::request(
			'POST',
			'inventory',
			'/location/' . rawurlencode( $key ),
			array(
				'body' => array(
					'location'               => array( 'address' => $address ),
					'locationTypes'          => array( 'WAREHOUSE' ),
					'name'                   => ! empty( $data['name'] ) ? $data['name'] : $key,
					'merchantLocationStatus' => 'ENABLED',
				),
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		delete_transient( 'wcec_locations_' . WCEC_Settings::get( 'environment' ) );
		return true;
	}

	/**
	 * Default category tree id of the marketplace.
	 *
	 * @return string|WP_Error
	 */
	public static function category_tree_id() {
		$market = WCEC_Settings::marketplace()['id'];
		$key    = 'wcec_cat_tree_' . $market . '_' . WCEC_Settings::get( 'environment' );
		$cached = get_transient( $key );
		if ( false !== $cached && '' !== $cached ) {
			return (string) $cached;
		}
		$result = WCEC_API::get( 'taxonomy', '/get_default_category_tree_id', array( 'marketplace_id' => $market ), true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$id = isset( $result['data']['categoryTreeId'] ) ? (string) $result['data']['categoryTreeId'] : '';
		if ( '' === $id ) {
			return new WP_Error( 'wcec_taxonomy', __( 'eBay category tree not found.', 'wc-ebay-connector' ) );
		}
		set_transient( $key, $id, WEEK_IN_SECONDS );
		return $id;
	}

	/**
	 * Category suggestions for a keyword string.
	 *
	 * @param string $query Keywords (usually the product title).
	 * @return array|WP_Error list of [id, name, path]
	 */
	public static function category_suggestions( $query ) {
		$tree = self::category_tree_id();
		if ( is_wp_error( $tree ) ) {
			return $tree;
		}
		$result = WCEC_API::get( 'taxonomy', '/category_tree/' . rawurlencode( $tree ) . '/get_category_suggestions', array( 'q' => $query ), true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$out = array();
		foreach ( isset( $result['data']['categorySuggestions'] ) ? (array) $result['data']['categorySuggestions'] : array() as $s ) {
			if ( empty( $s['category']['categoryId'] ) ) {
				continue;
			}
			$path = array();
			foreach ( isset( $s['categoryTreeNodeAncestors'] ) ? array_reverse( (array) $s['categoryTreeNodeAncestors'] ) : array() as $a ) {
				if ( ! empty( $a['categoryName'] ) ) {
					$path[] = $a['categoryName'];
				}
			}
			$path[] = $s['category']['categoryName'];
			$out[]  = array(
				'id'   => (string) $s['category']['categoryId'],
				'name' => (string) $s['category']['categoryName'],
				'path' => implode( ' > ', $path ),
			);
		}
		return $out;
	}

	/**
	 * Required and recommended item specifics of a category.
	 *
	 * @param string $category_id eBay leaf category id.
	 * @return array|WP_Error list of [name, required, multi, free_text, values[]]
	 */
	public static function category_aspects( $category_id ) {
		$category_id = preg_replace( '/\D/', '', (string) $category_id );
		if ( '' === $category_id ) {
			return new WP_Error( 'wcec_taxonomy', __( 'Invalid eBay category number.', 'wc-ebay-connector' ) );
		}
		$cache_key = 'wcec_aspects_' . WCEC_Settings::marketplace()['id'] . '_' . $category_id;
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$tree = self::category_tree_id();
		if ( is_wp_error( $tree ) ) {
			return $tree;
		}
		$result = WCEC_API::get( 'taxonomy', '/category_tree/' . rawurlencode( $tree ) . '/get_item_aspects_for_category', array( 'category_id' => $category_id ), true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$out = array();
		foreach ( isset( $result['data']['aspects'] ) ? (array) $result['data']['aspects'] : array() as $a ) {
			$c        = isset( $a['aspectConstraint'] ) ? $a['aspectConstraint'] : array();
			$required = ! empty( $c['aspectRequired'] );
			$usage    = isset( $c['aspectUsage'] ) ? $c['aspectUsage'] : '';
			if ( ! $required && 'RECOMMENDED' !== $usage ) {
				continue;
			}
			$values = array();
			foreach ( isset( $a['aspectValues'] ) ? array_slice( (array) $a['aspectValues'], 0, 60 ) : array() as $v ) {
				if ( isset( $v['localizedValue'] ) ) {
					$values[] = $v['localizedValue'];
				}
			}
			$out[] = array(
				'name'      => isset( $a['localizedAspectName'] ) ? $a['localizedAspectName'] : '',
				'required'  => $required,
				'multi'     => isset( $c['itemToAspectCardinality'] ) && 'MULTI' === $c['itemToAspectCardinality'],
				'free_text' => ! isset( $c['aspectMode'] ) || 'FREE_TEXT' === $c['aspectMode'],
				'values'    => $values,
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return (int) $b['required'] - (int) $a['required'];
			}
		);
		set_transient( $cache_key, $out, DAY_IN_SECONDS );
		return $out;
	}
}
