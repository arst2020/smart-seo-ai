<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Optional module: Google Analytics 4 next to Search Console.
 *
 * Uses the Search Console connection's Google access (service account, Google sign-in, or relay 1.2.0+),
 * read-only (analytics.readonly). For each landing page: sessions, engagement, key events and revenue,
 * all traffic and organic search, side by side with Search Console clicks.
 */
class SSAI_GA4 {

	const OPT   = 'ssai_ga4';
	const SLUG  = 'smart-seo-ai-ga4';
	const ADMIN = 'https://analyticsadmin.googleapis.com/v1beta/accountSummaries?pageSize=200';
	const DATA  = 'https://analyticsdata.googleapis.com/v1beta/';
	const CACHE = 21600; // Seconds a report is reused (6 hours).

	public static function settings() {
		$o = get_option( self::OPT );
		return wp_parse_args(
			is_array( $o ) ? $o : array(),
			array(
				'on'       => 0,
				'property' => '', // properties/123456789
				'name'     => '',
			)
		);
	}

	public static function on() {
		return (bool) self::settings()['on'];
	}

	/** "properties/123", "123" → "properties/123"; anything else → ''. */
	public static function prop_id( $p ) {
		return preg_match( '/^(?:properties\/)?(\d{3,20})$/', trim( (string) $p ), $m ) ? 'properties/' . $m[1] : '';
	}

	public static function ready() {
		return self::on() && '' !== self::settings()['property'] && SSAI_GSC::has_credentials();
	}

	public static function init() {
		if ( ! self::on() ) {
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 49 );
		add_action( 'admin_post_ssai_ga4_property', array( __CLASS__, 'save_property' ) );
		add_action( 'ssai_history_daily', array( __CLASS__, 'daily' ), 6 );
	}

	/* ------------------------------------------------------------ Google */

	/** Persian explanation (with the fix) of a Google Analytics error. */
	public static function fa( $msg ) {
		$msg = (string) $msg;
		$sa  = 'service' === SSAI_GSC::get( 'mode' ) && '' !== SSAI_GSC::get( 'email' ) ? SSAI_GSC::get( 'email' ) : '';
		if ( false !== stripos( $msg, 'insufficient authentication scopes' ) || false !== stripos( $msg, 'ACCESS_TOKEN_SCOPE_INSUFFICIENT' ) ) {
			return SSAI_GSC_Relay::configured() && ! SSAI_GSC::has_direct()
				? 'ورود گوگل در سرور واسط اجازه خواندن Analytics را ندارد. سرور واسط را به نسخه ۱.۲.۰ به‌روز کنید، آدرسش (' . SSAI_GSC::get( 'relay_url' ) . ') را باز کنید، «Sign in with Google again» را بزنید و تیک «See and download your Google Analytics data» را هم بزنید.'
				: 'اتصال گوگل اجازه خواندن Analytics را ندارد. در «سرچ کنسول › تنظیمات اتصال» یک بار دیگر «اتصال به حساب گوگل» را بزنید و در صفحه اجازه‌ها تیک Google Analytics را هم بزنید.';
		}
		if ( false !== stripos( $msg, 'has not been used in project' ) || false !== stripos( $msg, 'is disabled' ) || false !== stripos( $msg, 'SERVICE_DISABLED' ) ) {
			return 'در پروژه Google Cloud همان کلید/برنامه، دو API را فعال کنید: «Google Analytics Data API» و «Google Analytics Admin API» (APIs & Services › Library). چند دقیقه بعد دوباره امتحان کنید. — ' . $msg;
		}
		if ( false !== stripos( $msg, 'sufficient permissions' ) || false !== stripos( $msg, 'PERMISSION_DENIED' ) ) {
			return 'این حساب به ویژگی Analytics دسترسی ندارد. در Google Analytics › Admin › Property access management' . ( $sa ? ' ایمیل حساب سرویس (' . $sa . ')' : ' همان حساب گوگلی که وصل کرده‌اید' ) . ' را با نقش Viewer اضافه کنید.';
		}
		if ( false !== stripos( $msg, 'unknown operation' ) ) {
			return 'سرور واسط قدیمی است و Analytics را نمی‌شناسد. فایل index.php سرور واسط را به نسخه ۱.۲.۰ (پوشه relay مخزن) به‌روز کنید.';
		}
		return SSAI_GSC_Relay::fa( $msg );
	}

