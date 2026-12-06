<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST API (namespace ssai/v1), the block editor sidebar and WP-CLI commands.
 *
 * REST routes (all need a logged-in user with the matching capability):
 *   GET  /ssai/v1/score/<id>         SEO score and checks of a page (saved version)
 *   POST /ssai/v1/score/<id>         same, for unsaved editor values: title, content, slug, meta_description, focus_keyword
 *   GET  /ssai/v1/pages              score, keyword and errors of every page (paged: page, per_page)
 *   GET  /ssai/v1/site               cached whole-site audit summary
 *   GET  /ssai/v1/map                graphical site map numbers (stats)
 */
class SSAI_API {

	const NS = 'ssai/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'editor_assets' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'ssai', 'SSAI_CLI' );
		}
	}

	/* ------------------------------------------------------------ REST */

	public static function routes() {
		$can_post = function ( $req ) {
			$id = (int) $req['id'];
			return $id && get_post( $id ) && current_user_can( 'edit_post', $id );
		};
		$can_site = function () {
			return current_user_can( 'ssai_site' );
		};
		register_rest_route(
			self::NS,
			'/score/(?P<id>\d+)',
			array(
				array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'score' ), 'permission_callback' => $can_post ),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'score' ),
					'permission_callback' => $can_post,
					'args'                => array(
						'title'            => array( 'type' => 'string' ),
						'content'          => array( 'type' => 'string' ),
						'slug'             => array( 'type' => 'string' ),
						'meta_description' => array( 'type' => 'string' ),
						'focus_keyword'    => array( 'type' => 'string' ),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/pages',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'pages' ),
				'permission_callback' => function () {
					return current_user_can( 'ssai_pages' ) || current_user_can( 'ssai_site' );
				},
				'args'                => array(
					'page'     => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
					'per_page' => array( 'type' => 'integer', 'default' => 50, 'minimum' => 1, 'maximum' => 200 ),
				),
			)
		);
		register_rest_route( self::NS, '/site', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'site' ), 'permission_callback' => $can_site ) );
		register_rest_route( self::NS, '/map', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'map' ), 'permission_callback' => $can_site ) );
	}

	/** Score + checks; with draft values when sent by POST. */
	public static function score( $req ) {
		$id = (int) $req['id'];
		if ( 'POST' === $req->get_method() ) {
			$draft = array();
			foreach ( array( 'title', 'content', 'slug', 'meta_description', 'focus_keyword' ) as $f ) {
				if ( null !== $req->get_param( $f ) ) {
					$draft[ $f ] = 'content' === $f ? (string) $req->get_param( $f ) : sanitize_text_field( (string) $req->get_param( $f ) );
				}
			}
			SSAI_Content::$draft[ $id ] = $draft;
		}
		$r = SSAI_Analyzer::rules( $id, false );
		unset( SSAI_Content::$draft[ $id ] );
		$d     = $r['data'];
		$items = array();
		foreach ( $r['items'] as $it ) {
			$items[] = array(
				'status'  => $it['status'],
				'message' => wp_strip_all_tags( (string) $it['message'] ),
			);
		}
		return rest_ensure_response(
			array(
				'id'        => $id,
				'score'     => (int) $r['score'],
				'items'     => $items,
				'seo_title' => isset( $d['seo_title'] ) ? $d['seo_title'] : '',
				'meta'      => isset( $d['meta_description'] ) ? $d['meta_description'] : '',
				'keyword'   => isset( $d['focus_keyword'] ) ? $d['focus_keyword'] : '',
				'url'       => isset( $d['url'] ) ? $d['url'] : '',
				'words'     => isset( $d['words'] ) ? (int) $d['words'] : 0,
				'report'    => SSAI_Report::url( $id ),
			)
		);
	}

	public static function pages( $req ) {
		$q   = new WP_Query(
			array(
				'post_type'      => SSAI_Admin::post_types(),
				'post_status'    => 'publish',
				'posts_per_page' => (int) $req['per_page'],
				'paged'          => (int) $req['page'],
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);
		$out = array();
		foreach ( $q->posts as $p ) {
			if ( ! current_user_can( 'edit_post', $p->ID ) ) {
				continue;
			}
			$row   = SSAI_Admin::scan_row( $p );
			$out[] = array(
				'id'       => $p->ID,
				'type'     => $p->post_type,
				'title'    => $row['title'],
				'url'      => $row['url'],
				'keyword'  => $row['kw'],
				'score'    => $row['score'],
				'words'    => $row['words'],
				'errors'   => $row['err'],
				'warnings' => $row['wrn'],
			);
		}
		$res = rest_ensure_response( $out );
		$res->header( 'X-WP-Total', (int) $q->found_posts );
		$res->header( 'X-WP-TotalPages', (int) $q->max_num_pages );
		return $res;
	}

	public static function site() {
		$a = SSAI_Site::cached_audit();
		if ( ! $a ) {
			return new WP_Error( 'ssai_no_audit', 'بررسی کل سایت هنوز اجرا نشده است.', array( 'status' => 404 ) );
		}
		return rest_ensure_response(
			array(
				'time'       => $a['time'],
				'pages'      => $a['pages'],
				'avg_score'  => $a['avg_score'],
				'with_err'   => $a['with_err'],
				'no_meta'    => count( $a['no_meta'] ),
				'thin'       => count( $a['thin'] ),
				'dup_titles' => count( $a['dup_titles'] ),
				'dup_metas'  => count( $a['dup_metas'] ),
				'orphans'    => count( $a['orphans'] ),
				'broken'     => count( $a['broken'] ),
				'noindex'    => count( $a['noindex'] ),
				'img_noalt'  => $a['img_noalt'],
			)
		);
	}

	public static function map() {
		$g = SSAI_Map::graph();
		if ( ! $g ) {
			return new WP_Error( 'ssai_no_map', 'نقشه سایت هنوز ساخته نشده است.', array( 'status' => 404 ) );
		}
		return rest_ensure_response( array_merge( $g['stats'], array( 'last' => $g['last'] ) ) );
	}

	/* ------------------------------------------------------------ Block editor sidebar */

	public static function editor_assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && ! in_array( $screen->post_type, SSAI_Admin::post_types(), true ) ) {
			return;
		}
		wp_enqueue_script(
			'ssai-editor-sidebar',
			SSAI_URL . 'assets/editor-sidebar.js',
			array( 'wp-plugins', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-compose' ),
			SSAI_VERSION,
			true
		);
		wp_add_inline_style( 'wp-components', '.ssai-sb .ssai-sb-score{display:flex;align-items:center;gap:10px;margin-bottom:10px}.ssai-sb .ssai-sb-ring{width:46px;height:46px;border-radius:50%;display:grid;place-items:center;font-weight:700;color:#fff}.ssai-sb ul{margin:0}.ssai-sb li{display:flex;gap:6px;margin:0 0 6px;font-size:12px;line-height:1.6}.ssai-sb li i{flex:0 0 8px;height:8px;border-radius:50%;margin-top:6px}.ssai-sb .ssai-sb-serp{border:1px solid #ddd;border-radius:8px;padding:8px 10px;margin:6px 0 10px;direction:rtl}.ssai-sb .ssai-sb-serp b{display:block;color:#1a0dab;font-weight:400;font-size:15px;line-height:1.4}.ssai-sb .ssai-sb-serp small{color:#006621;display:block;direction:ltr;text-align:left;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.ssai-sb .ssai-sb-serp span{color:#4d5156;font-size:12px}' );
	}
}

