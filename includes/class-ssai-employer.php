<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Employer (client) report: a short monthly or quarterly report for a non-technical site owner.
 *
 * 1. Plain-language summary with a colour status (written by the AI for a non-expert).
 * 2. Key numbers against the previous period and the same period last year (incl. WooCommerce orders).
 * 3. Trend chart of monthly Google clicks (12 months).
 * 4. Target keywords: position before / now and the ranking page.
 * 5. Work done in the period (approved changes, grouped) and their measured effect.
 * 6. What happened and why, next month's plan, tasks for the employer, a personal note.
 * Reports are saved to an archive with a private link for the employer and can be e-mailed monthly.
 */
class SSAI_Employer {

	const SLUG  = 'smart-seo-ai-employer';
	const OPT   = 'ssai_employer';
	const DRAFT = 'ssai_employer_draft';
	const CPT   = 'ssai_emp_report';
	const CRON  = 'ssai_employer_daily';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 45 );
		add_action( 'admin_post_ssai_emp_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_ssai_emp_draft', array( __CLASS__, 'save_draft' ) );
		add_action( 'admin_post_ssai_emp_preview', array( __CLASS__, 'preview' ) );
		add_action( 'admin_post_ssai_emp_final', array( __CLASS__, 'finalize_request' ) );
		add_action( 'admin_post_ssai_emp_delete', array( __CLASS__, 'delete_request' ) );
		add_action( 'admin_post_ssai_emp_cleanup', array( __CLASS__, 'cleanup_request' ) );
		add_action( 'admin_post_ssai_emp_view', array( __CLASS__, 'public_view' ) );
		add_action( 'admin_post_nopriv_ssai_emp_view', array( __CLASS__, 'public_view' ) );
		add_action( 'wp_ajax_ssai_emp_ai', array( __CLASS__, 'ajax_ai' ) );
		add_action( self::CRON, array( __CLASS__, 'cron' ) );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	public static function register() {
		register_post_type( self::CPT, array( 'public' => false, 'show_ui' => false, 'rewrite' => false, 'query_var' => false, 'supports' => array( 'title' ), 'label' => 'گزارش کارفرما' ) );
	}

	public static function menu() {
		add_submenu_page( 'smart-seo-ai', 'گزارش کارفرما', 'گزارش کارفرما', 'ssai_reports', self::SLUG, array( __CLASS__, 'page' ) );
	}

	public static function settings() {
		$o = get_option( self::OPT );
		return wp_parse_args(
			is_array( $o ) ? $o : array(),
			array(
				'name'     => '',
				'logo'     => '',
				'emails'   => '',
				'keywords' => array(),
				'start'    => '',
				'type'     => 'month',
				'auto'     => 0,
				'day'      => 3,
				'ai'       => 1,
			)
		);
	}

	public static function jalali() {
		return (bool) SSAI_Persian::settings()['jalali'];
	}

	/* ------------------------------------------------------------ Calendar */

	/** Start and end (00:00 UTC) of a calendar month. */
	public static function month_bounds( $y, $m, $jalali ) {
		list( $ny, $nm ) = self::month_add( $y, $m, 1 );
		if ( $jalali ) {
			$s = SSAI_Persian::to_gregorian_ts( $y, $m, 1 );
			$e = SSAI_Persian::to_gregorian_ts( $ny, $nm, 1 ) - DAY_IN_SECONDS;
		} else {
			$s = gmmktime( 0, 0, 0, $m, 1, $y );
			$e = gmmktime( 0, 0, 0, $nm, 1, $ny ) - DAY_IN_SECONDS;
		}
		return array( $s, $e );
	}

	public static function month_add( $y, $m, $d ) {
		$i = $y * 12 + ( $m - 1 ) + $d;
		return array( (int) floor( $i / 12 ), $i % 12 + 1 );
	}

	public static function month_label( $y, $m, $jalali ) {
		return $jalali ? SSAI_Persian::month_name( $m ) . ' ' . SSAI_Persian::digits( $y ) : date_i18n( 'F Y', gmmktime( 0, 0, 0, $m, 1, $y ) );
	}

	/** [ y, m ] of the month containing a time. */
	public static function month_of( $ts, $jalali ) {
		if ( $jalali ) {
			$j = SSAI_Persian::to_jalali( (int) gmdate( 'Y', $ts ), (int) gmdate( 'n', $ts ), (int) gmdate( 'j', $ts ) );
			return array( $j[0], $j[1] );
		}
		return array( (int) gmdate( 'Y', $ts ), (int) gmdate( 'n', $ts ) );
	}

	/** The last $n complete months, newest first: key => label. */
	public static function months( $n = 13 ) {
		$j            = self::jalali();
		list( $y, $m ) = self::month_of( time(), $j );
		$out          = array();
		for ( $i = 1; $i <= $n; $i++ ) {
			list( $yy, $mm ) = self::month_add( $y, $m, -$i );
			$out[ sprintf( '%04d-%02d', $yy, $mm ) ] = self::month_label( $yy, $mm, $j );
		}
		return $out;
	}

	/**
	 * Date ranges of a report.
	 *
	 * @param string $key  "YYYY-MM" of the (last) month.
	 * @param string $type month | quarter.
	 */
	public static function range( $key, $type ) {
		$j            = self::jalali();
		list( $y, $m ) = array_map( 'intval', explode( '-', $key ) );
		$len          = 'quarter' === $type ? 3 : 1;
		$b            = function ( $dy ) use ( $y, $m, $len, $j ) {
			list( $sy, $sm ) = self::month_add( $y + $dy, $m, -( $len - 1 ) );
			$s               = self::month_bounds( $sy, $sm, $j );
			$e               = self::month_bounds( $y + $dy, $m, $j );
			return array( $s[0], $e[1] );
		};
		$cur          = $b( 0 );
		list( $py, $pm ) = self::month_add( $y, $m, -$len );
		list( $psy, $psm ) = self::month_add( $py, $pm, -( $len - 1 ) );
		$prev         = array( self::month_bounds( $psy, $psm, $j )[0], self::month_bounds( $py, $pm, $j )[1] );
		$yoy          = $b( -1 );
		list( $sy, $sm ) = self::month_add( $y, $m, -( $len - 1 ) );
		$label        = 'quarter' === $type ? self::month_label( $sy, $sm, $j ) . ' تا ' . self::month_label( $y, $m, $j ) : self::month_label( $y, $m, $j );
		$f            = function ( $p ) {
			return array( gmdate( 'Y-m-d', $p[0] ), gmdate( 'Y-m-d', $p[1] ) );
		};
		return array( 'key' => $key, 'type' => $type, 'label' => $label, 'cur' => $f( $cur ), 'prev' => $f( $prev ), 'yoy' => $f( $yoy ), 'ts' => $cur );
	}

	/* ------------------------------------------------------------ Data */

	private static function q( $start, $end, $dims = array(), $limit = 5000 ) {
		$body = array( 'startDate' => $start, 'endDate' => $end, 'rowLimit' => $limit );
		if ( $dims ) {
			$body['dimensions'] = $dims;
		}
		return SSAI_GSC::query( $body );
	}

	private static function tot( $r ) {
		if ( is_wp_error( $r ) || empty( $r['rows'][0] ) ) {
			return null;
		}
		$x = $r['rows'][0];
		return array( 'clicks' => (int) $x['clicks'], 'impr' => (int) $x['impressions'], 'pos' => round( (float) $x['position'], 1 ) );
	}

	private static function by_key( $r ) {
		$o = array();
		foreach ( is_wp_error( $r ) || empty( $r['rows'] ) ? array() : $r['rows'] as $x ) {
			$o[ $x['keys'][0] ] = array( (int) $x['clicks'], (int) $x['impressions'], round( (float) $x['position'], 1 ) );
		}
		return $o;
	}

	/** Search Console numbers of a report range (cached 12 h). @return array|WP_Error */
	public static function gsc( $rg ) {
		$ck = 'ssai_emp_' . md5( wp_json_encode( $rg ) . ( self::jalali() ? 'j' : 'g' ) );
		$c  = get_transient( $ck );
		if ( is_array( $c ) ) {
			return $c;
		}
		$cur = self::q( $rg['cur'][0], $rg['cur'][1] );
		if ( is_wp_error( $cur ) ) {
			return $cur;
		}
		$out = array(
			'cur'      => self::tot( $cur ),
			'prev'     => self::tot( self::q( $rg['prev'][0], $rg['prev'][1] ) ),
			'yoy'      => self::tot( self::q( $rg['yoy'][0], $rg['yoy'][1] ) ),
			'queries'  => self::by_key( self::q( $rg['cur'][0], $rg['cur'][1], array( 'query' ) ) ),
			'pqueries' => self::by_key( self::q( $rg['prev'][0], $rg['prev'][1], array( 'query' ) ) ),
			'pages'    => self::by_key( self::q( $rg['cur'][0], $rg['cur'][1], array( 'page' ), 25 ) ),
			'ppages'   => self::by_key( self::q( $rg['prev'][0], $rg['prev'][1], array( 'page' ), 500 ) ),
		);
		// Trend: 12 calendar months ending with the report month.
		$j            = self::jalali();
		list( $y, $m ) = array_map( 'intval', explode( '-', $rg['key'] ) );
		list( $fy, $fm ) = self::month_add( $y, $m, -11 );
		$from         = self::month_bounds( $fy, $fm, $j )[0];
		$days         = self::by_key( self::q( gmdate( 'Y-m-d', $from ), $rg['cur'][1], array( 'date' ) ) );
		$trend        = array();
		for ( $i = 0; $i < 12; $i++ ) {
			list( $ty, $tm )                         = self::month_add( $fy, $fm, $i );
			$trend[ sprintf( '%04d-%02d', $ty, $tm ) ] = array( 'label' => $j ? SSAI_Persian::month_name( $tm ) : date_i18n( 'M', gmmktime( 0, 0, 0, $tm, 1, $ty ) ), 'clicks' => 0, 'days' => 0 );
		}
		foreach ( $days as $date => $v ) {
			list( $ty, $tm ) = self::month_of( strtotime( $date . ' 00:00 UTC' ), $j );
			$k               = sprintf( '%04d-%02d', $ty, $tm );
			if ( isset( $trend[ $k ] ) ) {
				$trend[ $k ]['clicks'] += $v[0];
				$trend[ $k ]['days']++;
			}
		}
		$out['trend'] = $trend;
		set_transient( $ck, $out, 12 * HOUR_IN_SECONDS );
		return $out;
	}

	/**
	 * Same shape as gsc(), built from the imported exports: totals and trend from the daily archive
	 * (exact for the days it covers), searches and pages from the latest export (its own date range),
	 * keyword positions from the rank history that every import adds to.
	 *
	 * @return array|null
	 */
	public static function gsc_offline( $rg ) {
		$arch = SSAI_GSC_Import::daily();
		$site = SSAI_GSC_Import::site();
		if ( ! $arch && ! $site ) {
			return null;
		}
		$win = function ( $r ) use ( $arch ) {
			$w = SSAI_GSC_Import::daily_window( $r[0], $r[1], $arch );
			return $w['days'] >= $w['total'] * 0.5 ? array( 'clicks' => $w['clicks'], 'impr' => $w['impr'], 'pos' => $w['pos'], 'days' => $w['days'], 'total' => $w['total'] ) : null;
		};
		$out = array(
			'source'   => 'import',
			'cur'      => $win( $rg['cur'] ),
			'prev'     => $win( $rg['prev'] ),
			'yoy'      => $win( $rg['yoy'] ),
			'queries'  => array(),
			'pqueries' => array(),
			'pages'    => array(),
			'ppages'   => array(),
			'range'    => $site && ! empty( $site['range'] ) ? $site['range'] : '',
		);
		foreach ( $site && ! empty( $site['queries'] ) ? $site['queries'] : array() as $q ) {
			$out['queries'][ $q['key'] ] = array( (int) $q['clicks'], (int) $q['impressions'], round( (float) $q['position'], 1 ) );
		}
		foreach ( $site && ! empty( $site['pages'] ) ? $site['pages'] : array() as $k => $p ) {
			$u                   = 'https://' . SSAI_GSC_Import::url_key( $k );
			$out['pages'][ $u ]  = array( (int) $p['clicks'], (int) $p['impressions'], round( (float) $p['position'], 1 ) );
			if ( isset( $p['prev_clicks'] ) ) {
				$out['ppages'][ $u ] = array( (int) $p['prev_clicks'], 0, 0 );
			}
		}
		// Trend: months of the archive with at least half of their days.
		$j            = self::jalali();
		list( $y, $m ) = array_map( 'intval', explode( '-', $rg['key'] ) );
		$trend        = array();
		for ( $i = 11; $i >= 0; $i-- ) {
			list( $ty, $tm ) = self::month_add( $y, $m, -$i );
			$b               = self::month_bounds( $ty, $tm, $j );
			$w               = SSAI_GSC_Import::daily_window( gmdate( 'Y-m-d', $b[0] ), gmdate( 'Y-m-d', $b[1] ), $arch );
			if ( $w['days'] >= $w['total'] * 0.5 ) {
				$trend[ sprintf( '%04d-%02d', $ty, $tm ) ] = array( 'label' => $j ? SSAI_Persian::month_name( $tm ) : date_i18n( 'M', gmmktime( 0, 0, 0, $tm, 1, $ty ) ), 'clicks' => $w['clicks'], 'days' => $w['days'], 'partial' => $w['days'] < $w['total'] );
			}
		}
		$out['trend'] = $trend;
		return $out;
	}

	/** Keyword position and clicks from the rank history between two dates: norm kw => [ pos, clicks ]. */
	public static function rank_window( $from, $to ) {
		if ( ! class_exists( 'SSAI_Rank' ) ) {
			return array();
		}
		global $wpdb;
		$t    = SSAI_Rank::table();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) { // phpcs:ignore WordPress.DB
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT kw, AVG(pos) AS pos, SUM(clicks) AS clicks FROM $t WHERE day BETWEEN %s AND %s AND pos > 0 GROUP BY kw", $from, $to ) ); // phpcs:ignore WordPress.DB
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r->kw ] = array( round( (float) $r->pos, 1 ), (int) $r->clicks );
		}
		return $out;
	}

	/** Orders (all channels) of a date range: [ count, total ] or null without WooCommerce. */
	public static function orders( $start, $end ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return null;
		}
		$ids = wc_get_orders( array( 'status' => array( 'wc-completed', 'wc-processing' ), 'date_created' => $start . '...' . $end, 'limit' => 5000, 'return' => 'ids', 'type' => 'shop_order' ) );
		$sum = 0.0;
		foreach ( (array) $ids as $id ) {
			$o = wc_get_order( $id );
			if ( $o ) {
				$sum += (float) $o->get_total() - (float) $o->get_total_refunded();
			}
		}
		return array( count( (array) $ids ), $sum );
	}

	/** Approved changes in the range, grouped by kind, with their measured effect. */
	public static function work( $rg ) {
		$from   = strtotime( $rg['cur'][0] . ' 00:00 UTC' );
		$to     = strtotime( $rg['cur'][1] . ' 23:59 UTC' );
		$fields = SSAI_Applier::fields();
		$groups = array();
		$pages  = array();
		$eff    = array( 'n' => 0, 'before' => 0, 'after' => 0 );
		$cache  = array();
		foreach ( SSAI_Impact::changes( 1000 ) as $c ) {
			if ( $c['time'] < $from || $c['time'] > $to ) {
				continue;
			}
			$label = isset( $fields[ $c['field'] ] ) ? $fields[ $c['field'] ] : $c['field'];
			if ( ! isset( $groups[ $label ] ) ) {
				$groups[ $label ] = array();
			}
			$groups[ $label ][ $c['post'] ] = true;
			$pages[ $c['post'] ]            = true;
			if ( $eff['n'] < 40 ) {
				if ( ! array_key_exists( $c['post'], $cache ) ) {
					$cache[ $c['post'] ] = SSAI_Impact::series( $c['post'], $c['time'] - 40 * DAY_IN_SECONDS );
				}
				$m = $cache[ $c['post'] ] ? SSAI_Impact::measure( $cache[ $c['post'] ], $c['time'] ) : null;
				if ( $m && $m['before'] && $m['days'] >= 14 ) {
					$eff['n']++;
					$eff['before'] += $m['before']['clicks'];
					$eff['after']  += $m['after']['clicks'];
				}
			}
		}
		$out = array();
		foreach ( $groups as $label => $ids ) {
			$out[] = array( 'label' => $label, 'pages' => count( $ids ) );
		}
		usort( $out, function ( $a, $b ) { return $b['pages'] - $a['pages']; } );
		return array( 'groups' => $out, 'pages' => count( $pages ), 'effect' => $eff );
	}

	/** Target keywords: settings list, else the manual rank-tracking list, else the busiest focus keywords. */
	public static function target_keywords() {
		$s = self::settings();
		$k = array_filter( array_map( 'trim', (array) $s['keywords'] ) );
		if ( ! $k && class_exists( 'SSAI_Rank' ) ) {
			$k = array_filter( (array) SSAI_Rank::get( 'manual' ) );
		}
		if ( ! $k && class_exists( 'SSAI_Rank' ) ) {
			$k = array_slice( array_keys( SSAI_Rank::keywords() ), 0, 12 );
		}
		return array_slice( array_values( array_unique( $k ) ), 0, 20 );
	}

	/** Everything the report shows. */
	public static function data( $key, $type ) {
		$rg = self::range( $key, $type );
		$d  = array( 'range' => $rg, 'gsc' => null, 'notes' => array() );
		$live_err = null;
		if ( SSAI_GSC::connected() ) {
			$g = self::gsc( $rg );
			if ( is_wp_error( $g ) ) {
				$live_err = $g;
			} else {
				$d['gsc'] = $g;
			}
		}
		if ( $live_err && ! SSAI_GSC_Import::daily() && ! SSAI_GSC_Import::site() ) {
			$d['notes'][] = 'سرچ کنسول: ' . $live_err->get_error_message();
		} elseif ( ! $d['gsc'] ) {
			if ( $live_err ) {
				$d['notes'][] = 'سرچ کنسول در دسترس نبود (' . $live_err->get_error_message() . ')؛ عددهای گوگل از آخرین خروجی واردشده هستند.';
			}
			$off = self::gsc_offline( $rg );
			if ( $off && ( $off['cur'] || $off['queries'] ) ) {
				$d['gsc'] = $off;
				if ( class_exists( 'SSAI_Rank' ) ) {
					SSAI_Rank::from_import( true ); // Adds the latest export to the keyword history (incl. the target keywords).
				}
				if ( ! $off['cur'] ) {
					$d['notes'][] = 'خروجی‌های واردشده سرچ کنسول کمتر از نیمی از روزهای این بازه را پوشش می‌دهند، پس بازدید این دوره حساب نشد. خروجی با بازه «Last 3 months» (یا یک بار «Last 16 months») وارد کنید.';
				} elseif ( $off['cur']['days'] < $off['cur']['total'] ) {
					$d['notes'][] = sprintf( 'داده %s روز از %s روز این بازه در خروجی‌های واردشده هست؛ عددها برای همین روزهاست.', number_format_i18n( $off['cur']['days'] ), number_format_i18n( $off['cur']['total'] ) );
				}
			} else {
				$d['notes'][] = 'سرچ کنسول وصل نیست و خروجی آن هم وارد نشده؛ آمار گوگل در این گزارش نیست.';
			}
		}
		if ( $d['gsc'] ) {
			$g     = $d['gsc'];
			$first = function ( $qs ) {
				return count( array_filter( $qs, function ( $v ) { return $v[2] > 0 && $v[2] <= 10; } ) );
			};
			$d['first_page'] = array( $first( $g['queries'] ), $g['pqueries'] ? $first( $g['pqueries'] ) : null );
			$kw              = array();
			$norm            = function ( $s ) { return class_exists( 'SSAI_Rank' ) ? SSAI_Rank::norm( $s ) : mb_strtolower( trim( $s ) ); };
			$qn              = array();
			foreach ( $g['queries'] as $q => $v ) {
				$qn[ $norm( $q ) ] = $v;
			}
			$qp = array();
			foreach ( $g['pqueries'] as $q => $v ) {
				$qp[ $norm( $q ) ] = $v;
			}
			$map = class_exists( 'SSAI_Rank' ) ? SSAI_Rank::keywords() : array();
			if ( isset( $g['source'] ) && 'import' === $g['source'] ) {
				// The latest export covers its own range, not this month: positions come from the rank history only.
				$qn = array();
				$qp = array();
				$rn = self::rank_window( $rg['cur'][0], $rg['cur'][1] );
				$rp = self::rank_window( $rg['prev'][0], $rg['prev'][1] );
				foreach ( $rn as $k => $v ) {
					$qn[ $k ] = array( $v[1], 0, $v[0] );
				}
				foreach ( $rp as $k => $v ) {
					$qp[ $k ] = array( $v[1], 0, $v[0] );
				}
			}
			foreach ( self::target_keywords() as $k ) {
				$n    = $norm( $k );
				$kw[] = array(
					'kw'     => $k,
					'now'    => isset( $qn[ $n ] ) ? $qn[ $n ][2] : null,
					'before' => isset( $qp[ $n ] ) ? $qp[ $n ][2] : null,
					'clicks' => isset( $qn[ $n ] ) ? $qn[ $n ][0] : 0,
					'page'   => ! empty( $map[ $n ] ) ? $map[ $n ] : 0,
				);
			}
			$d['keywords'] = $kw;
			$top           = $g['pages'];
			uasort( $top, function ( $a, $b ) { return $b[0] - $a[0]; } );
			$d['top_pages'] = array();
			foreach ( array_slice( $top, 0, 5, true ) as $u => $v ) {
				$d['top_pages'][] = array( 'url' => $u, 'clicks' => $v[0], 'prev' => isset( $g['ppages'][ $u ] ) ? $g['ppages'][ $u ][0] : 0 );
			}
		}
		$d['orders'] = function_exists( 'wc_get_orders' ) ? array(
			'cur'  => self::orders( $rg['cur'][0], $rg['cur'][1] ),
			'prev' => self::orders( $rg['prev'][0], $rg['prev'][1] ),
			'yoy'  => self::orders( $rg['yoy'][0], $rg['yoy'][1] ),
			'cur_sym' => get_woocommerce_currency_symbol(),
		) : null;
		$d['work']   = self::work( $rg );
		return $d;
	}

	/* ------------------------------------------------------------ Drafts and AI */

	public static function draft( $key, $type ) {
		$all = get_option( self::DRAFT );
		$k   = $type . ':' . $key;
		return wp_parse_args( is_array( $all ) && isset( $all[ $k ] ) ? $all[ $k ] : array(), array( 'note' => '', 'tasks' => '', 'ai' => null ) );
	}

	public static function set_draft( $key, $type, $draft ) {
		$all       = get_option( self::DRAFT );
		$all       = is_array( $all ) ? $all : array();
		$all[ $type . ':' . $key ] = $draft;
		$all       = array_slice( $all, -24, null, true );
		update_option( self::DRAFT, $all, false );
	}

	private static function pct( $a, $b ) {
		return $a ? round( ( $b - $a ) / $a * 100 ) : null;
	}

	/** Plain-language summary for the employer. @return array|WP_Error */
	public static function ai_summary( $d ) {
		$g   = $d['gsc'];
		$in  = array(
			'period'          => $d['range']['label'],
			'google'          => $g ? array( 'clicks' => $g['cur'], 'previous_period' => $g['prev'], 'same_period_last_year' => $g['yoy'], 'searches_on_first_page' => $d['first_page'] ) : null,
			'target_keywords' => isset( $d['keywords'] ) ? $d['keywords'] : array(),
			'top_pages'       => isset( $d['top_pages'] ) ? array_map( function ( $p ) { return array( 'page' => rawurldecode( (string) wp_parse_url( $p['url'], PHP_URL_PATH ) ), 'clicks' => $p['clicks'], 'previous' => $p['prev'] ); }, $d['top_pages'] ) : array(),
			'orders_all_channels' => $d['orders'],
			'work_done'       => $d['work'],
			'notes'           => $d['notes'],
		);
		$tech = class_exists( 'SSAI_Insight' ) ? SSAI_Insight::latest( 28 ) : null;
		if ( $tech && $tech['time'] > time() - 45 * DAY_IN_SECONDS ) {
			$in['expert_analysis'] = array( 'summary' => $tech['summary'], 'happened' => $tech['happened'], 'actions' => array_slice( $tech['actions'], 0, 6 ) );
		}
		$sys = "You write the summary of a monthly SEO report for a business owner who does NOT know SEO.\n"
			. "Rules:\n"
			. "- Use only the numbers in the data; never invent or estimate numbers.\n"
			. "- Talk only about the report period (" . $d['range']['label'] . "). expert_analysis is background from another date range: use it only to explain causes or plan work, never quote its numbers as this period's numbers.\n"
			. "- If google is null, Google numbers are NOT available: status must be \"nodata\", say plainly that visits from Google could not be measured for this period because Search Console is not connected, and do not say visits went up or down.\n"
			. "- Do not say that the work done caused a drop or a rise unless work_done.effect has n >= 3; even then say 'probably'.\n"
			. "- No technical words. Do not write: CTR, SERP, alt, meta, متا, schema, اسکیما, canonical, index, ایندکس, crawl, robot, ربات, redirect, ریدایرکت, 301, 404, orphan, slug. Say instead: 'title shown in Google', 'short description shown in Google', 'image descriptions', 'pages Google can't reach', 'links between pages'.\n"
			. "- Short, friendly, honest sentences. Mention problems with their likely reason and the fix. Orders are all orders of the shop, not only from Google — never claim they came from SEO.\n"
			. "- status: up (clearly better than the previous period), flat, down (clearly worse), nodata (no Google numbers).\n"
			. "Write in Persian (Farsi).\n"
			. 'Return JSON {"status":"up|flat|down|nodata","headline":"one short sentence","summary":"3-4 sentences","happened":[{"text":"","reason":""}],"plan":[{"task":"","expected":""}],"client_tasks":["things only the owner can do, if any"]}. happened: 2-4 items. plan: 3-5 items.';
		SSAI_AI_Client::$min_timeout = 120;
		$r = SSAI_AI_Client::chat_json( $sys, wp_json_encode( $in, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$out = self::clean_ai( $r );
		if ( ! $g ) {
			$out['status'] = 'nodata';
		}
		return $out;
	}

	public static function clean_ai( $r ) {
		$s   = function ( $v ) { return is_string( $v ) ? trim( wp_strip_all_tags( $v ) ) : ''; };
		$out = array(
			'status'       => isset( $r['status'] ) && in_array( $r['status'], array( 'up', 'flat', 'down', 'nodata' ), true ) ? $r['status'] : 'flat',
			'headline'     => $s( isset( $r['headline'] ) ? $r['headline'] : '' ),
			'summary'      => $s( isset( $r['summary'] ) ? $r['summary'] : '' ),
			'happened'     => array(),
			'plan'         => array(),
			'client_tasks' => array(),
			'time'         => time(),
		);
		foreach ( isset( $r['happened'] ) && is_array( $r['happened'] ) ? $r['happened'] : array() as $h ) {
			if ( is_array( $h ) && '' !== $s( isset( $h['text'] ) ? $h['text'] : '' ) ) {
				$out['happened'][] = array( 'text' => $s( $h['text'] ), 'reason' => $s( isset( $h['reason'] ) ? $h['reason'] : '' ) );
			}
		}
		foreach ( isset( $r['plan'] ) && is_array( $r['plan'] ) ? $r['plan'] : array() as $p ) {
			if ( is_array( $p ) && '' !== $s( isset( $p['task'] ) ? $p['task'] : '' ) ) {
				$out['plan'][] = array( 'task' => $s( $p['task'] ), 'expected' => $s( isset( $p['expected'] ) ? $p['expected'] : '' ) );
			}
		}
		foreach ( isset( $r['client_tasks'] ) && is_array( $r['client_tasks'] ) ? $r['client_tasks'] : array() as $t ) {
			if ( '' !== $s( $t ) ) {
				$out['client_tasks'][] = $s( $t );
			}
		}
		$out['happened'] = array_slice( $out['happened'], 0, 4 );
		$out['plan']     = array_slice( $out['plan'], 0, 5 );
		return $out;
	}

	public static function ajax_ai() {
		check_ajax_referer( 'ssai', 'nonce' );
		if ( ! current_user_can( 'ssai_reports' ) ) {
			wp_send_json_error( array( 'message' => 'دسترسی ندارید.' ), 403 );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
		$key  = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		$type = isset( $_POST['type'] ) && 'quarter' === $_POST['type'] ? 'quarter' : 'month';
		if ( ! preg_match( '/^\d{4}-\d{2}$/', $key ) ) {
			wp_send_json_error( array( 'message' => 'بازه نامعتبر است.' ) );
		}
		$ai = self::ai_summary( self::data( $key, $type ) );
		if ( is_wp_error( $ai ) ) {
			wp_send_json_error( array( 'message' => $ai->get_error_message() ) );
		}
		$dr       = self::draft( $key, $type );
		$dr['ai'] = $ai;
		self::set_draft( $key, $type, $dr );
		wp_send_json_success();
	}

	/* ------------------------------------------------------------ Rendering */

	private static function n( $x, $dec = 0 ) {
		return esc_html( number_format_i18n( $x, $dec ) );
	}

	private static function delta( $a, $b, $suffix = 'نسبت به دوره قبل', $lower_better = false ) {
		if ( null === $a || null === $b ) {
			return '';
		}
		$p = self::pct( $a, $b );
		if ( null === $p ) {
			return '';
		}
		$good = $lower_better ? $p < 0 : $p > 0;
		$cls  = 0 === (int) $p ? '' : ( $good ? 'up' : 'down' );
		return '<span class="' . $cls . '">' . ( $p > 0 ? '▲ ' : ( $p < 0 ? '▼ ' : '' ) ) . esc_html( number_format_i18n( abs( $p ) ) . '٪ ' . $suffix ) . '</span>';
	}

	/** Inline SVG line chart of monthly clicks. */
	public static function chart( $trend, $color, $start = '' ) {
		$pts = array_values( $trend );
		$n   = count( $pts );
		if ( $n < 2 ) {
			return '';
		}
		$max = max( 1, max( wp_list_pluck( $pts, 'clicks' ) ) );
		$w   = 700;
		$h   = 200;
		$pl  = 20;
		$pr  = 20;
		$pt  = 24;
		$pb  = 34;
		$x   = function ( $i ) use ( $n, $w, $pl, $pr ) { return $w - $pr - ( $w - $pl - $pr ) * $i / ( $n - 1 ); }; // Right to left.
		$y   = function ( $v ) use ( $max, $h, $pt, $pb ) { return $h - $pb - ( $h - $pt - $pb ) * $v / $max; };
		$path = '';
		$dots = '';
		foreach ( $pts as $i => $p ) {
			$px    = round( $x( $i ), 1 );
			$py    = round( $y( $p['clicks'] ), 1 );
			$path .= ( $i ? ' L' : 'M' ) . $px . ' ' . $py;
			$dots .= '<circle cx="' . $px . '" cy="' . $py . '" r="3.5" fill="' . esc_attr( $color ) . '"/>';
			$dots .= '<text x="' . $px . '" y="' . ( $py - 8 ) . '" text-anchor="middle" font-size="10" fill="#50575e">' . esc_html( number_format_i18n( $p['clicks'] ) ) . '</text>';
			$dots .= '<text x="' . $px . '" y="' . ( $h - 12 ) . '" text-anchor="middle" font-size="10" fill="#646970">' . esc_html( $p['label'] ) . '</text>';
		}
		$area   = $path . ' L' . round( $x( $n - 1 ), 1 ) . ' ' . ( $h - $pb ) . ' L' . round( $x( 0 ), 1 ) . ' ' . ( $h - $pb ) . ' Z';
		$marker = '';
		if ( '' !== $start ) {
			$keys = array_keys( $trend );
			list( $sy, $sm ) = self::month_of( strtotime( $start . ' 00:00 UTC' ), self::jalali() );
			$i = array_search( sprintf( '%04d-%02d', $sy, $sm ), $keys, true );
			if ( false !== $i ) {
				$mx     = round( $x( $i ), 1 );
				$marker = '<line x1="' . $mx . '" x2="' . $mx . '" y1="' . $pt . '" y2="' . ( $h - $pb ) . '" stroke="#d63638" stroke-dasharray="4 3"/><text x="' . $mx . '" y="14" text-anchor="middle" font-size="10" fill="#d63638">شروع همکاری</text>';
			}
		}
		return '<svg viewBox="0 0 ' . $w . ' ' . $h . '" width="100%" role="img" aria-label="روند بازدید ماهانه از گوگل"><line x1="' . $pl . '" x2="' . ( $w - $pr ) . '" y1="' . ( $h - $pb ) . '" y2="' . ( $h - $pb ) . '" stroke="#dcdcde"/><path d="' . $area . '" fill="' . esc_attr( $color ) . '" fill-opacity=".08"/><path d="' . $path . '" fill="none" stroke="' . esc_attr( $color ) . '" stroke-width="2.5" stroke-linejoin="round"/>' . $marker . $dots . '</svg>';
	}

	/** The whole report as a standalone HTML document. */
	public static function render( $d, $dr, $opts = array() ) {
		$s      = self::settings();
		$w      = SSAI_More::wl();
		$color  = $w['color'] ? $w['color'] : '#2271b1';
		$ai     = $dr['ai'];
		$g      = $d['gsc'];
		$rg     = $d['range'];
		$status = $ai ? $ai['status'] : '';
		$st     = array( 'up' => array( 'رو به رشد', '#1e7e34', '#e7f5ea' ), 'flat' => array( 'ثابت', '#996800', '#fcf6e5' ), 'down' => array( 'افت — نیاز به توجه', '#b32d2e', '#fcf0f1' ), 'nodata' => array( 'آمار گوگل در دسترس نیست', '#50575e', '#f0f0f1' ) );
		$date   = function ( $ymd ) { return SSAI_Persian::display_date( 'Y/m/d', strtotime( $ymd . ' 12:00 UTC' ) ); };
		ob_start();
		?>
<!DOCTYPE html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><title><?php echo esc_html( 'گزارش سئو — ' . get_bloginfo( 'name' ) . ' — ' . $rg['label'] ); ?></title>
<style>
@font-face { font-family: Vazirmatn; src: url(<?php echo esc_url( SSAI_URL . 'assets/fonts/Vazirmatn.woff2' ); ?>) format("woff2"); font-weight: 100 900; }
* { box-sizing: border-box; }
body { font-family: Vazirmatn, Tahoma, sans-serif; color: #1d2327; margin: 0; background: #f4f6fb; line-height: 1.8; }
.page { max-width: 840px; margin: 24px auto; background: #fff; padding: 34px 42px; border-radius: 14px; box-shadow: 0 2px 14px rgba(0,0,0,.06); }
header { display: flex; align-items: center; justify-content: space-between; gap: 16px; border-bottom: 3px solid <?php echo esc_attr( $color ); ?>; padding-bottom: 14px; margin-bottom: 22px; }
header img { max-height: 52px; max-width: 200px; } .logos { display: flex; gap: 14px; align-items: center; }
h1 { font-size: 21px; margin: 0; } h2 { font-size: 16px; color: <?php echo esc_attr( $color ); ?>; margin: 28px 0 10px; }
.muted { color: #646970; font-size: 13px; }
.exec { border-radius: 12px; padding: 16px 18px; margin-bottom: 8px; }
.exec .badge { display: inline-block; font-size: 12px; font-weight: 700; border-radius: 99px; padding: 2px 10px; color: #fff; margin-bottom: 6px; }
.exec .head { font-size: 17px; font-weight: 700; display: block; margin-bottom: 4px; }
.kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px; }
.kpi { border: 1px solid #e2e4e7; border-radius: 12px; padding: 12px 14px; } .kpi b { display: block; font-size: 24px; line-height: 1.4; } .kpi .t { font-size: 13px; color: #50575e; } .kpi span { display: block; font-size: 12px; }
.up { color: #1e7e34; } .down { color: #b32d2e; }
table { width: 100%; border-collapse: collapse; font-size: 13.5px; } th, td { text-align: right; padding: 7px 8px; border-bottom: 1px solid #eef0f2; } th { background: #f6f7f7; font-weight: 600; }
ul, ol { padding-inline-start: 20px; margin: 6px 0; } li { margin-bottom: 6px; }
.note { background: #f6f7fb; border-radius: 10px; padding: 12px 14px; white-space: pre-line; }
.tasks li::marker { content: "☐  "; }
.bar { display: flex; gap: 8px; justify-content: center; margin: 16px; } .bar button { font: inherit; padding: 8px 18px; border-radius: 8px; border: 0; background: <?php echo esc_attr( $color ); ?>; color: #fff; cursor: pointer; }
footer { margin-top: 30px; font-size: 12px; color: #8c8f94; text-align: center; border-top: 1px solid #eef0f2; padding-top: 12px; }
.appendix { page-break-before: always; }
@media print { body { background: #fff; } .page { box-shadow: none; margin: 0; max-width: none; padding: 0 8px; } .bar { display: none; } h2 { page-break-after: avoid; } table, .kpi, .exec { page-break-inside: avoid; } }
@media (max-width: 600px) { .page { padding: 20px 16px; margin: 0; border-radius: 0; } header { flex-direction: column; align-items: flex-start; } }
</style></head><body>
<?php if ( empty( $opts['no_bar'] ) ) : ?><div class="bar"><button onclick="window.print()">چاپ / ذخیره به‌صورت PDF</button></div><?php endif; ?>
<div class="page">
	<header>
		<div><h1><?php echo esc_html( 'گزارش سئو — ' . ( '' !== $s['name'] ? $s['name'] : get_bloginfo( 'name' ) ) ); ?></h1>
		<div class="muted"><?php echo esc_html( $rg['label'] . ' (' . $date( $rg['cur'][0] ) . ' تا ' . $date( $rg['cur'][1] ) . ') — ' . preg_replace( '#^https?://#', '', home_url() ) ); ?></div></div>
		<div class="logos">
			<?php if ( $s['logo'] ) : ?><img src="<?php echo esc_url( $s['logo'] ); ?>" alt=""><?php endif; ?>
			<?php if ( $w['logo'] ) : ?><img src="<?php echo esc_url( $w['logo'] ); ?>" alt=""><?php elseif ( $w['agency'] ) : ?><strong><?php echo esc_html( $w['agency'] ); ?></strong><?php endif; ?>
		</div>
	</header>

	<?php if ( $ai ) : $c = $st[ $status ]; ?>
		<div class="exec" style="background:<?php echo esc_attr( $c[2] ); ?>">
			<span class="badge" style="background:<?php echo esc_attr( $c[1] ); ?>"><?php echo esc_html( $c[0] ); ?></span>
			<?php if ( '' !== $ai['headline'] ) : ?><span class="head"><?php echo esc_html( $ai['headline'] ); ?></span><?php endif; ?>
			<div><?php echo esc_html( $ai['summary'] ); ?></div>
		</div>
	<?php endif; ?>
	<?php if ( $d['notes'] ) : ?>
		<div class="<?php echo $g ? 'muted' : 'note'; ?>" style="<?php echo $g ? '' : 'border:1px solid #dcdcde'; ?>"><?php echo esc_html( implode( ' ', $d['notes'] ) ); ?></div>
	<?php endif; ?>

	<h2>عددهای کلیدی</h2>
	<div class="kpis">
		<?php if ( $g && $g['cur'] ) : ?>
			<div class="kpi"><div class="t">بازدید از گوگل</div><b><?php echo self::n( $g['cur']['clicks'] ); // phpcs:ignore ?></b><?php echo $g['prev'] ? self::delta( $g['prev']['clicks'], $g['cur']['clicks'] ) : ''; // phpcs:ignore ?><?php echo $g['yoy'] && $g['yoy']['clicks'] ? self::delta( $g['yoy']['clicks'], $g['cur']['clicks'], 'نسبت به سال قبل' ) : ''; // phpcs:ignore ?></div>
			<div class="kpi"><div class="t">دفعات دیده‌شدن در گوگل</div><b><?php echo self::n( $g['cur']['impr'] ); // phpcs:ignore ?></b><?php echo $g['prev'] ? self::delta( $g['prev']['impr'], $g['cur']['impr'] ) : ''; // phpcs:ignore ?><?php echo $g['yoy'] && $g['yoy']['impr'] ? self::delta( $g['yoy']['impr'], $g['cur']['impr'], 'نسبت به سال قبل' ) : ''; // phpcs:ignore ?></div>
			<div class="kpi"><div class="t">جستجوهایی که در صفحه اول گوگل هستیم<?php echo isset( $g['source'] ) && 'import' === $g['source'] && $g['range'] ? '<br><small>(' . esc_html( $g['range'] ) . ')</small>' : ''; ?></div><b><?php echo self::n( $d['first_page'][0] ); // phpcs:ignore ?></b><?php echo self::delta( $d['first_page'][1], $d['first_page'][0] ); // phpcs:ignore ?></div>
		<?php endif; ?>
		<?php if ( $d['orders'] && $d['orders']['cur'] ) : $o = $d['orders']; ?>
			<div class="kpi"><div class="t">سفارش‌های فروشگاه (همه کانال‌ها)</div><b><?php echo self::n( $o['cur'][0] ); // phpcs:ignore ?></b><?php echo $o['prev'] ? self::delta( $o['prev'][0], $o['cur'][0] ) : ''; // phpcs:ignore ?><?php echo $o['yoy'] && $o['yoy'][0] ? self::delta( $o['yoy'][0], $o['cur'][0], 'نسبت به سال قبل' ) : ''; // phpcs:ignore ?></div>
			<div class="kpi"><div class="t">مبلغ فروش (همه کانال‌ها)</div><b style="font-size:19px"><?php echo self::n( $o['cur'][1] ) . ' ' . esc_html( html_entity_decode( $o['cur_sym'] ) ); // phpcs:ignore ?></b><?php echo $o['prev'] ? self::delta( $o['prev'][1], $o['cur'][1] ) : ''; // phpcs:ignore ?></div>
		<?php endif; ?>
		<?php if ( $d['work']['pages'] ) : ?>
			<div class="kpi"><div class="t">صفحه‌هایی که بهبود داده شد</div><b><?php echo self::n( $d['work']['pages'] ); // phpcs:ignore ?></b></div>
		<?php endif; ?>
	</div>
	<?php if ( $d['orders'] ) : ?><p class="muted">سفارش‌ها کل سفارش‌های فروشگاه است، نه فقط سفارش‌هایی که از گوگل آمده‌اند.</p><?php endif; ?>

	<?php if ( $g && ! empty( $g['trend'] ) ) : ?>
		<h2>روند بازدید ماهانه از گوگل</h2>
		<?php echo self::chart( $g['trend'], $color, $s['start'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
		<?php $last = end( $g['trend'] ); if ( $last && $last['days'] && $last['days'] < 25 ) : ?><p class="muted">ماه آخر ممکن است کامل نباشد (داده گوگل حدود ۳ روز عقب است).</p><?php endif; ?>
	<?php endif; ?>

	<?php if ( ! empty( $d['keywords'] ) ) : ?>
		<h2>جایگاه کلمات هدف در گوگل</h2>
		<table><thead><tr><th>کلمه</th><th>قبل</th><th>اکنون</th><th>وضعیت</th><th>بازدید</th></tr></thead><tbody>
		<?php foreach ( $d['keywords'] as $k ) : ?>
			<?php
			$now = $k['now'];
			$bef = $k['before'];
			$tag = null === $now ? '<span class="muted">' . ( isset( $g['source'] ) && 'import' === $g['source'] ? 'داده این دوره نیست' : 'در نتایج دیده نشد' ) . '</span>' : ( $now <= 3 ? '<span class="up">سه نتیجه اول</span>' : ( $now <= 10 ? '<span class="up">صفحه اول</span>' : ( $now <= 20 ? 'صفحه دوم' : 'دورتر' ) ) );
			$arr = null !== $now && null !== $bef && abs( $bef - $now ) >= 0.5 ? ( $now < $bef ? ' <span class="up">▲</span>' : ' <span class="down">▼</span>' ) : '';
			?>
			<tr><td><?php echo esc_html( $k['kw'] ); ?></td><td><?php echo null === $bef ? '—' : self::n( round( $bef ) ); // phpcs:ignore ?></td><td><?php echo null === $now ? '—' : self::n( round( $now ) ) . $arr; // phpcs:ignore ?></td><td><?php echo $tag; // phpcs:ignore ?></td><td><?php echo self::n( $k['clicks'] ); // phpcs:ignore ?></td></tr>
		<?php endforeach; ?>
		</tbody></table>
		<p class="muted">عدد «جایگاه» میانگین رتبه در نتایج گوگل است (۱ یعنی اولین نتیجه).</p>
	<?php endif; ?>

	<?php if ( $d['work']['groups'] ) : ?>
		<h2>کارهایی که انجام شد</h2>
		<ul>
		<?php foreach ( $d['work']['groups'] as $wg ) : ?>
			<li><?php echo esc_html( $wg['label'] . ' — ' . number_format_i18n( $wg['pages'] ) . ' صفحه' ); ?></li>
		<?php endforeach; ?>
		</ul>
		<?php $ef = $d['work']['effect']; if ( $ef['n'] >= 3 ) : ?>
			<p><?php echo esc_html( sprintf( 'اثر اندازه‌گیری‌شده: صفحه‌هایی که تغییرشان دست‌کم دو هفته داده دارد، در مجموع از %s به %s بازدید رسیدند (%s).', number_format_i18n( $ef['before'] ), number_format_i18n( $ef['after'] ), null === self::pct( $ef['before'], $ef['after'] ) ? '—' : sprintf( '%+d٪', self::pct( $ef['before'], $ef['after'] ) ) ) ); ?></p>
		<?php endif; ?>
	<?php endif; ?>

	<?php if ( $ai && $ai['happened'] ) : ?>
		<h2>چه شد و چرا</h2>
		<ul>
		<?php foreach ( $ai['happened'] as $h ) : ?>
			<li><strong><?php echo esc_html( $h['text'] ); ?></strong><?php echo '' !== $h['reason'] ? '<br><span class="muted">' . esc_html( $h['reason'] ) . '</span>' : ''; ?></li>
		<?php endforeach; ?>
		</ul>
	<?php endif; ?>

	<?php if ( $ai && $ai['plan'] ) : ?>
		<h2>برنامه دوره بعد</h2>
		<ol>
		<?php foreach ( $ai['plan'] as $p ) : ?>
			<li><?php echo esc_html( $p['task'] ); ?><?php echo '' !== $p['expected'] ? '<br><span class="muted">نتیجه مورد انتظار: ' . esc_html( $p['expected'] ) . '</span>' : ''; ?></li>
		<?php endforeach; ?>
		</ol>
	<?php endif; ?>

	<?php
	$tasks = array_filter( array_map( 'trim', preg_split( '/\R/u', (string) $dr['tasks'] ) ) );
	if ( ! $tasks && $ai ) {
		$tasks = $ai['client_tasks'];
	}
	?>
	<?php if ( $tasks ) : ?>
		<h2>کارهایی که از شما لازم داریم</h2>
		<ul class="tasks">
		<?php foreach ( $tasks as $t ) : ?><li><?php echo esc_html( $t ); ?></li><?php endforeach; ?>
		</ul>
	<?php endif; ?>

	<?php if ( '' !== trim( (string) $dr['note'] ) ) : ?>
		<h2>یادداشت</h2>
		<div class="note"><?php echo esc_html( $dr['note'] ); ?></div>
	<?php endif; ?>

	<?php if ( $g && ! empty( $g['queries'] ) ) : ?>
		<div class="appendix">
			<h2>پیوست: جزئیات</h2>
			<?php
			$q = $g['queries'];
			uasort( $q, function ( $a, $b ) { return $b[0] * 1000 + $b[1] - ( $a[0] * 1000 + $a[1] ); } );
			?>
			<h3 style="font-size:14px">پرکلیک‌ترین جستجوها<?php echo isset( $g['source'] ) && 'import' === $g['source'] && $g['range'] ? ' <small class="muted">(بازه خروجی: ' . esc_html( $g['range'] ) . ')</small>' : ''; ?></h3>
			<table><thead><tr><th>جستجو</th><th>بازدید</th><th>دفعات دیده‌شدن</th><th>جایگاه</th></tr></thead><tbody>
			<?php foreach ( array_slice( $q, 0, 15, true ) as $k => $v ) : ?>
				<tr><td><?php echo esc_html( $k ); ?></td><td><?php echo self::n( $v[0] ); // phpcs:ignore ?></td><td><?php echo self::n( $v[1] ); // phpcs:ignore ?></td><td><?php echo self::n( $v[2], 1 ); // phpcs:ignore ?></td></tr>
			<?php endforeach; ?>
			</tbody></table>
			<?php if ( ! empty( $d['top_pages'] ) ) : ?>
				<h3 style="font-size:14px">پربازدیدترین صفحه‌ها<?php echo isset( $g['source'] ) && 'import' === $g['source'] && $g['range'] ? ' <small class="muted">(بازه خروجی: ' . esc_html( $g['range'] ) . ')</small>' : ''; ?></h3>
				<table><thead><tr><th>صفحه</th><th>بازدید</th><th>دوره قبل</th></tr></thead><tbody>
				<?php foreach ( $d['top_pages'] as $p ) : ?>
					<tr><td><?php echo esc_html( rawurldecode( (string) wp_parse_url( $p['url'], PHP_URL_PATH ) ) ); ?></td><td><?php echo self::n( $p['clicks'] ); // phpcs:ignore ?></td><td><?php echo self::n( $p['prev'] ); // phpcs:ignore ?></td></tr>
				<?php endforeach; ?>
				</tbody></table>
			<?php endif; ?>
			<h3 style="font-size:14px">واژه‌نامه</h3>
			<ul class="muted">
				<li><b>بازدید از گوگل:</b> تعداد دفعاتی که کسی در نتایج گوگل روی سایت کلیک کرده است.</li>
				<li><b>دفعات دیده‌شدن:</b> تعداد دفعاتی که سایت در نتایج جستجوی کسی نمایش داده شده (حتی اگر کلیک نکرده باشد).</li>
				<li><b>جایگاه:</b> میانگین رتبه سایت در نتایج؛ ۱ تا ۱۰ یعنی صفحه اول گوگل.</li>
				<li><b>صفحه اول گوگل:</b> ده نتیجه اولی که بیشترِ مردم فقط همان‌ها را می‌بینند.</li>
			</ul>
		</div>
	<?php endif; ?>

	<footer><?php echo esc_html( ( $w['agency'] ? $w['agency'] . ' — ' : '' ) . 'تهیه‌شده در ' . SSAI_Persian::display_date( 'Y/m/d' ) . ( $w['agency_url'] ? ' — ' . preg_replace( '#^https?://#', '', $w['agency_url'] ) : '' ) ); ?></footer>
</div></body></html>
		<?php
		return ob_get_clean();
	}

	/* ------------------------------------------------------------ Archive, e-mail */

	/** Save a snapshot to the archive. @return int post id */
	public static function finalize( $key, $type, $send = false ) {
		// One build at a time: a second click (or a retry while the first request is still running) waits.
		if ( get_transient( 'ssai_emp_lock' ) ) {
			return new WP_Error( 'ssai_emp_busy', 'گزارش دیگری همین حالا در حال ساخت است؛ یکی دو دقیقه بعد دوباره امتحان کنید.' );
		}
		set_transient( 'ssai_emp_lock', 1, 5 * MINUTE_IN_SECONDS );
		$r = self::build_archive( $key, $type, $send );
		delete_transient( 'ssai_emp_lock' );
		return $r;
	}

	/*
	 * Archive lookups go straight to the database and always check the post type. WP_Query / get_posts
	 * can be changed by other plugins (pre_get_posts) and then return unrelated posts — those must never
	 * be renamed or deleted here.
	 */

	/** Newest archive ids. */
	public static function archive_ids( $limit = 30 ) {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s ORDER BY post_date_gmt DESC, ID DESC LIMIT %d", self::CPT, $limit ) ) ); // phpcs:ignore WordPress.DB
	}

	/** Newest archive id with a meta value, or 0. */
	public static function find_by_meta( $meta_key, $value ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = %s AND m.meta_key = %s AND m.meta_value = %s ORDER BY p.ID DESC LIMIT 1", self::CPT, $meta_key, $value ) ); // phpcs:ignore WordPress.DB
	}

	/** True only for a real archive entry. */
	public static function is_archive( $id ) {
		$p = get_post( (int) $id );
		return $p && self::CPT === $p->post_type;
	}

	/** The archived report of a period, if any (newest). */
	public static function archived( $key, $type ) {
		return self::find_by_meta( '_ssai_period', $type . ':' . $key );
	}

	private static function build_archive( $key, $type, $send ) {
		$d  = self::data( $key, $type );
		$dr = self::draft( $key, $type );
		if ( ! $dr['ai'] && self::settings()['ai'] && SSAI_Settings::chain() ) {
			$ai = self::ai_summary( $d );
			if ( ! is_wp_error( $ai ) ) {
				$dr['ai'] = $ai;
				self::set_draft( $key, $type, $dr );
			}
		}
		$html  = self::render( $d, $dr );
		$title = ( 'quarter' === $type ? 'گزارش فصلی ' : 'گزارش ' ) . $d['range']['label'];
		// One archive entry per period: finalizing again updates it and keeps the link the employer already has.
		$id = self::archived( $key, $type );
		if ( $id && self::is_archive( $id ) ) {
			wp_update_post( array( 'ID' => $id, 'post_title' => $title ) );
		} else {
			$id = wp_insert_post(
				array(
					'post_type'    => self::CPT,
					'post_status'  => 'private',
					'post_title'   => $title,
					'post_content' => '',
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			update_post_meta( $id, '_ssai_token', wp_generate_password( 32, false, false ) );
		}
		update_post_meta( $id, '_ssai_html', wp_slash( $html ) ); // Kept out of post_content so no filter touches the markup.
		update_post_meta( $id, '_ssai_updated', time() );
		update_post_meta( $id, '_ssai_period', $type . ':' . $key );
		update_post_meta( $id, '_ssai_brief', wp_slash( wp_json_encode( array( 'label' => $d['range']['label'], 'ai' => $dr['ai'], 'gsc' => $d['gsc'] ? array( 'cur' => $d['gsc']['cur'], 'prev' => $d['gsc']['prev'] ) : null ), JSON_UNESCAPED_UNICODE ) ) );
		if ( $send ) {
			$r = self::email( $id );
			update_post_meta( $id, '_ssai_sent', is_wp_error( $r ) ? 'error: ' . $r->get_error_message() : (string) time() );
		}
		return $id;
	}

	public static function link( $id ) {
		return add_query_arg( array( 'action' => 'ssai_emp_view', 'r' => (int) $id, 'k' => get_post_meta( $id, '_ssai_token', true ) ), admin_url( 'admin-post.php' ) );
	}

	public static function recipients() {
		return array_values( array_filter( array_map( 'trim', preg_split( '/[\s,،;]+/u', (string) self::settings()['emails'] ) ), 'is_email' ) );
	}

	/** Short HTML e-mail (works in mail apps) with the link to the full report. @return true|WP_Error */
	public static function email( $id ) {
		$to = self::recipients();
		if ( ! $to ) {
			return new WP_Error( 'ssai_emp_mail', 'ایمیل کارفرما در تنظیمات گزارش کارفرما وارد نشده است.' );
		}
		$b     = json_decode( (string) get_post_meta( $id, '_ssai_brief', true ), true );
		$w     = SSAI_More::wl();
		$c     = $w['color'] ? $w['color'] : '#2271b1';
		$name  = '' !== self::settings()['name'] ? self::settings()['name'] : get_bloginfo( 'name' );
		$body  = '<div dir="rtl" style="font-family:Tahoma,Arial,sans-serif;font-size:14px;line-height:1.9;color:#1d2327;max-width:600px">';
		$body .= '<h2 style="font-size:18px;margin:0 0 8px;color:' . esc_attr( $c ) . '">' . esc_html( 'گزارش سئو ' . $b['label'] . ' — ' . $name ) . '</h2>';
		if ( ! empty( $b['ai'] ) ) {
			$body .= '<p style="font-weight:bold;margin:0">' . esc_html( $b['ai']['headline'] ) . '</p><p>' . esc_html( $b['ai']['summary'] ) . '</p>';
		}
		if ( ! empty( $b['gsc']['cur'] ) ) {
			$p     = ! empty( $b['gsc']['prev']['clicks'] ) ? sprintf( ' (%+d٪ نسبت به دوره قبل)', round( ( $b['gsc']['cur']['clicks'] - $b['gsc']['prev']['clicks'] ) / $b['gsc']['prev']['clicks'] * 100 ) ) : '';
			$body .= '<p>' . esc_html( 'بازدید از گوگل: ' . number_format_i18n( $b['gsc']['cur']['clicks'] ) . $p ) . '</p>';
		}
		$body .= '<p><a href="' . esc_url( self::link( $id ) ) . '" style="display:inline-block;background:' . esc_attr( $c ) . ';color:#fff;padding:10px 18px;border-radius:8px;text-decoration:none">مشاهده گزارش کامل</a></p>';
		$body .= '<p style="color:#646970;font-size:12px">در صفحه گزارش با دکمه «چاپ / ذخیره به‌صورت PDF» نسخه PDF بگیرید.' . ( $w['agency'] ? '<br>' . esc_html( $w['agency'] ) : '' ) . '</p></div>';
		$ok    = wp_mail( $to, 'گزارش سئو ' . $b['label'] . ' — ' . $name, $body, array( 'Content-Type: text/html; charset=UTF-8' ) );
		return $ok ? true : new WP_Error( 'ssai_emp_mail', 'ایمیل ارسال نشد (تنظیمات ارسال ایمیل سرور را بررسی کنید).' );
	}

	/** Daily: on the chosen day of the month, finalize and send last month's report (once). */
	public static function cron() {
		$s = self::settings();
		if ( ! $s['auto'] || ! self::recipients() ) {
			return;
		}
		$j            = self::jalali();
		$today        = self::month_of( time(), $j );
		$dnow         = $j ? SSAI_Persian::to_jalali( (int) gmdate( 'Y' ), (int) gmdate( 'n' ), (int) gmdate( 'j' ) )[2] : (int) gmdate( 'j' );
		if ( $dnow < (int) $s['day'] ) {
			return;
		}
		list( $y, $m ) = self::month_add( $today[0], $today[1], -1 );
		$type         = 'quarter' === $s['type'] ? 'quarter' : 'month';
		if ( 'quarter' === $type && 0 !== $m % 3 ) {
			return; // Quarterly reports after months 3, 6, 9, 12.
		}
		$key  = sprintf( '%04d-%02d', $y, $m );
		if ( self::find_by_meta( '_ssai_auto', $type . ':' . $key ) ) {
			return;
		}
		if ( self::archived( $key, $type ) && get_post_meta( self::archived( $key, $type ), '_ssai_auto', true ) ) {
			return;
		}
		$id = self::finalize( $key, $type, true );
		if ( ! is_wp_error( $id ) ) {
			update_post_meta( $id, '_ssai_auto', $type . ':' . $key );
		}
	}

	/* ------------------------------------------------------------ Requests */

	private static function check( $action ) {
		check_admin_referer( $action );
		if ( ! current_user_can( 'ssai_reports' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
	}

	private static function period_in() {
		$key  = isset( $_REQUEST['key'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$type = isset( $_REQUEST['type'] ) && 'quarter' === $_REQUEST['type'] ? 'quarter' : 'month'; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! preg_match( '/^\d{4}-\d{2}$/', $key ) ) {
			$key = (string) key( self::months( 1 ) );
		}
		return array( $key, $type );
	}

	private static function back( $args ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function save_settings() {
		self::check( 'ssai_emp_settings' );
		$in = isset( $_POST['s'] ) && is_array( $_POST['s'] ) ? wp_unslash( $_POST['s'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$st = isset( $in['start'] ) ? sanitize_text_field( $in['start'] ) : '';
		update_option(
			self::OPT,
			array(
				'name'     => isset( $in['name'] ) ? sanitize_text_field( $in['name'] ) : '',
				'logo'     => isset( $in['logo'] ) ? esc_url_raw( $in['logo'] ) : '',
				'emails'   => isset( $in['emails'] ) ? sanitize_text_field( $in['emails'] ) : '',
				'keywords' => isset( $in['keywords'] ) ? array_slice( array_values( array_filter( array_map( 'sanitize_text_field', preg_split( '/\R/u', (string) $in['keywords'] ) ) ) ), 0, 20 ) : array(),
				'start'    => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $st ) ? $st : '',
				'type'     => isset( $in['type'] ) && 'quarter' === $in['type'] ? 'quarter' : 'month',
				'auto'     => empty( $in['auto'] ) ? 0 : 1,
				'day'      => isset( $in['day'] ) ? max( 1, min( 28, absint( $in['day'] ) ) ) : 3,
				'ai'       => empty( $in['ai'] ) ? 0 : 1,
			),
			false
		);
		self::back( array( 'msg' => rawurlencode( 'تنظیمات ذخیره شد.' ) ) );
	}

	public static function save_draft() {
		self::check( 'ssai_emp_draft' );
		list( $key, $type ) = self::period_in();
		$dr          = self::draft( $key, $type );
		$dr['note']  = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		$dr['tasks'] = isset( $_POST['tasks'] ) ? sanitize_textarea_field( wp_unslash( $_POST['tasks'] ) ) : '';
		if ( ! empty( $_POST['clear_ai'] ) ) {
			$dr['ai'] = null;
		}
		self::set_draft( $key, $type, $dr );
		self::back( array( 'key' => $key, 'type' => $type, 'msg' => rawurlencode( 'پیش‌نویس ذخیره شد.' ) ) );
	}

	public static function preview() {
		self::check( 'ssai_emp_preview' );
		list( $key, $type ) = self::period_in();
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore
		}
		header( 'Content-Type: text/html; charset=utf-8' );
		echo self::render( self::data( $key, $type ), self::draft( $key, $type ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	public static function finalize_request() {
		self::check( 'ssai_emp_final' );
		list( $key, $type ) = self::period_in();
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
		$send = ! empty( $_POST['send'] );
		$id   = self::finalize( $key, $type, $send );
		if ( is_wp_error( $id ) ) {
			self::back( array( 'key' => $key, 'type' => $type, 'msg' => rawurlencode( '✗ ' . $id->get_error_message() ) ) );
		}
		$sent = (string) get_post_meta( $id, '_ssai_sent', true );
		$msg  = $send ? ( 0 === strpos( $sent, 'error' ) ? '✗ در آرشیو ذخیره شد ولی ' . substr( $sent, 7 ) : '✓ ذخیره و برای کارفرما ایمیل شد.' ) : '✓ در آرشیو ذخیره شد.';
		self::back( array( 'key' => $key, 'type' => $type, 'msg' => rawurlencode( $msg ) ) );
	}

	public static function delete_request() {
		self::check( 'ssai_emp_delete' );
		$id = isset( $_GET['r'] ) ? absint( $_GET['r'] ) : 0;
		if ( $id && self::CPT === get_post_type( $id ) ) {
			wp_delete_post( $id, true );
		}
		self::back( array( 'msg' => rawurlencode( 'گزارش و لینک آن حذف شد.' ) ) );
	}

	/** Keep the newest archived report of each period; remove duplicates and broken entries. */
	public static function cleanup() {
		global $wpdb;
		$seen  = array();
		$found = 0;
		$del   = 0;
		$fail  = 0;
		// Straight from the database, every status: nothing can hide a row from the clean-up.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s ORDER BY ID DESC", self::CPT ) ); // phpcs:ignore WordPress.DB
		foreach ( (array) $ids as $id ) {
			$id = (int) $id;
			$found++;
			$p    = (string) get_post_meta( $id, '_ssai_period', true );
			$html = (string) get_post_meta( $id, '_ssai_html', true );
			$tok  = (string) get_post_meta( $id, '_ssai_token', true );
			if ( '' === $p || '' === $html || '' === $tok || isset( $seen[ $p ] ) ) {
				if ( wp_delete_post( $id, true ) ) {
					$del++;
				} else {
					// Another plugin blocked the delete (pre_delete_post): remove the row and its meta directly.
					$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $id ) ); // phpcs:ignore WordPress.DB
					$ok = $wpdb->delete( $wpdb->posts, array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB
					clean_post_cache( $id );
					$ok ? $del++ : $fail++;
				}
			} else {
				$seen[ $p ] = true;
			}
		}
		return array( 'found' => $found, 'deleted' => $del, 'failed' => $fail );
	}

	public static function cleanup_request() {
		self::check( 'ssai_emp_cleanup' );
		$n = self::cleanup();
		self::back( array( 'msg' => rawurlencode( sprintf( 'در آرشیو %s ردیف بود؛ %s ردیف تکراری یا ناقص حذف شد%s. از هر دوره فقط جدیدترین ماند.', number_format_i18n( $n['found'] ), number_format_i18n( $n['deleted'] ), $n['failed'] ? '، ' . number_format_i18n( $n['failed'] ) . ' ردیف حذف نشد' : '' ) ) ) );
	}

	/** Archived report by its private link (no login needed). */
	public static function public_view() {
		$id  = isset( $_GET['r'] ) ? absint( $_GET['r'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$tok = isset( $_GET['k'] ) ? sanitize_text_field( wp_unslash( $_GET['k'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$ok  = $id && self::CPT === get_post_type( $id ) && '' !== $tok && hash_equals( (string) get_post_meta( $id, '_ssai_token', true ), $tok );
		if ( ! $ok ) {
			status_header( 404 );
			wp_die( 'گزارش پیدا نشد یا لینک آن منقضی شده است.', 'گزارش', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		echo get_post_meta( $id, '_ssai_html', true ); // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped by render().
		exit;
	}

	/* ------------------------------------------------------------ Screen */

	public static function page() {
		if ( ! current_user_can( 'ssai_reports' ) ) {
			return;
		}
		$s                  = self::settings();
		list( $key, $type ) = self::period_in();
		if ( ! isset( $_GET['type'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$type = $s['type'];
		}
		$dr     = self::draft( $key, $type );
		$months = self::months( 13 );
		$msg    = isset( $_GET['msg'] ) ? sanitize_text_field( wp_unslash( $_GET['msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$post   = admin_url( 'admin-post.php' );
		$arch   = array_values( array_filter( array_map( 'get_post', self::archive_ids( 30 ) ) ) );
		?>
		<div class="wrap ssai ssai-report" dir="rtl">
			<h1>گزارش کارفرما</h1>
			<hr class="wp-header-end">
			<?php if ( '' !== $msg ) : ?><div class="notice notice-info is-dismissible"><p><?php echo esc_html( $msg ); ?></p></div><?php endif; ?>

			<?php if ( ! SSAI_GSC::connected() ) : ?>
				<?php $daily = SSAI_GSC_Import::daily(); ?>
				<div class="notice notice-info inline"><p><strong>منبع داده: خروجی‌های واردشده سرچ کنسول.</strong> <?php echo $daily ? esc_html( sprintf( 'آرشیو روزانه از %s تا %s (%s روز).', SSAI_Persian::display_date( 'Y/m/d', strtotime( min( array_keys( $daily ) ) . ' 12:00 UTC' ) ), SSAI_Persian::display_date( 'Y/m/d', strtotime( max( array_keys( $daily ) ) . ' 12:00 UTC' ) ), number_format_i18n( count( $daily ) ) ) ) : 'هنوز خروجی کل سایتی وارد نشده است.'; ?> هر خروجی کل سایت که وارد می‌کنید روزهای خودش را به این آرشیو اضافه می‌کند. بهترین روش: یک بار بازه «Last 16 months» و بعد هر هفته «Last 3 months» را export و وارد کنید. بازدید ماه، مقایسه‌ها و نمودار از این آرشیو دقیق حساب می‌شوند؛ جستجوها و صفحه‌ها از آخرین خروجی می‌آیند. اتصال مستقیم سرچ کنسول دقیق‌تر است و ایمپورت لازم ندارد.</p></div>
			<?php endif; ?>
			<section class="ssai-card">
				<p class="description">گزارش ساده و کوتاه برای کارفرمایی که سئو نمی‌داند: خلاصه با وضعیت رنگی، عددهای کلیدی در برابر دوره قبل و سال قبل، روند ۱۲ ماهه، جایگاه کلمات هدف، کارهای انجام‌شده و اثرشان، برنامه دوره بعد، کارهایی که از کارفرما لازم است و یادداشت شما. برند و لوگوی شما از «تنظیمات بیشتر › برند» می‌آید.</p>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
					<select name="type"><option value="month" <?php selected( $type, 'month' ); ?>>ماهانه</option><option value="quarter" <?php selected( $type, 'quarter' ); ?>>فصلی (۳ ماه)</option></select>
					<select name="key"><?php foreach ( $months as $k => $l ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $key, $k ); ?>><?php echo esc_html( $l ); ?></option><?php endforeach; ?></select>
					<button class="button">انتخاب</button>
					<span class="description"><?php echo esc_html( 'بازه: ' . self::range( $key, $type )['label'] ); ?></span>
				</form>
			</section>

			<section class="ssai-card">
				<h2>۱. خلاصه برای کارفرما (هوش مصنوعی)</h2>
				<?php if ( $dr['ai'] ) : ?>
					<p><strong><?php echo esc_html( $dr['ai']['headline'] ); ?></strong> <span class="description">(<?php echo esc_html( array( 'up' => 'رو به رشد', 'flat' => 'ثابت', 'down' => 'افت', 'nodata' => 'بدون آمار گوگل' )[ $dr['ai']['status'] ] ); ?>)</span></p>
					<p><?php echo esc_html( $dr['ai']['summary'] ); ?></p>
				<?php else : ?>
					<p class="description">هنوز ساخته نشده. اگر نسازید، موقع «نهایی کردن» خودکار ساخته می‌شود.</p>
				<?php endif; ?>
				<p><button type="button" class="button" id="ssai-emp-ai" data-key="<?php echo esc_attr( $key ); ?>" data-type="<?php echo esc_attr( $type ); ?>"><?php echo $dr['ai'] ? 'ساخت دوباره خلاصه' : 'ساخت خلاصه با هوش مصنوعی'; ?></button> <span id="ssai-emp-ai-out" class="description" role="status"></span></p>
			</section>

			<section class="ssai-card">
				<h2>۲. یادداشت شما و کارهای کارفرما</h2>
				<form method="post" action="<?php echo esc_url( $post ); ?>">
					<input type="hidden" name="action" value="ssai_emp_draft"><input type="hidden" name="key" value="<?php echo esc_attr( $key ); ?>"><input type="hidden" name="type" value="<?php echo esc_attr( $type ); ?>">
					<?php wp_nonce_field( 'ssai_emp_draft' ); ?>
					<p><label><strong>یادداشت</strong> (اختیاری؛ تشکر، توضیح، خبر خاص)<br><textarea name="note" rows="3" class="large-text"><?php echo esc_textarea( $dr['note'] ); ?></textarea></label></p>
					<p><label><strong>کارهایی که از کارفرما لازم است</strong> (هر خط یک کار؛ اگر خالی بماند، پیشنهاد هوش مصنوعی استفاده می‌شود)<br><textarea name="tasks" rows="3" class="large-text" placeholder="مثلاً: عکس واقعی از مطب برای صفحه خدمات بفرستید"><?php echo esc_textarea( $dr['tasks'] ); ?></textarea></label></p>
					<?php if ( $dr['ai'] && $dr['ai']['client_tasks'] ) : ?><p class="description">پیشنهاد هوش مصنوعی: <?php echo esc_html( implode( '؛ ', $dr['ai']['client_tasks'] ) ); ?></p><?php endif; ?>
					<p><button class="button">ذخیره پیش‌نویس</button></p>
				</form>
			</section>

			<section class="ssai-card">
				<h2>۳. پیش‌نمایش، ذخیره و ارسال</h2>
				<p>
					<a class="button" target="_blank" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'ssai_emp_preview', 'key' => $key, 'type' => $type ), $post ), 'ssai_emp_preview' ) ); ?>">پیش‌نمایش / چاپ و PDF</a>
				</p>
				<form method="post" action="<?php echo esc_url( $post ); ?>" style="display:inline">
					<input type="hidden" name="action" value="ssai_emp_final"><input type="hidden" name="key" value="<?php echo esc_attr( $key ); ?>"><input type="hidden" name="type" value="<?php echo esc_attr( $type ); ?>">
					<?php wp_nonce_field( 'ssai_emp_final' ); ?>
					<button class="button button-primary ssai-emp-final">نهایی کردن و ذخیره در آرشیو</button>
					<button class="button" name="send" value="1" <?php disabled( ! self::recipients() ); ?> onclick="return confirm('گزارش نهایی و برای <?php echo esc_attr( implode( '، ', self::recipients() ) ); ?> ایمیل شود؟');">نهایی کردن و ایمیل به کارفرما</button>
				</form>
				<p class="description">نسخه نهایی در آرشیو می‌ماند و یک لینک خصوصی دارد که کارفرما بدون ورود به سایت می‌تواند باز کند (و از همان‌جا PDF بگیرد). ایمیل شامل خلاصه و دکمه «مشاهده گزارش کامل» است. ساخت فایل PDF روی سرور فارسی را درست نشان نمی‌دهد؛ برای همین PDF با «چاپ › ذخیره به‌صورت PDF» مرورگر گرفته می‌شود.</p>
				<?php if ( $arch ) : ?>
					<?php if ( count( $arch ) > 1 ) : ?>
						<p><a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'ssai_emp_cleanup' ), $post ), 'ssai_emp_cleanup' ) ); ?>" onclick="return confirm('از هر دوره فقط جدیدترین گزارش بماند و تکراری‌ها و گزارش‌های خراب حذف شوند؟ لینک گزارش‌های حذف‌شده دیگر کار نمی‌کند.');">حذف گزارش‌های تکراری</a></p>
					<?php endif; ?>
					<table class="widefat striped" style="margin-top:10px"><thead><tr><th>گزارش</th><th>تاریخ ساخت</th><th>ایمیل</th><th>لینک کارفرما</th><th></th></tr></thead><tbody>
					<?php foreach ( $arch as $a ) : ?>
						<?php $sent = (string) get_post_meta( $a->ID, '_ssai_sent', true ); ?>
						<tr>
							<?php
							$pt = trim( $a->post_title );
							if ( '' === $pt ) {
								$pp = explode( ':', (string) get_post_meta( $a->ID, '_ssai_period', true ) );
								$pt = 2 === count( $pp ) && preg_match( '/^\d{4}-\d{2}$/', $pp[1] ) ? 'گزارش ' . self::range( $pp[1], $pp[0] )['label'] : '(بدون عنوان — احتمالاً ناقص)';
							}
							?>
							<td><?php echo esc_html( $pt ); ?><?php echo get_post_meta( $a->ID, '_ssai_auto', true ) ? ' <span class="description">(خودکار)</span>' : ''; ?></td>
							<td><?php echo esc_html( SSAI_Persian::display_date( 'Y/m/d H:i', strtotime( $a->post_date_gmt . ' UTC' ) ) ); ?></td>
							<td><?php echo '' === $sent ? '—' : ( 0 === strpos( $sent, 'error' ) ? '<span class="ssai-down">' . esc_html( substr( $sent, 7 ) ) . '</span>' : esc_html( '✓ ' . SSAI_Persian::display_date( 'Y/m/d', (int) $sent ) ) ); ?></td>
							<?php if ( '' === (string) get_post_meta( $a->ID, '_ssai_token', true ) || '' === (string) get_post_meta( $a->ID, '_ssai_html', true ) ) : ?>
								<td><span class="ssai-down">ناقص (ساخت آن کامل نشده)</span></td>
							<?php else : ?>
								<td><a href="<?php echo esc_url( self::link( $a->ID ) ); ?>" target="_blank">باز کردن</a> · <a href="#" class="ssai-emp-copy" data-link="<?php echo esc_attr( self::link( $a->ID ) ); ?>">کپی لینک</a></td>
							<?php endif; ?>
							<td><a class="ssai-down" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'ssai_emp_delete', 'r' => $a->ID ), $post ), 'ssai_emp_delete' ) ); ?>" onclick="return confirm('این گزارش و لینک آن حذف شود؟ کارفرما دیگر نمی‌تواند آن را باز کند.');">حذف</a></td>
						</tr>
					<?php endforeach; ?>
					</tbody></table>
				<?php endif; ?>
			</section>

			<?php
			global $wpdb;
			$diag_counts = $wpdb->get_results( $wpdb->prepare( "SELECT post_status, COUNT(*) AS n, MIN(post_date_gmt) AS first, MAX(post_date_gmt) AS last FROM {$wpdb->posts} WHERE post_type = %s GROUP BY post_status", self::CPT ) ); // phpcs:ignore WordPress.DB
			$diag_rows   = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_status, post_date_gmt, post_modified_gmt, CHAR_LENGTH(post_title) AS tl, post_author, post_parent FROM {$wpdb->posts} WHERE post_type = %s ORDER BY ID DESC LIMIT 5", self::CPT ) ); // phpcs:ignore WordPress.DB
			?>
			<details class="ssai-card">
				<summary>اطلاعات عیب‌یابی آرشیو</summary>
				<p class="description">برای بررسی مشکل ردیف‌های ناقص؛ از این بخش عکس بگیرید و بفرستید.</p>
				<pre dir="ltr" style="white-space:pre-wrap;font-size:12px"><?php
				echo esc_html( 'version ' . SSAI_VERSION . ' | now(UTC) ' . gmdate( 'Y-m-d H:i:s' ) . ' | lock ' . ( get_transient( 'ssai_emp_lock' ) ? 'on' : 'off' ) . ' | auto ' . (int) $s['auto'] . ' | next cron ' . ( wp_next_scheduled( self::CRON ) ? gmdate( 'Y-m-d H:i', wp_next_scheduled( self::CRON ) ) : '-' ) . ' | object cache ' . ( wp_using_ext_object_cache() ? 'external' : 'none' ) . "\n" );
				foreach ( (array) $diag_counts as $c ) {
					echo esc_html( sprintf( "status=%s count=%d first=%s last=%s\n", $c->post_status, $c->n, $c->first, $c->last ) );
				}
				foreach ( (array) $diag_rows as $r ) {
					$mk = $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->postmeta} WHERE post_id = %d", $r->ID ) ); // phpcs:ignore WordPress.DB
					echo esc_html( sprintf( "#%d %s date=%s mod=%s title_len=%d author=%d parent=%d meta=[%s]\n", $r->ID, $r->post_status, $r->post_date_gmt, $r->post_modified_gmt, $r->tl, $r->post_author, $r->post_parent, implode( ',', $mk ) ) );
				}
				?></pre>
			</details>

			<details class="ssai-card" <?php echo '' === $s['emails'] && ! $s['keywords'] ? 'open' : ''; ?>>
				<summary><strong>تنظیمات گزارش کارفرما</strong></summary>
				<form method="post" action="<?php echo esc_url( $post ); ?>">
					<input type="hidden" name="action" value="ssai_emp_settings">
					<?php wp_nonce_field( 'ssai_emp_settings' ); ?>
					<table class="form-table" role="presentation">
						<tr><th>نام کارفرما / کسب‌وکار</th><td><input type="text" name="s[name]" class="regular-text" value="<?php echo esc_attr( $s['name'] ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>"></td></tr>
						<tr><th>لوگوی کارفرما</th><td><input type="url" name="s[logo]" class="large-text" dir="ltr" value="<?php echo esc_attr( $s['logo'] ); ?>" placeholder="https://…/logo.png"></td></tr>
						<tr><th>ایمیل کارفرما</th><td><input type="text" name="s[emails]" class="large-text" dir="ltr" value="<?php echo esc_attr( $s['emails'] ); ?>"><p class="description">چند ایمیل را با ویرگول جدا کنید.</p></td></tr>
						<tr><th>کلمات هدف</th><td><textarea name="s[keywords]" rows="5" class="large-text" placeholder="هر خط یک کلمه (تا ۲۰ کلمه)"><?php echo esc_textarea( implode( "\n", (array) $s['keywords'] ) ); ?></textarea><p class="description">کلماتی که با کارفرما توافق کرده‌اید. اگر خالی باشد، فهرست دستی بخش «رتبه» یا کلمه کلیدی صفحه‌ها استفاده می‌شود.</p></td></tr>
						<tr><th>تاریخ شروع همکاری</th><td><input type="date" name="s[start]" value="<?php echo esc_attr( $s['start'] ); ?>"><p class="description">روی نمودار روند علامت زده می‌شود (میلادی).</p></td></tr>
						<tr><th>نوع پیش‌فرض</th><td><select name="s[type]"><option value="month" <?php selected( $s['type'], 'month' ); ?>>ماهانه</option><option value="quarter" <?php selected( $s['type'], 'quarter' ); ?>>فصلی</option></select></td></tr>
						<tr><th>خلاصه هوش مصنوعی</th><td><label><input type="checkbox" name="s[ai]" value="1" <?php checked( (bool) $s['ai'] ); ?>> اگر خلاصه ساخته نشده باشد، موقع نهایی کردن خودکار ساخته شود</label></td></tr>
						<tr><th>ارسال خودکار</th><td><label><input type="checkbox" name="s[auto]" value="1" <?php checked( (bool) $s['auto'] ); ?>> گزارش ماه (یا فصل) قبل خودکار ساخته، در آرشیو ذخیره و ایمیل شود</label> — روز <input type="number" name="s[day]" min="1" max="28" class="small-text" value="<?php echo esc_attr( $s['day'] ); ?>"> ماه <span class="description">(<?php echo self::jalali() ? 'شمسی' : 'میلادی'; ?>؛ روز ۳ یا بعدتر تا داده گوگل کامل شود)</span><p class="description">پیشنهاد: اول چند بار دستی بسازید و ببینید، بعد ارسال خودکار را روشن کنید.</p></td></tr>
					</table>
					<?php submit_button( 'ذخیره تنظیمات' ); ?>
				</form>
			</details>
		</div>
		<script>
		(function () {
			var b = document.getElementById('ssai-emp-ai'), out = document.getElementById('ssai-emp-ai-out');
			b.addEventListener('click', function () {
				var fd = new FormData(); fd.append('action', 'ssai_emp_ai'); fd.append('nonce', (window.SSAI || {}).nonce || ''); fd.append('key', b.getAttribute('data-key')); fd.append('type', b.getAttribute('data-type'));
				b.disabled = true; out.textContent = 'در حال جمع‌آوری داده و نوشتن خلاصه… (حدود یک دقیقه)';
				fetch((window.SSAI || {}).ajax || ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); })
					.then(function (j) { if (!j.success) throw new Error(j.data && j.data.message || 'خطا'); out.textContent = '✓ آماده شد؛ در حال بارگذاری…'; location.reload(); })
					.catch(function (e) { out.textContent = '✗ ' + e.message; b.disabled = false; });
			});
			document.querySelectorAll('form').forEach(function (f) {
				if (!f.querySelector('.ssai-emp-final')) return;
				f.addEventListener('submit', function () { setTimeout(function () { f.querySelectorAll('button').forEach(function (x) { x.disabled = true; }); }, 0); });
			});
			document.querySelectorAll('.ssai-emp-copy').forEach(function (a) {
				a.addEventListener('click', function (e) { e.preventDefault(); var l = a.getAttribute('data-link'); (navigator.clipboard ? navigator.clipboard.writeText(l) : Promise.reject()).then(function () { a.textContent = '✓ کپی شد'; }).catch(function () { window.prompt('لینک را کپی کنید:', l); }); });
			});
		})();
		</script>
		<?php
	}
}