	/**
	 * One read-only Analytics operation: this site's direct Google access first, the relay when there is none or it fails.
	 *
	 * @param string $op   properties | report.
	 * @param array  $body runReport body.
	 * @return array|WP_Error
	 */
	public static function call( $op, $body = array() ) {
		$prop = self::settings()['property'];
		$err  = null;
		if ( SSAI_GSC::has_direct() ) {
			$r = 'properties' === $op ? SSAI_GSC::google( 'GET', self::ADMIN ) : SSAI_GSC::google( 'POST', self::DATA . $prop . ':runReport', $body );
			if ( ! is_wp_error( $r ) || ! SSAI_GSC_Relay::configured() ) {
				return is_wp_error( $r ) ? new WP_Error( 'ssai_ga4', self::fa( $r->get_error_message() ) ) : $r;
			}
			$err = $r;
		}
		if ( ! SSAI_GSC_Relay::configured() ) {
			return new WP_Error( 'ssai_ga4_noauth', 'اتصال گوگل تنظیم نشده است: اول سرچ کنسول را وصل کنید (همان اتصال برای Analytics هم به کار می‌رود).' );
		}
		$r = SSAI_GSC_Relay::call( 'properties' === $op ? 'ga_properties' : 'ga_report', 'properties' === $op ? '' : $prop, $body );
		if ( is_wp_error( $r ) ) {
			$m = self::fa( $r->get_error_message() );
			return new WP_Error( 'ssai_ga4', $err ? self::fa( $err->get_error_message() ) . ' — سرور واسط: ' . $m : $m );
		}
		return $r;
	}

	/** @return array|WP_Error [ 'properties/1' => 'Name — Account' ] */
	public static function properties() {
		$r = self::call( 'properties' );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$out = array();
		foreach ( isset( $r['accountSummaries'] ) ? (array) $r['accountSummaries'] : array() as $a ) {
			foreach ( isset( $a['propertySummaries'] ) ? (array) $a['propertySummaries'] : array() as $p ) {
				if ( ! empty( $p['property'] ) ) {
					$out[ $p['property'] ] = ( isset( $p['displayName'] ) ? $p['displayName'] : $p['property'] ) . ( isset( $a['displayName'] ) ? ' — ' . $a['displayName'] : '' );
				}
			}
		}
		return $out;
	}

	/** Picks the property whose name contains this site's host, when there is exactly one such. */
	public static function guess( $props ) {
		$host = preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$hit  = array();
		foreach ( (array) $props as $id => $name ) {
			if ( '' !== $host && false !== stripos( $name, $host ) ) {
				$hit[] = $id;
			}
		}
		return 1 === count( $hit ) ? $hit[0] : ( 1 === count( (array) $props ) ? key( $props ) : '' );
	}

	public static function metric_names() {
		return array( 'sessions', 'engagedSessions', 'activeUsers', 'keyEvents', 'totalRevenue', 'userEngagementDuration' );
	}

	/** Rows of a runReport answer as [ dims[], metrics{} ]. */
	public static function rows( $r ) {
		$out   = array();
		$names = array();
		foreach ( isset( $r['metricHeaders'] ) ? $r['metricHeaders'] : array() as $h ) {
			$names[] = $h['name'];
		}
		foreach ( isset( $r['rows'] ) ? $r['rows'] : array() as $row ) {
			$d = array();
			foreach ( isset( $row['dimensionValues'] ) ? $row['dimensionValues'] : array() as $v ) {
				$d[] = isset( $v['value'] ) ? (string) $v['value'] : '';
			}
			$m = array();
			foreach ( isset( $row['metricValues'] ) ? $row['metricValues'] : array() as $i => $v ) {
				if ( isset( $names[ $i ] ) ) {
					$m[ $names[ $i ] ] = (float) ( isset( $v['value'] ) ? $v['value'] : 0 );
				}
			}
			$out[] = array( $d, $m );
		}
		return $out;
	}

