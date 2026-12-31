<?php
/**
 * Smart SEO AI — Search Console relay.
 *
 * A tiny stand-alone app (no WordPress, no database) for a server that can reach Google.
 * It holds the Google service-account key, answers signed requests from Smart SEO AI sites,
 * and keeps the last good answer of every request so a short Google outage does not empty reports.
 *
 * Only read-only operations exist: list properties, Search Analytics query, URL inspection, and (from 1.2.0)
 * Google Analytics 4: list properties and run a report.
 * It is not a general proxy: no other Google address can be reached through it.
 *
 * @package SmartSEOAI\Relay
 */

define( 'SSAI_RELAY_VERSION', '1.2.0' );
define( 'SSAI_RELAY_SCOPE', 'https://www.googleapis.com/auth/webmasters.readonly' );
define( 'SSAI_RELAY_GA_SCOPE', 'https://www.googleapis.com/auth/analytics.readonly' );
define( 'SSAI_RELAY_GA_ADMIN', 'https://analyticsadmin.googleapis.com/v1beta/accountSummaries' );
define( 'SSAI_RELAY_GA_DATA', 'https://analyticsdata.googleapis.com/v1beta/' );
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
	header( 'X-Frame-Options: DENY' );
	$cfg    = ssai_relay_config();
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET';
	$action = isset( $_GET['a'] ) ? (string) $_GET['a'] : '';

	// Browser pages: status, Google sign-in and its return.
	if ( 'POST' !== $method || '' !== $action ) {
		header( 'Content-Type: text/html; charset=utf-8' );
		if ( is_array( $cfg ) && 'oauth' === $cfg['auth'] ) {
			if ( 'POST' === $method && in_array( $action, array( 'connect', 'disconnect' ), true ) ) {
				$r = ssai_relay_oauth_action( $cfg, $action, isset( $_POST['password'] ) ? (string) $_POST['password'] : '' );
				if ( isset( $r['redirect'] ) ) {
					header( 'Location: ' . $r['redirect'], true, 302 );
					return;
				}
				echo ssai_relay_home( $cfg, $r['msg'], ! empty( $r['error'] ) ); // phpcs:ignore
				return;
			}
			if ( isset( $_GET['state'] ) && ( isset( $_GET['code'] ) || isset( $_GET['error'] ) ) ) {
				$r = ssai_relay_oauth_callback( $cfg, (string) $_GET['state'], isset( $_GET['code'] ) ? (string) $_GET['code'] : '', isset( $_GET['error'] ) ? (string) $_GET['error'] : '', isset( $_COOKIE['ssai_relay_state'] ) ? (string) $_COOKIE['ssai_relay_state'] : '' );
				setcookie( 'ssai_relay_state', '', time() - 3600, '/', '', true, true );
				echo ssai_relay_home( $cfg, $r['msg'], ! empty( $r['error'] ) ); // phpcs:ignore
				return;
			}
		}
		echo ssai_relay_home( $cfg ); // phpcs:ignore
		return;
	}
	if ( is_string( $cfg ) ) {
		ssai_relay_out( 503, array( 'ok' => false, 'error' => $cfg ) );
		return;
	}
	$raw = (string) file_get_contents( 'php://input', false, null, 0, 65536 );
	// Time and signature come in headers; the query string copy is used when a firewall removes custom headers.
	$time = ssai_relay_header( 'X-SSAI-Time' );
	$sig  = ssai_relay_header( 'X-SSAI-Signature' );
	$time = '' !== $time ? $time : ( isset( $_GET['t'] ) ? (string) $_GET['t'] : '' );
	$sig  = '' !== $sig ? $sig : ( isset( $_GET['s'] ) ? (string) $_GET['s'] : '' );
	$res  = ssai_relay_handle( $cfg, $raw, $time, $sig );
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

/**
 * Reads config.php.
 *
 * @param string|null $file For tests.
 * @return array|string Config, or a message saying what is wrong.
 */
