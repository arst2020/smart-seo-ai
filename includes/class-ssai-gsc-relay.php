<?php
/**
 * Search Console relay client and connection health.
 *
 * The relay (folder "relay" of the repository) runs on another server that can reach Google.
 * SSAI_GSC uses it when there is no direct connection, or when the direct connection fails.
 * Requests are signed with HMAC-SHA256 of "{time}\n{body}" using the shared key.
 *
 * @package SmartSEOAI
 */

defined( 'ABSPATH' ) || exit;

class SSAI_GSC_Relay {

	const STATUS = 'ssai_gsc_status';
	const ALERT  = 172800; // A failing source is reported after this long.

	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	public static function configured() {
		return '' !== (string) SSAI_GSC::get( 'relay_url' ) && '' !== (string) SSAI_GSC::get( 'relay_key' );
	}

	/** Relay addresses must be https (plain http is accepted only for this machine, for testing). */
	public static function valid_url( $url ) {
		$p = wp_parse_url( (string) $url );
		if ( empty( $p['scheme'] ) || empty( $p['host'] ) ) {
			return false;
		}
		return 'https' === $p['scheme'] || ( 'http' === $p['scheme'] && in_array( $p['host'], array( 'localhost', '127.0.0.1' ), true ) );
	}

	/** Headers of a signed request. */
	public static function sign( $raw, $key, $time = null ) {
		$time = null === $time ? time() : $time;
		return array(
			'Content-Type'     => 'application/json',
			'X-SSAI-Time'      => (string) $time,
			'X-SSAI-Signature' => hash_hmac( 'sha256', $time . "\n" . $raw, $key ),
		);
	}

	/**
	 * One relay operation: ping | sites | query | inspect.
	 *
	 * @return array|WP_Error Google's answer.
	 */
	public static function call( $op, $site = '', $body = array() ) {
		if ( ! self::configured() ) {
			return new WP_Error( 'ssai_relay_off', 'سرور واسط تنظیم نشده است.' );
		}
		$url = (string) SSAI_GSC::get( 'relay_url' );
		if ( ! self::valid_url( $url ) ) {
			return new WP_Error( 'ssai_relay_url', 'آدرس سرور واسط باید با https شروع شود.' );
		}
		$raw = wp_json_encode(
			array(
				'op'   => $op,
				'site' => $site,
				'body' => (object) $body,
			)
		);
		$r = self::send( $url, $raw, time() + self::offset() );
		// A clock difference between the two servers: use the relay's clock and try once more.
		if ( is_wp_error( $r ) ) {
			$d = $r->get_error_data();
			if ( is_array( $d ) && ! empty( $d['relay_now'] ) && in_array( $d['relay_code'], array( 'skew', 'no_time' ), true ) ) {
				$off = (int) $d['relay_now'] - time();
				set_transient( 'ssai_relay_offset', $off, DAY_IN_SECONDS );
				$r = self::send( $url, $raw, time() + $off );
			}
		}
		return $r;
	}

	/** Seconds to add to this server's clock to match the relay's (0 when they agree). */
	public static function offset() {
		return (int) get_transient( 'ssai_relay_offset' );
	}

	/** A DNS or connection failure (worth one more try), as opposed to an answer from the relay. */
	public static function net_error( $msg ) {
		return (bool) preg_match( '/resolv|could not resolve|name lookup|getaddrinfo|connection timed out|connect\(\) timed out|failed to connect|couldn\'t connect|operation timed out after \d+ milliseconds with 0 /i', (string) $msg );
	}