	public static function path_key( $p ) {
		$p = (string) wp_parse_url( (string) $p, PHP_URL_PATH );
		$p = '' === $p ? '/' : rawurldecode( $p );
		return '/' . trim( mb_strtolower( $p ), '/' );
	}

	private static function blank() {
		return array_fill_keys( self::metric_names(), 0.0 );
	}

	private static function add( &$into, $m ) {
		foreach ( self::metric_names() as $k ) {
			$into[ $k ] += isset( $m[ $k ] ) ? $m[ $k ] : 0;
		}
	}

	/**
	 * Per landing page: all traffic and organic search (Google and other engines), for a period.
	 *
	 * @return array|WP_Error [ 'pages' => [ path => [ 'all' => m, 'org' => m ] ], 'all' => m, 'org' => m ]
	 */
	public static function pages( $from, $to, $force = false ) {
		$key = 'ssai_ga4_p_' . md5( self::settings()['property'] . $from . $to );
		$c   = $force ? false : get_transient( $key );
		if ( is_array( $c ) ) {
			return $c;
		}
		$metrics = array();
		foreach ( self::metric_names() as $n ) {
			$metrics[] = array( 'name' => $n );
		}
		$r = self::call(
			'report',
			array(
				'dateRanges' => array( array( 'startDate' => $from, 'endDate' => $to ) ),
				'dimensions' => array( array( 'name' => 'landingPage' ), array( 'name' => 'sessionDefaultChannelGroup' ) ),
				'metrics'    => $metrics,
				'limit'      => 25000,
			)
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$out = array( 'pages' => array(), 'all' => self::blank(), 'org' => self::blank() );
		foreach ( self::rows( $r ) as $row ) {
			list( $d, $m ) = $row;
			$p = '(not set)' === $d[0] || '' === $d[0] ? '(not set)' : self::path_key( $d[0] );
			if ( ! isset( $out['pages'][ $p ] ) ) {
				$out['pages'][ $p ] = array( 'all' => self::blank(), 'org' => self::blank() );
			}
			self::add( $out['pages'][ $p ]['all'], $m );
			self::add( $out['all'], $m );
			if ( 'Organic Search' === $d[1] ) {
				self::add( $out['pages'][ $p ]['org'], $m );
				self::add( $out['org'], $m );
			}
		}
		uasort(
			$out['pages'],
			function ( $a, $b ) {
				return $b['org']['sessions'] <=> $a['org']['sessions'] ?: $b['all']['sessions'] <=> $a['all']['sessions'];
			}
		);
		set_transient( $key, $out, self::CACHE );
		return $out;
	}

	/** @return array|WP_Error [ 'Y-m-d' => [ 'all' => m, 'org' => m ] ] */
	public static function by_day( $from, $to ) {
		$metrics = array();
		foreach ( self::metric_names() as $n ) {
			$metrics[] = array( 'name' => $n );
		}
		$r = self::call(
			'report',
			array(
				'dateRanges' => array( array( 'startDate' => $from, 'endDate' => $to ) ),
				'dimensions' => array( array( 'name' => 'date' ), array( 'name' => 'sessionDefaultChannelGroup' ) ),
				'metrics'    => $metrics,
				'limit'      => 10000,
			)
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$out = array();
		foreach ( self::rows( $r ) as $row ) {
			list( $d, $m ) = $row;
			if ( ! preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $d[0], $x ) ) {
				continue;
			}
			$day = $x[1] . '-' . $x[2] . '-' . $x[3];
			if ( ! isset( $out[ $day ] ) ) {
				$out[ $day ] = array( 'all' => self::blank(), 'org' => self::blank() );
			}
			self::add( $out[ $day ]['all'], $m );
			if ( 'Organic Search' === $d[1] ) {
				self::add( $out[ $day ]['org'], $m );
			}
		}
		ksort( $out );
		return $out;
	}

	/** History values of one day. */
	public static function history_values( $v ) {
		return array(
			'ga_sessions' => (int) round( $v['all']['sessions'] ),
			'ga_organic'  => (int) round( $v['org']['sessions'] ),
			'ga_engaged'  => $v['org']['sessions'] > 0 ? (int) round( $v['org']['engagedSessions'] / $v['org']['sessions'] * 100 ) : null,
			'ga_key'      => (int) round( $v['all']['keyEvents'] ),
			'ga_key_org'  => (int) round( $v['org']['keyEvents'] ),
			'ga_revenue'  => round( $v['all']['totalRevenue'], 2 ),
		);
	}

	/** Daily: the last few days (Analytics finishes processing a day within ~48 hours) into the SEO history. */
	public static function daily() {
		if ( ! self::ready() || ! class_exists( 'SSAI_History' ) ) {
			return;
		}
		$days = self::by_day( wp_date( 'Y-m-d', time() - 4 * DAY_IN_SECONDS ), wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) );
		if ( is_wp_error( $days ) ) {
			update_option( 'ssai_ga4_error', array( 'at' => time(), 'msg' => $days->get_error_message() ), false );
			return;
		}
		delete_option( 'ssai_ga4_error' );
		foreach ( $days as $day => $v ) {
			SSAI_History::put( $day, array_filter( self::history_values( $v ), function ( $x ) { return null !== $x; } ) );
		}
	}