function ssai_relay_config( $file = null ) {
	$file = null === $file ? __DIR__ . '/config.php' : $file;
	if ( ! is_file( $file ) ) {
		return 'not configured (config.php not found)';
	}
	$cfg = include $file;
	if ( ! is_array( $cfg ) ) {
		return 'config.php must return an array';
	}
	$cfg += array( 'service_account' => '', 'oauth' => array(), 'admin_password' => '', 'auth' => '', 'public_url' => '', 'clients' => array(), 'data_dir' => dirname( $file ) . '/data', 'cache_minutes' => 60 );

	// Service account: JSON text, array, or path of the JSON file.
	$sa = $cfg['service_account'];
	if ( is_string( $sa ) && '' !== trim( $sa ) && '{' !== substr( ltrim( $sa ), 0, 1 ) ) {
		$path = trim( $sa );
		if ( ! file_exists( $path ) ) {
			return 'service account file not found: ' . $path . ' (check the folder and the exact file name)';
		}
		if ( ! is_readable( $path ) ) {
			return 'service account file exists but PHP cannot read it: ' . $path . ' (set permission 640 or 644, owner = the site user)';
		}
		$sa = (string) file_get_contents( $path );
	}
	if ( is_string( $sa ) && '' !== trim( $sa ) ) {
		$sa = json_decode( $sa, true );
		if ( ! is_array( $sa ) ) {
			return 'service account JSON is not valid JSON (' . json_last_error_msg() . ')';
		}
	}
	if ( is_array( $sa ) && $sa ) {
		if ( empty( $sa['client_email'] ) || empty( $sa['private_key'] ) ) {
			return 'service account JSON has no client_email or private_key';
		}
		if ( ! openssl_pkey_get_private( $sa['private_key'] ) ) {
			return 'service account private_key is damaged (copy it again exactly, or use the file path)';
		}
	} else {
		$sa = null;
	}
	$cfg['service_account'] = $sa;

	// Google sign-in (OAuth) as an alternative to the service account.
	$o             = is_array( $cfg['oauth'] ) ? $cfg['oauth'] : array();
	$cfg['oauth']  = ! empty( $o['client_id'] ) && ! empty( $o['client_secret'] ) ? array( 'client_id' => trim( (string) $o['client_id'] ), 'client_secret' => trim( (string) $o['client_secret'] ) ) : null;
	if ( ! $sa && ! $cfg['oauth'] ) {
		return 'no Google access in config.php: set service_account, or oauth client_id and client_secret';
	}
	$cfg['auth'] = in_array( $cfg['auth'], array( 'service', 'oauth' ), true ) ? $cfg['auth'] : ( $sa ? 'service' : 'oauth' );
	if ( 'service' === $cfg['auth'] && ! $sa ) {
		return 'auth is "service" but service_account is empty';
	}
	if ( 'oauth' === $cfg['auth'] ) {
		if ( ! $cfg['oauth'] ) {
			return 'auth is "oauth" but oauth client_id / client_secret are empty';
		}
		if ( strlen( (string) $cfg['admin_password'] ) < 12 ) {
			return 'admin_password (at least 12 characters) is required for Google sign-in';
		}
	}

	$clients = array();
	foreach ( (array) $cfg['clients'] as $name => $c ) {
		$c = is_array( $c ) ? $c : array( 'key' => (string) $c );
		if ( isset( $c['key'] ) && strlen( (string) $c['key'] ) >= 32 ) {
			$clients[] = array(
				'name'  => (string) $name,
				'key'   => (string) $c['key'],
				'sites' => isset( $c['sites'] ) ? array_values( (array) $c['sites'] ) : array(),
				// Google Analytics 4 properties this site may read, e.g. 'properties/123456789'. Empty: every property.
				'ga'    => isset( $c['ga'] ) ? array_values( array_map( 'ssai_relay_ga_id', (array) $c['ga'] ) ) : array(),
			);
		}
	}
	if ( ! $clients ) {
		return 'no client key (at least 32 characters) in config.php';
	}
	$cfg['clients'] = $clients;
	return $cfg;
}

function ssai_relay_h( $s ) {
	return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
}

