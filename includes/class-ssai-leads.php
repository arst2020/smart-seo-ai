<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Optional module: counts calls, WhatsApp, e-mail, booking clicks and form submissions per page
 * and per traffic source (Google, other search engines, AI assistants, social, other sites, direct).
 * No cookies, no IP address, no Google Analytics: one small beacon per action, stored in WordPress.
 */
class SSAI_Leads {

	const OPT  = 'ssai_leads';
	const SLUG = 'smart-seo-ai-leads';
	const DBV  = '1';
	const KEEP = 400; // Days of raw rows kept.

	public static function settings() {
		$o = get_option( self::OPT );
		return wp_parse_args(
			is_array( $o ) ? $o : array(),
			array(
				'on'        => 0,
				'tel'       => 1,
				'whatsapp'  => 1,
				'email'     => 1,
				'telegram'  => 0,
				'booking'   => '',  // URL parts or CSS selectors, one per line.
				'forms'     => 1,   // Contact Form 7, Elementor, WPForms, Gravity Forms success events.
				'form_css'  => '',  // Extra CSS selectors of forms counted on submit.
				'session'   => 0,   // Remember the visit's source while the tab is open (sessionStorage).
				'groups'    => '',  // Topic words for the keyword estimate, e.g. "ایمپلنت، لمینت".
			)
		);
	}

	public static function on() {
		return (bool) self::settings()['on'];
	}

	public static function types() {
		return array(
			'tel'      => 'تماس تلفنی',
			'whatsapp' => 'واتس‌اپ',
			'telegram' => 'تلگرام',
			'email'    => 'ایمیل',
			'booking'  => 'نوبت / رزرو',
			'form'     => 'فرم',
		);
	}

	public static function sources() {
		return array(
			'google' => 'جستجوی گوگل',
			'search' => 'موتورهای جستجوی دیگر',
			'ai'     => 'دستیارهای هوش مصنوعی',
			'social' => 'شبکه‌های اجتماعی',
			'ref'    => 'سایت‌های دیگر',
			'direct' => 'مستقیم / نامشخص',
			'paid'   => 'تبلیغات (gclid/utm)',
		);
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'ssai_leads';
	}

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		if ( ! self::on() ) {
			return;
		}
		add_action( 'admin_init', array( __CLASS__, 'install' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 48 );
		add_action( 'admin_post_ssai_leads_groups', array( __CLASS__, 'save_groups' ) );
		add_action( 'ssai_history_daily', array( __CLASS__, 'daily' ), 5 );
	}

	public static function install() {
		if ( self::DBV === get_option( 'ssai_leads_db' ) ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta(
			"CREATE TABLE $t (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				time int(10) unsigned NOT NULL,
				day date NOT NULL,
				type varchar(16) NOT NULL,
				source varchar(16) NOT NULL,
				post_id bigint(20) unsigned NOT NULL DEFAULT 0,
				path varchar(255) NOT NULL DEFAULT '',
				target varchar(190) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY day (day),
				KEY post_id (post_id)
			) " . $wpdb->get_charset_collate() . ';'
		);
		update_option( 'ssai_leads_db', self::DBV, true );
	}

	/* ------------------------------------------------------------ Front end */

	public static function enqueue() {
		if ( is_admin() || ( is_user_logged_in() && current_user_can( 'edit_posts' ) ) ) {
			return; // Do not count the site's own staff.
		}
		$s = self::settings();
		wp_enqueue_script( 'ssai-leads', SSAI_URL . 'assets/leads.js', array(), SSAI_VERSION, true );
		$booking = array_values( array_filter( array_map( 'trim', preg_split( '/\r?\n/', (string) $s['booking'] ) ) ) );
		wp_localize_script(
			'ssai-leads',
			'SSAI_LEADS',
			array(
				'url'      => esc_url_raw( rest_url( SSAI_API::NS . '/lead' ) ),
				'post'     => is_singular() ? (int) get_queried_object_id() : 0,
				'tel'      => (int) $s['tel'],
				'whatsapp' => (int) $s['whatsapp'],
				'telegram' => (int) $s['telegram'],
				'email'    => (int) $s['email'],
				'forms'    => (int) $s['forms'],
				'formCss'  => (string) $s['form_css'],
				'booking'  => $booking,
				'session'  => (int) $s['session'],
			)
		);
	}

	/* ------------------------------------------------------------ Collecting */