	/** Search Console clicks per page (path => clicks) for comparison; empty when not available. */
	public static function gsc_clicks( $from, $to ) {
		if ( ! SSAI_GSC::connected() ) {
			return array();
		}
		$key = 'ssai_ga4_g_' . md5( $from . $to );
		$c   = get_transient( $key );
		if ( is_array( $c ) ) {
			return $c;
		}
		$r = SSAI_GSC::query( array( 'startDate' => $from, 'endDate' => $to, 'dimensions' => array( 'page' ), 'rowLimit' => 25000 ) );
		if ( is_wp_error( $r ) ) {
			return array();
		}
		$out = array();
		foreach ( isset( $r['rows'] ) ? $r['rows'] : array() as $x ) {
			$p         = self::path_key( $x['keys'][0] );
			$out[ $p ] = ( isset( $out[ $p ] ) ? $out[ $p ] : 0 ) + (int) $x['clicks'];
		}
		set_transient( $key, $out, self::CACHE );
		return $out;
	}

	/**
	 * Findings with concrete pages and numbers.
	 *
	 * @return array list of [ type, text, rows[] ]
	 */
	public static function findings( $data, $gsc ) {
		$out  = array();
		$weak = array();
		$good = array();
		foreach ( $data['pages'] as $p => $v ) {
			$o = $v['org'];
			if ( '(not set)' === $p ) {
				continue;
			}
			if ( $o['sessions'] >= 20 && $o['engagedSessions'] / $o['sessions'] < 0.4 ) {
				$weak[] = array( $p, (int) $o['sessions'], (int) round( $o['engagedSessions'] / $o['sessions'] * 100 ) );
			}
			if ( $o['keyEvents'] >= 1 ) {
				$good[] = array( $p, (int) $o['sessions'], (int) round( $o['keyEvents'] ) );
			}
		}
		if ( $weak ) {
			$out[] = array( 'warning', sprintf( '%s صفحه از جستجو بازدید می‌گیرند ولی کمتر از ۴۰٪ بازدیدها «درگیر» است (کمتر از ۱۰ ثانیه ماندن، بدون کلیک یا صفحه دوم). احتمالاً پاسخ جستجو بالای صفحه نیست یا صفحه کند است:', number_format_i18n( count( $weak ) ) ), array_slice( $weak, 0, 10 ) );
		}
		if ( $good ) {
			usort( $good, function ( $a, $b ) { return $b[2] <=> $a[2]; } );
			$out[] = array( 'good', 'صفحه‌هایی که از جستجو «رویداد کلیدی» (تبدیل) آورده‌اند؛ برای این‌ها لینک داخلی بیشتر و به‌روزرسانی محتوا بیشترین سود را دارد:', array_slice( $good, 0, 10 ) );
		}
		$clicks = array_sum( $gsc );
		if ( $clicks >= 100 && $data['org']['sessions'] < 0.5 * $clicks ) {
			$out[] = array( 'error', sprintf( 'سرچ کنسول %s کلیک از گوگل نشان می‌دهد ولی Analytics فقط %s بازدید از همه موتورهای جستجو. معمولاً یعنی کد Analytics روی بعضی صفحه‌ها نیست، با بنر رضایت کوکی (Consent Mode) بخش بزرگی از بازدیدها ثبت نمی‌شود، یا ویژگی Analytics اشتباه انتخاب شده.', number_format_i18n( $clicks ), number_format_i18n( (int) $data['org']['sessions'] ) ), array() );
		}
		return $out;
	}

