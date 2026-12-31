<?php
// Bing keyword research: volume, weekly trend, related keywords.
require_once SSAI_DIR . 'includes/class-ssai-bing.php';
require_once SSAI_DIR . 'includes/class-ssai-rank.php';
if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) { return call_user_func( $GLOBALS['ssai_wp_http'], 'GET', $url, $args ); }
}
if ( ! function_exists( 'get_locale' ) ) {
	function get_locale() { return 'fa_IR'; }
}
eq( array( 'ir', 'fa-IR' ), SSAI_Bing::market(), 'Bing market from a Persian locale' );
$GLOBALS['ssai_test_options']['ssai_bing'] = array( 'key' => 'K', 'site' => 'https://www.example.ir/' );
$GLOBALS['bing_urls'] = array();
$GLOBALS['ssai_wp_http'] = function ( $m, $url, $args ) {
	$GLOBALS['bing_urls'][] = $url;
	$d = array();
	if ( false !== strpos( $url, '/GetKeyword?' ) ) {
		$d = array( 'Query' => 'dental implant', 'Impressions' => 1200, 'BroadImpressions' => 5400 );
	} elseif ( false !== strpos( $url, '/GetKeywordStats?' ) ) {
		$d = array( array( 'Date' => '/Date(1765000000000)/', 'Impressions' => 300, 'BroadImpressions' => 1300 ), array( 'Date' => '/Date(1764400000000)/', 'Impressions' => 250, 'BroadImpressions' => 1100 ) );
	} elseif ( false !== strpos( $url, '/GetRelatedKeywords?' ) ) {
		$d = array( array( 'Query' => 'Dental Implant', 'Impressions' => 9, 'BroadImpressions' => 9 ), array( 'Query' => 'implant cost', 'Impressions' => 90, 'BroadImpressions' => 400 ), array( 'Query' => 'implant near me', 'Impressions' => 300, 'BroadImpressions' => 700 ) );
	}
	return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'd' => $d ) ) );
};
$k = SSAI_Bing::keyword( '  dental   implant ', 'us', 'en-US' );
eq( 1200, $k['exact'], 'Bing keyword exact volume' );
eq( 5400, $k['broad'], 'Bing keyword broad volume' );
eq( '2025-11-29', $k['weeks'][0][0], 'Bing weekly trend sorted by date' );
eq( array( 'implant near me', 'implant cost' ), array_column( $k['related'], 0 ), 'Bing related keywords sorted, the query itself left out' );
ok( false !== strpos( $GLOBALS['bing_urls'][0], 'q=dental' ) && false !== strpos( $GLOBALS['bing_urls'][0], 'country=us' ) && false !== strpos( $GLOBALS['bing_urls'][0], 'startDate=' ), 'Bing keyword request has query, market and dates' );
$k = SSAI_Bing::keyword( 'x', 'bad!', 'nope' );
ok( false !== strpos( $GLOBALS['bing_urls'][3], 'country=ir' ) && false !== strpos( $GLOBALS['bing_urls'][3], 'language=fa-IR' ), 'Bing invalid market falls back to the site market' );
ok( is_wp_error( SSAI_Bing::keyword( '' ) ), 'Bing empty keyword refused' );
