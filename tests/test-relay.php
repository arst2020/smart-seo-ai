<?php
// Search Console relay: the stand-alone relay app and the plugin's client, end to end with a fake Google.
foreach ( array( 'persian', 'gsc-import', 'gsc', 'gsc-relay' ) as $c ) {
	require_once SSAI_DIR . 'includes/class-ssai-' . $c . '.php';
}
if ( ! defined( 'SSAI_RELAY_LIB' ) ) {
	define( 'SSAI_RELAY_LIB', true );
}
require_once SSAI_DIR . 'relay/index.php';

$GLOBALS['ssai_wp_http'] = null;
if ( ! function_exists( 'wp_remote_post' ) ) {
	function wp_remote_post( $url, $args = array() ) { return call_user_func( $GLOBALS['ssai_wp_http'], 'POST', $url, $args ); }
	function wp_remote_request( $url, $args = array() ) { return call_user_func( $GLOBALS['ssai_wp_http'], isset( $args['method'] ) ? $args['method'] : 'GET', $url, $args ); }
	function wp_remote_retrieve_response_code( $r ) { return $r['response']['code']; }
	function wp_remote_retrieve_body( $r ) { return $r['body']; }
}

// ---- Fake Google
$pk = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
openssl_pkey_export( $pk, $pem );
$dir = sys_get_temp_dir() . '/ssai-relay-test-' . getmypid();
$key = str_repeat( 'k', 40 );
$cfg = array(
	'auth'            => 'service',
	'service_account' => array( 'client_email' => 'relay@p.iam.gserviceaccount.com', 'private_key' => $pem ),
	'clients'         => array( array( 'name' => 'site1', 'key' => $key, 'sites' => array( 'sc-domain:example.ir' ) ) ),
	'data_dir'        => $dir,
	'cache_minutes'   => 60,
);
$GLOBALS['g_calls'] = array();
$GLOBALS['g_down']  = false;
$GLOBALS['ssai_relay_http_mock'] = function ( $m, $url, $body, $h ) {
	$GLOBALS['g_calls'][] = $url;
	if ( $GLOBALS['g_down'] ) {
		return array( 'status' => 0, 'body' => '', 'error' => 'timeout' );
	}
	if ( false !== strpos( $url, 'oauth2' ) ) {
		parse_str( $body, $f );
		list( $hd, $cl, $sg ) = explode( '.', $f['assertion'] );
		$ok = openssl_verify( $hd . '.' . $cl, base64_decode( strtr( $sg, '-_', '+/' ) ), openssl_pkey_get_details( openssl_pkey_get_private( $GLOBALS['relay_pem'] ) )['key'], OPENSSL_ALGO_SHA256 );
		return 1 === $ok ? array( 'status' => 200, 'body' => '{"access_token":"tok1","expires_in":3600}', 'error' => '' ) : array( 'status' => 400, 'body' => '{"error":"invalid_grant"}', 'error' => '' );
	}
	if ( substr( $url, -6 ) === '/sites' ) {
		return array( 'status' => 200, 'body' => '{"siteEntry":[{"siteUrl":"sc-domain:example.ir","permissionLevel":"siteRestrictedUser"},{"siteUrl":"sc-domain:other.com","permissionLevel":"siteOwner"}]}', 'error' => '' );
	}
	if ( false !== strpos( $url, 'searchAnalytics' ) ) {
		$b = json_decode( $body, true );
		if ( isset( $b['dimensions'][0] ) && 'date' === $b['dimensions'][0] ) {
			$e = gmdate( 'Y-m-d', time() - 2 * 86400 );
			$rows = array();
			for ( $i = 0; $i < 56; $i++ ) {
				$rows[] = array( 'keys' => array( gmdate( 'Y-m-d', strtotime( $e . ' -' . $i . ' days' ) ) ), 'clicks' => $i < 28 ? 30 : 20, 'impressions' => 1000, 'ctr' => 0.03, 'position' => 10 );
			}
			return array( 'status' => 200, 'body' => json_encode( array( 'rows' => $rows ) ), 'error' => '' );
		}
		if ( isset( $b['dimensions'][0] ) && 'page' === $b['dimensions'][0] ) {
			return array( 'status' => 200, 'body' => '{"rows":[{"keys":["https://drmasoudiclinic.com/a/"],"clicks":12,"impressions":300,"ctr":0.04,"position":4.5}]}', 'error' => '' );
		}
		if ( isset( $b['rowLimit'] ) && 99999 === $b['rowLimit'] ) {
			return array( 'status' => 400, 'body' => '{"error":{"message":"rowLimit too big"}}', 'error' => '' );
		}
		return array( 'status' => 200, 'body' => '{"rows":[{"keys":["seo"],"clicks":5,"impressions":50,"ctr":0.1,"position":3.2}]}', 'error' => '' );
	}
	return array( 'status' => 404, 'body' => '', 'error' => '' );
};
$GLOBALS['relay_pem'] = $pem;

