<?php
/**
 * Smart SEO AI — Search Console relay.
 *
 * A tiny stand-alone app (no WordPress, no database) for a server that can reach Google.
 * It holds the Google service-account key, answers signed requests from Smart SEO AI sites,
 * and keeps the last good answer of every request so a short Google outage does not empty reports.
 *
 * Only three read-only operations exist: list properties, Search Analytics query, URL inspection.
 * It is not a general proxy: no other Google address can be reached through it.
 *
 * @package SmartSEOAI\Relay
 */

define( 'SSAI_RELAY_VERSION', '1.0.0' );
define( 'SSAI_RELAY_SCOPE', 'https://www.googleapis.com/auth/webmasters.readonly' );
define( 'SSAI_RELAY_TOKEN', 'https://oauth2.googleapis.com/token' );
define( 'SSAI_RELAY_API', 'https://www.googleapis.com/webmasters/v3' );
define( 'SSAI_RELAY_INSPECT', 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect' );
define( 'SSAI_RELAY_SKEW', 300 ); // Seconds a signed request stays valid.

if ( ! defined( 'SSAI_RELAY_LIB' ) ) {
	ssai_relay_main();
}

/* ------------------------------------------------------------------ Entry */

function ssai_relay_main() {
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Cache-Control: no-store' );
	$cfg = ssai_relay_config();

	if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET' ) ) {
		header( 'Content-Type: text/html; charset=utf-8' );
		echo ssai_relay_home( $cfg ); // phpcs:ignore
		return;
	}
	if ( is_string( $cfg ) ) {
		ssai_relay_out( 503, array( 'ok' => false, 'error' => $cfg ) );
		return;
	}
	$raw = (string) file_get_contents( 'php://input', false, null, 0, 65536 );
	$res = ssai_relay_handle( $cfg, $raw, ssai_relay_header( 'X-SSAI-Time' ), ssai_relay_header( 'X-SSAI-Signature' ) );
	ssai_relay_out( $res[0], $res[1] );
}

function ssai_relay_header( $name ) {
	$k = 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) );
	return isset( $_SERVER[ $k ] ) ? (string) $_SERVER[ $k ] : '';
}

function ssai_relay_out( $code, $data ) {
	http_response_code( $code );
	header( 'Content-Type: application/json; charset=utf-8' );
	echo json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
}

/** @return array|string Config, or an error message when it is missing or invalid. */
function ssai_relay_config() {
	$file = __DIR__ . '/config.php';
	if ( ! is_file( $file ) ) {
		return 'not configured';
	}
	$cfg = include $file;
	if ( ! is_array( $cfg ) ) {
		return 'config.php must return an array';
	}
	$cfg += array( 'service_account' => '', 'clients' => array(), 'data_dir' => __DIR__ . '/data', 'cache_minutes' => 60 );
	$sa = $cfg['service_account'];
	if ( is_string( $sa ) && '' !== $sa && '{' !== substr( ltrim( $sa ), 0, 1 ) && is_file( $sa ) ) {
		$sa = (string) file_get_contents( $sa );
	}
	$sa = is_array( $sa ) ? $sa : json_decode( (string) $sa, true );
	if ( ! is_array( $sa ) || empty( $sa['client_email'] ) || empty( $sa['private_key'] ) ) {
		return 'service account key missing or invalid';
	}
	$cfg['service_account'] = $sa;
	$clients = array();
	foreach ( (array) $cfg['clients'] as $name => $c ) {
		$c = is_array( $c ) ? $c : array( 'key' => (string) $c );
		if ( isset( $c['key'] ) && strlen( (string) $c['key'] ) >= 32 ) {
			$clients[] = array(
				'name'  => (string) $name,
				'key'   => (string) $c['key'],
				'sites' => isset( $c['sites'] ) ? array_values( (array) $c['sites'] ) : array(),
			);
		}
	}
	if ( ! $clients ) {
		return 'no client key (at least 32 characters) in config.php';
	}
	$cfg['clients'] = $clients;
	return $cfg;
}

