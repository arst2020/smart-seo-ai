<?php
// Relay: one retry on DNS/connection failure, with the last known address.
ok( SSAI_GSC_Relay::net_error( 'cURL error 28: Resolving timed out after 10002 milliseconds' ), 'relay: DNS timeout is a network error' );
ok( SSAI_GSC_Relay::net_error( 'cURL error 6: Could not resolve host: gsc.example.com' ), 'relay: unknown host is a network error' );
ok( ! SSAI_GSC_Relay::net_error( 'Google error (403): forbidden' ), 'relay: Google answer is not a network error' );
$GLOBALS['ssai_test_options']['ssai_gsc'] = array( 'relay_url' => 'https://relay.test/', 'relay_key' => str_repeat( 'k', 40 ), 'site' => 'sc-domain:example.ir' );
$GLOBALS['ssai_test_options']['ssai_relay_ip'] = array( 'host' => 'relay.test', 'ip' => '203.0.113.5', 'at' => time() );
$GLOBALS['net_tries'] = 0;
$GLOBALS['ssai_wp_http'] = function ( $m, $url, $args ) {
	$GLOBALS['net_tries']++;
	if ( 1 === $GLOBALS['net_tries'] ) {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Resolving timed out after 10002 milliseconds' );
	}
	return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'ok' => true, 'data' => array( 'version' => '1.2.0' ) ) ) );
};
$r = SSAI_GSC_Relay::call( 'ping' );
ok( ! is_wp_error( $r ), 'relay: second try after a DNS timeout succeeds' );
eq( 2, $GLOBALS['net_tries'], 'relay: exactly one retry' );
$GLOBALS['net_tries'] = 0;
unset( $GLOBALS['ssai_test_options']['ssai_relay_ip'] );
$GLOBALS['ssai_wp_http'] = function () { $GLOBALS['net_tries']++; return new WP_Error( 'x', 'cURL error 6: Could not resolve host: relay.test' ); };
$r = SSAI_GSC_Relay::call( 'ping' );
ok( is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'DNS' ), 'relay: lasting DNS failure explained in Persian' );
eq( 2, $GLOBALS['net_tries'], 'relay: gives up after one retry' );