$sign = function ( $raw, $k = null, $t = null ) use ( $key ) {
	$t = null === $t ? time() : $t;
	return array( (string) $t, hash_hmac( 'sha256', $t . "\n" . $raw, null === $k ? $key : $k ) );
};
$run = function ( $req, $k = null, $t = null ) use ( $cfg, $sign ) {
	$raw = json_encode( $req );
	list( $tt, $sg ) = $sign( $raw, $k, $t );
	return ssai_relay_handle( $cfg, $raw, $tt, $sg );
};

// ---- Relay app
$r = $run( array( 'op' => 'ping' ), str_repeat( 'x', 40 ) );
eq( $r[0], 401, 'relay: wrong key refused' );
$r = $run( array( 'op' => 'ping' ), null, time() - 1000 );
eq( $r[0], 401, 'relay: old timestamp refused' );
$r = $run( array( 'op' => 'ping' ) );
ok( 200 === $r[0] && 'relay@p.iam.gserviceaccount.com' === $r[1]['data']['account'], 'relay: ping signs a JWT Google accepts' );
$r = $run( array( 'op' => 'sites' ) );
eq( array_column( $r[1]['data']['siteEntry'], 'siteUrl' ), array( 'sc-domain:example.ir' ), 'relay: sites limited to the key\'s properties' );
$r = $run( array( 'op' => 'query', 'site' => 'sc-domain:other.com', 'body' => array( 'startDate' => '2026-11-01' ) ) );
eq( $r[0], 403, 'relay: other property refused' );
$r = $run( array( 'op' => 'inspect', 'body' => array( 'inspectionUrl' => 'https://x', 'siteUrl' => 'sc-domain:other.com' ) ) );
eq( $r[0], 403, 'relay: inspection of other property refused' );
$r = $run( array( 'op' => 'fetch', 'body' => array( 'url' => 'https://evil' ) ) );
eq( $r[0], 400, 'relay: no other operations' );

$q = array( 'op' => 'query', 'site' => 'sc-domain:example.ir', 'body' => array( 'startDate' => '2026-11-01', 'endDate' => '2026-11-28', 'dimensions' => array( 'query' ) ) );
$GLOBALS['g_calls'] = array();
$r = $run( $q );
ok( 200 === $r[0] && 5 === $r[1]['data']['rows'][0]['clicks'] && ! $r[1]['cached'], 'relay: query answered from Google' );
$r = $run( $q );
ok( $r[1]['cached'] && 1 === count( array_filter( $GLOBALS['g_calls'], function ( $u ) { return false !== strpos( $u, 'searchAnalytics' ); } ) ), 'relay: repeat served from cache' );