function ssai_relay_home( $cfg ) {
	$ok   = is_array( $cfg );
	$body = $ok
		? '<p>✓ Ready. This address is the relay URL for Smart SEO AI.</p>'
		: '<p>Not ready: ' . htmlspecialchars( $cfg ) . '.</p><p>Copy <code>config.sample.php</code> to <code>config.php</code> and fill it in. A fresh random key you can use:</p><p><code>' . bin2hex( random_bytes( 24 ) ) . '</code></p>';
	return '<!doctype html><meta charset="utf-8"><meta name="robots" content="noindex"><title>Smart SEO AI relay</title><body style="font:15px system-ui;max-width:640px;margin:40px auto;padding:0 16px"><h1>Smart SEO AI — Search Console relay ' . SSAI_RELAY_VERSION . '</h1>' . $body . '</body>';
}

/* ------------------------------------------------------------------ Request handling */

/**
 * Checks the signature and runs one operation.
 *
 * @return array [ http status, response data ]
 */
function ssai_relay_handle( $cfg, $raw, $time, $sig, $now = null ) {
	$now = null === $now ? time() : $now;
	if ( ! ctype_digit( $time ) || abs( $now - (int) $time ) > SSAI_RELAY_SKEW ) {
		return array( 401, array( 'ok' => false, 'error' => 'request time is missing or too far from the relay clock' ) );
	}
	$client = null;
	foreach ( $cfg['clients'] as $c ) {
		if ( '' !== $sig && hash_equals( hash_hmac( 'sha256', $time . "\n" . $raw, $c['key'] ), strtolower( $sig ) ) ) {
			$client = $c;
			break;
		}
	}
	if ( ! $client ) {
		return array( 401, array( 'ok' => false, 'error' => 'bad signature (relay key does not match)' ) );
	}
	$req = json_decode( $raw, true );
	if ( ! is_array( $req ) || empty( $req['op'] ) ) {
		return array( 400, array( 'ok' => false, 'error' => 'bad request' ) );
	}
	$op   = (string) $req['op'];
	$site = isset( $req['site'] ) ? (string) $req['site'] : '';
	$body = isset( $req['body'] ) && is_array( $req['body'] ) ? $req['body'] : array();

	switch ( $op ) {
		case 'ping':
			$t = ssai_relay_token( $cfg );
			if ( is_array( $t ) && isset( $t['error'] ) ) {
				return array( 502, array( 'ok' => false, 'error' => $t['error'] ) );
			}
			return array( 200, array( 'ok' => true, 'data' => array( 'version' => SSAI_RELAY_VERSION, 'account' => $cfg['service_account']['client_email'], 'client' => $client['name'], 'sites' => $client['sites'] ) ) );

		case 'sites':
			$r = ssai_relay_cached( $cfg, 'GET', SSAI_RELAY_API . '/sites', null, 'sites' );
			if ( $r[1]['ok'] && $client['sites'] && isset( $r[1]['data']['siteEntry'] ) ) {
				$r[1]['data']['siteEntry'] = array_values(
					array_filter(
						$r[1]['data']['siteEntry'],
						function ( $s ) use ( $client ) {
							return in_array( $s['siteUrl'], $client['sites'], true );
						}
					)
				);
			}
			return $r;

		case 'query':
			if ( ! ssai_relay_site_ok( $client, $site ) ) {
				return array( 403, array( 'ok' => false, 'error' => 'this key may not read property ' . $site ) );
			}
			return ssai_relay_cached( $cfg, 'POST', SSAI_RELAY_API . '/sites/' . rawurlencode( $site ) . '/searchAnalytics/query', $body, 'q|' . $site );

		case 'inspect':
			$site = isset( $body['siteUrl'] ) ? (string) $body['siteUrl'] : '';
			if ( empty( $body['inspectionUrl'] ) || ! ssai_relay_site_ok( $client, $site ) ) {
				return array( 403, array( 'ok' => false, 'error' => 'this key may not inspect property ' . $site ) );
			}
			return ssai_relay_cached( $cfg, 'POST', SSAI_RELAY_INSPECT, $body, 'i|' . $site );
	}
	return array( 400, array( 'ok' => false, 'error' => 'unknown operation' ) );
}

