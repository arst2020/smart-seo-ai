<?php
/**
 * Live site-wide Search Console data for every part of the plugin.
 *
 * When Search Console is connected (directly or through the relay), SSAI_GSC_Import::site() returns this
 * instead of the last imported export, in the same shape, so every report reads live data without changes.
 * The period (7 days … 16 months) is one setting for the whole plugin. Results are cached for 6 hours.
 * A daily job also copies Google's daily totals of the last 16 months into the daily archive used by the
 * employer report and the AI analysis.
 *
 * @package SmartSEOAI
 */

defined( 'ABSPATH' ) || exit;

class SSAI_GSC_Live {

	const PERIOD = 'ssai_gsc_period';
	const CRON   = 'ssai_gsc_live_sync';
	const LAG    = 2;   // Google's data is complete up to about two days ago.
	const KEEP   = 486; // Search Console keeps about 16 months.

	public static function periods() {
		return array(
			7   => '۷ روز',
			28  => '۲۸ روز',
			90  => '۳ ماه',
			180 => '۶ ماه',
			365 => '۱۲ ماه',
			480 => '۱۶ ماه',
		);
	}

	public static function init() {
		add_action( self::CRON, array( __CLASS__, 'sync_daily' ) );
		add_action( 'admin_post_ssai_gsc_period', array( __CLASS__, 'handle_period' ) );
		add_action( 'admin_post_ssai_gsc_refresh', array( __CLASS__, 'handle_refresh' ) );
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
	}