$cfg0                  = $cfg;
$cfg0['cache_minutes'] = 0;
$GLOBALS['g_down']     = true;
$raw = json_encode( $q );
list( $tt, $sg ) = $sign( $raw );
$r = ssai_relay_handle( $cfg0, $raw, $tt, $sg );
ok( 200 === $r[0] && ! empty( $r[1]['stale'] ) && 5 === $r[1]['data']['rows'][0]['clicks'], 'relay: Google down -> last good answer, marked stale' );
$q2 = $q;
$q2['body']['startDate'] = '2026-10-01';
$raw = json_encode( $q2 );
list( $tt, $sg ) = $sign( $raw );
$r = ssai_relay_handle( $cfg0, $raw, $tt, $sg );
eq( $r[0], 502, 'relay: Google down and nothing cached -> error' );
$GLOBALS['g_down'] = false;
ok( ! is_readable( $dir . '/token.json' ) && 0 === strpos( (string) file_get_contents( $dir . '/token.php' ), '<?php exit; ?>' ), 'relay: stored files are PHP that exits' );

$bad = ssai_relay_config();
ok( is_string( $bad ), 'relay: missing config.php reported' );

// ---- Plugin client, end to end: WordPress HTTP -> relay handler
$GLOBALS['ssai_wp_http'] = function ( $m, $url, $args ) use ( $cfg ) {
	if ( 0 === strpos( $url, 'https://relay.test/' ) ) {
		$r = ssai_relay_handle( $cfg, $args['body'], $args['headers']['X-SSAI-Time'], $args['headers']['X-SSAI-Signature'] );
		return array( 'response' => array( 'code' => $r[0] ), 'body' => json_encode( $r[1] ) );
	}
	return new WP_Error( 'http', 'cURL error 7: connection refused' ); // The site's own server cannot reach Google.
};

ok( SSAI_GSC_Relay::valid_url( 'https://gsc.example.com/' ) && ! SSAI_GSC_Relay::valid_url( 'http://gsc.example.com/' ) && ! SSAI_GSC_Relay::valid_url( 'gsc.example.com' ), 'client: relay URL must be https' );

$GLOBALS['ssai_test_options']['ssai_gsc'] = array( 'relay_url' => 'https://relay.test/', 'relay_key' => $key, 'site' => 'sc-domain:example.ir' );
ok( SSAI_GSC::connected() && ! SSAI_GSC::has_direct(), 'client: relay alone counts as connected' );
$r = SSAI_GSC::query( array( 'startDate' => '2026-11-01', 'endDate' => '2026-11-28', 'dimensions' => array( 'query' ) ) );
ok( ! is_wp_error( $r ) && 5 === $r['rows'][0]['clicks'], 'client: query through relay' );
$s = SSAI_GSC::sites();
eq( count( $s ), 1, 'client: properties through relay' );
eq( SSAI_GSC_Relay::source_label(), 'سرور واسط', 'client: source recorded' );

// This server's clock is 20 minutes off -> first request refused, retried with the relay's time.
$GLOBALS['ssai_wp_http'] = function ( $m, $url, $args ) use ( $cfg ) {
	$GLOBALS['relay_hits'] = isset( $GLOBALS['relay_hits'] ) ? $GLOBALS['relay_hits'] + 1 : 1;
	$r = ssai_relay_handle( $cfg, $args['body'], $args['headers']['X-SSAI-Time'], $args['headers']['X-SSAI-Signature'], time() + 1200 );
	return array( 'response' => array( 'code' => $r[0] ), 'body' => json_encode( $r[1] ) );
};
$GLOBALS['relay_hits'] = 0;
$r = SSAI_GSC::query( array( 'startDate' => '2026-11-03', 'endDate' => '2026-11-28' ) );
ok( ! is_wp_error( $r ) && 2 === $GLOBALS['relay_hits'], 'client: clock difference corrected with one retry' );

// A firewall removed the custom headers -> the query-string copy is used.
$GLOBALS['ssai_wp_http'] = function ( $m, $url, $args ) use ( $cfg ) {
	parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
	$r = ssai_relay_handle( $cfg, $args['body'], isset( $q['t'] ) ? $q['t'] : '', isset( $q['s'] ) ? $q['s'] : '' );
	return array( 'response' => array( 'code' => $r[0] ), 'body' => json_encode( $r[1] ) );
};
$r = SSAI_GSC::query( array( 'startDate' => '2026-11-04', 'endDate' => '2026-11-28' ) );
ok( ! is_wp_error( $r ), 'client: works when headers are stripped' );

