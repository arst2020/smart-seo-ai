<?php
require_once SSAI_DIR . 'includes/class-ssai-woo.php';
if ( ! class_exists( 'SSAI_Schema' ) ) {
	class SSAI_Schema {
		public static function currency( $c, $p ) { return 'IRT' === $c ? array( 'IRR', (float) $p * 10 ) : array( $c, (float) $p ); }
		public static function entity_id() { return 'https://example.ir/#org'; }
	}
}
if ( ! function_exists( 'get_woocommerce_currency' ) ) {
	function get_woocommerce_currency() { return 'IRT'; }
}
class SSAI_Test_Date { private $t; function __construct( $t ) { $this->t = $t; } function date( $f ) { return gmdate( $f, $this->t ); } }
class SSAI_Test_Product {
	public $sale = true;
	function is_on_sale() { return $this->sale; }
	function get_regular_price() { return '1200000'; }
	function get_price() { return '900000'; }
	function get_stock_status() { return 'instock'; }
	function get_date_on_sale_from() { return new SSAI_Test_Date( gmmktime( 0, 0, 0, 12, 1, 2026 ) ); }
	function get_date_on_sale_to() { return new SSAI_Test_Date( gmmktime( 0, 0, 0, 12, 20, 2026 ) ); }
}
eq( SSAI_Woo::attr_prop( 'رنگ pa_color' ), 'color', 'colour attribute' );
eq( SSAI_Woo::attr_prop( 'سایز pa_size' ), 'size', 'size attribute' );
eq( SSAI_Woo::attr_prop( 'گارانتی pa_warranty' ), '', 'other attribute goes to additionalProperty' );
$o = SSAI_Woo::offer( new SSAI_Test_Product(), 'https://example.ir/p' );
eq( $o['price'], '9000000', 'Toman converted to Rial' );
eq( $o['priceValidUntil'], '2026-12-20', 'sale end date' );
ok( 0 === strpos( $o['validFrom'], '2026-12-01' ), 'sale start date' );
eq( $o['priceSpecification'][1]['priceType'], 'https://schema.org/StrikethroughPrice', 'regular price as strikethrough' );
eq( $o['priceSpecification'][1]['price'], '12000000', 'strikethrough price converted' );
$p       = new SSAI_Test_Product();
$p->sale = false;
$o       = SSAI_Woo::offer( $p, 'https://example.ir/p' );
ok( ! isset( $o['priceSpecification'] ) && ! isset( $o['validFrom'] ), 'no sale fields when not on sale' );