	public static function schedule() {
		if ( SSAI_GSC::connected() && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	public static function period() {
		$p = (int) get_option( self::PERIOD, 90 );
		return isset( self::periods()[ $p ] ) ? $p : 90;
	}

	public static function period_label( $p = null ) {
		$p = null === $p ? self::period() : $p;
		return self::periods()[ $p ];
	}

	/** [ start, end ] (Y-m-d) of a period ending two days ago, $back periods earlier. */
	public static function range( $days, $back = 0, $now = null ) {
		$now = null === $now ? time() : $now;
		$end = strtotime( gmdate( 'Y-m-d', $now - self::LAG * DAY_IN_SECONDS ) . ' 12:00 UTC' ) - $back * $days * DAY_IN_SECONDS;
		return array( gmdate( 'Y-m-d', $end - ( $days - 1 ) * DAY_IN_SECONDS ), gmdate( 'Y-m-d', $end ) );
	}

	private static function key( $days ) {
		return 'ssai_gsc_live_' . md5( (string) SSAI_GSC::get( 'site' ) . '|' . $days );
	}

	public static function flush() {
		foreach ( array_keys( self::periods() ) as $d ) {
			delete_transient( self::key( $d ) );
			delete_transient( self::key( $d ) . '_err' );
		}
	}

	/** Last error of a live fetch (cleared after 10 minutes), for notices. */
	public static function error() {
		$e = get_transient( self::key( self::period() ) . '_err' );
		return $e ? (string) $e : '';
	}

	/**
	 * Site data of the chosen period, shaped like an imported export.
	 *
	 * @return array|WP_Error|null Null when not connected.
	 */
	public static function site( $force = false, $days = null ) {
		if ( ! SSAI_GSC::connected() ) {
			return null;
		}
		$days = null === $days ? self::period() : (int) $days;
		$key  = self::key( $days );
		if ( ! $force ) {
			$c = get_transient( $key );
			if ( is_array( $c ) ) {
				return $c;
			}
			$e = get_transient( $key . '_err' );
			if ( $e ) {
				return new WP_Error( 'ssai_gsc_live', (string) $e );
			}
		}
		$out = self::fetch( $days );
		if ( is_wp_error( $out ) ) {
			set_transient( $key . '_err', $out->get_error_message(), 10 * MINUTE_IN_SECONDS );
			return $out;
		}
		delete_transient( $key . '_err' );
		set_transient( $key, $out, 6 * HOUR_IN_SECONDS );
		return $out;
	}

	private static function q( $range, $dim, $limit = 1000 ) {
		$body = array( 'startDate' => $range[0], 'endDate' => $range[1], 'rowLimit' => $limit );
		if ( $dim ) {
			$body['dimensions'] = array( $dim );
		}
		$r = SSAI_GSC::query( $body );
		return is_wp_error( $r ) ? $r : ( isset( $r['rows'] ) ? $r['rows'] : array() );
	}

	private static function row( $r ) {
		return array(
			'key'         => isset( $r['keys'][0] ) ? $r['keys'][0] : '',
			'clicks'      => (int) $r['clicks'],
			'impressions' => (int) $r['impressions'],
			'ctr'         => (float) $r['ctr'],
			'position'    => round( (float) $r['position'], 2 ),
			'prev'        => null,
		);
	}

	/** @return array|WP_Error */
	public static function fetch( $days ) {
		$cur   = self::range( $days );
		$prev  = self::range( $days, 1 );
		$has_p = strtotime( $prev[0] . ' 12:00 UTC' ) >= time() - self::KEEP * DAY_IN_SECONDS;

		$dates = self::q( $cur, 'date', 1000 );
		if ( is_wp_error( $dates ) ) {
			return $dates;
		}
		$by = array();
		foreach ( $dates as $r ) {
			$by[ $r['keys'][0] ] = self::row( $r );
		}
		$list = array();
		for ( $t = strtotime( $cur[0] . ' 12:00 UTC' ), $e = strtotime( $cur[1] . ' 12:00 UTC' ); $t <= $e; $t += DAY_IN_SECONDS ) {
			$d      = gmdate( 'Y-m-d', $t );
			$list[] = isset( $by[ $d ] ) ? $by[ $d ] : array( 'key' => $d, 'clicks' => 0, 'impressions' => 0, 'ctr' => 0, 'position' => 0, 'prev' => null );
		}
		if ( $list && class_exists( 'SSAI_GSC_Import' ) ) {
			SSAI_GSC_Import::archive_days( array_values( $by ) );
		}

		$pages = array();
		foreach ( (array) self::q( $cur, 'page' ) as $r ) {
			$p                                     = self::row( $r );
			$p['url']                              = $p['key'];
			$pages[ SSAI_GSC_Import::url_key( $p['key'] ) ] = $p;
		}
		$queries = array();
		foreach ( (array) self::q( $cur, 'query' ) as $r ) {
			$queries[ $r['keys'][0] ] = self::row( $r );
		}
		$devices = array();
		foreach ( (array) self::q( $cur, 'device', 10 ) as $r ) {
			$k             = strtolower( $r['keys'][0] );
			$devices[ $k ] = array( 'clicks' => (int) $r['clicks'], 'position' => round( (float) $r['position'], 2 ) );
		}

		$totals      = self::totals( $list );
		$prev_totals = null;
		if ( $has_p ) {
			foreach ( (array) self::q( $prev, 'page' ) as $r ) {
				$k = SSAI_GSC_Import::url_key( $r['keys'][0] );
				if ( isset( $pages[ $k ] ) ) {
					$pages[ $k ]['prev']        = round( (float) $r['position'], 2 );
					$pages[ $k ]['prev_clicks'] = (int) $r['clicks'];
					$pages[ $k ]['prev_impr']   = (int) $r['impressions'];
				}
			}
			foreach ( (array) self::q( $prev, 'query' ) as $r ) {
				if ( isset( $queries[ $r['keys'][0] ] ) ) {
					$queries[ $r['keys'][0] ]['prev'] = round( (float) $r['position'], 2 );
				}
			}
			$pt = self::q( $prev, '', 1 );
			if ( ! is_wp_error( $pt ) && $pt ) {
				$prev_totals = array(
					'clicks'      => (int) $pt[0]['clicks'],
					'impressions' => (int) $pt[0]['impressions'],
					'ctr'         => (float) $pt[0]['ctr'],
					'position'    => (float) $pt[0]['position'],
				);
			}
		}
		// Pages that had clicks before but none now (dropped out) keep a row, as with comparison exports.
		return array(
			'live'        => true,
			'period'      => $days,
			'time'        => time(),
			'range'       => $cur[0] . ' تا ' . $cur[1],
			'prev_range'  => $has_p ? $prev[0] . ' تا ' . $prev[1] : '',
			'dates'       => $list,
			'pages'       => $pages,
			'queries'     => array_values( $queries ),
			'devices'     => $devices,
			'filter_page' => '',
			'compare'     => $has_p,
			'totals'      => $totals,
			'prev_totals' => $prev_totals,
			'source'      => class_exists( 'SSAI_GSC_Relay' ) ? SSAI_GSC_Relay::source_label() : '',
		);
	}

	public static function totals( $rows ) {
		$c = 0;
		$i = 0;
		$p = 0.0;
		foreach ( $rows as $r ) {
			$c += $r['clicks'];
			$i += $r['impressions'];
			$p += $r['position'] * $r['impressions'];
		}
		return array( 'clicks' => $c, 'impressions' => $i, 'ctr' => $i ? $c / $i : 0, 'position' => $i ? $p / $i : 0 );
	}

	/** Copies Google's daily totals of the last 16 months into the daily archive (daily job). */
	public static function sync_daily() {
		if ( ! SSAI_GSC::connected() ) {
			return 0;
		}
		$r    = self::range( 480 );
		$rows = self::q( $r, 'date', 1000 );
		if ( is_wp_error( $rows ) || ! $rows ) {
			return 0;
		}
		$list = array();
		foreach ( $rows as $x ) {
			$list[] = self::row( $x );
		}
		return SSAI_GSC_Import::archive_days( $list );
	}

	/* ------------------------------------------------------------ UI */

	/** Period selector (a small form), shown on the dashboard and the Search Console page. */
	public static function selector( $back = '' ) {
		if ( ! SSAI_GSC::connected() ) {
			return '';
		}
		$back = '' !== $back ? $back : ( isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '' );
		$h    = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ssai-period" style="display:inline-flex;gap:6px;align-items:center;flex-wrap:wrap">'
			. '<input type="hidden" name="action" value="ssai_gsc_period">'
			. wp_nonce_field( 'ssai_gsc_period', '_wpnonce', true, false )
			. '<input type="hidden" name="back" value="' . esc_attr( $back ) . '">'
			. '<label>بازه گزارش سرچ کنسول: <select name="period" onchange="this.form.submit()">';
		foreach ( self::periods() as $d => $l ) {
			$h .= '<option value="' . (int) $d . '"' . selected( self::period(), $d, false ) . '>' . esc_html( $l ) . '</option>';
		}
		$h .= '</select></label><noscript><button class="button">اعمال</button></noscript>';
		$h .= ' <a href="' . esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'ssai_gsc_refresh', 'back' => rawurlencode( $back ) ), admin_url( 'admin-post.php' ) ), 'ssai_gsc_refresh' ) ) . '">تازه کردن داده</a>';
		return $h . '</form>';
	}

	private static function back_to() {
		$b = isset( $_REQUEST['back'] ) ? esc_url_raw( rawurldecode( wp_unslash( $_REQUEST['back'] ) ) ) : '';
		return $b ? $b : admin_url( 'admin.php?page=smart-seo-ai' );
	}

	public static function handle_period() {
		if ( ! current_user_can( 'ssai_reports' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'ssai_gsc_period' );
		$p = isset( $_POST['period'] ) ? (int) $_POST['period'] : 90;
		if ( isset( self::periods()[ $p ] ) ) {
			update_option( self::PERIOD, $p, false );
		}
		wp_safe_redirect( self::back_to() );
		exit;
	}

	public static function handle_refresh() {
		if ( ! current_user_can( 'ssai_reports' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		check_admin_referer( 'ssai_gsc_refresh' );
		self::flush();
		delete_transient( 'ssai_gsc_direct_skip' );
		self::site( true );
		wp_safe_redirect( self::back_to() );
		exit;
	}
}