	public static function routes() {
		register_rest_route(
			SSAI_API::NS,
			'/lead',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'collect' ),
				'permission_callback' => '__return_true', // Public beacon; validated and rate-limited below.
			)
		);
	}

	/** Where a visit came from, from the referrer and the landing URL. */
	public static function classify( $ref, $landing = '' ) {
		$q = (string) wp_parse_url( (string) $landing, PHP_URL_QUERY );
		parse_str( $q, $args );
		if ( ! empty( $args['gclid'] ) || ! empty( $args['gbraid'] ) || ! empty( $args['wbraid'] ) || ! empty( $args['msclkid'] ) || ( isset( $args['utm_medium'] ) && preg_match( '/cpc|ppc|paid/i', (string) $args['utm_medium'] ) ) ) {
			return 'paid';
		}
		$host = strtolower( (string) wp_parse_url( (string) $ref, PHP_URL_HOST ) );
		$host = preg_replace( '/^(www|m|l|lm)\./', '', $host );
		if ( '' === $host ) {
			return 'direct';
		}
		if ( $host === preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) ) {
			return 'direct'; // Internal navigation with no remembered source.
		}
		if ( preg_match( '/(^|\.)google\.[a-z.]+$/', $host ) && false === strpos( $host, 'mail.' ) ) {
			return 'google';
		}
		if ( preg_match( '/(^|\.)(chatgpt\.com|openai\.com|perplexity\.ai|gemini\.google\.com|copilot\.microsoft\.com|claude\.ai|you\.com|poe\.com|deepseek\.com)$/', $host ) ) {
			return 'ai';
		}
		if ( preg_match( '/(^|\.)(bing\.com|duckduckgo\.com|yandex\.[a-z.]+|yahoo\.com|ecosia\.org|baidu\.com|naver\.com|seznam\.cz|qwant\.com|brave\.com)$/', $host ) ) {
			return 'search';
		}
		if ( preg_match( '/(^|\.)(facebook\.com|instagram\.com|t\.co|twitter\.com|x\.com|linkedin\.com|t\.me|telegram\.org|youtube\.com|pinterest\.[a-z.]+|tiktok\.com|reddit\.com|aparat\.com|virgool\.io)$/', $host ) ) {
			return 'social';
		}
		return 'ref';
	}

	public static function collect( WP_REST_Request $req ) {
		$d    = json_decode( (string) $req->get_body(), true );
		$d    = is_array( $d ) ? $d : $req->get_params();
		$type = isset( $d['type'] ) ? sanitize_key( $d['type'] ) : '';
		if ( ! isset( self::types()[ $type ] ) || ! self::on() ) {
			return new WP_REST_Response( array( 'ok' => false ), 400 );
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( '' === $ua || preg_match( '/bot|crawl|spider|slurp|headless|lighthouse|pingdom|monitor/i', $ua ) ) {
			return new WP_REST_Response( array( 'ok' => true ), 202 );
		}
		// Rate limit per visitor without storing the address: a short-lived salted hash.
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$key = 'ssai_lrl_' . substr( hash_hmac( 'sha256', $ip . gmdate( 'YmdH' ), wp_salt( 'nonce' ) ), 0, 24 );
		$n   = (int) get_transient( $key );
		if ( $n >= 20 ) {
			return new WP_REST_Response( array( 'ok' => false ), 429 );
		}
		set_transient( $key, $n + 1, HOUR_IN_SECONDS );

		$page = isset( $d['page'] ) ? esc_url_raw( (string) $d['page'] ) : '';
		$home = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
		if ( preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $page, PHP_URL_HOST ) ) ) !== $home ) {
			return new WP_REST_Response( array( 'ok' => false ), 400 );
		}
		$post = isset( $d['post'] ) ? absint( $d['post'] ) : 0;
		if ( $post && 'publish' !== get_post_status( $post ) ) {
			$post = 0;
		}
		$target = isset( $d['target'] ) ? (string) $d['target'] : '';
		if ( 'tel' === $type ) {
			$target = preg_replace( '/[^0-9+]/', '', $target );
		} elseif ( 'email' === $type ) {
			$target = sanitize_email( $target );
		} else {
			$target = esc_url_raw( $target );
		}
		$src = self::classify( isset( $d['ref'] ) ? (string) $d['ref'] : '', isset( $d['landing'] ) ? (string) $d['landing'] : $page );
		self::install();
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB
			self::table(),
			array(
				'time'    => time(),
				'day'     => wp_date( 'Y-m-d' ),
				'type'    => $type,
				'source'  => $src,
				'post_id' => $post,
				'path'    => mb_substr( rawurldecode( (string) wp_parse_url( $page, PHP_URL_PATH ) ), 0, 250 ),
				'target'  => mb_substr( $target, 0, 190 ),
			),
			array( '%d', '%s', '%s', '%s', '%d', '%s', '%s' )
		);
		return new WP_REST_Response( array( 'ok' => true ), 201 );
	}

	/* ------------------------------------------------------------ Daily */

	/** Daily totals into the SEO history; old raw rows removed. */
	public static function daily() {
		global $wpdb;
		self::install();
		$t = self::table();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT day, COUNT(*) AS n, SUM(source = 'google') AS g FROM $t WHERE day >= %s GROUP BY day", gmdate( 'Y-m-d', time() - 3 * DAY_IN_SECONDS ) ) ) as $r ) { // phpcs:ignore WordPress.DB
			if ( class_exists( 'SSAI_History' ) ) {
				SSAI_History::put( $r->day, array( 'leads' => (int) $r->n, 'leads_google' => (int) $r->g ) );
			}
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM $t WHERE day < %s", gmdate( 'Y-m-d', time() - self::KEEP * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
	}

	/** Totals for the dashboard / reports. */
	public static function totals( $days ) {
		global $wpdb;
		if ( ! self::on() || self::DBV !== get_option( 'ssai_leads_db' ) ) {
			return null;
		}
		$t    = self::table();
		$from = wp_date( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS );
		$prev = wp_date( 'Y-m-d', time() - ( 2 * $days - 1 ) * DAY_IN_SECONDS );
		$now  = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, SUM(source = 'google') AS g FROM $t WHERE day >= %s", $from ) ); // phpcs:ignore WordPress.DB
		$bef  = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, SUM(source = 'google') AS g FROM $t WHERE day >= %s AND day < %s", $prev, $from ) ); // phpcs:ignore WordPress.DB
		return array(
			'n'      => (int) $now->n,
			'g'      => (int) $now->g,
			'prev_n' => (int) $bef->n,
			'prev_g' => (int) $bef->g,
		);
	}

	/* ------------------------------------------------------------ Keyword estimate */

	private static function path_key( $url_or_path ) {
		$p = (string) wp_parse_url( (string) $url_or_path, PHP_URL_PATH );
		$p = '' === $p ? '/' : rawurldecode( $p );
		return '/' . trim( mb_strtolower( $p ), '/' );
	}

	/**
	 * Search Console clicks per page and query for a period: path => [ query => clicks ].
	 * From the connection (API or relay); otherwise from the per-page imported exports.
	 *
	 * @return array{0: array, 1: string} [ data, source label ]
	 */
	public static function gsc_queries( $from, $to ) {
		$key = 'ssai_leads_q_' . md5( $from . $to );
		$c   = get_transient( $key );
		if ( is_array( $c ) ) {
			return $c;
		}
		$out = array();
		$src = '';
		if ( SSAI_GSC::connected() ) {
			$end = min( $to, gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ) );
			for ( $row = 0; $row < 75000; $row += 25000 ) {
				$r = SSAI_GSC::query( array( 'startDate' => $from, 'endDate' => max( $from, $end ), 'dimensions' => array( 'page', 'query' ), 'rowLimit' => 25000, 'startRow' => $row ) );
				if ( is_wp_error( $r ) ) {
					break;
				}
				$rows = isset( $r['rows'] ) ? $r['rows'] : array();
				foreach ( $rows as $x ) {
					if ( (int) $x['clicks'] > 0 ) {
						$p                 = self::path_key( $x['keys'][0] );
						$q                 = SSAI_Rank::norm( $x['keys'][1] );
						$out[ $p ][ $q ] = ( isset( $out[ $p ][ $q ] ) ? $out[ $p ][ $q ] : 0 ) + (int) $x['clicks'];
					}
				}
				if ( count( $rows ) < 25000 ) {
					break;
				}
			}
			$src = 'سرچ کنسول (' . $from . ' تا ' . $end . ')';
		}
		if ( ! $out ) {
			global $wpdb;
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", SSAI_GSC_Import::POSTMETA ) ); // phpcs:ignore WordPress.DB
			foreach ( (array) $rows as $r ) {
				$d = maybe_unserialize( $r->meta_value );
				if ( ! is_array( $d ) || empty( $d['queries'] ) ) {
					continue;
				}
				$p = self::path_key( get_permalink( (int) $r->post_id ) );
				foreach ( $d['queries'] as $q ) {
					if ( ! empty( $q['clicks'] ) && isset( $q['key'] ) ) {
						$k                 = SSAI_Rank::norm( $q['key'] );
						$out[ $p ][ $k ] = ( isset( $out[ $p ][ $k ] ) ? $out[ $p ][ $k ] : 0 ) + (int) $q['clicks'];
					}
				}
			}
			if ( $out ) {
				$src = 'خروجی‌های واردشده سرچ کنسول برای صفحه‌ها (بازه همان خروجی‌ها)';
			}
		}
		$res = array( $out, $src );
		set_transient( $key, $res, 12 * HOUR_IN_SECONDS );
		return $res;
	}

	/**
	 * Leads from Google split over each page's Search Console queries by their share of clicks.
	 *
	 * @param array $pages rows with path, post_id, g (leads from Google).
	 * @return array [ 'by_page' => path => [ query => est ], 'by_query' => query => est, 'nodata' => leads without data, 'src' => label ]
	 */
	public static function estimate( $pages, $from, $to ) {
		list( $gsc, $src ) = self::gsc_queries( $from, $to );
		$by_page  = array();
		$by_query = array();
		$nodata   = 0;
		foreach ( $pages as $r ) {
			$g = (int) $r->g;
			if ( ! $g ) {
				continue;
			}
			$p = self::path_key( $r->post_id ? get_permalink( (int) $r->post_id ) : $r->path );
			if ( empty( $gsc[ $p ] ) || array_sum( $gsc[ $p ] ) < 5 ) {
				$nodata += $g;
				continue;
			}
			$tot = array_sum( $gsc[ $p ] );
			arsort( $gsc[ $p ] );
			foreach ( $gsc[ $p ] as $q => $clk ) {
				$e                        = $g * $clk / $tot;
				$by_page[ $p ][ $q ]      = $e;
				$by_query[ $q ]           = ( isset( $by_query[ $q ] ) ? $by_query[ $q ] : 0 ) + $e;
			}
		}
		arsort( $by_query );
		return array( 'by_page' => $by_page, 'by_query' => $by_query, 'nodata' => $nodata, 'src' => $src );
	}

	/** Estimated leads per topic word (first matching word wins). */
	public static function by_group( $by_query, $groups ) {
		$words = array_values( array_filter( array_map( array( 'SSAI_Rank', 'norm' ), preg_split( '/[\r\n,،]+/u', (string) $groups ) ) ) );
		$out   = array_fill_keys( $words, 0.0 );
		$other = 0.0;
		foreach ( $by_query as $q => $e ) {
			$hit = false;
			foreach ( $words as $w ) {
				if ( false !== mb_strpos( $q, $w ) ) {
					$out[ $w ] += $e;
					$hit        = true;
					break;
				}
			}
			if ( ! $hit ) {
				$other += $e;
			}
		}
		arsort( $out );
		return array( $out, $other );
	}

	public static function save_groups() {
		check_admin_referer( 'ssai_leads_groups' );
		if ( ! current_user_can( 'ssai_reports' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		$s           = self::settings();
		$s['groups'] = isset( $_POST['groups'] ) ? sanitize_textarea_field( wp_unslash( $_POST['groups'] ) ) : '';
		update_option( self::OPT, $s, false );
		$range = isset( $_POST['range'] ) ? absint( $_POST['range'] ) : 30;
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'range' => $range ), admin_url( 'admin.php' ) ) . '#ssai-leads-kw' );
		exit;
	}

	/* ------------------------------------------------------------ Report */

	public static function menu() {
		add_submenu_page( 'smart-seo-ai', 'تماس و نوبت از سایت', 'تماس و نوبت', 'ssai_reports', self::SLUG, array( __CLASS__, 'page' ) );
	}

	public static function page() {
		if ( ! current_user_can( 'ssai_reports' ) ) {
			return;
		}
		self::install();
		global $wpdb;
		$t     = self::table();
		$range = isset( $_GET['range'] ) ? absint( $_GET['range'] ) : 30; // phpcs:ignore WordPress.Security.NonceVerification
		$range = in_array( $range, array( 7, 30, 90, 365 ), true ) ? $range : 30;
		$from  = wp_date( 'Y-m-d', time() - ( $range - 1 ) * DAY_IN_SECONDS );
		$base  = admin_url( 'admin.php?page=' . self::SLUG );
		$n     = function ( $x ) { return number_format_i18n( (int) $x ); };
		$tot   = self::totals( $range );
		$types = $wpdb->get_results( $wpdb->prepare( "SELECT type, COUNT(*) AS n, SUM(source = 'google') AS g FROM $t WHERE day >= %s GROUP BY type ORDER BY n DESC", $from ) ); // phpcs:ignore WordPress.DB
		$srcs  = $wpdb->get_results( $wpdb->prepare( "SELECT source, COUNT(*) AS n FROM $t WHERE day >= %s GROUP BY source ORDER BY n DESC", $from ) ); // phpcs:ignore WordPress.DB
		$pages = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, path, COUNT(*) AS n, SUM(source = 'google') AS g, SUM(type = 'tel') AS tel, SUM(type = 'whatsapp') AS wa, SUM(type IN ('booking','form')) AS bk FROM $t WHERE day >= %s GROUP BY post_id, path ORDER BY n DESC LIMIT 50", $from ) ); // phpcs:ignore WordPress.DB
		$daily = $wpdb->get_results( $wpdb->prepare( "SELECT day, COUNT(*) AS n, SUM(source = 'google') AS g FROM $t WHERE day >= %s GROUP BY day ORDER BY day ASC", $from ) ); // phpcs:ignore WordPress.DB
		$tl    = self::types();
		$sl    = self::sources();
		$est   = $tot['g'] ? self::estimate( $pages, $from, wp_date( 'Y-m-d' ) ) : null;
		$fmt1  = function ( $x ) { return $x >= 10 ? number_format_i18n( round( $x ) ) : number_format_i18n( $x, 1 ); };
		?>
		<div class="wrap ssai" dir="rtl">
			<h1>تماس و نوبت از سایت</h1>
			<p class="description">هر کلیک روی تلفن، واتس‌اپ، ایمیل و دکمه نوبت، و هر فرم ارسال‌شده شمرده می‌شود؛ همراه با صفحه‌ای که در آن بوده و این‌که بازدیدکننده از کجا آمده. بدون کوکی و بدون ذخیره IP. بازدید مدیران و نویسندگان سایت و ربات‌ها شمرده نمی‌شود. «کلیک روی تلفن» یعنی قصد تماس، نه لزوماً تماس برقرارشده.
				<?php if ( current_user_can( 'ssai_settings' ) ) : ?><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . SSAI_More::SLUG . '&tab=modules' ) ); ?>">تنظیمات</a><?php endif; ?></p>
			<p>
				<?php foreach ( array( 7 => '۷ روز', 30 => '۳۰ روز', 90 => '۹۰ روز', 365 => '۱ سال' ) as $d => $l ) : ?>
					<a class="button<?php echo $range === $d ? ' button-primary' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'range', $d, $base ) ); ?>"><?php echo esc_html( $l ); ?></a>
				<?php endforeach; ?>
			</p>
			<div class="ssai-tiles" style="margin-bottom:16px">
				<div class="ssai-tile"><span class="ssai-tile-label">همه تماس‌ها و نوبت‌ها</span><strong><?php echo esc_html( $n( $tot['n'] ) ); ?></strong><span class="description"><?php echo esc_html( 'دوره قبل: ' . $n( $tot['prev_n'] ) ); ?></span></div>
				<div class="ssai-tile ssai-tile-good"><span class="ssai-tile-label">از جستجوی گوگل</span><strong><?php echo esc_html( $n( $tot['g'] ) ); ?></strong><span class="description"><?php echo esc_html( 'دوره قبل: ' . $n( $tot['prev_g'] ) ); ?></span></div>
				<?php foreach ( $types as $r ) : ?>
					<div class="ssai-tile"><span class="ssai-tile-label"><?php echo esc_html( isset( $tl[ $r->type ] ) ? $tl[ $r->type ] : $r->type ); ?></span><strong><?php echo esc_html( $n( $r->n ) ); ?></strong><span class="description"><?php echo esc_html( 'از گوگل: ' . $n( $r->g ) ); ?></span></div>
				<?php endforeach; ?>
			</div>
			<?php if ( ! $tot['n'] ) : ?>
				<div class="ssai-card"><p>در این بازه چیزی ثبت نشده است. اگر بخش تازه روشن شده، از این به بعد شمرده می‌شود. برای آزمایش، از یک مرورگر دیگر (بدون ورود به وردپرس) روی شماره تلفن سایت کلیک کنید.</p></div>
			<?php else : ?>
				<div class="ssai-dash-cols">
					<?php if ( count( $daily ) > 1 ) : ?>
						<section class="ssai-card"><h2>روزانه</h2>
							<?php
							$pts = array();
							$gp  = array();
							foreach ( $daily as $r ) {
								$pts[] = array( $r->day, (int) $r->n );
								$gp[]  = array( $r->day, (int) $r->g );
							}
							echo SSAI_Report::chart( $pts, 'همه', '#6366f1' ) . SSAI_Report::chart( $gp, 'از گوگل', '#16a34a' ); // phpcs:ignore WordPress.Security.EscapeOutput
							?>
						</section>
					<?php endif; ?>
					<section class="ssai-card"><h2>از کجا آمده‌اند</h2>
						<table class="widefat striped"><tbody>
						<?php foreach ( $srcs as $r ) : ?>
							<tr><td><?php echo esc_html( isset( $sl[ $r->source ] ) ? $sl[ $r->source ] : $r->source ); ?></td><td><?php echo esc_html( $n( $r->n ) ); ?></td><td><?php echo esc_html( $tot['n'] ? round( $r->n / $tot['n'] * 100 ) . '٪' : '' ); ?></td></tr>
						<?php endforeach; ?>
						</tbody></table>
						<?php if ( ! self::settings()['session'] ) : ?><p class="description">منبع از صفحه‌ای خوانده می‌شود که کلیک در آن بوده؛ اگر بازدیدکننده بعد از ورود از گوگل چند صفحه جابه‌جا شده باشد، «مستقیم» حساب می‌شود. برای دقت بیشتر «به خاطر سپردن منبع بازدید» را در تنظیمات روشن کنید.</p><?php endif; ?>
					</section>
				</div>
				<section class="ssai-card"><h2>صفحه‌هایی که تماس و نوبت آورده‌اند</h2>
					<table class="widefat striped"><thead><tr><th>صفحه</th><th>همه</th><th>از گوگل</th><th>تلفن</th><th>واتس‌اپ</th><th>نوبت و فرم</th><th>کلمه‌های تخمینی (تماس از گوگل)</th></tr></thead><tbody>
					<?php foreach ( $pages as $r ) : ?>
						<tr>
							<td><?php echo $r->post_id ? '<a href="' . esc_url( SSAI_Report::url( (int) $r->post_id ) ) . '">' . esc_html( get_the_title( (int) $r->post_id ) ) . '</a>' : '<span dir="ltr">' . esc_html( $r->path ) . '</span>'; ?></td>
							<td><strong><?php echo esc_html( $n( $r->n ) ); ?></strong></td><td><?php echo esc_html( $n( $r->g ) ); ?></td><td><?php echo esc_html( $n( $r->tel ) ); ?></td><td><?php echo esc_html( $n( $r->wa ) ); ?></td><td><?php echo esc_html( $n( $r->bk ) ); ?></td>
							<td>
							<?php
							$pk = self::path_key( $r->post_id ? get_permalink( (int) $r->post_id ) : $r->path );
							if ( (int) $r->g && $est && ! empty( $est['by_page'][ $pk ] ) ) {
								$bits = array();
								$rest = 0;
								$i    = 0;
								foreach ( $est['by_page'][ $pk ] as $q => $e ) {
									if ( $i++ < 3 && $e >= 0.3 ) {
										$bits[] = esc_html( '«' . $q . '» ' . $fmt1( $e ) );
									} else {
										$rest += $e;
									}
								}
								echo implode( '<br>', $bits ) . ( $rest >= 0.3 ? '<br><span class="description">' . esc_html( 'سایر: ' . $fmt1( $rest ) ) . '</span>' : '' ); // phpcs:ignore WordPress.Security.EscapeOutput
							} elseif ( (int) $r->g ) {
								echo '<span class="description">داده کافی سرچ کنسول نیست</span>';
							}
							?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody></table>
				</section>
				<?php if ( $est ) : ?>
					<section class="ssai-card" id="ssai-leads-kw"><h2>تماس تخمینی به تفکیک کلمه کلیدی</h2>
						<p class="description">گوگل کلمه جستجوشده را به سایت نمی‌فرستد، پس این عددها <strong>تخمین</strong>اند: تماس‌هایی که از گوگل به هر صفحه رسیده، به نسبت کلیک هر کلمه در سرچ کنسول برای همان صفحه تقسیم شده‌اند. فرض شده هر کلمه به یک اندازه به تماس می‌رسد (در واقع «قیمت…» معمولاً بیشتر از «… چیست» تماس می‌آورد). برای صفحه‌های تک‌موضوعی دقیق‌تر است تا صفحه اصلی و «ارتباط با ما».
							<?php echo '' !== $est['src'] ? esc_html( ' منبع: ' . $est['src'] . '.' ) : ''; ?></p>
						<?php if ( '' === $est['src'] ) : ?>
							<div class="notice notice-warning inline"><p>داده سرچ کنسولِ به تفکیک صفحه در دسترس نیست. سرچ کنسول را وصل کنید (مستقیم یا با سرور واسط)، یا برای صفحه‌های مهم خروجی سرچ کنسولِ فیلترشده روی همان صفحه را در گزارش صفحه وارد کنید.</p></div>
						<?php else : ?>
							<?php
							$grp_txt = (string) self::settings()['groups'];
							if ( '' !== trim( $grp_txt ) ) :
								list( $grp, $other ) = self::by_group( $est['by_query'], $grp_txt );
								$sum = array_sum( $grp ) + $other;
								?>
								<h3>به تفکیک موضوع</h3>
								<table class="widefat striped" style="max-width:640px"><thead><tr><th>موضوع (جستجوهای شامل این کلمه)</th><th>تماس تخمینی از گوگل</th><th>سهم</th></tr></thead><tbody>
								<?php foreach ( $grp as $w => $e ) : ?>
									<tr><td><strong><?php echo esc_html( $w ); ?></strong></td><td><?php echo esc_html( $fmt1( $e ) ); ?></td><td><?php echo esc_html( $sum ? round( $e / $sum * 100 ) . '٪' : '' ); ?></td></tr>
								<?php endforeach; ?>
								<tr><td>سایر جستجوها</td><td><?php echo esc_html( $fmt1( $other ) ); ?></td><td><?php echo esc_html( $sum ? round( $other / $sum * 100 ) . '٪' : '' ); ?></td></tr>
								</tbody></table>
							<?php endif; ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:12px 0">
								<input type="hidden" name="action" value="ssai_leads_groups"><input type="hidden" name="range" value="<?php echo esc_attr( $range ); ?>"><?php wp_nonce_field( 'ssai_leads_groups' ); ?>
								<label>موضوع‌ها برای جمع‌بندی (با ویرگول یا خط جدید؛ هر جستجو به اولین موضوعی که در آن آمده تعلق می‌گیرد):<br>
								<input type="text" name="groups" class="large-text" value="<?php echo esc_attr( $grp_txt ); ?>" placeholder="ایمپلنت، لمینت، کامپوزیت، بلیچینگ، عصب‌کشی"></label>
								<button class="button">ذخیره و محاسبه</button>
							</form>
							<h3>به تفکیک جستجو</h3>
							<table class="widefat striped" style="max-width:640px"><thead><tr><th>جستجو در گوگل</th><th>تماس تخمینی</th></tr></thead><tbody>
							<?php foreach ( array_slice( $est['by_query'], 0, 30, true ) as $q => $e ) : ?>
								<?php if ( $e >= 0.2 ) : ?><tr><td><?php echo esc_html( $q ); ?></td><td><?php echo esc_html( $fmt1( $e ) ); ?></td></tr><?php endif; ?>
							<?php endforeach; ?>
							</tbody></table>
							<?php if ( $est['nodata'] ) : ?><p class="description"><?php echo esc_html( number_format_i18n( $est['nodata'] ) . ' تماس از گوگل در صفحه‌هایی بوده که در این بازه کلیک کافی در سرچ کنسول نداشته‌اند (یا داده‌شان نیامده) و در این جدول نیستند.' ); ?></p><?php endif; ?>
						<?php endif; ?>
					</section>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}
}
