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
	const LINKS = 'ssai_bing_links';
	const CRON  = 'ssai_bing_daily';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 21 );
		add_action( 'admin_post_ssai_bing', array( __CLASS__, 'handle' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( self::CRON, array( __CLASS__, 'cron' ) );
	}

	public static function schedule() {
		if ( self::connected() && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 900, 'daily', self::CRON );
		}
	}

	/** Daily: backlinks snapshot + Bing clicks/impressions into the SEO history. */
	public static function cron() {
		if ( ! self::connected() ) {
			return;
		}
		self::links( true );
		$d = self::data( true );
		if ( ! is_wp_error( $d ) && class_exists( 'SSAI_History' ) ) {
			SSAI_History::install();
			foreach ( $d['days'] as $day => $v ) {
				SSAI_History::put( $day, array( 'bing_clicks' => (int) $v[0], 'bing_impr' => (int) $v[1] ) );
			}
		}
	}

	/** List part of a Bing answer, whether it is wrapped ({Links:[…]}) or not. */
	private static function rows_of( $d, $key ) {
		if ( is_array( $d ) && isset( $d[ $key ] ) && is_array( $d[ $key ] ) ) {
			return $d[ $key ];
		}
		return is_array( $d ) && isset( $d[0] ) ? $d : array();
	}

	private static function domain( $url ) {
		return preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) ) );
	}

	/**
	 * Inbound links known to Bing: total, linked pages, referring domains (sampled from the most
	 * linked pages), new / lost domains since the previous snapshot. Kept with a daily history.
	 *
	 * @return array|WP_Error
	 */
	public static function links( $force = false ) {
		$snap = get_option( self::LINKS );
		$snap = is_array( $snap ) ? $snap : array();
		if ( ! $force && ! empty( $snap['time'] ) && $snap['time'] > time() - DAY_IN_SECONDS ) {
			return $snap;
		}
		$site    = self::get()['site'];
		$targets = array();
		$total   = 0;
		for ( $page = 0; $page < 20; $page++ ) {
			$r = self::api( 'GetLinkCounts', array( 'siteUrl' => $site, 'page' => $page ) );
			if ( is_wp_error( $r ) ) {
				if ( 0 === $page ) {
					return $r;
				}
				break;
			}
			foreach ( self::rows_of( $r, 'Links' ) as $l ) {
				if ( ! empty( $l['Url'] ) ) {
					$targets[ $l['Url'] ] = (int) ( isset( $l['Count'] ) ? $l['Count'] : 0 );
					$total               += $targets[ $l['Url'] ];
				}
			}
			$pages = isset( $r['TotalPages'] ) ? (int) $r['TotalPages'] : 1;
			if ( $page + 1 >= $pages ) {
				break;
			}
		}
		arsort( $targets );
		// Referring domains: source pages of the most linked targets (first page of each).
		$domains = array();
		$self    = self::domain( home_url() );
		foreach ( array_slice( array_keys( $targets ), 0, 25 ) as $t ) {
			$r = self::api( 'GetUrlLinks', array( 'siteUrl' => $site, 'link' => $t, 'page' => 0 ) );
			if ( is_wp_error( $r ) ) {
				continue;
			}
			foreach ( self::rows_of( $r, 'Details' ) as $x ) {
				$dm = self::domain( isset( $x['Url'] ) ? $x['Url'] : '' );
				if ( '' === $dm || $dm === $self ) {
					continue;
				}
				if ( ! isset( $domains[ $dm ] ) ) {
					$domains[ $dm ] = array( 'n' => 0, 'anchor' => '', 'from' => '', 'to' => $t );
				}
				++$domains[ $dm ]['n'];
				if ( '' === $domains[ $dm ]['anchor'] && ! empty( $x['AnchorText'] ) ) {
					$domains[ $dm ]['anchor'] = sanitize_text_field( $x['AnchorText'] );
					$domains[ $dm ]['from']   = esc_url_raw( $x['Url'] );
				}
			}
		}
		uasort( $domains, function ( $a, $b ) { return $b['n'] - $a['n']; } );
		$old_domains = isset( $snap['domain_list'] ) ? (array) $snap['domain_list'] : array();
		$names       = array_keys( $domains );
		$hist        = isset( $snap['hist'] ) ? (array) $snap['hist'] : array();
		$today       = gmdate( 'Y-m-d' );
		$hist[ $today ] = array( $total, count( $targets ), count( $domains ) );
		ksort( $hist );
		$out = array(
			'time'        => time(),
			'total'       => $total,
			'targets'     => array_slice( $targets, 0, 100, true ),
			'target_n'    => count( $targets ),
			'domains'     => array_slice( $domains, 0, 200, true ),
			'domain_list' => $names,
			'new'         => $old_domains ? array_values( array_diff( $names, $old_domains ) ) : array(),
			'lost'        => $old_domains ? array_values( array_diff( $old_domains, $names ) ) : array(),
			'prev_time'   => isset( $snap['time'] ) ? $snap['time'] : 0,
			'hist'        => array_slice( $hist, -400, null, true ),
		);
		update_option( self::LINKS, $out, false );
		if ( class_exists( 'SSAI_History' ) ) {
			SSAI_History::install();
			SSAI_History::put( $today, array( 'bing_links' => $total, 'bing_rd' => count( $domains ) ) );
		}
		return $out;
	}

	/** Referring domains grew suddenly (more than 3× within ~30 days)? */
	public static function sudden_growth() {
		$s = get_option( self::LINKS );
		if ( ! is_array( $s ) || empty( $s['hist'] ) ) {
			return false;
		}
		$now  = end( $s['hist'] );
		$then = null;
		foreach ( $s['hist'] as $day => $v ) {
			if ( $day >= gmdate( 'Y-m-d', time() - 35 * DAY_IN_SECONDS ) ) {
				$then = $v;
				break;
			}
		}
		return $then && $then[2] >= 5 && $now[2] > 3 * $then[2];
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
		if ( ! empty( $_POST['links_refresh'] ) ) {
			$l   = self::links( true );
			$msg = is_wp_error( $l ) ? $l->get_error_message() : 'بک‌لینک‌های بینگ دریافت شد.';
			wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'msg' => rawurlencode( $msg ) ), admin_url( 'admin.php' ) ) . '#ssai-bing-links' );
			exit;
		}
		if ( ! empty( $_POST['disconnect'] ) ) {
			delete_option( self::OPT );
			delete_option( self::LINKS );
			wp_clear_scheduled_hook( self::CRON );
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
				<?php self::links_section(); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function links_section() {
		$l = self::links();
		$n = function ( $x ) { return number_format_i18n( $x ); };
		?>
		<section class="ssai-card" id="ssai-bing-links">
			<h2>بک‌لینک‌ها از دید بینگ</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:10px">
				<input type="hidden" name="action" value="ssai_bing"><input type="hidden" name="links_refresh" value="1"><?php wp_nonce_field( 'ssai_bing' ); ?>
				<button class="button">دریافت دوباره بک‌لینک‌ها</button>
				<span class="description">هر روز خودکار دریافت و در «تاریخچه سئو» ثبت می‌شود. دامنه‌های لینک‌دهنده از صفحه‌های پرلینک‌تر نمونه‌برداری می‌شوند، پس عدد آن کمتر از Ahrefs است؛ روندش مهم است.</span>
			</form>
			<?php if ( is_wp_error( $l ) ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $l->get_error_message() ); ?></p></div>
			<?php else : ?>
				<?php if ( self::sudden_growth() ) : ?>
					<p class="ssai-msg ssai-msg-error"><strong>رشد ناگهانی:</strong> تعداد دامنه‌های لینک‌دهنده در حدود یک ماه بیش از ۳ برابر شده است. اگر خودتان لینک‌سازی نکرده‌اید، فهرست دامنه‌های جدید را بررسی کنید؛ ممکن است لینک اسپم خودکار باشد.</p>
				<?php endif; ?>
				<div class="ssai-tiles">
					<div class="ssai-tile"><span class="ssai-tile-label">لینک‌های ورودی</span><strong><?php echo esc_html( $n( $l['total'] ) ); ?></strong></div>
					<div class="ssai-tile"><span class="ssai-tile-label">صفحه‌های لینک‌گرفته</span><strong><?php echo esc_html( $n( $l['target_n'] ) ); ?></strong></div>
					<div class="ssai-tile"><span class="ssai-tile-label">دامنه‌های لینک‌دهنده (نمونه)</span><strong><?php echo esc_html( $n( count( $l['domain_list'] ) ) ); ?></strong></div>
					<?php if ( $l['prev_time'] ) : ?>
						<div class="ssai-tile"><span class="ssai-tile-label">دامنه جدید / ازدست‌رفته</span><strong><?php echo esc_html( $n( count( $l['new'] ) ) . ' / ' . $n( count( $l['lost'] ) ) ); ?></strong><span class="description"><?php echo esc_html( 'از ' . wp_date( 'Y/m/d', $l['prev_time'] ) ); ?></span></div>
					<?php endif; ?>
				</div>
				<?php if ( $l['new'] || $l['lost'] ) : ?>
					<p><?php if ( $l['new'] ) : ?><strong>جدید:</strong> <span dir="ltr"><?php echo esc_html( implode( '، ', array_slice( $l['new'], 0, 30 ) ) ); ?></span><br><?php endif; ?>
					<?php if ( $l['lost'] ) : ?><strong>ازدست‌رفته:</strong> <span dir="ltr"><?php echo esc_html( implode( '، ', array_slice( $l['lost'], 0, 30 ) ) ); ?></span><?php endif; ?></p>
				<?php endif; ?>
				<div class="ssai-cards">
					<div>
						<h3>صفحه‌های با بیشترین لینک</h3>
						<table class="widefat striped"><thead><tr><th>صفحه</th><th>لینک</th></tr></thead><tbody>
						<?php foreach ( array_slice( $l['targets'], 0, 25, true ) as $u => $c ) : ?>
							<tr><td dir="ltr" style="text-align:left"><?php echo esc_html( rawurldecode( (string) wp_parse_url( $u, PHP_URL_PATH ) ) ); ?></td><td><?php echo esc_html( $n( $c ) ); ?></td></tr>
						<?php endforeach; ?>
						</tbody></table>
					</div>
					<div>
						<h3>دامنه‌های لینک‌دهنده</h3>
						<table class="widefat striped"><thead><tr><th>دامنه</th><th>لینک</th><th>نمونه انکر</th></tr></thead><tbody>
						<?php foreach ( array_slice( $l['domains'], 0, 40, true ) as $dm => $x ) : ?>
							<tr><td dir="ltr" style="text-align:left"><?php echo '' !== $x['from'] ? '<a href="' . esc_url( $x['from'] ) . '" target="_blank" rel="noopener nofollow">' . esc_html( $dm ) . '</a>' : esc_html( $dm ); ?></td><td><?php echo esc_html( $n( $x['n'] ) ); ?></td><td><?php echo esc_html( $x['anchor'] ); ?></td></tr>
						<?php endforeach; ?>
						</tbody></table>
					</div>
				</div>
				<p class="description"><?php echo esc_html( 'دریافت: ' . wp_date( 'Y/m/d H:i', $l['time'] ) ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}
}