/** Public address of the relay; also the OAuth redirect URI. */
function ssai_relay_self_url( $cfg ) {
	if ( is_array( $cfg ) && '' !== (string) $cfg['public_url'] ) {
		return rtrim( (string) $cfg['public_url'], '/' ) . '/';
	}
	$https = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'] ) || ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === strtolower( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) );
	$host  = isset( $_SERVER['HTTP_HOST'] ) ? preg_replace( '/[^a-z0-9.:\-]/i', '', $_SERVER['HTTP_HOST'] ) : 'localhost';
	$dir   = isset( $_SERVER['SCRIPT_NAME'] ) ? rtrim( str_replace( '\\', '/', dirname( $_SERVER['SCRIPT_NAME'] ) ), '/' ) : '';
	return ( $https ? 'https' : 'http' ) . '://' . $host . $dir . '/';
}

function ssai_relay_home( $cfg, $msg = '', $is_error = false ) {
	$css  = 'font:15px/1.6 system-ui;max-width:700px;margin:40px auto;padding:0 16px';
	$note = '' === $msg ? '' : '<p style="padding:10px 14px;border-radius:6px;background:' . ( $is_error ? '#fde8e8' : '#e6f4ea' ) . '">' . ssai_relay_h( $msg ) . '</p>';
	if ( ! is_array( $cfg ) ) {
		$body = '<p><strong>Not ready:</strong> ' . ssai_relay_h( $cfg ) . '.</p><p>Copy <code>config.sample.php</code> to <code>config.php</code> and fill it in. A fresh random key you can use:</p><p><code>' . bin2hex( random_bytes( 24 ) ) . '</code></p>';
	} elseif ( 'service' === $cfg['auth'] ) {
		$body = '<p>✓ <strong>Ready.</strong> Google access: service account <code>' . ssai_relay_h( $cfg['service_account']['client_email'] ) . '</code>. This address is the relay URL for Smart SEO AI.</p>';
	} else {
		$t    = ssai_relay_store_get( $cfg, 'oauth' );
		$url  = ssai_relay_h( ssai_relay_self_url( $cfg ) );
		$form = function ( $a, $label ) use ( $url ) {
			return '<form method="post" action="' . $url . '?a=' . $a . '" style="margin:12px 0"><input type="password" name="password" placeholder="admin_password" required autocomplete="current-password" style="padding:6px"> <button style="padding:6px 12px">' . $label . '</button></form>';
		};
		if ( $t && ! empty( $t['refresh'] ) ) {
			$body = '<p>✓ <strong>Ready.</strong> Google access: signed in as <code>' . ssai_relay_h( $t['email'] ? $t['email'] : 'Google account' ) . '</code> since ' . gmdate( 'Y-m-d', (int) $t['at'] ) . ' (UTC). This address is the relay URL for Smart SEO AI.</p>'
				. ( ! empty( $t['error'] ) ? '<p style="color:#b32d2e">Last Google error: ' . ssai_relay_h( $t['error'] ) . ' — sign in again.</p>' : '' )
				. ( empty( $t['ga'] ) ? '<p style="color:#555">Google Analytics 4: not allowed by this sign-in (needed only for the plugin\'s optional GA4 section). To allow it, sign in again and tick "See and download your Google Analytics data".</p>' : '' )
				. '<details><summary>Sign in again / disconnect</summary>' . $form( 'connect', 'Sign in with Google again' ) . $form( 'disconnect', 'Disconnect' ) . '</details>';
		} else {
			$body = '<p><strong>Not connected to Google yet.</strong> Sign in with the Google account that has access to your Search Console properties. Access is read-only.</p>' . $form( 'connect', 'Sign in with Google' );
		}
		$body .= '<p style="color:#555;font-size:13px">Redirect URI for the OAuth client in Google Cloud: <code>' . $url . '</code></p>';
	}
	return '<!doctype html><meta charset="utf-8"><meta name="robots" content="noindex"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Smart SEO AI relay</title><body style="' . $css . '"><h1 style="font-size:22px">Smart SEO AI — Search Console relay ' . SSAI_RELAY_VERSION . '</h1>' . $note . $body . '</body>';
}

/* ------------------------------------------------------------------ Google sign-in (OAuth) */