	/** The relay host's address, remembered while DNS works, for when this server's DNS is slow or down. */
	public static function remember_ip( $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' === $host || filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return;
		}
		$known = get_option( 'ssai_relay_ip' );
		if ( is_array( $known ) && $known['host'] === $host && $known['at'] > time() - DAY_IN_SECONDS ) {
			return;
		}
		$ip = gethostbyname( $host );
		if ( $ip && $ip !== $host && filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			update_option( 'ssai_relay_ip', array( 'host' => $host, 'ip' => $ip, 'at' => time() ), false );
		}
	}

	private static function post( $u, $raw, $h, $pin = '' ) {
		$host = (string) wp_parse_url( $u, PHP_URL_HOST );
		$port = (int) wp_parse_url( $u, PHP_URL_PORT );
		$port = $port ? $port : ( 'http' === wp_parse_url( $u, PHP_URL_SCHEME ) ? 80 : 443 );
		// WordPress gives curl only 10 seconds to resolve and connect; some hosts' DNS needs longer.
		$tune = function ( $ch, $args, $url ) use ( $host, $port, $pin ) {
			if ( (string) wp_parse_url( $url, PHP_URL_HOST ) !== $host ) {
				return;
			}
			curl_setopt( $ch, CURLOPT_CONNECTTIMEOUT, 30 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( '' !== $pin && defined( 'CURLOPT_RESOLVE' ) ) {
				curl_setopt( $ch, CURLOPT_RESOLVE, array( $host . ':' . $port . ':' . $pin ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		};
		add_action( 'http_api_curl', $tune, 10, 3 );
		$res = wp_remote_post( $u, array( 'timeout' => 60, 'headers' => $h, 'body' => $raw ) );
		remove_action( 'http_api_curl', $tune, 10 );
		return $res;
	}

	private static function send( $url, $raw, $time ) {
		$h = self::sign( $raw, (string) SSAI_GSC::get( 'relay_key' ), $time );
		// The same values also go in the query string, for hosts whose firewall removes custom headers.
		$u   = $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . 't=' . rawurlencode( $h['X-SSAI-Time'] ) . '&s=' . rawurlencode( $h['X-SSAI-Signature'] );
		$res = self::post( $u, $raw, $h );
		if ( is_wp_error( $res ) && self::net_error( $res->get_error_message() ) ) {
			// One more try: with the last known address of the relay when DNS was the problem.
			$known = get_option( 'ssai_relay_ip' );
			$pin   = is_array( $known ) && $known['host'] === wp_parse_url( $url, PHP_URL_HOST ) ? (string) $known['ip'] : '';
			$res2  = self::post( $u, $raw, $h, $pin );
			if ( ! is_wp_error( $res2 ) ) {
				$res = $res2;
			} elseif ( '' === $pin ) {
				$res = new WP_Error( 'ssai_relay_net', $res->get_error_message() . ' — سرور میزبانی این سایت نتوانست آدرس ' . wp_parse_url( $url, PHP_URL_HOST ) . ' را پیدا کند یا به آن وصل شود (DNS یا فایروال خروجی). معمولاً موقتی است؛ اگر ادامه داشت از پشتیبانی هاست بخواهید DNS سرور (resolver) را بررسی کنند یا اتصال خروجی به این آدرس را باز کنند.' );
			}
		}
		if ( ! is_wp_error( $res ) ) {
			self::remember_ip( $url );
		}
		return self::decode( $res );
	}

	/** Persian text (with the fix) for the relay's known English errors. */
	public static function fa( $msg ) {
		$url = (string) SSAI_GSC::get( 'relay_url' );
		$url = '' !== $url ? $url : 'همان آدرسی که در تنظیمات سرچ کنسول افزونه وارد کرده‌اید';
		if ( false !== stripos( $msg, 'has expired or was revoked' ) ) {
			return 'ورود گوگل در سرور واسط منقضی یا لغو شده است. آدرس سرور واسط (' . $url . ') را در مرورگر باز کنید و دوباره با گوگل وارد شوید. اگر این هر ۷ روز تکرار می‌شود، برنامه OAuth در Google Cloud هنوز در حالت Testing است: در Google Auth Platform › Audience آن را Publish (In production) کنید، بعد یک بار دوباره وارد شوید.';
		}
		if ( false !== stripos( $msg, 'insufficient authentication scopes' ) || false !== stripos( $msg, 'Search Console access was not granted' ) ) {
			return 'ورود گوگل در سرور واسط اجازه خواندن سرچ کنسول را ندارد. آدرس سرور واسط (' . $url . ') را باز کنید، «Sign in with Google again» را بزنید و در صفحه اجازه‌های گوگل تیک «View Search Console data for your verified sites» را حتماً بزنید (گوگل اجازه می‌دهد آن را برندارید). اگر سرور واسط را به نسخه ۱.۱.۲ به‌روز کنید، همان لحظه ورود این را تشخیص می‌دهد.';
		}
		if ( false !== stripos( $msg, 'not signed in to Google yet' ) ) {
			return 'سرور واسط هنوز به گوگل وارد نشده است. آدرس سرور واسط (' . $url . ') را در مرورگر باز کنید و با گوگل وارد شوید.';
		}
		if ( preg_match( '/Google token request failed \((\d+)\): (.*)$/s', $msg, $m ) ) {
			return 'سرور واسط از گوگل توکن نگرفت (کد ' . $m[1] . '): ' . $m[2];
		}
		return $msg;
	}

	public static function decode( $res ) {
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'ssai_relay_http', 'اتصال به سرور واسط ناموفق بود: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'ssai_relay_bad', 'سرور واسط پاسخ معتبری نداد (کد ' . $code . '). آدرس را بررسی کنید؛ باید آدرس پوشه‌ای باشد که index.php واسط در آن است.' );
		}
		if ( empty( $data['ok'] ) ) {
			$msg  = isset( $data['error'] ) ? self::fa( (string) $data['error'] ) : 'خطای ناشناخته';
			$rc   = isset( $data['code'] ) ? (string) $data['code'] : '';
			if ( 'bad_key' === $rc ) {
				$msg .= ' — کلید افزونه با کلید config.php واسط یکی نیست.';
			} elseif ( 'skew' === $rc ) {
				$msg .= ' — ساعت یکی از دو سرور درست نیست.';
			} elseif ( 401 === $code && '' === $rc ) {
				$msg .= ' — کلید افزونه با کلید config.php واسط یکی نیست، یا ساعت یکی از دو سرور تنظیم نیست.';
			}
			return new WP_Error(
				'ssai_relay_api',
				'سرور واسط: ' . $msg,
				array(
					'status'     => isset( $data['status'] ) ? (int) $data['status'] : $code,
					'relay_code' => $rc,
					'relay_now'  => isset( $data['now'] ) ? (int) $data['now'] : 0,
				)
			);
		}
		return isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : array();
	}

	/* ------------------------------------------------------------ Health */

	public static function status() {
		$s = get_option( self::STATUS, array() );
		$s = is_array( $s ) ? $s : array();
		foreach ( array( 'direct', 'relay' ) as $k ) {
			$s[ $k ] = wp_parse_args( isset( $s[ $k ] ) ? (array) $s[ $k ] : array(), array( 'ok' => 0, 'fail' => 0, 'error' => '' ) );
		}
		$s += array( 'source' => '', 'at' => 0 );
		return $s;
	}

	/**
	 * Records the outcome of a call. The option is written only when something changes, or at most hourly.
	 *
	 * @param string          $src direct | relay.
	 * @param array|WP_Error  $r   Result.
	 */
	public static function record( $src, $r ) {
		$s   = self::status();
		$now = time();
		$old = $s;
		if ( is_wp_error( $r ) ) {
			$s[ $src ]['fail']  = $s[ $src ]['fail'] ? $s[ $src ]['fail'] : $now;
			$s[ $src ]['error'] = mb_substr( $r->get_error_message(), 0, 300 );
		} else {
			$s[ $src ]['ok']    = $now;
			$s[ $src ]['fail']  = 0;
			$s[ $src ]['error'] = '';
			$s['source']        = $src;
			$s['at']            = $now;
		}
		$changed = $old[ $src ]['fail'] !== $s[ $src ]['fail'] || $old['source'] !== $s['source'] || $old[ $src ]['error'] !== $s[ $src ]['error'];
		if ( $changed || $now - (int) $old[ $src ]['ok'] > HOUR_IN_SECONDS ) {
			update_option( self::STATUS, $s, false );
		}
	}

	/** Problems worth telling the admin about, as plain sentences. */
	public static function problems( $now = null ) {
		$now = null === $now ? time() : $now;
		$s   = self::status();
		$out = array();
		$fmt = function ( $t ) {
			return SSAI_Persian::display_date( 'Y/m/d', $t );
		};
		if ( SSAI_GSC::has_direct() && $s['direct']['fail'] && $now - $s['direct']['fail'] > self::ALERT ) {
			$out[] = sprintf( 'اتصال مستقیم سرچ کنسول از %s خطا می‌دهد: %s', $fmt( $s['direct']['fail'] ), $s['direct']['error'] ) . ( self::configured() && ! $s['relay']['fail'] ? ' — داده فعلاً از سرور واسط می‌آید.' : '' );
		}
		if ( self::configured() && $s['relay']['fail'] && $now - $s['relay']['fail'] > self::ALERT ) {
			$out[] = sprintf( 'سرور واسط سرچ کنسول از %s خطا می‌دهد: %s', $fmt( $s['relay']['fail'] ), self::fa( $s['relay']['error'] ) );
		}
		return $out;
	}

	public static function source_label() {
		$s = self::status();
		return 'relay' === $s['source'] ? 'سرور واسط' : ( 'direct' === $s['source'] ? 'اتصال مستقیم' : '' );
	}

	public static function notice() {
		if ( ! current_user_can( 'ssai_reports' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'smart-seo-ai' ) ) {
			return;
		}
		foreach ( self::problems() as $p ) {
			echo '<div class="notice notice-warning"><p><strong>Smart SEO AI:</strong> ' . esc_html( $p ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=smart-seo-ai-gsc' ) ) . '">تنظیمات سرچ کنسول</a></p></div>';
		}
	}
}