function ssai_relay_site_ok( $client, $site ) {
	return '' !== $site && ( ! $client['sites'] || in_array( $site, $client['sites'], true ) );
}

/**
 * Calls Google, keeping the last good answer. A fresh cached answer is returned without calling Google;
 * when Google fails, an older cached answer is returned with "stale" set.
 */
function ssai_relay_cached( $cfg, $method, $url, $body, $scope ) {
	$key  = hash( 'sha256', $scope . '|' . $method . '|' . $url . '|' . json_encode( $body ) );
	$hit  = ssai_relay_store_get( $cfg, 'c_' . $key );
	$ttl  = max( 0, (int) $cfg['cache_minutes'] ) * 60;
	if ( $hit && time() - $hit['t'] < $ttl ) {
		return array( 200, array( 'ok' => true, 'data' => $hit['d'], 'fetched' => $hit['t'], 'cached' => true ) );
	}
	$r = ssai_relay_google( $cfg, $method, $url, $body );
	if ( isset( $r['error'] ) ) {
		if ( $hit && empty( $r['client_error'] ) ) {
			return array( 200, array( 'ok' => true, 'data' => $hit['d'], 'fetched' => $hit['t'], 'cached' => true, 'stale' => true, 'warning' => $r['error'] ) );
		}
		return array( $r['client_error'] ? 400 : 502, array( 'ok' => false, 'error' => $r['error'], 'status' => $r['status'] ) );
	}
	ssai_relay_store_put( $cfg, 'c_' . $key, array( 't' => time(), 'd' => $r['data'] ) );
	return array( 200, array( 'ok' => true, 'data' => $r['data'], 'fetched' => time(), 'cached' => false ) );
}

/* ------------------------------------------------------------------ Google */