/** Too many wrong passwords in 15 minutes locks the sign-in page for the rest of that window. */
function ssai_relay_password_ok( $cfg, $password ) {
	$l = ssai_relay_store_get( $cfg, 'lock' );
	$l = $l && time() - $l['since'] < 900 ? $l : array( 'since' => time(), 'n' => 0 );
	if ( $l['n'] >= 10 ) {
		return 'Too many wrong passwords. Try again in 15 minutes.';
	}
	if ( hash_equals( (string) $cfg['admin_password'], (string) $password ) ) {
		return true;
	}
	$l['n']++;
	ssai_relay_store_put( $cfg, 'lock', $l );
	if ( ! defined( 'SSAI_RELAY_LIB' ) ) {
		sleep( 2 );
	}
	return 'Wrong password.';
}

/** @return array [ 'redirect' => url ] or [ 'msg' => text, 'error' => bool ] */
function ssai_relay_oauth_action( $cfg, $action, $password ) {
	$ok = ssai_relay_password_ok( $cfg, $password );
	if ( true !== $ok ) {
		return array( 'msg' => $ok, 'error' => true );
	}
	if ( 'disconnect' === $action ) {
		$t = ssai_relay_store_get( $cfg, 'oauth' );
		if ( $t && ! empty( $t['refresh'] ) ) {
			ssai_relay_http( 'POST', 'https://oauth2.googleapis.com/revoke', http_build_query( array( 'token' => $t['refresh'] ) ), array( 'Content-Type: application/x-www-form-urlencoded' ) );
		}
		ssai_relay_store_put( $cfg, 'oauth', array() );
		ssai_relay_store_put( $cfg, 'token', array( 'tok' => '', 'exp' => 0 ) );
		return array( 'msg' => 'Disconnected from Google.', 'error' => false );
	}
	$state = bin2hex( random_bytes( 16 ) );
	ssai_relay_store_put( $cfg, 'state', array( 's' => hash( 'sha256', $state ), 'exp' => time() + 900 ) );
	if ( ! defined( 'SSAI_RELAY_LIB' ) ) {
		setcookie( 'ssai_relay_state', $state, time() + 900, '/', '', true, true );
	}
	$q = array(
		'client_id'     => $cfg['oauth']['client_id'],
		'redirect_uri'  => ssai_relay_self_url( $cfg ),
		'response_type' => 'code',
		'scope'         => SSAI_RELAY_SCOPE . ' ' . SSAI_RELAY_GA_SCOPE . ' openid email',
		'access_type'   => 'offline',
		'prompt'        => 'consent',
		'state'         => $state,
	);
	return array( 'redirect' => 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query( $q ), 'state' => $state );
}