// Relay refuses a signature made with another key, even with a correct time.
$raw = json_encode( array( 'op' => 'ping' ) );
$r   = ssai_relay_handle( $cfg, $raw, (string) time(), hash_hmac( 'sha256', time() . "\n" . $raw, str_repeat( 'w', 40 ) ) );
ok( 401 === $r[0] && 'bad_key' === $r[1]['code'] && ! isset( $r[1]['now'] ), 'relay: wrong key gives bad_key, no clock' );

$GLOBALS['ssai_wp_http'] = function ( $m, $url, $args ) use ( $cfg ) {
	if ( 0 === strpos( $url, 'https://relay.test/' ) ) {
		$r = ssai_relay_handle( $cfg, $args['body'], $args['headers']['X-SSAI-Time'], $args['headers']['X-SSAI-Signature'] );
		return array( 'response' => array( 'code' => $r[0] ), 'body' => json_encode( $r[1] ) );
	}
	return new WP_Error( 'http', 'cURL error 7: connection refused' );
};

// Live site data through the relay: every caller of SSAI_GSC_Import::site() gets it.
require_once SSAI_DIR . 'includes/class-ssai-gsc-live.php';
require_once SSAI_DIR . 'includes/class-ssai-dashboard.php';
$GLOBALS['ssai_test_options']['ssai_gsc_period'] = 28;
$lv = SSAI_GSC_Live::site( true );
ok( is_array( $lv ) && 28 === count( $lv['dates'] ) && 840 === $lv['totals']['clicks'] && 28 === $lv['period'], 'live: 28-day period totals' );
ok( is_array( $lv ) && 1 === count( $lv['pages'] ) && 12 === $lv['pages'][ SSAI_GSC_Import::url_key( 'https://drmasoudiclinic.com/a/' ) ]['clicks'], 'live: pages keyed like an import' );
ok( is_array( $lv ) && $lv['compare'] && null !== $lv['prev_totals'], 'live: previous period compared' );
$GLOBALS['ssai_test_options']['ssai_gsc_period'] = 90;
$lv = SSAI_GSC_Live::site( true );
ok( is_array( $lv ) && 90 === count( $lv['dates'] ) && 90 === $lv['period'], 'live: period setting changes the range' );
$GLOBALS['ssai_test_options']['ssai_gsc_period'] = 480;
$lv = SSAI_GSC_Live::site( true );
ok( is_array( $lv ) && ! $lv['compare'] && null === $lv['prev_totals'], 'live: 16 months has no earlier period to compare' );
$GLOBALS['ssai_test_options']['ssai_gsc_period'] = 12345;
eq( SSAI_GSC_Live::period(), 90, 'live: unknown period falls back to 3 months' );
$GLOBALS['ssai_test_options']['ssai_gsc_import_site'] = array( 'time' => 1, 'dates' => array(), 'pages' => array(), 'queries' => array(), 'range' => 'old export' );
$st = SSAI_GSC_Import::site( true );
eq( $st['range'], 'old export', 'live: stored export still readable' );
ok( 56 <= count( SSAI_GSC_Import::daily() ), 'live: Google days copied into the daily archive' );
unset( $GLOBALS['ssai_test_options']['ssai_gsc_import_site'], $GLOBALS['ssai_test_options']['ssai_gsc_period'] );

