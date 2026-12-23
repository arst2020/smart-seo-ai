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
					<table class="widefat striped"><thead><tr><th>صفحه</th><th>همه</th><th>از گوگل</th><th>تلفن</th><th>واتس‌اپ</th><th>نوبت و فرم</th></tr></thead><tbody>
					<?php foreach ( $pages as $r ) : ?>
						<tr>
							<td><?php echo $r->post_id ? '<a href="' . esc_url( SSAI_Report::url( (int) $r->post_id ) ) . '">' . esc_html( get_the_title( (int) $r->post_id ) ) . '</a>' : '<span dir="ltr">' . esc_html( $r->path ) . '</span>'; ?></td>
							<td><strong><?php echo esc_html( $n( $r->n ) ); ?></strong></td><td><?php echo esc_html( $n( $r->g ) ); ?></td><td><?php echo esc_html( $n( $r->tel ) ); ?></td><td><?php echo esc_html( $n( $r->wa ) ); ?></td><td><?php echo esc_html( $n( $r->bk ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody></table>
				</section>
			<?php endif; ?>
		</div>
		<?php
	}
}
