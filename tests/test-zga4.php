<?php
// Google Analytics 4 module: relay operations (1.2.0) and the plugin's aggregation, findings and error texts.
// Runs after test-relay.php (which defines the fake wp_remote_* functions).
foreach ( array( 'persian', 'gsc-import', 'gsc', 'gsc-relay', 'ga4' ) as $c ) {
	require_once SSAI_DIR . 'includes/class-ssai-' . $c . '.php';
}
if ( ! defined( 'SSAI_RELAY_LIB' ) ) {
	define( 'SSAI_RELAY_LIB', true );
}
require_once SSAI_DIR . 'relay/index.php';

$ga_report = array(
	'metricHeaders' => array( array( 'name' => 'sessions' ), array( 'name' => 'engagedSessions' ), array( 'name' => 'activeUsers' ), array( 'name' => 'keyEvents' ), array( 'name' => 'totalRevenue' ), array( 'name' => 'userEngagementDuration' ) ),
	'rows'          => array(
		array( 'dimensionValues' => array( array( 'value' => '/implant/' ), array( 'value' => 'Organic Search' ) ), 'metricValues' => array( array( 'value' => '100' ), array( 'value' => '30' ), array( 'value' => '90' ), array( 'value' => '0' ), array( 'value' => '0' ), array( 'value' => '900' ) ) ),
		array( 'dimensionValues' => array( array( 'value' => '/implant/?utm=x' ), array( 'value' => 'Direct' ) ), 'metricValues' => array( array( 'value' => '20' ), array( 'value' => '15' ), array( 'value' => '18' ), array( 'value' => '1' ), array( 'value' => '0' ), array( 'value' => '300' ) ) ),
		array( 'dimensionValues' => array( array( 'value' => '/%D9%84%D9%85%DB%8C%D9%86%D8%AA' ), array( 'value' => 'Organic Search' ) ), 'metricValues' => array( array( 'value' => '40' ), array( 'value' => '32' ), array( 'value' => '38' ), array( 'value' => '5' ), array( 'value' => '0' ), array( 'value' => '2000' ) ) ),
		array( 'dimensionValues' => array( array( 'value' => '(not set)' ), array( 'value' => 'Organic Search' ) ), 'metricValues' => array( array( 'value' => '7' ), array( 'value' => '0' ), array( 'value' => '7' ), array( 'value' => '0' ), array( 'value' => '0' ), array( 'value' => '0' ) ) ),
	),
);

// ---- Relay: ga_properties filtered per client, ga_report only for allowed properties.
$gdir = sys_get_temp_dir() . '/ssai-relay-ga-' . getmypid();
$pk   = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
openssl_pkey_export( $pk, $gpem );
$gkey = str_repeat( 'g', 40 );
@mkdir( $gdir, 0700, true );
file_put_contents( $gdir . '/config.php', '<?php return ' . var_export(
	array(
		'auth'            => 'service',
		'service_account' => array( 'client_email' => 'relay@p.iam.gserviceaccount.com', 'private_key' => $gpem ),
		'clients'         => array( 'site1' => array( 'key' => $gkey, 'sites' => array( 'sc-domain:example.ir' ), 'ga' => array( '111' ) ) ),
		'data_dir'        => $gdir,
		'cache_minutes'   => 60,
	),
	true
) . ';' );
$gcfg = ssai_relay_config( $gdir . '/config.php' );
$GLOBALS['ga_seen'] = array();
$GLOBALS['ssai_relay_http_mock'] = function ( $m, $url, $body, $h ) use ( $ga_report ) {
	$GLOBALS['ga_seen'][] = array( $url, $body );
	if ( false !== strpos( $url, 'oauth2' ) ) {
		parse_str( $body, $f );
		$cl = json_decode( base64_decode( strtr( explode( '.', $f['assertion'] )[1], '-_', '+/' ) ), true );
		$GLOBALS['ga_scope'] = $cl['scope'];
		return array( 'status' => 200, 'body' => '{"access_token":"tokga","expires_in":3600}', 'error' => '' );
	}
	if ( false !== strpos( $url, 'accountSummaries' ) ) {
		return array( 'status' => 200, 'body' => json_encode( array( 'accountSummaries' => array( array( 'displayName' => 'Clinic', 'propertySummaries' => array( array( 'property' => 'properties/111', 'displayName' => 'drmasoudiclinic.com' ), array( 'property' => 'properties/222', 'displayName' => 'other' ) ) ) ) ) ), 'error' => '' );
	}
	if ( false !== strpos( $url, 'properties/111:runReport' ) ) {
		return array( 'status' => 200, 'body' => json_encode( $ga_report ), 'error' => '' );
	}
	return array( 'status' => 404, 'body' => '{"error":{"message":"not found"}}', 'error' => '' );
};
$req = function ( $op, $site = '', $body = array() ) use ( $gcfg, $gkey ) {
	$raw = json_encode( array( 'op' => $op, 'site' => $site, 'body' => (object) $body ) );
	$t   = (string) time();
	return ssai_relay_handle( $gcfg, $raw, $t, hash_hmac( 'sha256', $t . "\n" . $raw, $gkey ) );
};
$r = $req( 'ga_properties' );
eq( 200, $r[0], 'relay ga_properties ok' );
eq( array( 'properties/111' ), array_column( $r[1]['data']['accountSummaries'][0]['propertySummaries'], 'property' ), 'relay ga_properties filtered to the client\'s list' );
ok( false !== strpos( $GLOBALS['ga_scope'], 'analytics.readonly' ) && false !== strpos( $GLOBALS['ga_scope'], 'webmasters.readonly' ), 'relay service token asks for both scopes' );
$r = $req( 'ga_report', '111', array( 'limit' => 10 ) );
eq( 200, $r[0], 'relay ga_report for an allowed property (bare id accepted)' );
$r = $req( 'ga_report', 'properties/222', array() );
eq( 403, $r[0], 'relay ga_report refused for a property not in the list' );
$r = $req( 'ga_report', '../x', array() );
eq( 403, $r[0], 'relay ga_report refuses a non-numeric property' );
eq( 'properties/123', ssai_relay_ga_id( '123' ), 'relay ga id normalised' );
$r = $req( 'ping' );
eq( array( 'properties/111' ), $r[1]['data']['ga'], 'relay ping lists allowed GA properties' );