	/* ------------------------------------------------------------ Admin */

	public static function menu() {
		add_submenu_page( 'smart-seo-ai', 'Google Analytics 4', 'Google Analytics 4', 'ssai_reports', self::SLUG, array( __CLASS__, 'page' ) );
	}

	public static function save_property() {
		check_admin_referer( 'ssai_ga4_property' );
		if ( ! current_user_can( 'ssai_settings' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		$o = self::settings();
		$p = self::prop_id( isset( $_POST['property'] ) ? sanitize_text_field( wp_unslash( $_POST['property'] ) ) : '' );
		$o['property'] = $p;
		$props         = '' !== $p ? self::properties() : array();
		$o['name']     = is_array( $props ) && isset( $props[ $p ] ) ? sanitize_text_field( $props[ $p ] ) : '';
		update_option( self::OPT, $o, false );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . ( '' === $p ? '&bad=1' : '' ) ) );
		exit;
	}

	private static function pct( $a, $b ) {
		return $b > 0 ? min( 100, round( $a / $b * 100 ) ) . '٪' : '—';
	}

	private static function dur( $sec ) {
		$sec = (int) round( $sec );
		return $sec >= 60 ? sprintf( '%d:%02d', floor( $sec / 60 ), $sec % 60 ) : $sec . ' ثانیه';
	}

	private static function setup_box( $msg = '' ) {
		$s = self::settings();
		echo '<section class="ssai-card"><h2>انتخاب ویژگی Google Analytics</h2>';
		if ( '' !== $msg ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $msg ) . '</p></div>';
		}
		$props = SSAI_GSC::has_credentials() ? self::properties() : new WP_Error( 'x', 'اول سرچ کنسول را وصل کنید (Smart SEO AI › سرچ کنسول)؛ Analytics از همان اتصال استفاده می‌کند.' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="ssai_ga4_property">';
		wp_nonce_field( 'ssai_ga4_property' );
		if ( is_wp_error( $props ) || ! $props ) {
			echo '<p>' . esc_html( is_wp_error( $props ) ? 'فهرست ویژگی‌ها خوانده نشد: ' . $props->get_error_message() : 'این حساب گوگل به هیچ ویژگی Analytics دسترسی ندارد.' ) . '</p>';
			echo '<p><label>شناسه ویژگی (Property ID، عدد؛ در Analytics › Admin › Property details) <input type="text" name="property" dir="ltr" class="regular-text" value="' . esc_attr( $s['property'] ) . '" placeholder="123456789"></label></p>';
		} else {
			$pick = '' !== $s['property'] ? $s['property'] : self::guess( $props );
			echo '<p><select name="property">';
			foreach ( $props as $id => $name ) {
				echo '<option value="' . esc_attr( $id ) . '" ' . selected( $pick, $id, false ) . '>' . esc_html( $name . ' (' . str_replace( 'properties/', '', $id ) . ')' ) . '</option>';
			}
			echo '</select></p>';
		}
		echo '<p><button class="button button-primary">ذخیره</button></p></form>';
		echo '<p class="description">حساب سرویس: ایمیلش را در Analytics › Admin › Property access management با نقش Viewer اضافه کنید. ورود با گوگل یا سرور واسط: یک بار دوباره وارد شوید و اجازه Analytics را تیک بزنید (سرور واسط باید نسخه ۱.۲.۰ یا بالاتر باشد). در Google Cloud هم «Google Analytics Data API» و «Google Analytics Admin API» را فعال کنید.</p></section>';
	}

