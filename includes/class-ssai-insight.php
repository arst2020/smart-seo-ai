<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AI analysis report: the plugin gathers the site's real numbers (Search Console / Bing, approved
 * changes and their effect, content decay, competing pages, site audit, site map, Google ranking
 * updates) and the AI writes "what it was, what happened and why, what to do next".
 * The AI only interprets the numbers it is given; nothing on the site is changed.
 */
class SSAI_Insight {

	const SLUG = 'smart-seo-ai-insight';
	const OPT  = 'ssai_insight';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 46 );
		add_action( 'wp_ajax_ssai_insight', array( __CLASS__, 'ajax' ) );
	}

	public static function menu() {
		add_submenu_page( 'smart-seo-ai', 'گزارش تحلیلی هوشمند', 'گزارش تحلیلی هوشمند', 'ssai_reports', self::SLUG, array( __CLASS__, 'page' ) );
	}

	public static function periods() {
		return array( 7 => '۷ روز', 28 => '۲۸ روز', 90 => '۹۰ روز' );
	}

	/** Screens the AI may point to: key => [ label, url ]. */
	public static function tools() {
		$a = function ( $slug, $args = array() ) {
			return add_query_arg( array_merge( array( 'page' => $slug ), $args ), admin_url( 'admin.php' ) );
		};
		return array(
			'page_report' => array( 'گزارش سئوی صفحه', '' ),
			'decay'       => array( 'افت محتوا', $a( 'smart-seo-ai-decay' ) ),
			'cannibal'    => array( 'رقابت صفحه‌ها', $a( 'smart-seo-ai-decay', array( 'tab' => 'cannibal' ) ) ),
			'topics'      => array( 'نقشه موضوعی', $a( 'smart-seo-ai-topics' ) ),
			'studio'      => array( 'استودیو محتوا', $a( 'smart-seo-ai-studio' ) ),
			'site_audit'  => array( 'بررسی کل سایت', $a( 'smart-seo-ai-site' ) ),
			'site_map'    => array( 'نقشه گرافیکی سایت', $a( 'smart-seo-ai-map' ) ),
			'redirects'   => array( 'ریدایرکت و ۴۰۴', $a( 'smart-seo-ai-redirects' ) ),
			'schema'      => array( 'نوع Schema صفحه‌ها', $a( 'smart-seo-ai-schema-types' ) ),
			'impact'      => array( 'اثر تغییرات', $a( 'smart-seo-ai-impact' ) ),
			'bing'        => array( 'Bing', $a( 'smart-seo-ai-bing' ) ),
		);
	}

	/* ------------------------------------------------------------ Data */

	private static function gsc( $days, $offset, $dim ) {
		$end = time() - ( 3 + $offset ) * DAY_IN_SECONDS;
		$r   = SSAI_GSC::query(
			array(
				'startDate'  => gmdate( 'Y-m-d', $end - ( $days - 1 ) * DAY_IN_SECONDS ),
				'endDate'    => gmdate( 'Y-m-d', $end ),
				'dimensions' => array( $dim ),
				'rowLimit'   => 2000,
			)
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$out = array();
		foreach ( isset( $r['rows'] ) ? $r['rows'] : array() as $row ) {
			$out[ $row['keys'][0] ] = array( (int) $row['clicks'], (int) $row['impressions'], round( (float) $row['position'], 1 ) );
		}
		return $out;
	}

	/** Totals of a [key => [clicks, impr, pos]] map. */
	public static function totals( $rows ) {
		$c = 0;
		$i = 0;
		$p = 0.0;
		foreach ( $rows as $r ) {
			$c += $r[0];
			$i += $r[1];
			$p += $r[2] * $r[1];
		}
		return array( 'clicks' => $c, 'impressions' => $i, 'ctr_pct' => $i ? round( $c / $i * 100, 2 ) : 0, 'avg_position' => $i ? round( $p / $i, 1 ) : 0 );
	}

	/** Biggest click gains and losses between two periods. */
	public static function movers( $now, $prev, $n = 8, $label = 'key' ) {
		$d = array();
		foreach ( $now + $prev as $k => $x ) {
			$a = isset( $prev[ $k ] ) ? $prev[ $k ] : array( 0, 0, 0 );
			$b = isset( $now[ $k ] ) ? $now[ $k ] : array( 0, 0, 0 );
			if ( $a[0] === $b[0] && abs( $a[1] - $b[1] ) < 20 ) {
				continue;
			}
			$d[] = array( $label => $k, 'clicks_before' => $a[0], 'clicks_now' => $b[0], 'impr_before' => $a[1], 'impr_now' => $b[1], 'pos_before' => $a[2], 'pos_now' => $b[2], 'diff' => $b[0] - $a[0] );
		}
		usort( $d, function ( $x, $y ) { return $y['diff'] - $x['diff']; } );
		$up   = array_slice( array_filter( $d, function ( $x ) { return $x['diff'] > 0; } ), 0, $n );
		$down = array_slice( array_reverse( array_filter( $d, function ( $x ) { return $x['diff'] < 0; } ) ), 0, $n );
		$strip = function ( $l ) { return array_map( function ( $x ) { unset( $x['diff'] ); return $x; }, array_values( $l ) ); };
		return array( 'up' => $strip( $up ), 'down' => $strip( $down ) );
	}

	private static function path( $u ) {
		$p = rawurldecode( (string) wp_parse_url( (string) $u, PHP_URL_PATH ) );
		return '' === $p ? '/' : $p;
	}

	/** Everything the AI gets, as plain data (numbers only from the site's own sources). */
	public static function collect( $days ) {
		$now_ts = time();
		$d      = array(
			'site'        => array( 'name' => get_bloginfo( 'name' ), 'url' => home_url( '/' ), 'shop' => class_exists( 'WooCommerce' ), 'language' => SSAI_Settings::get( 'language' ) ),
			'period'      => array( 'days' => $days, 'from' => gmdate( 'Y-m-d', $now_ts - ( $days + 2 ) * DAY_IN_SECONDS ), 'to' => gmdate( 'Y-m-d', $now_ts - 3 * DAY_IN_SECONDS ), 'compared_with' => 'the ' . $days . ' days before' ),
			'search'      => null,
			'notes'       => array(),
		);
		if ( SSAI_GSC::connected() ) {
			$ck = 'ssai_ins_gsc_' . $days;
			$g  = get_transient( $ck );
			if ( ! is_array( $g ) ) {
				$pn = self::gsc( $days, 0, 'page' );
				$pp = is_wp_error( $pn ) ? $pn : self::gsc( $days, $days, 'page' );
				$qn = is_wp_error( $pp ) ? $pp : self::gsc( $days, 0, 'query' );
				$qp = is_wp_error( $qn ) ? $qn : self::gsc( $days, $days, 'query' );
				$g  = is_wp_error( $qp ) ? array( 'error' => $qp->get_error_message() ) : array( 'pn' => $pn, 'pp' => $pp, 'qn' => $qn, 'qp' => $qp );
				if ( empty( $g['error'] ) ) {
					set_transient( $ck, $g, 6 * HOUR_IN_SECONDS );
				}
			}
			if ( ! empty( $g['error'] ) ) {
				$d['notes'][] = 'Search Console error: ' . $g['error'];
			} else {
				$pm = self::movers( $g['pn'], $g['pp'], 8, 'page' );
				foreach ( array( 'up', 'down' ) as $k ) {
					foreach ( $pm[ $k ] as $i => $r ) {
						$pm[ $k ][ $i ]['page'] = self::path( $r['page'] );
					}
				}
				$gone = array();
				foreach ( $g['pp'] as $u => $r ) {
					if ( $r[1] >= 50 && ( ! isset( $g['pn'][ $u ] ) || 0 === $g['pn'][ $u ][1] ) ) {
						$gone[] = self::path( $u );
					}
				}
				$top = $g['qn'];
				uasort( $top, function ( $a, $b ) { return $b[0] * 1000 + $b[1] - ( $a[0] * 1000 + $a[1] ); } );
				$near = array();
				foreach ( $g['qn'] as $q => $r ) {
					if ( $r[2] > 4 && $r[2] <= 15 && $r[1] >= 50 ) {
						$near[] = array( 'query' => $q, 'impr' => $r[1], 'pos' => $r[2], 'clicks' => $r[0] );
					}
				}
				usort( $near, function ( $a, $b ) { return $b['impr'] - $a['impr']; } );
				$d['search'] = array(
					'source'            => 'Google Search Console API',
					'now'               => self::totals( $g['pn'] ),
					'before'            => self::totals( $g['pp'] ),
					'pages'             => $pm,
					'queries'           => self::movers( $g['qn'], $g['qp'], 8, 'query' ),
					'top_queries'       => array_map( function ( $q, $r ) { return array( 'query' => $q, 'clicks' => $r[0], 'impr' => $r[1], 'pos' => $r[2] ); }, array_keys( array_slice( $top, 0, 10, true ) ), array_slice( $top, 0, 10, true ) ),
					'near_first_page'   => array_slice( $near, 0, 10 ),
					'vanished_pages'    => array_slice( $gone, 0, 10 ),
				);
			}
		} else {
			$s    = SSAI_GSC_Import::site();
			$arch = SSAI_GSC_Import::daily();
			if ( $arch ) {
				$end  = min( strtotime( max( array_keys( $arch ) ) . ' 00:00 UTC' ), $now_ts - 3 * DAY_IN_SECONDS );
				$cw   = SSAI_GSC_Import::daily_window( gmdate( 'Y-m-d', $end - ( $days - 1 ) * DAY_IN_SECONDS ), gmdate( 'Y-m-d', $end ), $arch );
				$pw   = SSAI_GSC_Import::daily_window( gmdate( 'Y-m-d', $end - ( 2 * $days - 1 ) * DAY_IN_SECONDS ), gmdate( 'Y-m-d', $end - $days * DAY_IN_SECONDS ), $arch );
				if ( $cw['days'] >= $cw['total'] * 0.5 ) {
					$tq = $s && ! empty( $s['queries'] ) ? $s['queries'] : array();
					usort( $tq, function ( $a, $b ) { return $b['clicks'] - $a['clicks']; } );
					$d['search'] = array(
						'source'      => 'daily archive of imported Search Console exports (period ends ' . gmdate( 'Y-m-d', $end ) . ', the last imported day)',
						'now'         => array( 'clicks' => $cw['clicks'], 'impressions' => $cw['impr'], 'avg_position' => $cw['pos'], 'days_with_data' => $cw['days'] . '/' . $cw['total'] ),
						'before'      => $pw['days'] >= $pw['total'] * 0.5 ? array( 'clicks' => $pw['clicks'], 'impressions' => $pw['impr'], 'avg_position' => $pw['pos'], 'days_with_data' => $pw['days'] . '/' . $pw['total'] ) : null,
						'top_queries_of_latest_export' => array_map( function ( $q ) { return array( 'query' => $q['key'], 'clicks' => $q['clicks'], 'impr' => $q['impressions'], 'pos' => round( $q['position'], 1 ) ); }, array_slice( $tq, 0, 10 ) ),
						'latest_export_range' => $s && ! empty( $s['range'] ) ? $s['range'] : '',
					);
					$d['notes'][] = 'Search Console is not connected; numbers come from imported exports. Searches and pages are from the latest export range, not from the analysed period.';
				}
			}
			if ( ! $d['search'] && $s ) {
				$d['search'] = array(
					'source' => 'imported Search Console export (' . gmdate( 'Y-m-d', (int) $s['time'] ) . '), its own date range',
					'now'    => array( 'clicks' => (int) $s['totals']['clicks'], 'impressions' => (int) $s['totals']['impressions'] ),
					'before' => ! empty( $s['prev_totals'] ) ? array( 'clicks' => (int) $s['prev_totals']['clicks'], 'impressions' => (int) $s['prev_totals']['impressions'] ) : null,
				);
				$d['notes'][] = 'Search Console is not connected; only an imported export is available, so period comparison is limited.';
			} elseif ( ! $d['search'] ) {
				$d['notes'][] = 'No Search Console data at all.';
			}
		}
		if ( SSAI_Bing::connected() ) {
			$b = SSAI_Bing::data();
			if ( ! is_wp_error( $b ) ) {
				$d['bing_28_days'] = array( 'clicks_now' => $b['totals']['now'][0], 'clicks_before' => $b['totals']['prev'][0], 'impr_now' => $b['totals']['now'][1], 'impr_before' => $b['totals']['prev'][1] );
			}
		}

		// Approved changes in the period (and their measured effect when there is enough data).
		$from    = $now_ts - $days * DAY_IN_SECONDS;
		$changes = array();
		$fields  = SSAI_Applier::fields();
		foreach ( SSAI_Impact::changes( 300 ) as $c ) {
			if ( $c['time'] < $from - 60 * DAY_IN_SECONDS ) {
				break;
			}
			$row = array( 'date' => gmdate( 'Y-m-d', $c['time'] ), 'page' => self::path( get_permalink( $c['post'] ) ), 'change' => isset( $fields[ $c['field'] ] ) ? $fields[ $c['field'] ] : $c['field'] );
			if ( count( $changes ) < 12 ) {
				$s = SSAI_Impact::series( $c['post'], $c['time'] - 40 * DAY_IN_SECONDS );
				$m = $s ? SSAI_Impact::measure( $s, $c['time'] ) : null;
				if ( $m && $m['before'] ) {
					$row['effect'] = array( 'days' => $m['days'], 'clicks' => $m['before']['clicks'] . ' -> ' . $m['after']['clicks'], 'position' => round( $m['before']['pos'], 1 ) . ' -> ' . round( $m['after']['pos'], 1 ) );
				}
			}
			$changes[] = $row;
		}
		$d['approved_changes'] = array( 'in_period' => count( array_filter( $changes, function ( $r ) use ( $from ) { return strtotime( $r['date'] ) >= $from; } ) ), 'list' => array_slice( $changes, 0, 12 ) );
		$sum = get_option( SSAI_Impact::SUM );
		if ( is_array( $sum ) && ! empty( $sum['fields'] ) ) {
			$d['effect_by_change_type'] = $sum['fields'];
		}

		$decay = SSAI_Decay::decay();
		if ( is_array( $decay ) && ! empty( $decay['rows'] ) ) {
			$d['content_decay'] = array_map( function ( $r ) { return array( 'page' => self::path( $r['url'] ), 'clicks' => $r['prev_clicks'] . ' -> ' . $r['clicks'], 'impr' => $r['prev_impr'] . ' -> ' . $r['impr'] ); }, array_slice( $decay['rows'], 0, 8 ) );
		}
		$can = SSAI_Decay::cannibal();
		if ( is_array( $can ) && ! empty( $can['rows'] ) ) {
			$d['competing_pages'] = array_map( function ( $r ) { return array( 'query' => $r['q'], 'impr' => $r['impr'], 'pages' => array_map( function ( $p ) { return self::path( $p[3] ); }, array_values( $r['pages'] ) ) ); }, array_slice( $can['rows'], 0, 6 ) );
		}

		$a = SSAI_Site::cached_audit();
		if ( $a ) {
			$d['site_audit'] = array(
				'date'          => gmdate( 'Y-m-d', $a['time'] ),
				'pages'         => $a['pages'],
				'avg_score'     => $a['avg_score'],
				'pages_errors'  => $a['with_err'],
				'no_meta'       => count( $a['no_meta'] ),
				'thin'          => count( $a['thin'] ),
				'dup_titles'    => count( $a['dup_titles'] ),
				'orphans'       => count( $a['orphans'] ),
				'broken_links'  => count( $a['broken'] ),
				'img_no_alt'    => $a['img_noalt'],
			);
		} else {
			$d['notes'][] = 'The whole-site audit has not been run.';
		}
		$g = SSAI_Map::graph();
		if ( $g ) {
			$d['site_structure'] = array( 'max_click_depth' => $g['stats']['max_depth'], 'deeper_than_3' => $g['stats']['deep'], 'unreachable' => $g['stats']['unreach'], 'without_content_links' => $g['stats']['no_in'] );
		}
		global $wpdb;
		$log = $wpdb->prefix . 'ssai_404';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $log ) ) === $log ) { // phpcs:ignore WordPress.DB
			$d['new_404'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $log WHERE first_seen >= %s", gmdate( 'Y-m-d H:i:s', $from ) ) ); // phpcs:ignore WordPress.DB
		}
		$u = SSAI_Guidelines::updates();
		$w = array();
		foreach ( $u['items'] as $it ) {
			if ( $it['date'] && $it['date'] >= gmdate( 'Y-m-d', $from - 2 * $days * DAY_IN_SECONDS ) ) {
				$w[] = $it['date'] . ( $it['end'] ? ' to ' . $it['end'] : '' ) . ': ' . $it['title'];
			}
		}
		if ( $w ) {
			$d['google_ranking_updates'] = $w;
		}
		return $d;
	}

	/* ------------------------------------------------------------ AI */

	/** @return array|WP_Error the stored report */
	public static function generate( $days ) {
		$days = isset( self::periods()[ $days ] ) ? (int) $days : 28;
		$data = self::collect( $days );
		if ( empty( $data['search'] ) && empty( $data['site_audit'] ) ) {
			return new WP_Error( 'ssai_insight_data', 'داده‌ای برای تحلیل نیست: سرچ کنسول را وصل کنید (یا خروجی آن را وارد کنید) یا «بررسی کل سایت» را اجرا کنید.' );
		}
		$fa   = 'en' !== SSAI_Settings::get( 'language' );
		$sys  = "You are a senior SEO analyst writing a report for the owner of one website.\n"
			. "You get ONLY the site's real data as JSON. Rules:\n"
			. "- Use only numbers and facts that are in the data. Never invent numbers, pages, queries, competitors or causes. If the data cannot explain something, say it is uncertain.\n"
			. "- Link causes to evidence: a change approved before a rise, a Google ranking update in the same dates, a position drop, lower demand (impressions down but position stable), lower CTR (impressions stable, clicks down).\n"
			. "- Do not blame (or credit) approved changes for a drop (or rise) unless approved_changes has an effect with enough days for those pages; changes in the same weeks are not proof.\n"
			. "- Actions must be concrete, ordered by expected impact, and doable with the plugin tools listed. Prefer fixing existing pages (titles/meta of pages near the first page, refreshing decayed pages, merging competing pages, linking deep or unreachable pages) over generic advice.\n"
			. "- tool must be one of: " . implode( ', ', array_keys( self::tools() ) ) . ". page must be a path that appears in the data, or \"\".\n"
			. '- Write all text in ' . ( $fa ? 'Persian (Farsi), plain and clear for a non-expert' : 'English' ) . ". Keep sentences short.\n"
			. 'Return JSON: {"summary":"3-4 sentences","before":["bullet: how things were in the previous period"],"happened":[{"what":"","why":"","evidence":"numbers from the data","confidence":"high|medium|low"}],"actions":[{"priority":1,"title":"","why":"","how":"step-by-step in 1-3 sentences","page":"","tool":""}],"watch":["what to check next time"],"data_gaps":["missing data that limits this analysis"]}';
		SSAI_AI_Client::$min_timeout = 150;
		$r = SSAI_AI_Client::chat_json( $sys, wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$rep = self::clean( $r );
		if ( '' === $rep['summary'] && ! $rep['actions'] ) {
			return new WP_Error( 'ssai_insight_bad', 'پاسخ هوش مصنوعی قابل استفاده نبود؛ دوباره امتحان کنید یا مدل قوی‌تری انتخاب کنید.' );
		}
		$rep['time']  = time();
		$rep['days']  = $days;
		$rep['by']    = SSAI_AI_Client::$used;
		$rep['input'] = array( 'search' => ! empty( $data['search'] ), 'period' => $data['period'], 'notes' => $data['notes'] );
		$all          = get_option( self::OPT );
		$all          = is_array( $all ) ? $all : array();
		$all[ $days ] = $rep;
		update_option( self::OPT, $all, false );
		return $rep;
	}

	/** Keep the AI answer to the expected shape; drop unknown tools. */
	public static function clean( $r ) {
		$s     = function ( $v ) { return is_string( $v ) ? trim( wp_strip_all_tags( $v ) ) : ''; };
		$list  = function ( $v ) use ( $s ) { return array_values( array_filter( array_map( $s, is_array( $v ) ? $v : array() ) ) ); };
		$tools = self::tools();
		$out   = array( 'summary' => $s( isset( $r['summary'] ) ? $r['summary'] : '' ), 'before' => $list( isset( $r['before'] ) ? $r['before'] : array() ), 'happened' => array(), 'actions' => array(), 'watch' => $list( isset( $r['watch'] ) ? $r['watch'] : array() ), 'data_gaps' => $list( isset( $r['data_gaps'] ) ? $r['data_gaps'] : array() ) );
		foreach ( isset( $r['happened'] ) && is_array( $r['happened'] ) ? $r['happened'] : array() as $h ) {
			if ( is_array( $h ) && '' !== $s( isset( $h['what'] ) ? $h['what'] : '' ) ) {
				$c                 = isset( $h['confidence'] ) && in_array( $h['confidence'], array( 'high', 'medium', 'low' ), true ) ? $h['confidence'] : 'medium';
				$out['happened'][] = array( 'what' => $s( $h['what'] ), 'why' => $s( isset( $h['why'] ) ? $h['why'] : '' ), 'evidence' => $s( isset( $h['evidence'] ) ? $h['evidence'] : '' ), 'confidence' => $c );
			}
		}
		foreach ( isset( $r['actions'] ) && is_array( $r['actions'] ) ? $r['actions'] : array() as $a ) {
			if ( ! is_array( $a ) || '' === $s( isset( $a['title'] ) ? $a['title'] : '' ) ) {
				continue;
			}
			$tool             = isset( $a['tool'] ) && isset( $tools[ $a['tool'] ] ) ? $a['tool'] : '';
			$page             = $s( isset( $a['page'] ) ? $a['page'] : '' );
			$out['actions'][] = array( 'priority' => isset( $a['priority'] ) ? (int) $a['priority'] : 99, 'title' => $s( $a['title'] ), 'why' => $s( isset( $a['why'] ) ? $a['why'] : '' ), 'how' => $s( isset( $a['how'] ) ? $a['how'] : '' ), 'page' => '' !== $page && '/' === $page[0] ? $page : '', 'tool' => $tool );
		}
		usort( $out['actions'], function ( $x, $y ) { return $x['priority'] - $y['priority']; } );
		$out['actions'] = array_slice( $out['actions'], 0, 10 );
		return $out;
	}

	/** Latest stored report for a period (null if none). */
	public static function latest( $days ) {
		$all = get_option( self::OPT );
		return is_array( $all ) && isset( $all[ $days ] ) ? $all[ $days ] : null;
	}

	/** Link of an action: the page's SEO report, else the tool's screen. */
	public static function action_link( $a ) {
		if ( '' !== $a['page'] ) {
			$post = SSAI_GSC_Import::find_post( home_url( $a['page'] ) );
			if ( $post ) {
				return array( 'گزارش این صفحه', SSAI_Report::url( $post ) );
			}
		}
		$t = self::tools();
		if ( $a['tool'] && '' !== $t[ $a['tool'] ][1] ) {
			return $t[ $a['tool'] ];
		}
		return null;
	}

	public static function ajax() {
		check_ajax_referer( 'ssai', 'nonce' );
		if ( ! current_user_can( 'ssai_reports' ) ) {
			wp_send_json_error( array( 'message' => 'دسترسی ندارید.' ), 403 );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
		$r = self::generate( isset( $_POST['days'] ) ? absint( $_POST['days'] ) : 28 );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		wp_send_json_success();
	}

	/* ------------------------------------------------------------ Output */

	/** HTML of a report (used on the screen and in the client report). */
	public static function render( $r, $links = true ) {
		$conf = array( 'high' => array( 'قطعی‌تر', '#1e7e34' ), 'medium' => array( 'محتمل', '#996800' ), 'low' => array( 'نامطمئن', '#646970' ) );
		$h    = '<div class="ssai-insight">';
		if ( '' !== $r['summary'] ) {
			$h .= '<div class="ssai-insight-sum">' . esc_html( $r['summary'] ) . '</div>';
		}
		if ( $r['before'] ) {
			$h .= '<h3>۱. چه بود</h3><ul>';
			foreach ( $r['before'] as $b ) {
				$h .= '<li>' . esc_html( $b ) . '</li>';
			}
			$h .= '</ul>';
		}
		if ( $r['happened'] ) {
			$h .= '<h3>۲. چه شد و چرا</h3>';
			foreach ( $r['happened'] as $x ) {
				$c  = $conf[ $x['confidence'] ];
				$h .= '<div class="ssai-insight-item"><strong>' . esc_html( $x['what'] ) . '</strong> <span class="ssai-insight-conf" style="color:' . $c[1] . ';border-color:' . $c[1] . '">' . esc_html( $c[0] ) . '</span>';
				$h .= '' !== $x['why'] ? '<div>' . esc_html( $x['why'] ) . '</div>' : '';
				$h .= '' !== $x['evidence'] ? '<div class="ssai-insight-ev">شاهد: ' . esc_html( $x['evidence'] ) . '</div>' : '';
				$h .= '</div>';
			}
		}
		if ( $r['actions'] ) {
			$h .= '<h3>۳. چه باید کرد</h3><ol class="ssai-insight-actions">';
			foreach ( $r['actions'] as $a ) {
				$l  = $links ? self::action_link( $a ) : null;
				$h .= '<li><strong>' . esc_html( $a['title'] ) . '</strong>';
				$h .= '' !== $a['why'] ? '<div>' . esc_html( $a['why'] ) . '</div>' : '';
				$h .= '' !== $a['how'] ? '<div class="ssai-insight-how">' . esc_html( $a['how'] ) . '</div>' : '';
				$h .= '' !== $a['page'] ? '<div class="ssai-insight-ev" dir="ltr" style="text-align:right">' . esc_html( $a['page'] ) . '</div>' : '';
				$h .= $l ? '<a class="button button-small" href="' . esc_url( $l[1] ) . '">' . esc_html( $l[0] ) . '</a>' : '';
				$h .= '</li>';
			}
			$h .= '</ol>';
		}
		if ( $r['watch'] ) {
			$h .= '<h3>برای دفعه بعد بررسی کنید</h3><ul>';
			foreach ( $r['watch'] as $w ) {
				$h .= '<li>' . esc_html( $w ) . '</li>';
			}
			$h .= '</ul>';
		}
		if ( $r['data_gaps'] ) {
			$h .= '<p class="ssai-insight-ev">محدودیت داده: ' . esc_html( implode( '؛ ', $r['data_gaps'] ) ) . '</p>';
		}
		return $h . '</div>';
	}

	/** Short text for the weekly report: summary + top actions. */
	public static function brief( $r, $n = 3 ) {
		$lines = array();
		if ( '' !== $r['summary'] ) {
			$lines[] = $r['summary'];
		}
		foreach ( array_slice( $r['actions'], 0, $n ) as $i => $a ) {
			$lines[] = ( $i + 1 ) . '. ' . $a['title'] . ( '' !== $a['page'] ? ' (' . $a['page'] . ')' : '' );
		}
		return $lines;
	}

	public static function page() {
		if ( ! current_user_can( 'ssai_reports' ) ) {
			return;
		}
		$per  = self::periods();
		$days = isset( $_GET['days'] ) && isset( $per[ (int) $_GET['days'] ] ) ? (int) $_GET['days'] : 28; // phpcs:ignore WordPress.Security.NonceVerification
		$r    = self::latest( $days );
		?>
		<div class="wrap ssai ssai-report" dir="rtl">
			<h1>گزارش تحلیلی هوشمند</h1>
			<hr class="wp-header-end">
			<section class="ssai-card">
				<p class="description">هوش مصنوعی عددهای واقعی سایت را تحلیل می‌کند: سرچ کنسول و بینگ، تغییرهایی که تأیید کرده‌اید و اثرشان، افت محتوا، رقابت صفحه‌ها، بررسی کل سایت، ساختار لینک‌ها و آپدیت‌های رسمی گوگل در همان بازه. گزارش می‌گوید چه بود، چه شد و چرا، و چه باید کرد. هوش مصنوعی فقط همین داده‌ها را می‌بیند و هر جا داده کافی نباشد باید بگوید نامطمئن است؛ هیچ تغییری روی سایت اعمال نمی‌شود.</p>
				<p>
					<?php foreach ( $per as $k => $l ) : ?>
						<a class="button <?php echo $k === $days ? 'button-primary' : ''; ?>" href="<?php echo esc_url( add_query_arg( array( 'page' => self::SLUG, 'days' => $k ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html( $l ); ?></a>
					<?php endforeach; ?>
					<span style="display:inline-block;width:14px"></span>
					<button type="button" class="button button-primary" id="ssai-ins-run" data-days="<?php echo (int) $days; ?>"><?php echo $r ? 'تحلیل دوباره' : 'ساخت گزارش'; ?></button>
					<?php if ( $r ) : ?><button type="button" class="button" onclick="window.print()">چاپ</button><?php endif; ?>
					<span id="ssai-ins-out" class="description" role="status"></span>
				</p>
				<?php if ( $r ) : ?>
					<p class="description"><?php echo esc_html( sprintf( 'ساخته‌شده: %s%s — بازه: %s تا %s در برابر %s روز قبل از آن', wp_date( 'Y/m/d H:i', $r['time'] ), $r['by'] ? '، با ' . $r['by'] : '', $r['input']['period']['from'], $r['input']['period']['to'], number_format_i18n( $days ) ) ); ?></p>
				<?php endif; ?>
			</section>
			<?php if ( $r ) : ?>
				<section class="ssai-card"><?php echo self::render( $r ); // phpcs:ignore WordPress.Security.EscapeOutput ?></section>
			<?php endif; ?>
		</div>
		<script>
		document.getElementById('ssai-ins-run').addEventListener('click', function () {
			var b = this, out = document.getElementById('ssai-ins-out'), fd = new FormData();
			fd.append('action', 'ssai_insight'); fd.append('nonce', (window.SSAI || {}).nonce || ''); fd.append('days', b.getAttribute('data-days'));
			b.disabled = true; out.textContent = 'در حال جمع‌آوری داده و تحلیل… (ممکن است یکی دو دقیقه طول بکشد)';
			fetch((window.SSAI || {}).ajax || ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); })
				.then(function (j) { if (!j.success) throw new Error(j.data && j.data.message || 'خطا'); out.textContent = '✓ آماده شد؛ در حال بارگذاری…'; location.reload(); })
				.catch(function (e) { out.textContent = '✗ ' + e.message; b.disabled = false; });
		});
		</script>
		<?php
	}
}
