<?php
/**
 * Settings storage helpers.
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read/write plugin settings and credentials.
 */
class WCEC_Settings {

	const OPTION      = 'wcec_settings';
	const CREDENTIALS = 'wcec_credentials';

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'environment'            => 'sandbox',
			'marketplace'            => 'EBAY_US',
			'fulfillment_policy'     => '',
			'payment_policy'         => '',
			'return_policy'          => '',
			'location_key'           => '',
			'default_category'       => '',
			'default_condition'      => 'NEW',
			'rate_mode'              => 'auto',
			'price_multiplier'       => '1',
			'price_markup'           => '0',
			'price_rounding'         => 'none',
			'qty_unmanaged'          => '1',
			'qty_max'                => '0',
			'mpn_from_sku'           => 'no',
			'description_template'   => self::default_template(),
			'aspect_mapping'         => self::default_mapping(),
			'sync_stock_price'       => 'yes',
			'sync_full_on_save'      => 'no',
			'end_on_trash'           => 'yes',
			'orders_import'          => 'yes',
			'orders_interval'        => '15',
			'orders_since'           => '',
			'orders_status_new'      => 'processing',
			'orders_customer_emails' => 'no',
			'orders_push_tracking'   => 'yes',
			'default_carrier'        => '',
			'debug_mode'             => 'no',
			'debug_until'            => '0',
		);
	}

	/**
	 * Default English description template (eBay listing body).
	 *
	 * @return string
	 */
	public static function default_template() {
		return '<div style="font-family:Arial,Helvetica,sans-serif;max-width:900px;margin:0 auto;color:#222;line-height:1.5;">
<h1 style="font-size:22px;margin:0 0 16px;">{title}</h1>
<div style="font-size:15px;">{description}</div>
{attributes}
<h2 style="font-size:18px;margin:24px 0 8px;">Shipping</h2>
<p>Every item is carefully packed and shipped with tracking.</p>
<h2 style="font-size:18px;margin:24px 0 8px;">Returns</h2>
<p>Returns are accepted according to the return policy shown in this listing.</p>
<p style="color:#666;font-size:12px;margin-top:24px;">Thank you for shopping with {store_name}.</p>
</div>';
	}

	/**
	 * Default attribute translations: from the store language to English, when the
	 * selected eBay site is an English-speaking one (eBay.com, .co.uk, .ca, .com.au).
	 *
	 * @return string
	 */
	public static function default_mapping() {
		$raw     = (array) get_option( self::OPTION, array() );
		$market  = isset( $raw['marketplace'] ) ? (string) $raw['marketplace'] : 'EBAY_US';
		$english = in_array( $market, array( 'EBAY_US', 'EBAY_GB', 'EBAY_CA', 'EBAY_AU' ), true );
		$store   = strtolower( substr( (string) get_locale(), 0, 2 ) );
		$maps    = array(
			'fr' => array( 'Couleur = Color', 'Taille = Size', 'Matière = Material', 'Marque = Brand', 'Modèle = Model', 'Motif = Pattern', 'Rouge = Red', 'Bleu = Blue', 'Vert = Green', 'Noir = Black', 'Blanc = White', 'Gris = Gray', 'Jaune = Yellow', 'Rose = Pink', 'Violet = Purple', 'Marron = Brown', 'Doré = Gold', 'Argenté = Silver', 'Coton = Cotton', 'Cuir = Leather', 'Bois = Wood', 'Verre = Glass', 'Acier inoxydable = Stainless Steel' ),
			'de' => array( 'Farbe = Color', 'Größe = Size', 'Marke = Brand', 'Modell = Model', 'Muster = Pattern', 'Rot = Red', 'Blau = Blue', 'Grün = Green', 'Schwarz = Black', 'Weiß = White', 'Grau = Gray', 'Gelb = Yellow', 'Rosa = Pink', 'Lila = Purple', 'Braun = Brown', 'Silber = Silver', 'Baumwolle = Cotton', 'Leder = Leather', 'Holz = Wood', 'Glas = Glass', 'Edelstahl = Stainless Steel' ),
			'es' => array( 'Talla = Size', 'Tamaño = Size', 'Marca = Brand', 'Modelo = Model', 'Estampado = Pattern', 'Rojo = Red', 'Azul = Blue', 'Verde = Green', 'Negro = Black', 'Blanco = White', 'Gris = Gray', 'Amarillo = Yellow', 'Rosa = Pink', 'Morado = Purple', 'Marrón = Brown', 'Dorado = Gold', 'Plateado = Silver', 'Algodón = Cotton', 'Cuero = Leather', 'Madera = Wood', 'Vidrio = Glass', 'Acero inoxidable = Stainless Steel' ),
			'it' => array( 'Colore = Color', 'Taglia = Size', 'Materiale = Material', 'Marca = Brand', 'Modello = Model', 'Fantasia = Pattern', 'Rosso = Red', 'Blu = Blue', 'Verde = Green', 'Nero = Black', 'Bianco = White', 'Grigio = Gray', 'Giallo = Yellow', 'Rosa = Pink', 'Viola = Purple', 'Marrone = Brown', 'Oro = Gold', 'Argento = Silver', 'Cotone = Cotton', 'Pelle = Leather', 'Legno = Wood', 'Vetro = Glass', 'Acciaio inossidabile = Stainless Steel' ),
		);
		return ( $english && isset( $maps[ $store ] ) ) ? implode( "\n", $maps[ $store ] ) : '';
	}

	/**
	 * Get all settings or a single key.
	 *
	 * @param string|null $key Setting key.
	 * @return mixed
	 */
	public static function get( $key = null ) {
		$settings = wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
		if ( null === $key ) {
			return $settings;
		}
		return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
	}

	/**
	 * Is a yes/no setting enabled?
	 *
	 * @param string $key Setting key.
	 * @return bool
	 */
	public static function is_yes( $key ) {
		return 'yes' === self::get( $key );
	}

	/**
	 * Merge and save settings.
	 *
	 * @param array $values Values to store.
	 */
	public static function update( array $values ) {
		update_option( self::OPTION, array_merge( self::get(), $values ) );
	}

	/**
	 * Supported marketplaces.
	 *
	 * @return array
	 */
	public static function marketplaces() {
		return array(
			'EBAY_US' => array( 'label' => __( 'eBay.com (United States)', 'wc-ebay-connector' ), 'currency' => 'USD', 'lang' => 'en-US', 'site' => 'www.ebay.com', 'brand' => 'Brand', 'mpn' => 'MPN', 'site_id' => 0 ),
			'EBAY_GB' => array( 'label' => __( 'eBay.co.uk (United Kingdom)', 'wc-ebay-connector' ), 'currency' => 'GBP', 'lang' => 'en-GB', 'site' => 'www.ebay.co.uk', 'brand' => 'Brand', 'mpn' => 'MPN', 'site_id' => 3 ),
			'EBAY_CA' => array( 'label' => __( 'eBay.ca (Canada)', 'wc-ebay-connector' ), 'currency' => 'CAD', 'lang' => 'en-CA', 'site' => 'www.ebay.ca', 'brand' => 'Brand', 'mpn' => 'MPN', 'site_id' => 2 ),
			'EBAY_AU' => array( 'label' => __( 'eBay.com.au (Australia)', 'wc-ebay-connector' ), 'currency' => 'AUD', 'lang' => 'en-AU', 'site' => 'www.ebay.com.au', 'brand' => 'Brand', 'mpn' => 'MPN', 'site_id' => 15 ),
			'EBAY_FR' => array( 'label' => __( 'eBay.fr (France)', 'wc-ebay-connector' ), 'currency' => 'EUR', 'lang' => 'fr-FR', 'site' => 'www.ebay.fr', 'brand' => 'Marque', 'mpn' => 'Numéro de pièce fabricant', 'site_id' => 71 ),
			'EBAY_DE' => array( 'label' => __( 'eBay.de (Germany)', 'wc-ebay-connector' ), 'currency' => 'EUR', 'lang' => 'de-DE', 'site' => 'www.ebay.de', 'brand' => 'Marke', 'mpn' => 'Herstellernummer', 'site_id' => 77 ),
			'EBAY_IT' => array( 'label' => __( 'eBay.it (Italy)', 'wc-ebay-connector' ), 'currency' => 'EUR', 'lang' => 'it-IT', 'site' => 'www.ebay.it', 'brand' => 'Marca', 'mpn' => 'MPN', 'site_id' => 101 ),
			'EBAY_ES' => array( 'label' => __( 'eBay.es (Spain)', 'wc-ebay-connector' ), 'currency' => 'EUR', 'lang' => 'es-ES', 'site' => 'www.ebay.es', 'brand' => 'Marca', 'mpn' => 'MPN', 'site_id' => 186 ),
		);
	}

	/**
	 * The currently selected marketplace with its id.
	 *
	 * @return array{id:string,label:string,currency:string,lang:string,site:string,brand:string,mpn:string,site_id:int}
	 */
	public static function marketplace() {
		$all = self::marketplaces();
		$id  = self::get( 'marketplace' );
		if ( ! isset( $all[ $id ] ) ) {
			$id = 'EBAY_US';
		}
		return array( 'id' => $id ) + $all[ $id ];
	}

	/**
	 * Sandbox mode?
	 *
	 * @return bool
	 */
	public static function is_sandbox() {
		return 'production' !== self::get( 'environment' );
	}

	/**
	 * Public URL of an eBay listing.
	 *
	 * @param string $listing_id Listing (item) id.
	 * @return string
	 */
	public static function listing_url( $listing_id ) {
		if ( '' === (string) $listing_id ) {
			return '';
		}
		$site = self::is_sandbox() ? 'www.sandbox.ebay.com' : self::marketplace()['site'];
		return 'https://' . $site . '/itm/' . rawurlencode( $listing_id );
	}

	/**
	 * Seller Hub URL of an eBay order.
	 *
	 * @param string $order_id eBay order id.
	 * @return string
	 */
	public static function order_url( $order_id ) {
		$site = self::is_sandbox() ? 'www.sandbox.ebay.com' : self::marketplace()['site'];
		return 'https://' . $site . '/sh/ord/details?orderid=' . rawurlencode( $order_id );
	}

	/**
	 * eBay application credentials (secret decrypted).
	 *
	 * @return array{client_id:string,client_secret:string,ru_name:string}
	 */
	public static function credentials() {
		$stored = (array) get_option( self::CREDENTIALS, array() );
		return array(
			'client_id'     => isset( $stored['client_id'] ) ? (string) $stored['client_id'] : '',
			'client_secret' => isset( $stored['client_secret'] ) ? WCEC_Crypto::decrypt( $stored['client_secret'] ) : '',
			'ru_name'       => isset( $stored['ru_name'] ) ? (string) $stored['ru_name'] : '',
		);
	}

	/**
	 * Save credentials. An empty secret keeps the stored one.
	 *
	 * @param string $client_id     App ID.
	 * @param string $client_secret Cert ID.
	 * @param string $ru_name       RuName.
	 */
	public static function save_credentials( $client_id, $client_secret, $ru_name ) {
		$stored = (array) get_option( self::CREDENTIALS, array() );
		$new    = array(
			'client_id'     => $client_id,
			'client_secret' => '' !== $client_secret ? WCEC_Crypto::encrypt( $client_secret ) : ( isset( $stored['client_secret'] ) ? $stored['client_secret'] : '' ),
			'ru_name'       => $ru_name,
		);
		update_option( self::CREDENTIALS, $new, false );
	}

	/**
	 * Are the app credentials filled in?
	 *
	 * @return bool
	 */
	public static function has_credentials() {
		$c = self::credentials();
		return '' !== $c['client_id'] && '' !== $c['client_secret'] && '' !== $c['ru_name'];
	}

	/**
	 * Item conditions offered in the UI (Inventory API enum => French label).
	 *
	 * @return array
	 */
	public static function conditions() {
		return array(
			'NEW'                      => __( 'New', 'wc-ebay-connector' ),
			'NEW_OTHER'                => __( 'New other (no original packaging)', 'wc-ebay-connector' ),
			'NEW_WITH_DEFECTS'         => __( 'New with defects', 'wc-ebay-connector' ),
			'LIKE_NEW'                 => __( 'Like new', 'wc-ebay-connector' ),
			'CERTIFIED_REFURBISHED'    => __( 'Certified refurbished', 'wc-ebay-connector' ),
			'EXCELLENT_REFURBISHED'    => __( 'Refurbished – excellent', 'wc-ebay-connector' ),
			'VERY_GOOD_REFURBISHED'    => __( 'Refurbished – very good', 'wc-ebay-connector' ),
			'GOOD_REFURBISHED'         => __( 'Refurbished – good', 'wc-ebay-connector' ),
			'SELLER_REFURBISHED'       => __( 'Seller refurbished', 'wc-ebay-connector' ),
			'USED_EXCELLENT'           => __( 'Used – excellent', 'wc-ebay-connector' ),
			'USED_VERY_GOOD'           => __( 'Used – very good', 'wc-ebay-connector' ),
			'USED_GOOD'                => __( 'Used – good', 'wc-ebay-connector' ),
			'USED_ACCEPTABLE'          => __( 'Used – acceptable', 'wc-ebay-connector' ),
			'FOR_PARTS_OR_NOT_WORKING' => __( 'For parts or not working', 'wc-ebay-connector' ),
		);
	}
}
