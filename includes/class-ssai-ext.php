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
 */
class SSAI_Ext {

	const CACHE = 43200;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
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

	public static function hello() {
		return rest_ensure_response(
			array(
				'name'    => get_bloginfo( 'name' ),
				'home'    => home_url( '/' ),
				'version' => SSAI_VERSION,
				'gsc'     => SSAI_GSC::connected(),
				'leads'   => class_exists( 'SSAI_Leads' ) && SSAI_Leads::on(),
				'ga4'     => class_exists( 'SSAI_GA4' ) && SSAI_GA4::ready(),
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
		$counts = array( 'near' => 0, 'ctr' => 0, 'cannibal' => 0 );
		foreach ( $q as $k => $v ) {
			$im  = $v['impressions'];
			$pos = $im ? $v['pw'] / $im : 0;
			$ctr = $im ? $v['clicks'] / $im : 0;
			usort( $v['pages'], function ( $a, $b ) { return $b['impressions'] <=> $a['impressions']; } );
			$flags = array();
			if ( $pos >= 8 && $pos <= 20 && $im >= 50 ) {
				$flags[] = 'near';
			}
			$exp = self::expected_ctr( $pos );
			if ( $pos <= 10 && $im >= 100 && $ctr < 0.5 * $exp ) {
				$flags[] = 'ctr';
			}
			$big = array_filter( $v['pages'], function ( $p ) use ( $im ) { return $p['impressions'] >= max( 10, 0.1 * $im ); } );
			if ( $im >= 50 && count( $big ) >= 2 ) {
				$flags[] = 'cannibal';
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
				'flags'       => $flags,
				'pages'       => array_slice( in_array( 'cannibal', $flags, true ) ? array_values( $big ) : $v['pages'], 0, 5 ),
			);
		}
		uasort( $out, function ( $a, $b ) { return $b['impressions'] <=> $a['impressions']; } );
		return array( 'queries' => $out, 'counts' => $counts );
	}

	public static function insights( $days ) {
		$days = max( 7, min( 480, (int) $days ) );
		$key  = 'ssai_ext_i_' . $days;
		$c    = get_transient( $key );
		if ( is_array( $c ) ) {
			return $c;
		}
		if ( ! SSAI_GSC::connected() ) {
			return new WP_Error( 'ssai_ext_gsc', 'سرچ کنسول در افزونه وردپرس این سایت وصل نیست.', array( 'status' => 409 ) );
		}
		$to = wp_date( 'Y-m-d', time() - 2 * DAY_IN_SECONDS );
		$r  = SSAI_GSC::query(
			array(
				'startDate'  => wp_date( 'Y-m-d', time() - ( $days + 1 ) * DAY_IN_SECONDS ),
				'endDate'    => $to,
				'dimensions' => array( 'query', 'page' ),
				'rowLimit'   => 25000,
			)
		);
		if ( is_wp_error( $r ) ) {
			return new WP_Error( 'ssai_ext_gsc', $r->get_error_message(), array( 'status' => 502 ) );
		}
		$a          = self::analyze( isset( $r['rows'] ) ? $r['rows'] : array() );
		$a['days']  = $days;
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
		set_transient( $key, $a, self::CACHE );
		return $a;
	}

	public static function insights_rest( $req ) {
		$a = self::insights( (int) $req['days'] );
		return is_wp_error( $a ) ? $a : rest_ensure_response( $a );
	}

	/** Path key shared with GA4: lower case, decoded, no trailing slash. */
	public static function path( $url ) {
		return class_exists( 'SSAI_GA4' ) ? SSAI_GA4::path_key( $url ) : '/' . trim( mb_strtolower( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ), '/' );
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
			$id = (int) url_to_postid( $u );
			if ( ! $id && '/' === self::path( $u ) ) {
				$id = (int) get_option( 'page_on_front' );
			}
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
}
