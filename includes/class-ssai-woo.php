<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce and Google merchant-listing additions:
 * - Variable products as ProductGroup + hasVariant (each variation with its own price, stock, colour/size…).
 * - Sale price window (validFrom / priceValidUntil) and the regular price as StrikethroughPrice.
 * - Product.category from the product category path.
 * - Out-of-stock policy: keep indexed (default), or after N days out of stock: noindex, 301 to the
 *   product category, or 410 Gone.
 * Also the [ssai_preferred_source] shortcode (Google "preferred sources" link).
 */
class SSAI_Woo {

	const OPT  = 'ssai_woo';
	const META = '_ssai_oos_since';
	const MAX_VARIANTS = 50;

	public static function settings() {
		$o = get_option( self::OPT );
		return wp_parse_args( is_array( $o ) ? $o : array(), array( 'variants' => 1, 'oos' => 'keep', 'oos_days' => 60 ) );
	}

	public static function init() {
		add_shortcode( 'ssai_preferred_source', array( __CLASS__, 'preferred_source' ) );
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'stock_changed' ), 10, 2 );
		add_filter( 'ssai_post_noindex', array( __CLASS__, 'noindex' ), 10, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'redirect' ), 5 );
	}

	/* ------------------------------------------------------------ Out of stock */

	public static function stock_changed( $product_id, $status ) {
		if ( 'outofstock' === $status ) {
			if ( ! get_post_meta( $product_id, self::META, true ) ) {
				update_post_meta( $product_id, self::META, time() );
			}
		} else {
			delete_post_meta( $product_id, self::META );
		}
	}

	/** Days the product has been out of stock (null = in stock). */
	public static function oos_days( $product_id ) {
		if ( 'product' !== get_post_type( $product_id ) || 'outofstock' !== get_post_meta( $product_id, '_stock_status', true ) ) {
			return null;
		}
		$since = (int) get_post_meta( $product_id, self::META, true );
		if ( ! $since ) {
			// Out of stock since before this feature: start counting now (never act on old products at once).
			update_post_meta( $product_id, self::META, time() );
			return 0;
		}
		return (int) floor( ( time() - $since ) / DAY_IN_SECONDS );
	}

	/** True when the policy applies to this product now. */
	public static function policy_applies( $product_id ) {
		$s = self::settings();
		if ( 'keep' === $s['oos'] ) {
			return false;
		}
		$d = self::oos_days( $product_id );
		return null !== $d && $d >= max( 1, (int) $s['oos_days'] );
	}

	public static function noindex( $noindex, $post_id ) {
		return $noindex || self::policy_applies( $post_id );
	}

	public static function redirect() {
		if ( ! is_singular( 'product' ) || is_admin() ) {
			return;
		}
		$id = get_queried_object_id();
		$s  = self::settings();
		if ( ! in_array( $s['oos'], array( 'redirect', 'gone' ), true ) || ! self::policy_applies( $id ) || current_user_can( 'edit_post', $id ) ) {
			return;
		}
		if ( 'gone' === $s['oos'] ) {
			status_header( 410 );
			nocache_headers();
			return; // The theme renders the page with status 410.
		}
		$cat = self::primary_cat( $id );
		$to  = $cat ? get_term_link( $cat ) : ( function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' ) );
		if ( $to && ! is_wp_error( $to ) ) {
			wp_safe_redirect( $to, 301, 'Smart SEO AI' );
			exit;
		}
	}

	/* ------------------------------------------------------------ Schema */

	/** Deepest product category of a product (Rank Math / Yoast primary category first). */
	public static function primary_cat( $product_id ) {
		foreach ( array( 'rank_math_primary_product_cat', '_yoast_wpseo_primary_product_cat' ) as $k ) {
			$p = (int) get_post_meta( $product_id, $k, true );
			if ( $p ) {
				$t = get_term( $p, 'product_cat' );
				if ( $t && ! is_wp_error( $t ) ) {
					return $t;
				}
			}
		}
		$terms = get_the_terms( $product_id, 'product_cat' );
		if ( ! $terms || is_wp_error( $terms ) ) {
			return null;
		}
		$best  = null;
		$depth = -1;
		foreach ( $terms as $t ) {
			$d = count( get_ancestors( $t->term_id, 'product_cat' ) );
			if ( $d > $depth ) {
				$best  = $t;
				$depth = $d;
			}
		}
		return $best;
	}

	/** "Parent > Child" path of the primary category. */
	public static function category_path( $product_id ) {
		$t = self::primary_cat( $product_id );
		if ( ! $t ) {
			return '';
		}
		$names = array();
		foreach ( array_reverse( get_ancestors( $t->term_id, 'product_cat' ) ) as $a ) {
			$at = get_term( $a, 'product_cat' );
			if ( $at && ! is_wp_error( $at ) ) {
				$names[] = $at->name;
			}
		}
		$names[] = $t->name;
		return html_entity_decode( implode( ' > ', $names ), ENT_QUOTES, 'UTF-8' );
	}

	private static function price( $p ) {
		return rtrim( rtrim( number_format( (float) $p, 2, '.', '' ), '0' ), '.' );
	}

	/** Offer for a simple product or a variation (sale window and strikethrough price included). */
	public static function offer( $prod, $url ) {
		if ( '' === (string) $prod->get_price() ) {
			return null;
		}
		$cur               = get_woocommerce_currency();
		list( $c, $price ) = SSAI_Schema::currency( $cur, $prod->get_price() );
		$stock             = $prod->get_stock_status();
		$o                 = array(
			'@type'         => 'Offer',
			'price'         => self::price( $price ),
			'priceCurrency' => $c,
			'availability'  => 'https://schema.org/' . ( 'outofstock' === $stock ? 'OutOfStock' : ( 'onbackorder' === $stock ? 'BackOrder' : 'InStock' ) ),
			'itemCondition' => 'https://schema.org/NewCondition',
			'url'           => $url,
			'seller'        => array( '@id' => SSAI_Schema::entity_id() ),
		);
		$o = self::sale( $o, $prod, $c );
		if ( empty( $o['priceValidUntil'] ) ) {
			$o['priceValidUntil'] = gmdate( 'Y-12-31', strtotime( '+1 year' ) );
		}
		return $o;
	}

	/** On sale: validFrom / priceValidUntil and the regular price as StrikethroughPrice. */
	public static function sale( $o, $prod, $c ) {
		if ( ! $prod->is_on_sale() || '' === (string) $prod->get_regular_price() ) {
			return $o;
		}
		$from = $prod->get_date_on_sale_from();
		$to   = $prod->get_date_on_sale_to();
		if ( $from ) {
			$o['validFrom'] = $from->date( 'c' );
		}
		if ( $to ) {
			$o['priceValidUntil'] = $to->date( 'Y-m-d' );
		}
		list( , $reg ) = SSAI_Schema::currency( get_woocommerce_currency(), $prod->get_regular_price() );
		if ( (float) $reg > (float) $o['price'] ) {
			$o['priceSpecification'] = array(
				array(
					'@type'         => 'UnitPriceSpecification',
					'price'         => $o['price'],
					'priceCurrency' => $c,
				),
				array(
					'@type'         => 'UnitPriceSpecification',
					'priceType'     => 'https://schema.org/StrikethroughPrice',
					'price'         => self::price( $reg ),
					'priceCurrency' => $c,
				),
			);
		}
		return $o;
	}

	/** schema.org property for a variation attribute name, or '' (then additionalProperty). */
	public static function attr_prop( $name ) {
		$n = mb_strtolower( (string) $name );
		$map = array(
			'color'          => '/colou?r|رنگ|farbe/u',
			'size'           => '/size|سایز|اندازه|größe|grosse/u',
			'material'       => '/material|جنس|متریال/u',
			'pattern'        => '/pattern|طرح|نقش|muster/u',
			'suggestedAge'   => '/\bage\b|سن|رده سنی/u',
			'suggestedGender' => '/gender|جنسیت/u',
		);
		foreach ( $map as $prop => $re ) {
			if ( preg_match( $re, $n ) ) {
				return $prop;
			}
		}
		return '';
	}

	/** Called at the end of SSAI_Schema::product(). */
	public static function enhance( $n, $prod, $url ) {
		$cat = self::category_path( $prod->get_id() );
		if ( '' !== $cat ) {
			$n['category'] = $cat;
		}
		if ( ! $prod->is_type( 'variable' ) ) {
			if ( isset( $n['offers']['@type'] ) && 'Offer' === $n['offers']['@type'] ) {
				$n['offers'] = self::sale( $n['offers'], $prod, $n['offers']['priceCurrency'] );
			}
			return $n;
		}
		if ( ! self::settings()['variants'] ) {
			return $n;
		}
		$ids = $prod->get_children();
		if ( ! $ids || count( $ids ) > self::MAX_VARIANTS ) {
			return $n; // Many variations: keep the AggregateOffer (lighter page).
		}
		$variants = array();
		$varies   = array();
		foreach ( $ids as $vid ) {
			$v = wc_get_product( $vid );
			if ( ! $v || ! $v->exists() || 'publish' !== get_post_status( $vid ) || '' === (string) $v->get_price() ) {
				continue;
			}
			$vurl = $v->get_permalink();
			$node = array(
				'@type' => 'Product',
				'@id'   => $url . '#variant-' . $vid,
				'name'  => wp_strip_all_tags( $v->get_name() ),
				'url'   => $vurl,
			);
			if ( $v->get_sku() && $v->get_sku() !== $prod->get_sku() ) {
				$node['sku'] = $v->get_sku();
			}
			if ( method_exists( $v, 'get_global_unique_id' ) && $v->get_global_unique_id() ) {
				$node['gtin'] = $v->get_global_unique_id();
			}
			$img = $v->get_image_id() ? wp_get_attachment_image_url( $v->get_image_id(), 'full' ) : '';
			if ( $img ) {
				$node['image'] = $img;
			}
			foreach ( $v->get_variation_attributes() as $key => $val ) {
				$tax   = str_replace( 'attribute_', '', $key );
				$label = taxonomy_exists( $tax ) ? wc_attribute_label( $tax ) : wc_attribute_label( $tax, $prod );
				$value = $val;
				if ( taxonomy_exists( $tax ) ) {
					$t     = get_term_by( 'slug', $val, $tax );
					$value = $t ? $t->name : $val;
				}
				if ( '' === (string) $value ) {
					continue; // "Any" value.
				}
				$prop = self::attr_prop( $label . ' ' . $tax );
				if ( $prop ) {
					$node[ $prop ]   = html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
					$varies[ $prop ] = 'https://schema.org/' . $prop;
				} else {
					$node['additionalProperty'][] = array( '@type' => 'PropertyValue', 'name' => $label, 'value' => $value );
				}
			}
			$o = self::offer( $v, $vurl );
			if ( $o ) {
				$node['offers'] = $o;
			}
			$variants[] = $node;
		}
		if ( count( $variants ) < 2 ) {
			return $n;
		}
		$n['@type']          = 'ProductGroup';
		$n['productGroupID'] = $prod->get_sku() ? $prod->get_sku() : (string) $prod->get_id();
		if ( $varies ) {
			$n['variesBy'] = array_values( $varies );
		}
		$n['hasVariant'] = $variants;
		unset( $n['offers'] );
		return $n;
	}

	/* ------------------------------------------------------------ Preferred sources */

	/**
	 * [ssai_preferred_source label="..."] – link that opens Google's source preferences for this site,
	 * so readers can add it as a preferred source (Top Stories / AI Mode). No external script is loaded.
	 */
	public static function preferred_source( $atts ) {
		$a    = shortcode_atts( array( 'label' => 'افزودن به منابع ترجیحی من در گوگل', 'style' => 'button' ), $atts, 'ssai_preferred_source' );
		$host = preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$url  = 'https://www.google.com/preferences/source?q=' . rawurlencode( $host );
		$css  = 'button' === $a['style'] ? 'display:inline-flex;align-items:center;gap:8px;padding:8px 14px;border:1px solid #dadce0;border-radius:999px;background:#fff;color:#1f1f1f;text-decoration:none;font-size:14px;line-height:1.4' : '';
		$icon = '<svg width="18" height="18" viewBox="0 0 24 24" aria-hidden="true"><path fill="#4285F4" d="M12 2l2.9 6.3 6.9.7-5.2 4.6 1.5 6.8L12 17l-6.1 3.4 1.5-6.8L2.2 9l6.9-.7z"/></svg>';
		return '<a class="ssai-preferred-source" href="' . esc_url( $url ) . '" target="_blank" rel="noopener" style="' . esc_attr( $css ) . '">' . ( 'button' === $a['style'] ? $icon : '' ) . esc_html( $a['label'] ) . '</a>';
	}
}
