<?php
/**
 * Minimal test runner + WordPress stubs for the plugin's pure logic (no WordPress install needed).
 * Run: php tests/run.php
 */
define( 'ABSPATH', sys_get_temp_dir() . '/' );
define( 'WPINC', 'wp-includes' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'SSAI_URL', './' );
define( 'SSAI_VERSION', 'test' );
define( 'SSAI_DIR', dirname( __DIR__ ) . '/' );

class WP_Error {
	public $code;
	public $msg;
	public $data;
	public function __construct( $code = '', $msg = '', $data = '' ) { $this->code = $code; $this->msg = $msg; $this->data = $data; }
	public function get_error_message() { return $this->msg; }
	public function get_error_code() { return $this->code; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function wp_parse_args( $a, $d ) { return array_merge( $d, (array) $a ); }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function home_url( $p = '' ) { return 'https://www.example.ir' . $p; }
function admin_url( $p = '' ) { return 'https://www.example.ir/wp-admin/' . $p; }
function add_query_arg( ...$x ) {
	if ( is_array( $x[0] ) ) { $a = $x[0]; $u = isset( $x[1] ) ? $x[1] : ''; } else { $a = array( $x[0] => $x[1] ); $u = isset( $x[2] ) ? $x[2] : ''; }
	return $u . ( false === strpos( $u, '?' ) ? '?' : '&' ) . http_build_query( $a );
}
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return (string) $s; }
function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d ); }
function wp_salt( $s ) { return 'test-salt-' . $s; }
function untrailingslashit( $s ) { return rtrim( $s, '/\\' ); }
function trailingslashit( $s ) { return untrailingslashit( $s ) . '/'; }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function wp_json_encode( $d, $f = 0 ) { return json_encode( $d, $f ); }
function __( $s ) { return $s; }
function wp_list_pluck( $l, $f ) { return array_map( function ( $o ) use ( $f ) { return is_array( $o ) ? $o[ $f ] : $o->$f; }, (array) $l ); }
$GLOBALS['ssai_test_options'] = array();
function get_option( $k, $d = false ) { return isset( $GLOBALS['ssai_test_options'][ $k ] ) ? $GLOBALS['ssai_test_options'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['ssai_test_options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['ssai_test_options'][ $k ] ); return true; }
function get_transient( $k ) { return false; }
function set_transient( $k, $v, $e = 0 ) { return true; }
function delete_transient( $k ) { return true; }
function add_action() {}
function remove_action() {}
function add_filter() {}
function apply_filters( $tag, $v ) { return $v; }
function current_user_can( $c ) { return true; }

$GLOBALS['ssai_tests'] = array( 'pass' => 0, 'fail' => 0 );
function ok( $cond, $name ) {
	if ( $cond ) {
		$GLOBALS['ssai_tests']['pass']++;
	} else {
		$GLOBALS['ssai_tests']['fail']++;
		fwrite( STDERR, "  FAIL: $name\n" );
	}
}
function eq( $a, $b, $name ) {
	ok( $a === $b, $name . ( $a === $b ? '' : ' — got ' . var_export( $a, true ) . ', want ' . var_export( $b, true ) ) );
}