/** Google's return after sign-in. */
function ssai_relay_oauth_callback( $cfg, $state, $code, $error, $cookie ) {
	$s = ssai_relay_store_get( $cfg, 'state' );
	ssai_relay_store_put( $cfg, 'state', array() );
	if ( ! $s || empty( $s['s'] ) || $s['exp'] < time() || ! hash_equals( $s['s'], hash( 'sha256', $state ) ) || ! hash_equals( $state, $cookie ) ) {
		return array( 'msg' => 'Sign-in request expired or did not start here. Try again.', 'error' => true );
	}
	if ( '' !== $error ) {
		return array( 'msg' => 'Google did not give access: ' . $error, 'error' => true );
	}
	$r = ssai_relay_http(
		'POST',
		SSAI_RELAY_TOKEN,
		http_build_query(
			array(
				'code'          => $code,
				'client_id'     => $cfg['oauth']['client_id'],
				'client_secret' => $cfg['oauth']['client_secret'],
				'redirect_uri'  => ssai_relay_self_url( $cfg ),
				'grant_type'    => 'authorization_code',
			)
		),
		array( 'Content-Type: application/x-www-form-urlencoded' )
	);
	$d = json_decode( $r['body'], true );
	if ( 200 !== $r['status'] || empty( $d['access_token'] ) ) {
		return array( 'msg' => 'Google sign-in failed (' . $r['status'] . '): ' . ssai_relay_gmsg( $d, $r ), 'error' => true );
	}
	// Google lets the user untick a permission on the consent screen (granular consent).
	if ( isset( $d['scope'] ) && false === strpos( ' ' . $d['scope'] . ' ', ' ' . SSAI_RELAY_SCOPE . ' ' ) ) {
		return array( 'msg' => 'Search Console access was not granted: on Google\'s consent screen tick the box "View Search Console data for your verified sites", then sign in again.', 'error' => true );
	}
	if ( empty( $d['refresh_token'] ) ) {
		return array( 'msg' => 'Google returned no refresh token. Remove this app at myaccount.google.com/permissions and sign in again.', 'error' => true );
	}
	$email = '';
	if ( ! empty( $d['id_token'] ) ) {
		$p     = explode( '.', $d['id_token'] );
		$claim = isset( $p[1] ) ? json_decode( base64_decode( strtr( $p[1], '-_', '+/' ) ), true ) : null;
		$email = is_array( $claim ) && isset( $claim['email'] ) ? (string) $claim['email'] : '';
	}
	$ga = ! isset( $d['scope'] ) || false !== strpos( ' ' . $d['scope'] . ' ', ' ' . SSAI_RELAY_GA_SCOPE . ' ' );
	ssai_relay_store_put( $cfg, 'oauth', array( 'refresh' => $d['refresh_token'], 'email' => $email, 'at' => time(), 'error' => '', 'ga' => $ga ) );
	ssai_relay_store_put( $cfg, 'token', array( 'tok' => $d['access_token'], 'by' => 'oauth', 'exp' => time() + (int) ( isset( $d['expires_in'] ) ? $d['expires_in'] : 3600 ) ) );
	return array( 'msg' => 'Connected to Google' . ( $email ? ' as ' . $email : '' ) . '. The relay is ready.' . ( $ga ? '' : ' Google Analytics was not allowed (only needed for the plugin\'s optional GA4 section; to add it, sign in again and tick "See and download your Google Analytics data").' ), 'error' => false );
}

/* ------------------------------------------------------------------ Request handling */

/**
 * Checks the signature and runs one operation.
 *
 * @return array [ http status, response data ]
 */
function ssai_relay_handle( $cfg, $raw, $time, $sig, $now = null ) {
	$now = null === $now ? time() : $now;
	// The relay's own time is returned so the plugin can correct for a server clock that is off.
	if ( ! ctype_digit( $time ) ) {
		return array( 401, array( 'ok' => false, 'error' => 'request time is missing (were the X-SSAI headers removed on the way?)', 'code' => 'no_time', 'now' => $now ) );
	}
	if ( abs( $now - (int) $time ) > SSAI_RELAY_SKEW ) {
		return array( 401, array( 'ok' => false, 'error' => 'the two servers\' clocks differ by ' . abs( $now - (int) $time ) . ' seconds', 'code' => 'skew', 'now' => $now ) );
	}
	$client = null;
	foreach ( $cfg['clients'] as $c ) {
		if ( '' !== $sig && hash_equals( hash_hmac( 'sha256', $time . "\n" . $raw, $c['key'] ), strtolower( $sig ) ) ) {
			$client = $c;
			break;
		}
	}
	if ( ! $client ) {
		return array( 401, array( 'ok' => false, 'error' => 'bad signature (relay key does not match)', 'code' => 'bad_key' ) );
	}
	$client += array( 'sites' => array(), 'ga' => array() );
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
			return array( 200, array( 'ok' => true, 'data' => array( 'version' => SSAI_RELAY_VERSION, 'account' => ssai_relay_account( $cfg ), 'client' => $client['name'], 'sites' => $client['sites'], 'ga' => $client['ga'] ) ) );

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

		case 'ga_properties':
			$r = ssai_relay_cached( $cfg, 'GET', SSAI_RELAY_GA_ADMIN . '?pageSize=200', null, 'ga' );
			if ( $r[1]['ok'] && $client['ga'] && isset( $r[1]['data']['accountSummaries'] ) ) {
				foreach ( $r[1]['data']['accountSummaries'] as $i => $a ) {
					$r[1]['data']['accountSummaries'][ $i ]['propertySummaries'] = array_values(
						array_filter(
							isset( $a['propertySummaries'] ) ? $a['propertySummaries'] : array(),
							function ( $p ) use ( $client ) {
								return in_array( $p['property'], $client['ga'], true );
							}
						)
					);
				}
			}
			return $r;

		case 'ga_report':
			$prop = ssai_relay_ga_id( $site );
			if ( '' === $prop || ( $client['ga'] && ! in_array( $prop, $client['ga'], true ) ) ) {
				return array( 403, array( 'ok' => false, 'error' => 'this key may not read Analytics property ' . $site ) );
			}
			return ssai_relay_cached( $cfg, 'POST', SSAI_RELAY_GA_DATA . $prop . ':runReport', $body, 'g|' . $prop );
	}
	return array( 400, array( 'ok' => false, 'error' => 'unknown operation' ) );
}