	public static function page() {
		if ( ! current_user_can( 'ssai_reports' ) ) {
			return;
		}
		$s     = self::settings();
		$range = isset( $_GET['range'] ) ? absint( $_GET['range'] ) : 28; // phpcs:ignore WordPress.Security.NonceVerification
		$range = in_array( $range, array( 7, 28, 90 ), true ) ? $range : 28;
		$force = ! empty( $_GET['refresh'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$base  = admin_url( 'admin.php?page=' . self::SLUG );
		$n     = function ( $x ) { return number_format_i18n( (float) $x ); };
		echo '<div class="wrap ssai ssai-report ssai-site" dir="rtl"><h1>Google Analytics 4</h1>';
		echo '<p class="description">بازدید، درگیری کاربر، رویدادهای کلیدی و درآمد هر صفحه ورودی، کنار کلیک‌های سرچ کنسول. فقط خواندنی؛ داده از خود Analytics می‌آید (۶ ساعت نگه داشته می‌شود).';
		if ( current_user_can( 'ssai_settings' ) ) {
			echo ' <a href="' . esc_url( admin_url( 'admin.php?page=' . SSAI_More::SLUG . '&tab=modules' ) ) . '">تنظیمات</a>';
		}
		echo '</p>';
		if ( '' === $s['property'] || isset( $_GET['change'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::setup_box( isset( $_GET['bad'] ) ? 'شناسه ویژگی باید عدد باشد (مثلاً 123456789).' : '' ); // phpcs:ignore WordPress.Security.NonceVerification
			echo '</div>';
			return;
		}
		$to    = wp_date( 'Y-m-d', time() - DAY_IN_SECONDS );
		$from  = wp_date( 'Y-m-d', time() - $range * DAY_IN_SECONDS );
		$pfrom = wp_date( 'Y-m-d', time() - 2 * $range * DAY_IN_SECONDS );
		$pto   = wp_date( 'Y-m-d', time() - ( $range + 1 ) * DAY_IN_SECONDS );
		$data  = self::pages( $from, $to, $force );
		echo '<p>';
		foreach ( array( 7 => '۷ روز', 28 => '۲۸ روز', 90 => '۹۰ روز' ) as $d => $l ) {
			echo '<a class="button' . ( $range === $d ? ' button-primary' : '' ) . '" href="' . esc_url( add_query_arg( 'range', $d, $base ) ) . '">' . esc_html( $l ) . '</a> ';
		}
		echo ' <a class="button" href="' . esc_url( add_query_arg( array( 'range' => $range, 'refresh' => 1 ), $base ) ) . '">دریافت دوباره</a>';
		echo ' <span class="description">' . esc_html( 'ویژگی: ' . ( '' !== $s['name'] ? $s['name'] : str_replace( 'properties/', '', $s['property'] ) ) ) . '</span> <a href="' . esc_url( add_query_arg( 'change', 1, $base ) ) . '">تغییر</a></p>';
		if ( is_wp_error( $data ) ) {
			self::setup_box( $data->get_error_message() );
			echo '</div>';
			return;
		}
		$prev = self::pages( $pfrom, $pto );
		$prev = is_wp_error( $prev ) ? null : $prev;
		$gsc  = self::gsc_clicks( $from, $to );
		$o    = $data['org'];
		$a    = $data['all'];
		$tile = function ( $label, $val, $before, $cls = '' ) {
			echo '<div class="ssai-tile' . ( $cls ? ' ' . esc_attr( $cls ) : '' ) . '"><span class="ssai-tile-label">' . esc_html( $label ) . '</span><strong>' . esc_html( $val ) . '</strong>' . ( null !== $before ? '<span class="description">' . esc_html( 'دوره قبل: ' . $before ) . '</span>' : '' ) . '</div>';
		};
		echo '<div class="ssai-tiles" style="margin-bottom:16px">';
		$tile( 'بازدید از جستجو (Organic)', $n( $o['sessions'] ), $prev ? $n( $prev['org']['sessions'] ) : null, 'ssai-tile-good' );
		$tile( 'همه بازدیدها', $n( $a['sessions'] ), $prev ? $n( $prev['all']['sessions'] ) : null );
		$tile( 'نرخ درگیری (جستجو)', self::pct( $o['engagedSessions'], $o['sessions'] ), $prev ? self::pct( $prev['org']['engagedSessions'], $prev['org']['sessions'] ) : null );
		$tile( 'زمان درگیری هر کاربر (جستجو)', $o['activeUsers'] ? self::dur( $o['userEngagementDuration'] / $o['activeUsers'] ) : '—', null );
		$tile( 'رویداد کلیدی از جستجو', $n( round( $o['keyEvents'] ) ), $prev ? $n( round( $prev['org']['keyEvents'] ) ) : null );
		if ( $a['totalRevenue'] > 0 ) {
			$tile( 'درآمد از جستجو', $n( round( $o['totalRevenue'] ) ), $prev ? $n( round( $prev['org']['totalRevenue'] ) ) : null );
		}
		if ( $gsc ) {
			$tile( 'کلیک گوگل (سرچ کنسول)', $n( array_sum( $gsc ) ), null );
		}
		echo '</div>';

		foreach ( self::findings( $data, $gsc ) as $f ) {
			$cls = 'good' === $f[0] ? 'success' : $f[0];
			echo '<div class="notice notice-' . esc_attr( $cls ) . ' inline"><p>' . esc_html( $f[1] ) . '</p>';
			if ( $f[2] ) {
				echo '<ol class="ssai-plist">';
				foreach ( $f[2] as $i => $r ) {
					$extra = 'good' === $f[0] ? sprintf( '%s رویداد کلیدی از %s بازدید', $n( $r[2] ), $n( $r[1] ) ) : sprintf( '%s بازدید از جستجو، درگیری %s٪', $n( $r[1] ), $n( $r[2] ) );
					echo '<li><a href="' . esc_url( home_url( $r[0] ) ) . '" target="_blank" rel="noopener" dir="ltr">' . esc_html( $r[0] ) . '</a> — ' . esc_html( $extra ) . '</li>';
				}
				echo '</ol>';
			}
			echo '</div>';
		}

		// Daily charts; the same days also go into the SEO history (so turning the module on fills the past too).
		$days = get_transient( 'ssai_ga4_d_' . md5( $s['property'] . $from . $to ) );
		if ( ! is_array( $days ) || $force ) {
			$days = self::by_day( $from, $to );
			if ( ! is_wp_error( $days ) ) {
				set_transient( 'ssai_ga4_d_' . md5( $s['property'] . $from . $to ), $days, self::CACHE );
				if ( class_exists( 'SSAI_History' ) ) {
					foreach ( $days as $day => $v ) {
						SSAI_History::put( $day, self::history_values( $v ) );
					}
				}
			}
		}
		if ( is_array( $days ) && count( $days ) > 1 ) {
			$pts = array();
			$key = array();
			foreach ( $days as $day => $v ) {
				$pts[] = array( $day, (int) round( $v['org']['sessions'] ) );
				$key[] = array( $day, (int) round( $v['org']['keyEvents'] ) );
			}
			echo '<section class="ssai-card"><h2>روزانه</h2>' . SSAI_Report::chart( $pts, 'بازدید از جستجو', '#16a34a' ); // phpcs:ignore WordPress.Security.EscapeOutput
			echo array_sum( array_column( $key, 1 ) ) ? SSAI_Report::chart( $key, 'رویداد کلیدی از جستجو', '#7c3aed' ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '</section>';
		}

		echo '<section class="ssai-card"><h2>صفحه‌های ورودی</h2><p class="description">«جستجو» یعنی کانال Organic Search در Analytics (گوگل، بینگ و موتورهای دیگر). رویداد کلیدی همان چیزی است که در Analytics به‌عنوان Key event علامت زده‌اید (مثلاً تماس، فرم، خرید).</p>';
		echo '<table class="widefat striped"><thead><tr><th>صفحه</th><th>کلیک گوگل (سرچ کنسول)</th><th>بازدید از جستجو</th><th>درگیری</th><th>رویداد کلیدی از جستجو</th><th>همه بازدیدها</th><th>رویداد کلیدی (همه)</th>' . ( $a['totalRevenue'] > 0 ? '<th>درآمد</th>' : '' ) . '</tr></thead><tbody>';
		$i = 0;
		foreach ( $data['pages'] as $p => $v ) {
			if ( $i++ >= 100 ) {
				break;
			}
			$pid = '(not set)' === $p ? 0 : url_to_postid( home_url( $p ) );
			$lab = $pid ? '<a href="' . esc_url( SSAI_Report::url( $pid ) ) . '">' . esc_html( get_the_title( $pid ) ) . '</a><br><span class="description" dir="ltr">' . esc_html( $p ) . '</span>' : '<span dir="ltr">' . esc_html( $p ) . '</span>';
			echo '<tr><td>' . $lab . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<td>' . esc_html( isset( $gsc[ $p ] ) ? $n( $gsc[ $p ] ) : '—' ) . '</td>';
			echo '<td><strong>' . esc_html( $n( $v['org']['sessions'] ) ) . '</strong></td>';
			echo '<td>' . esc_html( self::pct( $v['org']['engagedSessions'], $v['org']['sessions'] ) ) . '</td>';
			echo '<td>' . esc_html( $n( round( $v['org']['keyEvents'] ) ) ) . '</td>';
			echo '<td>' . esc_html( $n( $v['all']['sessions'] ) ) . '</td>';
			echo '<td>' . esc_html( $n( round( $v['all']['keyEvents'] ) ) ) . '</td>';
			echo $a['totalRevenue'] > 0 ? '<td>' . esc_html( $n( round( $v['all']['totalRevenue'] ) ) ) . '</td>' : '';
			echo '</tr>';
		}
		echo '</tbody></table></section>';
		$e = get_option( 'ssai_ga4_error' );
		if ( is_array( $e ) && ! empty( $e['msg'] ) ) {
			echo '<p class="description">' . esc_html( 'آخرین خطای به‌روزرسانی روزانه (' . wp_date( 'Y-m-d H:i', (int) $e['at'] ) . '): ' . $e['msg'] ) . '</p>';
		}
		echo '</div>';
	}

	/** Small section for the page report: this page's last 28 days. */
	public static function page_box( $url ) {
		if ( ! self::ready() ) {
			return;
		}
		$data = self::pages( wp_date( 'Y-m-d', time() - 28 * DAY_IN_SECONDS ), wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) );
		echo '<section class="ssai-card"><h2>Google Analytics 4 <span class="description">(۲۸ روز گذشته، این صفحه به‌عنوان صفحه ورودی)</span></h2>';
		if ( is_wp_error( $data ) ) {
			echo '<p>' . esc_html( $data->get_error_message() ) . '</p></section>';
			return;
		}
		$p = self::path_key( $url );
		if ( empty( $data['pages'][ $p ] ) ) {
			echo '<p>در این بازه بازدیدی با ورود از این صفحه در Analytics ثبت نشده است.</p></section>';
			return;
		}
		$v = $data['pages'][ $p ];
		$n = function ( $x ) { return number_format_i18n( round( (float) $x ) ); };
		echo '<div class="ssai-tiles">';
		foreach ( array(
			'بازدید از جستجو'      => $n( $v['org']['sessions'] ),
			'درگیری (جستجو)'      => self::pct( $v['org']['engagedSessions'], $v['org']['sessions'] ),
			'رویداد کلیدی از جستجو' => $n( $v['org']['keyEvents'] ),
			'همه بازدیدها'         => $n( $v['all']['sessions'] ),
			'رویداد کلیدی (همه)'   => $n( $v['all']['keyEvents'] ),
		) as $l => $x ) {
			echo '<div class="ssai-tile"><span>' . esc_html( $l ) . '</span><strong>' . esc_html( $x ) . '</strong></div>';
		}
		echo '</div><p><a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">گزارش کامل Analytics</a></p></section>';
	}
}