/**
 * WP-CLI: wp ssai <command>
 */
class SSAI_CLI {

	/**
	 * SEO score and failed checks of one page.
	 *
	 * ## OPTIONS
	 * <id>
	 * : Post ID.
	 *
	 * @when after_wp_load
	 */
	public function score( $args ) {
		$id = (int) $args[0];
		if ( ! get_post( $id ) ) {
			WP_CLI::error( 'Post not found.' );
		}
		$r = SSAI_Analyzer::rules( $id, false );
		WP_CLI::log( get_the_title( $id ) . ' — score ' . $r['score'] );
		foreach ( $r['items'] as $it ) {
			if ( 'good' !== $it['status'] ) {
				WP_CLI::log( '  [' . $it['status'] . '] ' . wp_strip_all_tags( (string) $it['message'] ) );
			}
		}
	}

	/**
	 * Run the whole-site audit and print the summary.
	 *
	 * @when after_wp_load
	 */
	public function audit() {
		$a = SSAI_Site::audit( true );
		$rows = array(
			array( 'item' => 'pages', 'value' => $a['pages'] ),
			array( 'item' => 'average score', 'value' => $a['avg_score'] ),
			array( 'item' => 'pages with errors', 'value' => $a['with_err'] ),
			array( 'item' => 'no meta description', 'value' => count( $a['no_meta'] ) ),
			array( 'item' => 'thin content', 'value' => count( $a['thin'] ) ),
			array( 'item' => 'duplicate titles', 'value' => count( $a['dup_titles'] ) ),
			array( 'item' => 'orphan pages', 'value' => count( $a['orphans'] ) ),
			array( 'item' => 'broken internal links', 'value' => count( $a['broken'] ) ),
			array( 'item' => 'images without alt', 'value' => $a['img_noalt'] ),
		);
		WP_CLI\Utils\format_items( 'table', $rows, array( 'item', 'value' ) );
	}

	/**
	 * Build (or update) the graphical site map and print its numbers.
	 *
	 * ## OPTIONS
	 * [--all]
	 * : Read every page again, not only new or changed ones.
	 *
	 * @when after_wp_load
	 */
	public function map( $args, $assoc ) {
		$n = SSAI_Map::scan_all( ! empty( $assoc['all'] ) );
		WP_CLI::log( $n . ' pages read.' );
		$g = SSAI_Map::graph();
		if ( $g ) {
			foreach ( $g['stats'] as $k => $v ) {
				WP_CLI::log( str_pad( $k, 14 ) . $v );
			}
		}
		WP_CLI::success( 'Site map updated.' );
	}

	/**
	 * Send the weekly SEO report now (email / Telegram, as set in the settings).
	 *
	 * @when after_wp_load
	 */
	public function report() {
		if ( ! class_exists( 'SSAI_Weekly' ) ) {
			WP_CLI::error( 'Weekly report is not available.' );
		}
		$r = SSAI_Weekly::send( true );
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() );
		}
		WP_CLI::success( 'Report sent.' );
	}
}