// ---- Plugin: aggregation per landing page.
$GLOBALS['ssai_test_options']['ssai_ga4'] = array( 'on' => 1, 'property' => 'properties/111' );
$GLOBALS['ssai_test_options']['ssai_gsc'] = array( 'mode' => 'service', 'sa_json' => json_encode( array( 'client_email' => 'sa@p.iam.gserviceaccount.com', 'private_key' => $gpem ) ), 'site' => 'sc-domain:example.ir', 'email' => 'sa@p.iam.gserviceaccount.com' );
$GLOBALS['ssai_wp_http'] = function ( $m, $url, $args ) use ( $ga_report ) {
	if ( false !== strpos( $url, 'oauth2' ) ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => '{"access_token":"t","expires_in":3600}' );
	}
	if ( false !== strpos( $url, 'properties/111:runReport' ) ) {
		$GLOBALS['ga_body'] = json_decode( $args['body'], true );
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $ga_report ) );
	}
	return array( 'response' => array( 'code' => 403 ), 'body' => '{"error":{"message":"User does not have sufficient permissions for this property."}}' );
};
$d = SSAI_GA4::pages( '2026-12-01', '2026-12-28', true );
ok( is_array( $d ), 'GA4 pages report read directly' );
eq( 'landingPage', $GLOBALS['ga_body']['dimensions'][0]['name'], 'GA4 report by landing page' );
eq( 120.0, $d['pages']['/implant']['all']['sessions'], 'GA4 query strings merged into one page' );
eq( 100.0, $d['pages']['/implant']['org']['sessions'], 'GA4 organic sessions per page' );
eq( 40.0, $d['pages']['/لمینت']['org']['sessions'], 'GA4 Persian path decoded' );
eq( 147.0, $d['org']['sessions'], 'GA4 organic total' );
eq( '/implant', key( $d['pages'] ), 'GA4 pages sorted by organic sessions' );
$f = SSAI_GA4::findings( $d, array( '/implant' => 300, '/لمینت' => 50 ) );
$types = array_column( $f, 0 );
ok( in_array( 'warning', $types, true ), 'GA4 finding: low engagement from search' );
eq( '/implant', $f[0][2][0][0], 'GA4 low-engagement page named' );
eq( 30, $f[0][2][0][2], 'GA4 low-engagement rate shown' );
ok( in_array( 'good', $types, true ), 'GA4 finding: pages with key events' );
ok( in_array( 'error', $types, true ), 'GA4 finding: far fewer organic sessions than Search Console clicks' );
eq( '', SSAI_GA4::prop_id( '42' ), 'GA4 short ids rejected' );
eq( 'properties/123456', SSAI_GA4::prop_id( 'properties/123456' ), 'GA4 property id kept' );
eq( 'properties/111', SSAI_GA4::guess( array( 'properties/111' => 'example.ir — Acc', 'properties/2' => 'other' ) ), 'GA4 property guessed by host' );

// ---- Errors become Persian with the fix.
$GLOBALS['ssai_test_options']['ssai_ga4']['property'] = 'properties/999';
$e = SSAI_GA4::pages( '2026-12-01', '2026-12-28', true );
ok( is_wp_error( $e ) && false !== strpos( $e->get_error_message(), 'Viewer' ) && false !== strpos( $e->get_error_message(), 'sa@p.iam' ), 'GA4 permission error explains adding the service account' );
ok( false !== strpos( SSAI_GA4::fa( 'Request had insufficient authentication scopes.' ), 'Analytics' ), 'GA4 scope error explained' );
ok( false !== strpos( SSAI_GA4::fa( 'Google Analytics Data API has not been used in project 1 before or it is disabled' ), 'Google Analytics Data API' ), 'GA4 disabled API explained' );
ok( false !== strpos( SSAI_GA4::fa( 'unknown operation' ), '۱.۲.۰' ), 'GA4 old relay explained' );
$hv = SSAI_GA4::history_values( array( 'all' => $d['all'], 'org' => $d['org'] ) );
eq( 147, $hv['ga_organic'], 'GA4 history organic sessions' );
eq( 42, $hv['ga_engaged'], 'GA4 history engagement %' );
