<?php
/**
 * Renders the eBay listing description from the template.
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Description template engine.
 */
class WCEC_Template {

	/**
	 * Available placeholders and their meaning (for the settings screen).
	 *
	 * @return array
	 */
	public static function placeholders() {
		return array(
			'{title}'             => __( 'eBay title (or product name)', 'wc-ebay-connector' ),
			'{description}'       => __( 'eBay description (or product description)', 'wc-ebay-connector' ),
			'{short_description}' => __( 'Product short description', 'wc-ebay-connector' ),
			'{attributes}'        => __( '“Item specifics” table of the attributes', 'wc-ebay-connector' ),
			'{sku}'               => __( 'SKU', 'wc-ebay-connector' ),
			'{store_name}'        => __( 'Site name', 'wc-ebay-connector' ),
		);
	}

	/**
	 * Full listing description (HTML).
	 *
	 * @param WC_Product $product Product (parent for variable products).
	 * @return string
	 */
	public static function render( WC_Product $product ) {
		$template = (string) WCEC_Settings::get( 'description_template' );
		if ( '' === trim( $template ) ) {
			$template = WCEC_Settings::default_template();
		}
		$html = strtr(
			$template,
			array(
				'{title}'             => esc_html( WCEC_Product_Data::title( $product ) ),
				'{description}'       => self::format( WCEC_Product_Data::raw_description( $product ) ),
				'{short_description}' => self::format( $product->get_short_description() ),
				'{attributes}'        => self::attributes_table( $product ),
				'{sku}'               => esc_html( $product->get_sku() ),
				'{store_name}'        => esc_html( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			)
		);
		$html = apply_filters( 'wcec_description_html', self::sanitize( $html ), $product );
		if ( strlen( $html ) > 500000 ) {
			$html = substr( $html, 0, 500000 );
		}
		return $html;
	}

	/**
	 * Prepare product content: shortcodes removed, paragraphs added.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	private static function format( $content ) {
		$content = strip_shortcodes( (string) $content );
		if ( '' === trim( $content ) ) {
			return '';
		}
		if ( ! preg_match( '/<(p|div|ul|ol|table|h[1-6]|br)[\s>\/]/i', $content ) ) {
			$content = wpautop( $content );
		}
		return $content;
	}

	/**
	 * HTML table of the product's item specifics.
	 *
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public static function attributes_table( WC_Product $product ) {
		$aspects = WCEC_Product_Data::aspects( $product, false );
		if ( empty( $aspects ) ) {
			return '';
		}
		$rows = '';
		foreach ( $aspects as $name => $values ) {
			$rows .= '<tr><td style="padding:6px 12px;border-bottom:1px solid #eee;font-weight:bold;">' . esc_html( $name ) . '</td><td style="padding:6px 12px;border-bottom:1px solid #eee;">' . esc_html( implode( ', ', (array) $values ) ) . '</td></tr>';
		}
		return '<h2 style="font-size:18px;margin:24px 0 8px;">Item specifics</h2><table style="border-collapse:collapse;width:100%;max-width:600px;">' . $rows . '</table>';
	}

	/**
	 * Keep listing-safe HTML only: no scripts, forms, iframes or links leaving eBay.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function sanitize( $html ) {
		$html = preg_replace( '/<!--.*?-->/s', '', (string) $html );
		$html = wp_kses_post( $html );
		// eBay does not allow links to outside websites: keep the text, drop the link.
		$html = preg_replace( '#<a\b[^>]*>(.*?)</a>#is', '$1', $html );
		return trim( $html );
	}
}