/** "properties/123", "123" or anything else → "properties/123" ('' when it is not a property id). */
function ssai_relay_ga_id( $p ) {
	return preg_match( '/^(?:properties\/)?(\d{3,20})$/', trim( (string) $p ), $m ) ? 'properties/' . $m[1] : '';
}

function ssai_relay_account( $cfg ) {
	if ( 'service' === $cfg['auth'] ) {
		return $cfg['service_account']['client_email'];
	}
	$o = ssai_relay_store_get( $cfg, 'oauth' );
	return 'Google sign-in' . ( $o && ! empty( $o['email'] ) ? ': ' . $o['email'] : '' );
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
	if ( $t && ! empty( $t['tok'] ) && $t['exp'] > time() + 60 && ( ! isset( $t['by'] ) || $t['by'] === $cfg['auth'] ) && ( 'service' !== $cfg['auth'] || ! empty( $t['v'] ) ) ) {
		return $t['tok'];
	}
	if ( 'oauth' === $cfg['auth'] ) {
		return ssai_relay_oauth_token( $cfg );
	}
	$sa  = $cfg['service_account'];
	$b64 = function ( $s ) {
		return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );
	};
	$now = time();
	$jwt = $b64( json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) ) . '.' . $b64( json_encode( array( 'iss' => $sa['client_email'], 'scope' => SSAI_RELAY_SCOPE . ' ' . SSAI_RELAY_GA_SCOPE, 'aud' => SSAI_RELAY_TOKEN, 'iat' => $now, 'exp' => $now + 3600 ) ) );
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
	ssai_relay_store_put( $cfg, 'token', array( 'tok' => $d['access_token'], 'by' => 'service', 'v' => 2, 'exp' => $now + (int) ( isset( $d['expires_in'] ) ? $d['expires_in'] : 3600 ) ) );
	return $d['access_token'];
}

/** Access token from the stored Google sign-in. @return string|array */
function ssai_relay_oauth_token( $cfg ) {
	$o = ssai_relay_store_get( $cfg, 'oauth' );
	if ( ! $o || empty( $o['refresh'] ) ) {
		return array( 'error' => 'relay is not signed in to Google yet: open the relay address in a browser and sign in' );
	}
	$r = ssai_relay_http( 'POST', SSAI_RELAY_TOKEN, http_build_query( array( 'grant_type' => 'refresh_token', 'refresh_token' => $o['refresh'], 'client_id' => $cfg['oauth']['client_id'], 'client_secret' => $cfg['oauth']['client_secret'] ) ), array( 'Content-Type: application/x-www-form-urlencoded' ) );
	$d = json_decode( $r['body'], true );
	if ( 200 !== $r['status'] || empty( $d['access_token'] ) ) {
		$msg = 'Google token request failed (' . $r['status'] . '): ' . ssai_relay_gmsg( $d, $r );
		if ( is_array( $d ) && isset( $d['error'] ) && 'invalid_grant' === $d['error'] ) {
			$msg        = 'Google sign-in has expired or was revoked: open the relay address in a browser and sign in again';
			$o['error'] = $msg;
			ssai_relay_store_put( $cfg, 'oauth', $o );
		}
		return array( 'error' => $msg );
	}
	if ( ! empty( $o['error'] ) ) {
		$o['error'] = '';
		ssai_relay_store_put( $cfg, 'oauth', $o );
	}
	ssai_relay_store_put( $cfg, 'token', array( 'tok' => $d['access_token'], 'by' => 'oauth', 'exp' => time() + (int) ( isset( $d['expires_in'] ) ? $d['expires_in'] : 3600 ) ) );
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