/** @return string|array access token, or [ 'error' => message ] */
function ssai_relay_token( $cfg ) {
	$t = ssai_relay_store_get( $cfg, 'token' );
	if ( $t && $t['exp'] > time() + 60 ) {
		return $t['tok'];
	}
	$sa  = $cfg['service_account'];
	$b64 = function ( $s ) {
		return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );
	};
	$now = time();
	$jwt = $b64( json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) ) . '.' . $b64( json_encode( array( 'iss' => $sa['client_email'], 'scope' => SSAI_RELAY_SCOPE, 'aud' => SSAI_RELAY_TOKEN, 'iat' => $now, 'exp' => $now + 3600 ) ) );
	$pk  = openssl_pkey_get_private( $sa['private_key'] );
	$sig = '';
	if ( ! $pk || ! openssl_sign( $jwt, $sig, $pk, OPENSSL_ALGO_SHA256 ) ) {
		return array( 'error' => 'service account private key is invalid (or PHP OpenSSL is missing)' );
	}
	$r = ssai_relay_http( 'POST', SSAI_RELAY_TOKEN, http_build_query( array( 'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt . '.' . $b64( $sig ) ) ), array( 'Content-Type: application/x-www-form-urlencoded' ) );
	$d = json_decode( $r['body'], true );
	if ( 200 !== $r['status'] || empty( $d['access_token'] ) ) {
		return array( 'error' => 'Google token request failed (' . $r['status'] . '): ' . ssai_relay_gmsg( $d, $r ) );
	}
	ssai_relay_store_put( $cfg, 'token', array( 'tok' => $d['access_token'], 'exp' => $now + (int) ( isset( $d['expires_in'] ) ? $d['expires_in'] : 3600 ) ) );
	return $d['access_token'];
}

/** @return array [ 'data' => ... ] or [ 'error' => message, 'status' => int, 'client_error' => bool ] */
function ssai_relay_google( $cfg, $method, $url, $body ) {
	$tok = ssai_relay_token( $cfg );
	if ( is_array( $tok ) ) {
		return $tok + array( 'status' => 0, 'client_error' => false );
	}
	$r = ssai_relay_http( $method, $url, null === $body ? null : json_encode( $body ), array( 'Authorization: Bearer ' . $tok, 'Content-Type: application/json' ) );
	$d = json_decode( $r['body'], true );
	if ( $r['status'] >= 200 && $r['status'] < 300 && is_array( $d ) ) {
		return array( 'data' => $d );
	}
	if ( 401 === $r['status'] ) {
		ssai_relay_store_put( $cfg, 'token', array( 'tok' => '', 'exp' => 0 ) );
	}
	return array( 'error' => 'Google error (' . $r['status'] . '): ' . ssai_relay_gmsg( $d, $r ), 'status' => $r['status'], 'client_error' => in_array( $r['status'], array( 400, 404 ), true ) );
}

function ssai_relay_gmsg( $d, $r ) {
	if ( is_array( $d ) && isset( $d['error']['message'] ) ) {
		return $d['error']['message'];
	}
	if ( is_array( $d ) && isset( $d['error_description'] ) ) {
		return $d['error_description'];
	}
	return '' !== $r['error'] ? $r['error'] : substr( trim( strip_tags( $r['body'] ) ), 0, 200 );
}

/** @return array [ 'status' => int, 'body' => string, 'error' => string ] */
function ssai_relay_http( $method, $url, $body, $headers ) {
	if ( isset( $GLOBALS['ssai_relay_http_mock'] ) ) {
		return call_user_func( $GLOBALS['ssai_relay_http_mock'], $method, $url, $body, $headers );
	}
	$ch = curl_init( $url );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_TIMEOUT        => 45,
			CURLOPT_CONNECTTIMEOUT => 15,
		)
	);
	if ( null !== $body ) {
		curl_setopt( $ch, CURLOPT_POSTFIELDS, $body );
	}
	$out = curl_exec( $ch );
	$res = array( 'status' => (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE ), 'body' => false === $out ? '' : (string) $out, 'error' => false === $out ? curl_error( $ch ) : '' );
	curl_close( $ch );
	return $res;
}

/* ------------------------------------------------------------------ Storage (PHP files, so a web request never reveals them) */

function ssai_relay_store_path( $cfg, $name ) {
	$dir = rtrim( $cfg['data_dir'], '/\\' );
	if ( ! is_dir( $dir ) ) {
		@mkdir( $dir, 0700, true ); // phpcs:ignore
		@file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore
		@file_put_contents( $dir . '/index.php', "<?php\nhttp_response_code(404);\n" ); // phpcs:ignore
	}
	return $dir . '/' . preg_replace( '/[^a-z0-9_]/i', '', $name ) . '.php';
}

function ssai_relay_store_get( $cfg, $name ) {
	$f = ssai_relay_store_path( $cfg, $name );
	if ( ! is_file( $f ) ) {
		return null;
	}
	$raw = (string) file_get_contents( $f );
	$pos = strpos( $raw, "\n" );
	$d   = false === $pos ? null : json_decode( substr( $raw, $pos + 1 ), true );
	return is_array( $d ) ? $d : null;
}

function ssai_relay_store_put( $cfg, $name, $data ) {
	$f   = ssai_relay_store_path( $cfg, $name );
	$tmp = substr( $f, 0, -4 ) . '_' . getmypid() . '_tmp.php';
	if ( false !== @file_put_contents( $tmp, "<?php exit; ?>\n" . json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) ) { // phpcs:ignore
		@rename( $tmp, $f ); // phpcs:ignore
	}
}
