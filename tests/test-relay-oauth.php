<?php
// Search Console relay: Google sign-in (OAuth) and config.php messages.
if ( ! defined( 'SSAI_RELAY_LIB' ) ) {
	define( 'SSAI_RELAY_LIB', true );
}
require_once SSAI_DIR . 'relay/index.php';

$tmp = sys_get_temp_dir() . '/ssai-relay-oauth-' . getmypid();
@mkdir( $tmp );
$write = function ( $php ) use ( $tmp ) {
	file_put_contents( $tmp . '/config.php', "<?php\nreturn " . $php . ';' );
	return ssai_relay_config( $tmp . '/config.php' );
};
$key = str_repeat( 'q', 40 );
$cl  = "'clients' => array( 'site' => array( 'key' => '$key', 'sites' => array( 'sc-domain:drmasoudiclinic.com' ) ) )";

// ---- config.php messages
$r = $write( "array( 'service_account' => '$tmp/nope.json', $cl )" );
ok( is_string( $r ) && false !== strpos( $r, 'file not found' ) && false !== strpos( $r, 'nope.json' ), 'config: missing JSON file named' );
file_put_contents( $tmp . '/bad.json', '{"client_email":"a@b"' );
$r = $write( "array( 'service_account' => '$tmp/bad.json', $cl )" );
ok( is_string( $r ) && false !== strpos( $r, 'not valid JSON' ), 'config: broken JSON reported' );
$r = $write( "array( 'service_account' => array( 'client_email' => 'a@b', 'private_key' => 'xx' ), $cl )" );
ok( is_string( $r ) && false !== strpos( $r, 'damaged' ), 'config: damaged private key reported' );
$r = $write( "array( 'oauth' => array( 'client_id' => 'id', 'client_secret' => 'sec' ), $cl )" );
ok( is_string( $r ) && false !== strpos( $r, 'admin_password' ), 'config: sign-in needs an admin password' );
$r = $write( "array( $cl )" );
ok( is_string( $r ) && false !== strpos( $r, 'no Google access' ), 'config: no Google access reported' );
$cfg = $write( "array( 'oauth' => array( 'client_id' => 'cid.apps.googleusercontent.com', 'client_secret' => 'sec' ), 'admin_password' => 'correct horse battery', 'public_url' => 'https://gsc.nfpsmart.com', $cl )" );
ok( is_array( $cfg ) && 'oauth' === $cfg['auth'], 'config: OAuth mode chosen without a service account' );
eq( ssai_relay_self_url( $cfg ), 'https://gsc.nfpsmart.com/', 'config: redirect URI from public_url' );

// ---- fake Google
$GLOBALS['go'] = array( 'calls' => array(), 'grant' => 'ok' );
$GLOBALS['ssai_relay_http_mock'] = function ( $m, $url, $body, $h ) {
	$GLOBALS['go']['calls'][] = array( $url, $body );
	if ( false !== strpos( $url, 'oauth2.googleapis.com/token' ) ) {
		parse_str( $body, $f );
		if ( 'authorization_code' === $f['grant_type'] ) {
			$idt = 'x.' . rtrim( strtr( base64_encode( json_encode( array( 'email' => 'owner@gmail.com' ) ) ), '+/', '-_' ), '=' ) . '.y';
			$tok = array( 'access_token' => 'A1', 'refresh_token' => 'R1', 'expires_in' => 3600, 'id_token' => $idt );
			if ( ! empty( $GLOBALS['ssai_relay_scope_only_email'] ) ) {
				$tok['scope'] = 'openid https://www.googleapis.com/auth/userinfo.email';
			}
			return array( 'status' => 200, 'body' => json_encode( $tok ), 'error' => '' );
		}
		if ( 'refresh_token' === $f['grant_type'] && 'R1' === $f['refresh_token'] && 'ok' === $GLOBALS['go']['grant'] ) {
			return array( 'status' => 200, 'body' => '{"access_token":"A2","expires_in":3600}', 'error' => '' );
		}
		return array( 'status' => 400, 'body' => '{"error":"invalid_grant","error_description":"Token has been expired or revoked."}', 'error' => '' );
	}
	if ( false !== strpos( $url, 'searchAnalytics' ) ) {
		$auth = implode( ' ', $h );
		return array( 'status' => 200, 'body' => json_encode( array( 'rows' => array( array( 'keys' => array( 'x' ), 'clicks' => 7, 'auth' => $auth ) ) ) ), 'error' => '' );
	}
	return array( 'status' => 200, 'body' => '{}', 'error' => '' );
};
$sign = function ( $req ) use ( $key, $cfg ) {
	$raw = json_encode( $req );
	$t   = (string) time();
	return ssai_relay_handle( $cfg, $raw, $t, hash_hmac( 'sha256', $t . "\n" . $raw, $key ) );
};

