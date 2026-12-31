<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data for the Smart SEO AI Chrome extension (shown on Google Search Console pages).
 *
 * The extension never talks to Google itself: it asks this site (Application Password, user with
 * ssai_reports), and the site uses its own Search Console connection (direct or relay), read-only.
 *
 *   GET  /ssai/v1/ext/hello                 site name, plugin version, which data is available
 *   GET  /ssai/v1/ext/insights?days=28      per-query flags: near page one, low CTR, several pages on one query
 *   POST /ssai/v1/ext/pages {urls:[…]}      per page: score, keyword, calls/bookings, GA4, report link
 *   GET  /ssai/v1/ext/compare?from&to&dim   winners and losers against the period just before
 *   GET  /ssai/v1/ext/timeline?from&to      Google ranking updates and this site's approved changes
 *   POST /ssai/v1/ext/fix {url, query}      AI titles and meta descriptions for that page and search
 *   POST /ssai/v1/ext/apply {post_id, field, value}  applies one (logged, can be undone)
 */
class SSAI_Ext {

	const CACHE = 43200;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'more_routes' ) );
	}

	public static function can() {
		return current_user_can( 'ssai_reports' ) || current_user_can( 'ssai_site' );
	}

	public static function routes() {
		$p = array( __CLASS__, 'can' );
		register_rest_route( SSAI_API::NS, '/ext/hello', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'hello' ), 'permission_callback' => $p ) );
		register_rest_route(
			SSAI_API::NS,
			'/ext/insights',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'insights_rest' ),
				'permission_callback' => $p,
				'args'                => array( 'days' => array( 'type' => 'integer', 'default' => 28, 'minimum' => 7, 'maximum' => 480 ) ),
			)
		);
		register_rest_route(
			SSAI_API::NS,
			'/ext/pages',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'pages_rest' ),
				'permission_callback' => $p,
				'args'                => array( 'urls' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'maxItems' => 200 ) ),
			)
		);
	}

	public static function more_routes() {
		$p    = array( __CLASS__, 'can' );
		$date = array( 'type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$' );
		register_rest_route(
			SSAI_API::NS,
			'/ext/compare',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'compare_rest' ),
				'permission_callback' => $p,
				'args'                => array( 'from' => $date + array( 'required' => true ), 'to' => $date + array( 'required' => true ), 'dim' => array( 'type' => 'string', 'enum' => array( 'query', 'page' ), 'default' => 'query' ) ),
			)
		);
		register_rest_route(
			SSAI_API::NS,
			'/ext/timeline',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'timeline_rest' ),
				'permission_callback' => $p,
				'args'                => array( 'from' => $date + array( 'required' => true ), 'to' => $date + array( 'required' => true ) ),
			)
		);
		register_rest_route(
			SSAI_API::NS,
			'/ext/fix',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'fix_rest' ),
				'permission_callback' => $p,
				'args'                => array( 'url' => array( 'type' => 'string', 'required' => true ), 'query' => array( 'type' => 'string', 'required' => true ) ),
			)
		);
		register_rest_route(
			SSAI_API::NS,
			'/ext/apply',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'apply_rest' ),
				'permission_callback' => function ( $req ) {
					return SSAI_Applier::can( (int) $req['post_id'] );
				},
				'args'                => array( 'post_id' => array( 'type' => 'integer', 'required' => true ), 'field' => array( 'type' => 'string', 'enum' => array( 'seo_title', 'meta_description' ) ), 'value' => array( 'type' => 'string', 'required' => true, 'maxLength' => 300 ) ),
			)
		);
	}

	public static function hello() {
		return rest_ensure_response(
			array(
				'name'    => get_bloginfo( 'name' ),
				'home'    => home_url( '/' ),
				'version' => SSAI_VERSION,
				'gsc'     => SSAI_GSC::connected(),
				'leads'   => class_exists( 'SSAI_Leads' ) && SSAI_Leads::on(),
				'ga4'     => class_exists( 'SSAI_GA4' ) && SSAI_GA4::ready(),
				'ai'      => class_exists( 'SSAI_AI_Client' ) && method_exists( 'SSAI_AI_Client', 'ready' ) ? (bool) SSAI_AI_Client::ready() : true,
				'apply'   => current_user_can( SSAI_Settings::get( 'apply_cap' ) ),
				'brand'   => self::brand_terms(),
			)
		);
	}

	/** Typical organic CTR at a position (rough industry curve; used only to flag outliers). */
	public static function expected_ctr( $pos ) {
		$c = array( 1 => 0.28, 2 => 0.15, 3 => 0.10, 4 => 0.07, 5 => 0.05, 6 => 0.04, 7 => 0.03, 8 => 0.025, 9 => 0.02, 10 => 0.018 );
		$p = max( 1, (int) round( $pos ) );
		return isset( $c[ $p ] ) ? $c[ $p ] : 0.01;
	}

	/**
	 * Flags from query+page rows of Search Console.
	 *
	 * @param array $rows [ keys => [ query, page ], clicks, impressions, ctr, position ].
	 * @return array [ 'queries' => [ q => {clicks, impressions, ctr, position, flags[], pages[]} ], 'counts' => {...} ]
	 */
	public static function analyze( $rows ) {
		$q = array();
		foreach ( $rows as $r ) {
			if ( empty( $r['keys'][0] ) ) {
				continue;
			}
			$k = (string) $r['keys'][0];
			if ( ! isset( $q[ $k ] ) ) {
				$q[ $k ] = array( 'clicks' => 0, 'impressions' => 0, 'pw' => 0.0, 'pages' => array() );
			}
			$im                  = (int) $r['impressions'];
			$q[ $k ]['clicks']      += (int) $r['clicks'];
			$q[ $k ]['impressions'] += $im;
			$q[ $k ]['pw']          += $im * (float) $r['position'];
			if ( isset( $r['keys'][1] ) ) {
				$q[ $k ]['pages'][] = array( 'url' => (string) $r['keys'][1], 'clicks' => (int) $r['clicks'], 'impressions' => $im, 'position' => round( (float) $r['position'], 1 ) );
			}
		}
		$out    = array();
		$counts = array( 'near' => 0, 'top3' => 0, 'ctr' => 0, 'cannibal' => 0, 'missing' => 0 );
		foreach ( $q as $k => $v ) {
			$im  = $v['impressions'];
			$pos = $im ? $v['pw'] / $im : 0;
			$ctr = $im ? $v['clicks'] / $im : 0;
			usort( $v['pages'], function ( $a, $b ) { return $b['impressions'] <=> $a['impressions']; } );
			// Opportunity flags use the position of the page Google shows most for this search: a second page far
			// down would otherwise drag the average (2.8 and 29.9 → "15").
			$pp    = $v['pages'] ? (float) $v['pages'][0]['position'] : $pos;
			$flags = array();
			if ( $pp >= 8 && $pp <= 20 && $im >= 50 ) {
				$flags[] = 'near';
			}
			if ( $pp >= 4 && $pp < 8 && $im >= 50 ) {
				$flags[] = 'top3';
			}
			$exp = self::expected_ctr( $pp );
			if ( $pp <= 10 && $im >= 100 && $ctr < 0.5 * $exp ) {
				$flags[] = 'ctr';
			}
			$big  = array_values( array_filter( $v['pages'], function ( $p ) use ( $im ) { return $p['impressions'] >= max( 10, 0.1 * $im ); } ) );
			$best = $big ? min( array_column( $big, 'position' ) ) : 0;
			$main = '';
			// Several pages count as competing only when none of them is already in the top 3; several pages
			// all near the top (sitelinks, brand searches) are good, not a problem.
			if ( $im >= 50 && count( $big ) >= 2 && $best > 3 ) {
				$flags[] = 'cannibal';
				$pick = $big;
				usort( $pick, function ( $a, $b ) { return $b['clicks'] <=> $a['clicks'] ?: $a['position'] <=> $b['position']; } );
				$main = $pick[0]['url'];
			}
			foreach ( $flags as $f ) {
				$counts[ $f ]++;
			}
			$out[ $k ] = array(
				'clicks'      => $v['clicks'],
				'impressions' => $im,
				'ctr'         => round( $ctr * 100, 1 ),
				'expected'    => round( $exp * 100, 1 ),
				'position'    => round( $pos, 1 ),
				'page_pos'    => round( $pp, 1 ),
				'main'        => $main,
				'flags'       => $flags,
				'pages'       => array_slice( in_array( 'cannibal', $flags, true ) ? array_values( $big ) : $v['pages'], 0, 5 ),
			);
		}
		uasort( $out, function ( $a, $b ) { return $b['impressions'] <=> $a['impressions']; } );
		return array( 'queries' => $out, 'counts' => $counts );
	}

	public static function insights( $days, $from = '', $to = '' ) {
		$days = max( 1, min( 480, (int) $days ) );
		$key  = 'ssai_ext_i_' . ( '' !== $from ? md5( $from . $to ) : $days );
		$c    = get_transient( $key );
		if ( is_array( $c ) ) {
			return $c;
		}
		if ( ! SSAI_GSC::connected() ) {
			return new WP_Error( 'ssai_ext_gsc', 'سرچ کنسول در افزونه وردپرس این سایت وصل نیست.', array( 'status' => 409 ) );
		}
		if ( '' === $from ) {
			$to   = wp_date( 'Y-m-d', time() - 2 * DAY_IN_SECONDS );
			$from = wp_date( 'Y-m-d', time() - ( $days + 1 ) * DAY_IN_SECONDS );
		} else {
			$days = (int) round( ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS ) + 1;
		}
		$r  = SSAI_GSC::query(
			array(
				'startDate'  => $from,
				'endDate'    => $to,
				'dimensions' => array( 'query', 'page' ),
				'rowLimit'   => 25000,
			)
		);
		if ( is_wp_error( $r ) ) {
			// Show the last good answer (marked as old) rather than nothing.
			$last = get_option( 'ssai_ext_last_' . $days );
			if ( is_array( $last ) && ! empty( $last['queries'] ) ) {
				$last['stale'] = array( 'at' => isset( $last['at'] ) ? $last['at'] : 0, 'error' => $r->get_error_message() );
				set_transient( $key, $last, 15 * MINUTE_IN_SECONDS );
				return $last;
			}
			return new WP_Error( 'ssai_ext_gsc', $r->get_error_message(), array( 'status' => 502 ) );
		}
		$a          = self::analyze( isset( $r['rows'] ) ? $r['rows'] : array() );
		self::mark_missing( $a );
		$a['noleads'] = self::noleads( $from, $to );
		$a['counts']['noleads'] = is_array( $a['noleads'] ) && ! empty( $a['noleads']['pages'] ) ? count( $a['noleads']['pages'] ) : 0;
		$a['days']  = $days;
		$a['from']  = $from;
		$a['until'] = $to;
		// Keep the answer small: flagged queries plus the 2,000 with most impressions.
		$keep = array();
		$i    = 0;
		foreach ( $a['queries'] as $k => $v ) {
			if ( $v['flags'] || $i < 2000 ) {
				$keep[ $k ] = $v;
			}
			$i++;
		}
		$a['queries'] = $keep;
		$a['at']      = time();
		set_transient( $key, $a, self::CACHE );
		if ( in_array( $days, array( 7, 28, 90, 180, 480 ), true ) ) {
			update_option( 'ssai_ext_last_' . $days, $a, false );
		}
		return $a;
	}

	public static function insights_rest( $req ) {
		$from = (string) $req->get_param( 'from' );
		$to   = (string) $req->get_param( 'to' );
		$ok   = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) && $from <= $to;
		$a    = self::insights( (int) $req['days'], $ok ? $from : '', $ok ? $to : '' );
		return is_wp_error( $a ) ? $a : rest_ensure_response( $a );
	}

	/** Path key shared with GA4: lower case, decoded, no trailing slash. */
	public static function path( $url ) {
		return class_exists( 'SSAI_GA4' ) ? SSAI_GA4::path_key( $url ) : '/' . trim( mb_strtolower( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ), '/' );
	}

	/**
	 * Post ID of an address on this site. WordPress's url_to_postid() misses pages served at the site root by
	 * builders or custom post types (Elementor landing pages, Avada portfolio, …), so the slug is tried too.
	 */
	public static function post_id( $url ) {
		// Icon words that can stick to an address copied from Search Console's table.
		$url = preg_replace( '#(launch|open_in_new|content_copy|filter_alt|more_vert)+$#', '', trim( (string) $url ) );
		$id  = (int) url_to_postid( $url );
		if ( $id ) {
			return $id;
		}
		$path = trim( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ), '/' );
		if ( '' === $path ) {
			return (int) get_option( 'page_on_front' );
		}
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		foreach ( array( 'e-landing-page', 'elementor_library' ) as $extra ) {
			if ( post_type_exists( $extra ) && ! in_array( $extra, $types, true ) ) {
				$types[] = $extra;
			}
		}
		$page = get_page_by_path( $path, OBJECT, $types );
		if ( $page && 'publish' === $page->post_status ) {
			return (int) $page->ID;
		}
		$slug = sanitize_title( basename( $path ) );
		$ids  = get_posts( array( 'name' => $slug, 'post_type' => $types, 'post_status' => 'publish', 'fields' => 'ids', 'numberposts' => 5, 'no_found_rows' => true, 'suppress_filters' => false ) );
		foreach ( $ids as $cand ) {
			// Accept only a post whose own address is this address (same path), so a same-named post elsewhere is not taken.
			if ( trim( rawurldecode( (string) wp_parse_url( get_permalink( $cand ), PHP_URL_PATH ) ), '/' ) === $path ) {
				return (int) $cand;
			}
		}
		return 1 === count( $ids ) ? (int) $ids[0] : 0;
	}

	public static function pages_rest( $req ) {
		global $wpdb;
		$urls  = array_slice( array_unique( array_map( 'strval', (array) $req['urls'] ) ), 0, 200 );
		$home  = preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$leads = array();
		if ( class_exists( 'SSAI_Leads' ) && SSAI_Leads::on() ) {
			$t    = $wpdb->prefix . 'ssai_leads';
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, path, COUNT(*) AS n, SUM(source = 'google') AS g FROM $t WHERE day >= %s GROUP BY post_id, path", wp_date( 'Y-m-d', time() - 28 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
			foreach ( (array) $rows as $r ) {
				$k = self::path( $r->path );
				if ( ! isset( $leads[ $k ] ) ) {
					$leads[ $k ] = array( 0, 0 );
				}
				$leads[ $k ][0] += (int) $r->n;
				$leads[ $k ][1] += (int) $r->g;
			}
		}
		$ga = null;
		if ( class_exists( 'SSAI_GA4' ) && SSAI_GA4::ready() ) {
			$g  = SSAI_GA4::pages( wp_date( 'Y-m-d', time() - 28 * DAY_IN_SECONDS ), wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) );
			$ga = is_wp_error( $g ) ? null : $g['pages'];
		}
		$out = array();
		foreach ( $urls as $u ) {
			$host = preg_replace( '/^www\./', '', (string) wp_parse_url( $u, PHP_URL_HOST ) );
			if ( '' === $host || $host !== $home ) {
				continue;
			}
			$id = self::post_id( $u );
			$k   = self::path( $u );
			$row = array( 'post_id' => $id );
			if ( $id && current_user_can( 'edit_post', $id ) ) {
				$score = get_post_meta( $id, SSAI_Analyzer::META_SCORE, true );
				$row  += array(
					'title'   => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
					'score'   => '' === $score ? null : (int) $score,
					'keyword' => (string) get_post_meta( $id, SSAI_Content::META_KW, true ),
					'report'  => SSAI_Report::url( $id ),
					'edit'    => get_edit_post_link( $id, 'raw' ),
				);
			}
			if ( $leads ) {
				$row['leads']        = isset( $leads[ $k ] ) ? $leads[ $k ][0] : 0;
				$row['leads_google'] = isset( $leads[ $k ] ) ? $leads[ $k ][1] : 0;
			}
			if ( is_array( $ga ) ) {
				$v         = isset( $ga[ $k ] ) ? $ga[ $k ] : null;
				$row['ga'] = $v ? array(
					'organic'  => (int) round( $v['org']['sessions'] ),
					'engaged'  => $v['org']['sessions'] > 0 ? (int) round( min( 1, $v['org']['engagedSessions'] / $v['org']['sessions'] ) * 100 ) : null,
					'key'      => (int) round( $v['org']['keyEvents'] ),
				) : array( 'organic' => 0, 'engaged' => null, 'key' => 0 );
			}
			$out[ $u ] = $row;
		}
		return rest_ensure_response( array( 'pages' => (object) $out ) );
	}
	/**
	 * Pages with real Google traffic but no calls, bookings or forms («تماس و نوبت» module).
	 * Expected calls = the page's Google clicks × the site's own rate of Google calls per Google click.
	 *
	 * @return array|null null when the module is off; [ status, from, to, rate, pages[] ]
	 */
	public static function noleads( $from, $to ) {
		if ( ! class_exists( 'SSAI_Leads' ) || ! SSAI_Leads::on() ) {
			return null;
		}
		global $wpdb;
		$t     = $wpdb->prefix . 'ssai_leads';
		$first = $wpdb->get_var( "SELECT MIN(day) FROM $t" ); // phpcs:ignore WordPress.DB
		if ( ! $first ) {
			return array( 'status' => 'nodata' );
		}
		$wf = max( $from, (string) $first );
		if ( strtotime( $to ) - strtotime( $wf ) < 13 * DAY_IN_SECONDS ) {
			return array( 'status' => 'short', 'since' => (string) $first );
		}
		$key = 'ssai_ext_n_' . md5( $wf . $to );
		$c   = get_transient( $key );
		if ( is_array( $c ) ) {
			return $c;
		}
		$r = SSAI_GSC::query( array( 'startDate' => $wf, 'endDate' => $to, 'dimensions' => array( 'page' ), 'rowLimit' => 5000 ) );
		if ( is_wp_error( $r ) ) {
			return array( 'status' => 'error', 'error' => $r->get_error_message() );
		}
		$clicks = array();
		foreach ( isset( $r['rows'] ) ? $r['rows'] : array() as $x ) {
			$clicks[ (string) $x['keys'][0] ] = array( (int) $x['clicks'], (int) $x['impressions'] );
		}
		$leads = array();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT path, COUNT(*) AS n, SUM(source = 'google') AS g FROM $t WHERE day >= %s AND day <= %s GROUP BY path", $wf, $to ) ); // phpcs:ignore WordPress.DB
		foreach ( (array) $rows as $x ) {
			$k = self::path( $x->path );
			if ( ! isset( $leads[ $k ] ) ) {
				$leads[ $k ] = array( 0, 0 );
			}
			$leads[ $k ][0] += (int) $x->n;
			$leads[ $k ][1] += (int) $x->g;
		}
		$out = self::noleads_pick( $clicks, $leads );
		$out += array( 'status' => 'ok', 'from' => $wf, 'to' => $to );
		foreach ( $out['pages'] as &$p ) {
			$id = self::post_id( $p['url'] );
			$p += array(
				'post_id' => $id,
				'title'   => $id ? html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ) : '',
				'edit'    => $id ? get_edit_post_link( $id, 'raw' ) : '',
			);
		}
		unset( $p );
		set_transient( $key, $out, self::CACHE );
		return $out;
	}

	/** Pure part of noleads(): [ url => [clicks, impr] ], [ path => [all, google] ] → rate and flagged pages. */
	public static function noleads_pick( $clicks, $leads ) {
		$gl = 0;
		$gc = 0;
		foreach ( $clicks as $u => $v ) {
			$gc += $v[0];
			$k   = self::path( $u );
			$gl += isset( $leads[ $k ] ) ? $leads[ $k ][1] : 0;
		}
		$rate  = $gc ? $gl / $gc : 0;
		$pages = array();
		foreach ( $clicks as $u => $v ) {
			$k   = self::path( $u );
			$all = isset( $leads[ $k ] ) ? $leads[ $k ][0] : 0;
			$exp = $v[0] * $rate;
			if ( $v[0] >= 10 && 0 === $all && ( $exp >= 2 || ( ! $rate && $v[0] >= 30 ) ) ) {
				$pages[] = array( 'url' => $u, 'path' => $k, 'clicks' => $v[0], 'impr' => $v[1], 'expected' => round( $exp, 1 ) );
			}
		}
		usort( $pages, function ( $a, $b ) { return $b['clicks'] <=> $a['clicks']; } );
		return array( 'rate' => round( $rate * 100, 2 ), 'google_leads' => $gl, 'google_clicks' => $gc, 'pages' => array_slice( $pages, 0, 30 ) );
	}

	/* ------------------------------------------------------------ v2: missing words, compare, timeline, fix */

	/** Brand words (Smart SEO AI › Local SEO name, site name, and the «brand» list of the extension option). */
	public static function brand_terms() {
		$o     = get_option( 'ssai_ext' );
		$terms = is_array( $o ) && ! empty( $o['brand'] ) ? (array) $o['brand'] : array();
		if ( ! $terms ) {
			$name = trim( preg_replace( '/[|\-–—:].*$/u', '', (string) get_bloginfo( 'name' ) ) );
			foreach ( preg_split( '/\s+/u', $name ) as $w ) {
				if ( mb_strlen( $w ) >= 4 && ! in_array( $w, array( 'کلینیک', 'دندانپزشکی', 'فروشگاه', 'شرکت', 'گروه', 'سایت', 'دکتر', 'clinic', 'shop', 'store' ), true ) ) {
					$terms[] = $w;
				}
			}
		}
		return array_values( array_unique( array_filter( array_map( 'trim', $terms ) ) ) );
	}

	/** Meaningful words of a search (normalised, short and common words dropped). */
	public static function words( $q ) {
		$stop = array( 'در', 'و', 'به', 'از', 'با', 'برای', 'که', 'را', 'این', 'آن', 'یا', 'تا', 'چی', 'چیست', 'چه', 'کجا', 'است', 'the', 'a', 'an', 'of', 'in', 'for', 'and', 'to', 'how', 'what' );
		$out  = array();
		foreach ( preg_split( '/[\s\x{200C}]+/u', SSAI_Persian::norm( mb_strtolower( (string) $q ) ) ) as $w ) {
			if ( mb_strlen( $w ) >= 2 && ! in_array( $w, $stop, true ) ) {
				$out[] = SSAI_Persian::stem( $w );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** Share (0..1) of the search's words found in a text. */
	public static function coverage( $words, $text ) {
		if ( ! $words ) {
			return 1.0;
		}
		$have = array();
		foreach ( preg_split( '/[\s\x{200C}]+/u', SSAI_Persian::norm( mb_strtolower( (string) $text ) ) ) as $w ) {
			if ( '' !== $w ) {
				$have[ SSAI_Persian::stem( $w ) ] = true;
			}
		}
		$n = 0;
		foreach ( $words as $w ) {
			$n += isset( $have[ $w ] ) ? 1 : 0;
		}
		return (float) $n / count( $words );
	}

	/** Flags searches whose main page lacks their words in the body ('missing') and notes title/H1 coverage. */
	public static function mark_missing( &$a, $limit = 400 ) {
		$texts = array();
		$i     = 0;
		foreach ( $a['queries'] as $q => &$v ) {
			if ( $i++ >= $limit || $v['impressions'] < 30 || empty( $v['pages'][0]['url'] ) ) {
				continue;
			}
			$url = $v['pages'][0]['url'];
			if ( ! isset( $texts[ $url ] ) ) {
				$id            = self::post_id( $url );
				$d             = $id ? SSAI_Content::data( $id ) : null;
				$h1            = array();
				// The published page's H1 (Elementor and other builders keep it outside the saved content).
				$ph = $id && method_exists( 'SSAI_Analyzer', 'page_h1s' ) ? SSAI_Analyzer::page_h1s( $id, false ) : null;
				if ( is_array( $ph ) && ! empty( $ph['h1'] ) ) {
					$h1 = array_values( (array) $ph['h1'] );
				}
				foreach ( $h1 ? array() : ( is_array( $d ) && ! empty( $d['headings'] ) ? $d['headings'] : array() ) as $h ) {
					if ( 1 === (int) $h['level'] ) {
						$h1[] = $h['text'];
					}
				}
				$texts[ $url ] = is_array( $d ) ? array( 'title' => ( '' !== (string) $d['seo_title'] ? $d['seo_title'] : $d['title'] ), 'h1' => $h1 ? implode( ' ', $h1 ) : $d['title'], 'body' => $d['title'] . ' ' . $d['text'] ) : null;
			}
			$t = $texts[ $url ];
			if ( ! $t ) {
				continue;
			}
			$w        = self::words( $q );
			$v['in']  = array(
				'title' => round( self::coverage( $w, $t['title'] ) * 100 ),
				'h1'    => round( self::coverage( $w, $t['h1'] ) * 100 ),
				'body'  => round( self::coverage( $w, $t['body'] ) * 100 ),
			);
			// Pages already in the top 3 for this search need nothing here (a low click rate shows as «CTR کم»).
			$pp = isset( $v['page_pos'] ) ? $v['page_pos'] : $v['position'];
			if ( $pp > 3 && ( $v['in']['body'] < 100 || $v['in']['title'] < 50 ) ) {
				$v['flags'][] = 'missing';
				$a['counts']['missing']++;
			}
		}
		unset( $v );
	}

	/** Totals per key (query or page) of one Search Console period. */
	private static function totals_by( $dim, $from, $to ) {
		$r = SSAI_GSC::query( array( 'startDate' => $from, 'endDate' => $to, 'dimensions' => array( $dim ), 'rowLimit' => 25000 ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$out = array();
		foreach ( isset( $r['rows'] ) ? $r['rows'] : array() as $x ) {
			$out[ (string) $x['keys'][0] ] = array( (int) $x['clicks'], (int) $x['impressions'], (float) $x['position'] );
		}
		return $out;
	}

	/**
	 * Winners and losers: this period against the same number of days just before it.
	 *
	 * @return array|WP_Error
	 */
	public static function compare( $from, $to, $dim = 'query' ) {
		$days  = (int) round( ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS ) + 1;
		$pto   = gmdate( 'Y-m-d', strtotime( $from ) - DAY_IN_SECONDS );
		$pfrom = gmdate( 'Y-m-d', strtotime( $pto ) - ( $days - 1 ) * DAY_IN_SECONDS );
		$key   = 'ssai_ext_c_' . md5( $dim . $from . $to );
		$c     = get_transient( $key );
		if ( is_array( $c ) ) {
			return $c;
		}
		if ( ! SSAI_GSC::connected() ) {
			return new WP_Error( 'ssai_ext_gsc', 'سرچ کنسول در افزونه وردپرس این سایت وصل نیست.', array( 'status' => 409 ) );
		}
		$now = self::totals_by( $dim, $from, $to );
		$old = is_wp_error( $now ) ? $now : self::totals_by( $dim, $pfrom, $pto );
		if ( is_wp_error( $old ) ) {
			return new WP_Error( 'ssai_ext_gsc', $old->get_error_message(), array( 'status' => 502 ) );
		}
		$a = self::diff( $now, $old );
		$a += array( 'dim' => $dim, 'from' => $from, 'to' => $to, 'pfrom' => $pfrom, 'pto' => $pto );
		set_transient( $key, $a, self::CACHE );
		return $a;
	}

	/** Pure part of compare(): rows with change and a likely reason, sorted. */
	public static function diff( $now, $old ) {
		$rows = array();
		foreach ( array_unique( array_merge( array_keys( $now ), array_keys( $old ) ) ) as $k ) {
			$n  = isset( $now[ $k ] ) ? $now[ $k ] : array( 0, 0, 0 );
			$o  = isset( $old[ $k ] ) ? $old[ $k ] : array( 0, 0, 0 );
			$dc = $n[0] - $o[0];
			if ( 0 === $dc && abs( $n[1] - $o[1] ) < 20 ) {
				continue;
			}
			$why = '';
			if ( ! $o[1] ) {
				$why = 'new';
			} elseif ( ! $n[1] ) {
				$why = 'gone';
			} elseif ( $n[2] && $o[2] && $n[2] - $o[2] >= 1.5 ) {
				$why = 'rank_down';
			} elseif ( $n[2] && $o[2] && $o[2] - $n[2] >= 1.5 ) {
				$why = 'rank_up';
			} elseif ( $o[1] && ( $n[1] - $o[1] ) / $o[1] <= -0.3 ) {
				$why = 'demand_down';
			} elseif ( $o[1] && ( $n[1] - $o[1] ) / $o[1] >= 0.3 ) {
				$why = 'demand_up';
			} elseif ( $o[1] && $n[1] && ( $n[0] / $n[1] ) < 0.7 * ( $o[0] / max( 1, $o[1] ) ) ) {
				$why = 'ctr_down';
			} elseif ( $o[1] && $n[1] && ( $n[0] / $n[1] ) > 1.3 * ( $o[0] / max( 1, $o[1] ) ) ) {
				$why = 'ctr_up';
			}
			$rows[] = array(
				'key'    => (string) $k,
				'clicks' => array( $n[0], $o[0] ),
				'impr'   => array( $n[1], $o[1] ),
				'pos'    => array( round( $n[2], 1 ), round( $o[2], 1 ) ),
				'why'    => $why,
			);
		}
		$win = array_values( array_filter( $rows, function ( $r ) { return $r['clicks'][0] > $r['clicks'][1]; } ) );
		$los = array_values( array_filter( $rows, function ( $r ) { return $r['clicks'][0] < $r['clicks'][1]; } ) );
		usort( $win, function ( $a, $b ) { return ( $b['clicks'][0] - $b['clicks'][1] ) <=> ( $a['clicks'][0] - $a['clicks'][1] ); } );
		usort( $los, function ( $a, $b ) { return ( $a['clicks'][0] - $a['clicks'][1] ) <=> ( $b['clicks'][0] - $b['clicks'][1] ); } );
		$tot = array( 0, 0, 0, 0 );
		foreach ( $now as $v ) {
			$tot[0] += $v[0];
			$tot[2] += $v[1];
		}
		foreach ( $old as $v ) {
			$tot[1] += $v[0];
			$tot[3] += $v[1];
		}
		return array(
			'winners' => array_slice( $win, 0, 50 ),
			'losers'  => array_slice( $los, 0, 50 ),
			'total'   => array( 'clicks' => array( $tot[0], $tot[1] ), 'impr' => array( $tot[2], $tot[3] ) ),
		);
	}

	public static function compare_rest( $req ) {
		if ( $req['from'] > $req['to'] ) {
			return new WP_Error( 'ssai_ext_range', 'بازه نامعتبر است.', array( 'status' => 400 ) );
		}
		$a = self::compare( $req['from'], $req['to'], $req['dim'] );
		return is_wp_error( $a ) ? $a : rest_ensure_response( $a );
	}

	/** Google ranking updates and this site's approved changes inside a period. */
	public static function timeline( $from, $to ) {
		$u = SSAI_Guidelines::updates();
		if ( empty( $u['time'] ) || $u['time'] < time() - 3 * DAY_IN_SECONDS ) {
			SSAI_Guidelines::fetch();
			$u = SSAI_Guidelines::updates();
		}
		$upd = array();
		foreach ( (array) $u['items'] as $it ) {
			$end = '' !== $it['end'] ? $it['end'] : gmdate( 'Y-m-d' );
			if ( '' !== $it['date'] && $it['date'] <= $to && $end >= $from ) {
				$upd[] = array( 'title' => $it['title'], 'date' => $it['date'], 'end' => $it['end'] );
			}
		}
		$fields = class_exists( 'SSAI_Applier' ) ? SSAI_Applier::fields() : array();
		$chg    = array();
		foreach ( SSAI_Impact::changes( 500 ) as $c ) {
			$day = wp_date( 'Y-m-d', $c['time'] );
			if ( $day < $from || $day > $to ) {
				continue;
			}
			$chg[] = array(
				'date'  => $day,
				'title' => html_entity_decode( get_the_title( $c['post'] ), ENT_QUOTES, 'UTF-8' ),
				'url'   => get_permalink( $c['post'] ),
				'field' => isset( $fields[ $c['field'] ] ) ? $fields[ $c['field'] ] : $c['field'],
				'new'   => mb_substr( wp_strip_all_tags( $c['new'] ), 0, 120 ),
			);
		}
		return array( 'updates' => $upd, 'changes' => array_slice( $chg, 0, 200 ) );
	}

	public static function timeline_rest( $req ) {
		return rest_ensure_response( self::timeline( $req['from'], $req['to'] ) );
	}

	/** AI: 3 SEO titles and 3 meta descriptions for a page so it answers one search better. */
	public static function fix_rest( $req ) {
		$url = (string) $req['url'];
		$q   = sanitize_text_field( (string) $req['query'] );
		$id  = self::post_id( $url );
		if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'ssai_ext_page', 'این صفحه در وردپرس پیدا نشد یا اجازه ویرایشش را ندارید.', array( 'status' => 404 ) );
		}
		$d = SSAI_Content::data( $id );
		$k = 'ssai_ext_f_' . md5( $id . '|' . $q . '|' . $d['seo_title'] . '|' . $d['meta_description'] );
		$c = get_transient( $k );
		if ( is_array( $c ) ) {
			return rest_ensure_response( $c );
		}
		$sq     = SSAI_Analyzer::search_queries( $id, false );
		$system = 'You are a senior SEO specialist. The page below shows in Google for the search in "target_search" but does not get enough clicks or rank. '
			. 'Write 3 alternative SEO titles (50-60 characters) that contain the target search (or its exact words) near the beginning, and 3 meta descriptions (120-155 characters) that contain it naturally and end with a call to action. '
			. 'Keep the page\'s other important searches (other_searches) in mind; do not drop the main topic. Same language as the page. Never invent facts, prices, numbers or claims that the content does not support. '
			. 'Also say in one short sentence (same language) what to add to the page body if the target search words are missing from it. Respond ONLY with JSON: {"titles":["","",""],"metas":["","",""],"body_tip":""}' . "\n\n" . SSAI_Guidelines::prompt();
		$input  = array(
			'target_search'    => $q,
			'current_title'    => $d['seo_title'] ? $d['seo_title'] : $d['title'],
			'current_meta'     => $d['meta_description'],
			'page_title'       => $d['title'],
			'site_name'        => get_bloginfo( 'name' ),
			'headings'         => array_slice( $d['headings'], 0, 20 ),
			'other_searches'   => array_slice( $sq['rows'], 0, 15 ),
			'words_in_body'    => self::coverage( self::words( $q ), $d['title'] . ' ' . $d['text'] ) >= 1 ? 'all' : 'some missing',
			'content_text'     => mb_substr( $d['text'], 0, 4000, 'UTF-8' ),
		);
		$res = SSAI_AI_Client::chat_json( $system, 'Input (JSON):' . "\n" . wp_json_encode( $input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'ssai_ext_ai', $res->get_error_message(), array( 'status' => 502 ) );
		}
		$clean = function ( $list, $max ) {
			$o = array();
			foreach ( array_slice( is_array( $list ) ? $list : array(), 0, 5 ) as $x ) {
				$x = is_string( $x ) ? trim( sanitize_text_field( $x ) ) : '';
				if ( '' !== $x && mb_strlen( $x ) <= $max && ! in_array( $x, $o, true ) ) {
					$o[] = $x;
				}
			}
			return $o;
		};
		$out = array(
			'post_id' => $id,
			'title'   => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
			'current' => array( 'seo_title' => $input['current_title'], 'meta_description' => (string) $d['meta_description'] ),
			'titles'  => $clean( isset( $res['titles'] ) ? $res['titles'] : array(), 90 ),
			'metas'   => $clean( isset( $res['metas'] ) ? $res['metas'] : array(), 220 ),
			'tip'     => isset( $res['body_tip'] ) && is_string( $res['body_tip'] ) ? sanitize_text_field( $res['body_tip'] ) : '',
			'can'     => SSAI_Applier::can( $id ),
			'report'  => SSAI_Report::url( $id ),
		);
		if ( ! $out['titles'] && ! $out['metas'] ) {
			return new WP_Error( 'ssai_ext_ai', 'هوش مصنوعی پیشنهاد قابل استفاده‌ای برنگرداند. دوباره امتحان کنید.', array( 'status' => 502 ) );
		}
		set_transient( $k, $out, DAY_IN_SECONDS );
		return rest_ensure_response( $out );
	}

	public static function apply_rest( $req ) {
		$id = (int) $req['post_id'];
		$f  = (string) $req['field'];
		$v  = 'meta_description' === $f ? sanitize_textarea_field( (string) $req['value'] ) : sanitize_text_field( (string) $req['value'] );
		$r  = SSAI_Applier::apply( $id, $f, $v, array( 'source' => 'chrome' ) );
		if ( is_wp_error( $r ) ) {
			return new WP_Error( 'ssai_ext_apply', $r->get_error_message(), array( 'status' => 400 ) );
		}
		delete_transient( 'ssai_ext_f_' . md5( $id ) ); // Harmless; fix answers are keyed by the old values anyway.
		return rest_ensure_response( array( 'ok' => true, 'report' => SSAI_Report::url( $id ) ) );
	}
}
