<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bing Webmaster Tools (API key): clicks and impressions, top searches and pages, crawl errors.
 * Bing's index also feeds several AI answer engines, so its numbers complement Search Console.
 */
class SSAI_Bing {

	const SLUG = 'smart-seo-ai-bing';
	const OPT  = 'ssai_bing';
	const API  = 'https://ssl.bing.com/webmaster/api.svc/json/';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 21 );
		add_action( 'admin_post_ssai_bing', array( __CLASS__, 'handle' ) );
	}

	public static function menu() {
		add_submenu_page( 'smart-seo-ai', 'Bing Webmaster Tools', 'Bing', 'ssai_reports', self::SLUG, array( __CLASS__, 'page' ) );
	}

	public static function get() {
		$o = get_option( self::OPT );
		return wp_parse_args( is_array( $o ) ? $o : array(), array( 'key' => '', 'site' => '' ) );
	}

	public static function connected() {
		$o = self::get();
		return '' !== $o['key'] && '' !== $o['site'];
	}

	/** @return array|WP_Error the "d" part of the answer */
	public static function api( $method, $args = array(), $key = null ) {
		$key = null === $key ? self::get()['key'] : $key;
		$url = add_query_arg( array_merge( $args, array( 'apikey' => $key ) ), self::API . $method );
		$res = wp_remote_get( $url, array( 'timeout' => 25, 'headers' => array( 'Accept' => 'application/json' ) ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code || ! is_array( $body ) || ! array_key_exists( 'd', $body ) ) {
			$msg = is_array( $body ) && isset( $body['Message'] ) ? $body['Message'] : 'HTTP ' . $code;
			if ( 401 === $code || false !== stripos( $msg, 'apikey' ) || false !== stripos( $msg, 'NotAuthorized' ) ) {
				$msg = 'کلید API بینگ نامعتبر است یا به این سایت دسترسی ندارد.';
			}
			return new WP_Error( 'ssai_bing', 'Bing: ' . $msg );
		}
		return $body['d'];
	}

	/** "/Date(1399014000000-0700)/" → Unix time. */
	public static function ts( $v ) {
		return preg_match( '/Date\((-?\d+)/', (string) $v, $m ) ? (int) floor( (int) $m[1] / 1000 ) : 0;
	}

	/** Sum rows of one key (Query / Page) between two times. */
	public static function sum( $rows, $field, $from, $to ) {
		$out = array();
		foreach ( (array) $rows as $r ) {
			$t = self::ts( isset( $r['Date'] ) ? $r['Date'] : '' );
			if ( $t < $from || $t > $to || ! isset( $r[ $field ] ) ) {
				continue;
			}
			$k = $r[ $field ];
			if ( ! isset( $out[ $k ] ) ) {
				$out[ $k ] = array( 'key' => $k, 'clicks' => 0, 'impr' => 0, 'posw' => 0.0 );
			}
			$out[ $k ]['clicks'] += (int) $r['Clicks'];
			$out[ $k ]['impr']   += (int) $r['Impressions'];
			$out[ $k ]['posw']   += (float) ( isset( $r['AvgImpressionPosition'] ) ? $r['AvgImpressionPosition'] : 0 ) * (int) $r['Impressions'];
		}
		foreach ( $out as &$o ) {
			$o['pos'] = $o['impr'] ? $o['posw'] / $o['impr'] : 0;
			unset( $o['posw'] );
		}
		unset( $o );
		usort( $out, function ( $a, $b ) { return ( $b['clicks'] * 1000 + $b['impr'] ) - ( $a['clicks'] * 1000 + $a['impr'] ); } );
		return $out;
	}

	/** Report data (cached 12 hours). @return array|WP_Error */
	public static function data( $force = false ) {
		$o   = self::get();
		$key = 'ssai_bing_data_' . md5( $o['site'] );
		$c   = $force ? false : get_transient( $key );
		if ( is_array( $c ) ) {
			return $c;
		}
		$args    = array( 'siteUrl' => $o['site'] );
		$traffic = self::api( 'GetRankAndTrafficStats', $args );
		if ( is_wp_error( $traffic ) ) {
			return $traffic;
		}
		$now  = time();
		$tot  = array( 'now' => array( 0, 0 ), 'prev' => array( 0, 0 ) );
		$days = array();
		foreach ( (array) $traffic as $r ) {
			$t = self::ts( $r['Date'] );
			if ( $t >= $now - 28 * DAY_IN_SECONDS ) {
				$tot['now'][0] += (int) $r['Clicks'];
				$tot['now'][1] += (int) $r['Impressions'];
				$days[ gmdate( 'Y-m-d', $t ) ] = array( (int) $r['Clicks'], (int) $r['Impressions'] );
			} elseif ( $t >= $now - 56 * DAY_IN_SECONDS ) {
				$tot['prev'][0] += (int) $r['Clicks'];
				$tot['prev'][1] += (int) $r['Impressions'];
			}
		}
		ksort( $days );
		$q     = self::api( 'GetQueryStats', $args );
		$p     = self::api( 'GetPageStats', $args );
		$crawl = self::api( 'GetCrawlStats', $args );
		$out   = array(
			'time'    => $now,
			'totals'  => $tot,
			'days'    => $days,
			'queries' => is_wp_error( $q ) ? array() : array_slice( self::sum( $q, 'Query', $now - 28 * DAY_IN_SECONDS, $now ), 0, 50 ),
			'pages'   => is_wp_error( $p ) ? array() : array_slice( self::sum( $p, 'Query', $now - 28 * DAY_IN_SECONDS, $now ), 0, 50 ),
			'crawl'   => is_wp_error( $crawl ) || ! $crawl ? null : end( $crawl ),
		);
		set_transient( $key, $out, 12 * HOUR_IN_SECONDS );
		return $out;
	}

	public static function handle() {
		check_admin_referer( 'ssai_bing' );
		if ( ! current_user_can( 'ssai_reports' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		$o   = self::get();
		$msg = '';
		if ( ! empty( $_POST['disconnect'] ) ) {
			delete_option( self::OPT );
			$msg = 'اتصال بینگ حذف شد.';
		} else {
			$key  = isset( $_POST['key'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$key  = '' === $key ? $o['key'] : $key;
			$site = isset( $_POST['site'] ) ? esc_url_raw( wp_unslash( $_POST['site'] ) ) : '';
			if ( '' === $key ) {
				$msg = 'کلید API را وارد کنید.';
			} else {
				$sites = self::api( 'GetUserSites', array(), $key );
				if ( is_wp_error( $sites ) ) {
					$msg = $sites->get_error_message();
				} else {
					$list = array();
					foreach ( (array) $sites as $s ) {
						if ( ! empty( $s['Url'] ) && ! empty( $s['IsVerified'] ) ) {
							$list[] = $s['Url'];
						}
					}
					if ( '' === $site || ! in_array( $site, $list, true ) ) {
						// Pick the site whose host matches this WordPress site.
						$host = preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
						foreach ( $list as $u ) {
							if ( preg_replace( '/^www\./', '', (string) wp_parse_url( $u, PHP_URL_HOST ) ) === $host ) {
								$site = $u;
								break;
							}
						}
					}
					update_option( self::OPT, array( 'key' => $key, 'site' => in_array( $site, $list, true ) ? $site : '', 'sites' => $list ), false );
					$msg = in_array( $site, $list, true ) ? 'وصل شد: ' . $site : ( $list ? 'کلید درست است؛ سایت را از فهرست انتخاب کنید.' : 'کلید درست است ولی هیچ سایت تأییدشده‌ای در حساب بینگ نیست.' );
					delete_transient( 'ssai_bing_data_' . md5( $site ) );
				}
			}
		}
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'msg' => rawurlencode( $msg ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/* ------------------------------------------------------------ Screen */

	private static function crawl_labels() {
		return array(
			'CrawledPages'       => 'صفحه‌های خزیده‌شده',
			'InIndex'            => 'صفحه‌های ایندکس‌شده',
			'CrawlErrors'        => 'خطاهای خزش',
			'Code4xx'            => 'خطای 4xx',
			'Code5xx'            => 'خطای 5xx',
			'Code301'            => 'ریدایرکت 301',
			'Code302'            => 'ریدایرکت 302',
			'BlockedByRobotsTxt' => 'مسدود با robots.txt',
			'ContainsMalware'    => 'بدافزار',
			'DnsFailures'        => 'خطای DNS',
			'ConnectionTimeout'  => 'قطع اتصال',
		);
	}

	public static function page() {
		if ( ! current_user_can( 'ssai_reports' ) ) {
			return;
		}
		$o   = self::get();
		$msg = isset( $_GET['msg'] ) ? sanitize_text_field( wp_unslash( $_GET['msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$d   = self::connected() ? self::data( isset( $_GET['refresh'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification
		$n   = function ( $x, $dec = 0 ) { return number_format_i18n( $x, $dec ); };
		?>
		<div class="wrap ssai ssai-report" dir="rtl">
			<h1>Bing Webmaster Tools</h1>
			<hr class="wp-header-end">
			<?php if ( '' !== $msg ) : ?><div class="notice notice-info"><p><?php echo esc_html( $msg ); ?></p></div><?php endif; ?>
			<section class="ssai-card">
				<p class="description">در bing.com/webmasters سایت را اضافه و تأیید کنید (می‌شود از سرچ کنسول وارد کرد)، بعد از Settings › API access › API Key یک کلید بسازید و این‌جا وارد کنید. کلید رمزنگاری‌شده ذخیره می‌شود. ارسال فوری صفحه‌ها به بینگ از قبل با IndexNow در افزونه هست.</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="ssai_bing">
					<?php wp_nonce_field( 'ssai_bing' ); ?>
					<p>
						<input type="password" name="key" class="regular-text" dir="ltr" autocomplete="off" placeholder="<?php echo '' !== $o['key'] ? '•••••••• (ذخیره شده)' : 'API Key'; ?>">
						<?php if ( ! empty( $o['sites'] ) ) : ?>
							<select name="site" dir="ltr">
								<?php foreach ( $o['sites'] as $s ) : ?>
									<option value="<?php echo esc_attr( $s ); ?>" <?php selected( $s, $o['site'] ); ?>><?php echo esc_html( $s ); ?></option>
								<?php endforeach; ?>
							</select>
						<?php endif; ?>
						<button class="button button-primary">ذخیره و اتصال</button>
						<?php if ( '' !== $o['key'] ) : ?><button class="button" name="disconnect" value="1">حذف اتصال</button><?php endif; ?>
					</p>
				</form>
			</section>
			<?php if ( is_wp_error( $d ) ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $d->get_error_message() ); ?></p></div>
			<?php elseif ( $d ) : ?>
				<?php $t = $d['totals']; ?>
				<div class="ssai-tiles">
					<div class="ssai-tile"><span>کلیک (۲۸ روز)</span><strong><?php echo esc_html( $n( $t['now'][0] ) ); ?></strong><span class="description"><?php echo esc_html( 'قبل: ' . $n( $t['prev'][0] ) ); ?></span></div>
					<div class="ssai-tile"><span>نمایش (۲۸ روز)</span><strong><?php echo esc_html( $n( $t['now'][1] ) ); ?></strong><span class="description"><?php echo esc_html( 'قبل: ' . $n( $t['prev'][1] ) ); ?></span></div>
					<?php if ( $d['crawl'] ) : ?>
						<?php foreach ( array( 'InIndex', 'CrawlErrors' ) as $k ) : ?>
							<?php if ( isset( $d['crawl'][ $k ] ) ) : ?>
								<div class="ssai-tile <?php echo 'CrawlErrors' === $k && $d['crawl'][ $k ] ? 'ssai-tile-warning' : ''; ?>"><span><?php echo esc_html( self::crawl_labels()[ $k ] ); ?></span><strong><?php echo esc_html( $n( $d['crawl'][ $k ] ) ); ?></strong></div>
							<?php endif; ?>
						<?php endforeach; ?>
					<?php endif; ?>
				</div>
				<p class="description"><?php echo esc_html( 'دریافت: ' . wp_date( 'Y/m/d H:i', $d['time'] ) ); ?> — <a href="<?php echo esc_url( add_query_arg( array( 'page' => self::SLUG, 'refresh' => 1 ), admin_url( 'admin.php' ) ) ); ?>">دریافت دوباره</a> — بینگ آمار جستجوها و صفحه‌ها را هفتگی به‌روز می‌کند.</p>
				<div class="ssai-cards">
					<section class="ssai-card">
						<h2>جستجوهای برتر در بینگ</h2>
						<?php if ( ! $d['queries'] ) : ?><p class="description">داده‌ای نیست.</p><?php else : ?>
						<table class="widefat striped"><thead><tr><th>جستجو</th><th>کلیک</th><th>نمایش</th><th>جایگاه</th></tr></thead><tbody>
						<?php foreach ( array_slice( $d['queries'], 0, 25 ) as $r ) : ?>
							<tr><td><?php echo esc_html( $r['key'] ); ?></td><td><?php echo esc_html( $n( $r['clicks'] ) ); ?></td><td><?php echo esc_html( $n( $r['impr'] ) ); ?></td><td><?php echo esc_html( $n( $r['pos'], 1 ) ); ?></td></tr>
						<?php endforeach; ?>
						</tbody></table>
						<?php endif; ?>
					</section>
					<section class="ssai-card">
						<h2>صفحه‌های برتر در بینگ</h2>
						<?php if ( ! $d['pages'] ) : ?><p class="description">داده‌ای نیست.</p><?php else : ?>
						<table class="widefat striped"><thead><tr><th>صفحه</th><th>کلیک</th><th>نمایش</th></tr></thead><tbody>
						<?php foreach ( array_slice( $d['pages'], 0, 25 ) as $r ) : ?>
							<tr><td dir="ltr" style="text-align:left"><?php echo esc_html( rawurldecode( (string) wp_parse_url( $r['key'], PHP_URL_PATH ) ) ); ?></td><td><?php echo esc_html( $n( $r['clicks'] ) ); ?></td><td><?php echo esc_html( $n( $r['impr'] ) ); ?></td></tr>
						<?php endforeach; ?>
						</tbody></table>
						<?php endif; ?>
					</section>
				</div>
				<?php if ( $d['crawl'] ) : ?>
					<section class="ssai-card">
						<h2>آخرین آمار خزش بینگ <span class="description">(<?php echo esc_html( wp_date( 'Y/m/d', self::ts( $d['crawl']['Date'] ) ) ); ?>)</span></h2>
						<table class="widefat striped"><tbody>
						<?php foreach ( self::crawl_labels() as $k => $label ) : ?>
							<?php if ( isset( $d['crawl'][ $k ] ) ) : ?>
								<tr><th><?php echo esc_html( $label ); ?></th><td><?php echo esc_html( $n( $d['crawl'][ $k ] ) ); ?></td></tr>
							<?php endif; ?>
						<?php endforeach; ?>
						</tbody></table>
					</section>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}
}