// Direct service account that works but sees no property -> the relay's list is used.
$GLOBALS['ssai_test_options']['ssai_gsc']['sa_json'] = json_encode( array( 'client_email' => 'sa@x.iam.gserviceaccount.com', 'private_key' => $pem ) );
$GLOBALS['ssai_wp_http'] = function ( $m, $url, $args ) use ( $cfg ) {
	if ( 0 === strpos( $url, 'https://relay.test/' ) ) {
		$r = ssai_relay_handle( $cfg, $args['body'], $args['headers']['X-SSAI-Time'], $args['headers']['X-SSAI-Signature'] );
		return array( 'response' => array( 'code' => $r[0] ), 'body' => json_encode( $r[1] ) );
	}
	if ( false !== strpos( $url, 'oauth2.googleapis.com/token' ) ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => '{"access_token":"d1","expires_in":3600}' );
	}
	if ( '/sites' === substr( $url, -6 ) ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => '{}' );
	}
	return new WP_Error( 'http', 'unexpected ' . $url );
};
$s = SSAI_GSC::sites();
ok( ! is_wp_error( $s ) && 1 === count( $s ) && 'sc-domain:example.ir' === $s[0]['siteUrl'], 'client: empty direct property list -> relay list' );
$GLOBALS['ssai_test_options']['ssai_gsc']['sa_json'] = '';
$GLOBALS['ssai_wp_http'] = function ( $m, $url, $args ) use ( $cfg ) {
	if ( 0 === strpos( $url, 'https://relay.test/' ) ) {
		$r = ssai_relay_handle( $cfg, $args['body'], $args['headers']['X-SSAI-Time'], $args['headers']['X-SSAI-Signature'] );
		return array( 'response' => array( 'code' => $r[0] ), 'body' => json_encode( $r[1] ) );
	}
	return new WP_Error( 'http', 'cURL error 7: connection refused' );
};

// Direct connection that fails (bad service-account key) -> relay used.
$GLOBALS['ssai_test_options']['ssai_gsc']['sa_json'] = json_encode( array( 'client_email' => 'a@b.c', 'private_key' => 'broken' ) );
unset( $GLOBALS['ssai_test_options'][ SSAI_GSC_Relay::STATUS ] );
ok( SSAI_GSC::has_direct(), 'client: direct credentials present' );
$r = SSAI_GSC::query( array( 'startDate' => '2026-11-02', 'endDate' => '2026-11-28' ) );
$st = SSAI_GSC_Relay::status();
ok( ! is_wp_error( $r ) && $st['direct']['fail'] && 'relay' === $st['source'], 'client: direct fails -> relay answers' );
ok( ! SSAI_GSC_Relay::problems(), 'client: no alert for a fresh failure' );
ok( 1 === count( SSAI_GSC_Relay::problems( time() + 3 * DAY_IN_SECONDS ) ), 'client: alert after two days of direct failure' );

// A bad query is not retried through the relay and gives the relay's error.
$GLOBALS['ssai_test_options']['ssai_gsc']['sa_json'] = '';
$r = SSAI_GSC::query( array( 'startDate' => '2026-11-01', 'rowLimit' => 99999 ) );
ok( is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'rowLimit' ), 'client: Google query error passed on' );

// Wrong key -> clear message.
$GLOBALS['ssai_test_options']['ssai_gsc']['relay_key'] = str_repeat( 'z', 40 );
$r = SSAI_GSC::query( array( 'startDate' => '2026-11-01' ) );
ok( is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'کلید افزونه' ), 'client: wrong key explained' );

// Both down -> both reasons.
$GLOBALS['ssai_test_options']['ssai_gsc']['sa_json']   = json_encode( array( 'client_email' => 'a@b.c', 'private_key' => 'broken' ) );
$r = SSAI_GSC::query( array( 'startDate' => '2026-11-01' ) );
ok( is_wp_error( $r ) && 'ssai_gsc_both' === $r->get_error_code(), 'client: both failing -> combined error' );

unset( $GLOBALS['ssai_test_options']['ssai_gsc'], $GLOBALS['ssai_test_options'][ SSAI_GSC_Relay::STATUS ] );
array_map( 'unlink', glob( $dir . '/*' ) + glob( $dir . '/.htaccess' ) );
@rmdir( $dir );
