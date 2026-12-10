<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Weekly SEO report by email and/or Telegram: clicks and impressions of the last 7 days against the
 * 7 days before, pages that gained / lost the most, pages that disappeared from search, new 404s,
 * changes approved this week and the latest site-audit numbers.
 */
class SSAI_Weekly {

	const OPT  = 'ssai_weekly';
	const HOOK = 'ssai_weekly_report';
	const LAST = 'ssai_weekly_last';

	public static function settings() {
		$o = get_option( self::OPT );
		return wp_parse_args(
			is_array( $o ) ? $o : array(),
			array(
				'on'       => 0,
				'email'    => 1,
				'emails'   => '',
				'tg'       => 0,
				'tg_token' => '',
				'tg_chat'  => '',
				'ai'       => 1, // Add the AI analysis (summary + top actions).
				'day'      => 6, // 0 = Sunday … 6 = Saturday.
				'hour'     => 9,
			)
		);
	}

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'cron' ) );
		add_action( 'update_option_' . self::OPT, array( __CLASS__, 'reschedule' ) );
		add_action( 'add_option_' . self::OPT, array( __CLASS__, 'reschedule' ) );
	}

	/** Next run at the chosen weekday and hour (site time), weekly. */
	public static function reschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		$s = self::settings();
		if ( ! $s['on'] ) {
			return;
		}
		$tz   = wp_timezone();
		$next = new DateTime( 'now', $tz );
		$next->setTime( (int) $s['hour'], 0 );
		$add = ( (int) $s['day'] - (int) $next->format( 'w' ) + 7 ) % 7;
		if ( 0 === $add && $next->getTimestamp() <= time() ) {
			$add = 7;
		}
		$next->modify( '+' . $add . ' days' );
		wp_schedule_event( $next->getTimestamp(), 'weekly', self::HOOK );
	}

	public static function cron() {
		self::send( false );
	}

	/* ------------------------------------------------------------ Data */

	private static function totals( $days, $offset ) {
		$end = time() - ( 3 + $offset ) * DAY_IN_SECONDS;
		$r   = SSAI_GSC::query(
			array(
				'startDate'  => gmdate( 'Y-m-d', $end - ( $days - 1 ) * DAY_IN_SECONDS ),
				'endDate'    => gmdate( 'Y-m-d', $end ),
				'dimensions' => array( 'page' ),
				'rowLimit'   => 5000,
			)
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$pages = array();
		$t     = array( 'clicks' => 0, 'impr' => 0, 'pos' => 0.0 );
		foreach ( isset( $r['rows'] ) ? $r['rows'] : array() as $row ) {
			$pages[ $row['keys'][0] ] = array( (int) $row['clicks'], (int) $row['impressions'] );
			$t['clicks']             += (int) $row['clicks'];
			$t['impr']               += (int) $row['impressions'];
			$t['pos']                += (float) $row['position'] * (int) $row['impressions'];
		}
		$t['pos'] = $t['impr'] ? $t['pos'] / $t['impr'] : 0;
		return array( 'totals' => $t, 'pages' => $pages );
	}

	/** Everything the report says, as plain data. */
	public static function collect() {
		$d = array( 'site' => get_bloginfo( 'name' ), 'url' => home_url( '/' ), 'gsc' => null, 'up' => array(), 'down' => array(), 'gone' => array() );
		if ( SSAI_GSC::connected() ) {
			$now  = self::totals( 7, 0 );
			$prev = is_wp_error( $now ) ? $now : self::totals( 7, 7 );
			if ( ! is_wp_error( $prev ) ) {
				$d['gsc'] = array( 'now' => $now['totals'], 'prev' => $prev['totals'] );
				$diff     = array();
				foreach ( $now['pages'] + $prev['pages'] as $u => $x ) {
					$a          = isset( $prev['pages'][ $u ] ) ? $prev['pages'][ $u ] : array( 0, 0 );
					$b          = isset( $now['pages'][ $u ] ) ? $now['pages'][ $u ] : array( 0, 0 );
					$diff[ $u ] = array( $b[0] - $a[0], $a[0], $b[0] );
					if ( $a[1] >= 50 && 0 === $b[1] ) {
						$d['gone'][] = $u;
					}
				}
				uasort( $diff, function ( $x, $y ) { return $y[0] - $x[0]; } );
				$d['up']   = array_slice( array_filter( $diff, function ( $x ) { return $x[0] > 0; } ), 0, 3, true );
				$d['down'] = array_slice( array_reverse( array_filter( $diff, function ( $x ) { return $x[0] < 0; } ), true ), 0, 3, true );
			}
		}
		global $wpdb;
		$since    = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		$log      = $wpdb->prefix . 'ssai_404';
		$d['404'] = array();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $log ) ) === $log ) { // phpcs:ignore WordPress.DB
			$d['404'] = (array) $wpdb->get_results( $wpdb->prepare( "SELECT uri, hits FROM $log WHERE first_seen >= %s ORDER BY hits DESC LIMIT 5", $since ) ); // phpcs:ignore WordPress.DB
		}
		$d['changes'] = 0;
		if ( class_exists( 'SSAI_Impact' ) ) {
			foreach ( SSAI_Impact::changes( 500 ) as $c ) {
				$d['changes'] += $c['time'] >= time() - 7 * DAY_IN_SECONDS ? 1 : 0;
			}
		}
		$d['gsc_source']   = $d['gsc'] && class_exists( 'SSAI_GSC_Relay' ) && SSAI_GSC_Relay::configured() ? SSAI_GSC_Relay::source_label() : '';
		$d['gsc_problems'] = class_exists( 'SSAI_GSC_Relay' ) ? SSAI_GSC_Relay::problems() : array();
		$d['bing'] = null;
		if ( class_exists( 'SSAI_Bing' ) && SSAI_Bing::connected() ) {
			$b = SSAI_Bing::data();
			if ( ! is_wp_error( $b ) ) {
				$d['bing'] = $b['totals'];
			}
		}
		$d['insight'] = null;
		if ( self::settings()['ai'] && class_exists( 'SSAI_Insight' ) && SSAI_Settings::chain() ) {
			$ins          = SSAI_Insight::generate( 7 );
			$d['insight'] = is_wp_error( $ins ) ? array( 'تحلیل هوش مصنوعی ساخته نشد: ' . $ins->get_error_message() ) : SSAI_Insight::brief( $ins, 3 );
		}
		$a          = SSAI_Site::cached_audit();
		$d['audit'] = $a ? array( 'score' => $a['avg_score'], 'errors' => $a['with_err'], 'orphans' => count( $a['orphans'] ), 'broken' => count( $a['broken'] ), 'time' => $a['time'] ) : null;
		return $d;
	}

	/* ------------------------------------------------------------ Format */

	private static function pct( $a, $b ) {
		return $a ? sprintf( '%+.0f٪', ( $b - $a ) / $a * 100 ) : '—';
	}

	private static function path( $u ) {
		$p = rawurldecode( (string) wp_parse_url( $u, PHP_URL_PATH ) );
		return '' === $p ? '/' : $p;
	}

	/** Lines of the report (shared by email and Telegram). @return array[] [ text, kind ] */
	public static function lines( $d ) {
		$L   = array();
		$n   = function ( $x, $dec = 0 ) { return number_format_i18n( $x, $dec ); };
		$L[] = array( 'گزارش هفتگی سئو — ' . $d['site'], 'h' );
		$L[] = array( SSAI_Persian::display_date( 'Y/m/d' ), 'muted' );
		if ( $d['gsc'] ) {
			$a   = $d['gsc']['prev'];
			$b   = $d['gsc']['now'];
			$L[] = array( 'گوگل (۷ روز اخیر در برابر ۷ روز قبل)', 'h2' );
			$L[] = array( sprintf( 'کلیک: %s (%s)', $n( $b['clicks'] ), self::pct( $a['clicks'], $b['clicks'] ) ), '' );
			$L[] = array( sprintf( 'نمایش: %s (%s)', $n( $b['impr'] ), self::pct( $a['impr'], $b['impr'] ) ), '' );
			$L[] = array( sprintf( 'میانگین جایگاه: %s (قبل: %s)', $n( $b['pos'], 1 ), $n( $a['pos'], 1 ) ), '' );
			if ( ! empty( $d['gsc_source'] ) ) {
				$L[] = array( 'منبع داده: ' . $d['gsc_source'], 'muted' );
			}
			if ( $d['up'] ) {
				$L[] = array( 'بیشترین رشد', 'h2' );
				foreach ( $d['up'] as $u => $x ) {
					$L[] = array( sprintf( '▲ %s: %s ← %s کلیک', self::path( $u ), $n( $x[1] ), $n( $x[2] ) ), 'up' );
				}
			}
			if ( $d['down'] ) {
				$L[] = array( 'بیشترین افت', 'h2' );
				foreach ( $d['down'] as $u => $x ) {
					$L[] = array( sprintf( '▼ %s: %s ← %s کلیک', self::path( $u ), $n( $x[1] ), $n( $x[2] ) ), 'down' );
				}
			}
			if ( $d['gone'] ) {
				$L[] = array( 'از نتایج گوگل غیب شده (هفته قبل نمایش داشت، این هفته هیچ)', 'h2' );
				foreach ( array_slice( $d['gone'], 0, 5 ) as $u ) {
					$L[] = array( '• ' . self::path( $u ), 'down' );
				}
			}
		} else {
			$L[] = array( 'سرچ کنسول وصل نیست؛ آمار کلیک و نمایش در گزارش نیست.', 'muted' );
		}
		if ( ! empty( $d['bing'] ) ) {
			$L[] = array( 'بینگ (۲۸ روز اخیر)', 'h2' );
			$L[] = array( sprintf( 'کلیک: %s (%s)، نمایش: %s (%s)', $n( $d['bing']['now'][0] ), self::pct( $d['bing']['prev'][0], $d['bing']['now'][0] ), $n( $d['bing']['now'][1] ), self::pct( $d['bing']['prev'][1], $d['bing']['now'][1] ) ), '' );
		}
		if ( $d['404'] ) {
			$L[] = array( 'خطاهای ۴۰۴ تازه این هفته', 'h2' );
			foreach ( $d['404'] as $r ) {
				$L[] = array( sprintf( '• %s (%s بار)', rawurldecode( $r->uri ), $n( $r->hits ) ), '' );
			}
		}
		if ( ! empty( $d['insight'] ) ) {
			$L[] = array( 'تحلیل هوش مصنوعی و کارهای پیشنهادی', 'h2' );
			foreach ( $d['insight'] as $x ) {
				$L[] = array( $x, '' );
			}
		}
		if ( ! empty( $d['gsc_problems'] ) ) {
			$L[] = array( 'هشدار اتصال سرچ کنسول', 'h2' );
			foreach ( $d['gsc_problems'] as $x ) {
				$L[] = array( '⚠ ' . $x, 'down' );
			}
		}
		$L[] = array( 'کارهای این هفته', 'h2' );
		$L[] = array( sprintf( 'تغییرهای تأییدشده: %s', $n( $d['changes'] ) ), '' );
		if ( $d['audit'] ) {
			$L[] = array( sprintf( 'آخرین بررسی کل سایت (%s): امتیاز میانگین %s، %s صفحه با خطا، %s صفحه یتیم، %s لینک خراب', SSAI_Persian::display_date( 'Y/m/d', $d['audit']['time'] ), $n( $d['audit']['score'] ), $n( $d['audit']['errors'] ), $n( $d['audit']['orphans'] ), $n( $d['audit']['broken'] ) ), '' );
		}
		return $L;
	}

	public static function html( $lines ) {
		$c   = array( 'up' => '#1e7e34', 'down' => '#b32d2e', 'muted' => '#646970' );
		$out = '<div dir="rtl" style="font-family:Tahoma,Arial,sans-serif;font-size:14px;line-height:1.9;color:#1d2327;max-width:640px">';
		foreach ( $lines as $l ) {
			if ( 'h' === $l[1] ) {
				$out .= '<h2 style="margin:0 0 4px;font-size:18px">' . esc_html( $l[0] ) . '</h2>';
			} elseif ( 'h2' === $l[1] ) {
				$out .= '<h3 style="margin:16px 0 4px;font-size:15px">' . esc_html( $l[0] ) . '</h3>';
			} else {
				$out .= '<div' . ( isset( $c[ $l[1] ] ) ? ' style="color:' . $c[ $l[1] ] . '"' : '' ) . '>' . esc_html( $l[0] ) . '</div>';
			}
		}
		$out .= '<p style="margin-top:18px"><a href="' . esc_url( admin_url( 'admin.php?page=smart-seo-ai-insight&days=7' ) ) . '">گزارش تحلیلی کامل</a> | <a href="' . esc_url( admin_url( 'admin.php?page=smart-seo-ai' ) ) . '">داشبورد</a></p></div>';
		return $out;
	}

	public static function telegram_text( $lines ) {
		$out = array();
		foreach ( $lines as $l ) {
			$t     = esc_html( $l[0] );
			$out[] = in_array( $l[1], array( 'h', 'h2' ), true ) ? ( 'h2' === $l[1] ? "\n" : '' ) . '<b>' . $t . '</b>' : $t;
		}
		return mb_substr( implode( "\n", $out ), 0, 4000 );
	}

	/* ------------------------------------------------------------ Send */

	public static function recipients() {
		$s    = self::settings();
		$list = array_filter( array_map( 'trim', preg_split( '/[\s,،;]+/u', (string) $s['emails'] ) ), 'is_email' );
		return $list ? array_values( $list ) : array( get_option( 'admin_email' ) );
	}

	/**
	 * @param bool $force Send even if the report is switched off (test / WP-CLI).
	 * @return true|WP_Error
	 */
	public static function send( $force = false ) {
		$s = self::settings();
		if ( ! $force && ! $s['on'] ) {
			return new WP_Error( 'ssai_weekly_off', 'گزارش هفتگی خاموش است.' );
		}
		$lines = self::lines( self::collect() );
		$errs  = array();
		$sent  = 0;
		if ( $s['email'] ) {
			$ok = wp_mail( self::recipients(), 'گزارش هفتگی سئو — ' . get_bloginfo( 'name' ), self::html( $lines ), array( 'Content-Type: text/html; charset=UTF-8' ) );
			if ( $ok ) {
				$sent++;
			} else {
				$errs[] = 'ایمیل ارسال نشد (تنظیمات ارسال ایمیل سرور را بررسی کنید).';
			}
		}
		if ( $s['tg'] && '' !== $s['tg_token'] && '' !== $s['tg_chat'] ) {
			$r = wp_remote_post(
				'https://api.telegram.org/bot' . rawurlencode( $s['tg_token'] ) . '/sendMessage',
				array(
					'timeout' => 20,
					'body'    => array(
						'chat_id'                  => $s['tg_chat'],
						'text'                     => self::telegram_text( $lines ),
						'parse_mode'               => 'HTML',
						'disable_web_page_preview' => 'true',
					),
				)
			);
			$j = is_wp_error( $r ) ? null : json_decode( wp_remote_retrieve_body( $r ), true );
			if ( is_wp_error( $r ) ) {
				$errs[] = 'تلگرام: ' . $r->get_error_message() . ' (اگر سرور در ایران است، به api.telegram.org دسترسی ندارد).';
			} elseif ( empty( $j['ok'] ) ) {
				$errs[] = 'تلگرام: ' . ( isset( $j['description'] ) ? $j['description'] : 'خطای ناشناخته' );
			} else {
				$sent++;
			}
		}
		update_option( self::LAST, array( 'time' => time(), 'sent' => $sent, 'errors' => $errs ), false );
		if ( ! $sent ) {
			return new WP_Error( 'ssai_weekly_fail', $errs ? implode( ' ', $errs ) : 'هیچ روش ارسالی فعال نیست.' );
		}
		return true;
	}
}