// Before sign-in
$r = $sign( array( 'op' => 'ping' ) );
ok( 502 === $r[0] && false !== strpos( $r[1]['error'], 'not signed in' ), 'oauth: clear error before sign-in' );
ok( false !== strpos( ssai_relay_home( $cfg ), 'Sign in with Google' ) && false !== strpos( ssai_relay_home( $cfg ), 'https://gsc.nfpsmart.com/' ), 'oauth: home page offers sign-in and shows redirect URI' );

// Wrong password, then lockout
$r = ssai_relay_oauth_action( $cfg, 'connect', 'wrong' );
ok( ! empty( $r['error'] ) && ! isset( $r['redirect'] ), 'oauth: wrong password refused' );

// Sign-in
$r = ssai_relay_oauth_action( $cfg, 'connect', 'correct horse battery' );
ok( isset( $r['redirect'] ) && false !== strpos( $r['redirect'], 'access_type=offline' ) && false !== strpos( $r['redirect'], rawurlencode( 'https://gsc.nfpsmart.com/' ) ) && false !== strpos( $r['redirect'], 'webmasters.readonly' ), 'oauth: redirect to Google with offline read-only scope' );
$state = $r['state'];
$bad   = ssai_relay_oauth_callback( $cfg, $state, 'CODE', '', 'other-cookie' );
ok( ! empty( $bad['error'] ), 'oauth: callback refused without the matching cookie' );
$r = ssai_relay_oauth_action( $cfg, 'connect', 'correct horse battery' );
$ok = ssai_relay_oauth_callback( $cfg, $r['state'], 'CODE', '', $r['state'] );
ok( empty( $ok['error'] ) && false !== strpos( $ok['msg'], 'owner@gmail.com' ), 'oauth: callback stores the sign-in' );
$again = ssai_relay_oauth_callback( $cfg, $r['state'], 'CODE', '', $r['state'] );
// Granular consent: Search Console box unticked -> refused.
$GLOBALS['ssai_relay_scope_only_email'] = true;
$r2 = ssai_relay_oauth_action( $cfg, 'connect', 'correct horse battery' );
$ns = ssai_relay_oauth_callback( $cfg, $r2['state'], 'CODE', '', $r2['state'] );
ok( ! empty( $ns['error'] ) && false !== strpos( $ns['msg'], 'Search Console' ), 'oauth: sign-in without the Search Console scope is refused' );
$GLOBALS['ssai_relay_scope_only_email'] = false;
ok( ! empty( $again['error'] ), 'oauth: state can be used once' );
ok( false !== strpos( ssai_relay_home( $cfg ), 'owner@gmail.com' ), 'oauth: home page shows the account' );

// Use
$r = $sign( array( 'op' => 'ping' ) );
ok( 200 === $r[0] && 'Google sign-in: owner@gmail.com' === $r[1]['data']['account'], 'oauth: ping reports the account' );
ssai_relay_store_put( $cfg, 'token', array( 'tok' => '', 'exp' => 0 ) );
$r = $sign( array( 'op' => 'query', 'site' => 'sc-domain:drmasoudiclinic.com', 'body' => array( 'startDate' => '2026-11-01' ) ) );
ok( 200 === $r[0] && false !== strpos( $r[1]['data']['rows'][0]['auth'], 'Bearer A2' ), 'oauth: refresh token gives a new access token' );

// Revoked
ssai_relay_store_put( $cfg, 'token', array( 'tok' => '', 'exp' => 0 ) );
$GLOBALS['go']['grant'] = 'revoked';
$r = $sign( array( 'op' => 'query', 'site' => 'sc-domain:drmasoudiclinic.com', 'body' => array( 'startDate' => '2026-10-01' ) ) );
ok( 502 === $r[0] && false !== strpos( $r[1]['error'], 'sign in again' ), 'oauth: revoked sign-in explained' );
ok( false !== strpos( ssai_relay_home( $cfg ), 'sign in again' ), 'oauth: home page warns after revocation' );

// Disconnect
$r = ssai_relay_oauth_action( $cfg, 'disconnect', 'correct horse battery' );
ok( empty( $r['error'] ) && false !== strpos( ssai_relay_home( $cfg ), 'Not connected' ), 'oauth: disconnect' );

// Lockout after 10 wrong passwords
for ( $i = 0; $i < 10; $i++ ) {
	ssai_relay_oauth_action( $cfg, 'connect', 'wrong' . $i );
}
$r = ssai_relay_oauth_action( $cfg, 'connect', 'correct horse battery' );
ok( ! empty( $r['error'] ) && false !== strpos( $r['msg'], 'Too many' ), 'oauth: locked after repeated wrong passwords' );

unset( $GLOBALS['ssai_relay_http_mock'] );
foreach ( array_merge( glob( $tmp . '/data/*' ), glob( $tmp . '/data/.htaccess' ), glob( $tmp . '/*.*' ) ) as $f ) {
	@unlink( $f );
}
@rmdir( $tmp . '/data' );
@rmdir( $tmp );
