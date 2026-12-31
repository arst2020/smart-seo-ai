<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Optional module: Smart SEO AI for AI agents (WordPress Abilities API, WordPress 6.9+).
 *
 * Read-only abilities give agents a page's SEO checks and searches, the weak pages and a site summary.
 * The one writing ability only *proposes* a change: it waits in «پیشنهادهای عامل‌ها» until a person
 * approves it, and approving goes through SSAI_Applier, so it is logged and can be undone.
 * With the MCP Adapter plugin installed, the abilities are also MCP tools.
 */
class SSAI_Agents {

	const OPT  = 'ssai_agents';
	const META = '_ssai_agent_proposals';
	const SLUG = 'smart-seo-ai-agents';
	const CAT  = 'smart-seo-ai';
	const MAX  = 20; // Proposals kept per page.

	public static function fields() {
		return array(
			'seo_title'        => 'عنوان سئو',
			'meta_description' => 'توضیحات متا',
			'focus_keyword'    => 'کلمه کلیدی',
		);
	}

	public static function on() {
		$o = get_option( self::OPT );
		return is_array( $o ) && ! empty( $o['on'] );
	}

	public static function supported() {
		return function_exists( 'wp_register_ability' ) && function_exists( 'wp_register_ability_category' );
	}

	public static function init() {
		if ( ! self::on() ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 50 );
		add_action( 'admin_post_ssai_agent_decide', array( __CLASS__, 'decide' ) );
	}

	public static function category() {
		wp_register_ability_category(
			self::CAT,
			array(
				'label'       => 'Smart SEO AI',
				'description' => 'SEO checks, search data and change proposals of this site (Smart SEO AI).',
			)
		);
	}

	private static function meta( $readonly ) {
		return array(
			'show_in_rest' => true,
			'public'       => true,
			'mcp'          => array( 'public' => true ),
			'annotations'  => array(
				'readonly'    => $readonly,
				'destructive' => false,
				'idempotent'  => $readonly,
			),
		);
	}

	/** Ability definitions (name => args), also used by the tests. */
	public static function definitions() {
		$page_in = array(
			'type'       => 'object',
			'properties' => array(
				'post_id' => array( 'type' => 'integer', 'description' => 'ID of the post, page or product.' ),
				'url'     => array( 'type' => 'string', 'description' => 'Address of the page on this site (instead of post_id).' ),
			),
		);
		$reports = function () {
			return current_user_can( 'ssai_reports' ) || current_user_can( 'ssai_site' );
		};
		return array(
			'smart-seo-ai/get-page-seo'    => array(
				'label'               => 'Get page SEO',
				'description'         => 'SEO score, every check (error/warning/ok with its message), SEO title, meta description, focus keyword, word count and the real Google searches (Search Console) of one page.',
				'input_schema'        => $page_in,
				'execute_callback'    => array( __CLASS__, 'get_page' ),
				'permission_callback' => function ( $in = null ) {
					$id = self::resolve( $in );
					return $id && current_user_can( 'edit_post', $id );
				},
				'meta'                => self::meta( true ),
			),
			'smart-seo-ai/list-pages'      => array(
				'label'               => 'List pages by SEO score',
				'description'         => 'Published pages with SEO score, focus keyword, errors and warnings, weakest first. Use max_score to get only weak pages.',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'max_score' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 100, 'default' => 100 ),
						'limit'     => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50 ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'list_pages' ),
				'permission_callback' => function () {
					return current_user_can( 'ssai_pages' ) || current_user_can( 'ssai_site' );
				},
				'meta'                => self::meta( true ),
			),
			'smart-seo-ai/site-summary'    => array(
				'label'               => 'Site SEO summary',
				'description'         => 'Last 28 days against the 28 before: Google clicks, impressions and position, average SEO score, weak pages, and (when those optional parts are on) calls/bookings and Analytics organic sessions.',
				'input_schema'        => array( 'type' => 'object', 'properties' => (object) array() ),
				'execute_callback'    => array( __CLASS__, 'summary' ),
				'permission_callback' => $reports,
				'meta'                => self::meta( true ),
			),
			'smart-seo-ai/propose-change'  => array(
				'label'               => 'Propose an SEO change',
				'description'         => 'Proposes a new SEO title, meta description or focus keyword for a page. Nothing changes on the site: a person reviews the proposal in Smart SEO AI and approves or rejects it.',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'field', 'value', 'reason' ),
					'properties' => array(
						'post_id' => array( 'type' => 'integer' ),
						'url'     => array( 'type' => 'string' ),
						'field'   => array( 'type' => 'string', 'enum' => array_keys( self::fields() ) ),
						'value'   => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 400 ),
						'reason'  => array( 'type' => 'string', 'maxLength' => 600, 'description' => 'Why, in one or two sentences, for the person who reviews it.' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'propose' ),
				'permission_callback' => function ( $in = null ) {
					$id = self::resolve( $in );
					return $id && current_user_can( 'edit_post', $id );
				},
				'meta'                => self::meta( false ),
			),
		);
	}

	public static function register() {
		foreach ( self::definitions() as $name => $args ) {
			wp_register_ability( $name, $args + array( 'category' => self::CAT ) );
		}
	}

	/** post_id or url → post ID (0 when not found). */
	public static function resolve( $in ) {
		$in = is_array( $in ) ? $in : array();
		if ( ! empty( $in['post_id'] ) ) {
			$id = (int) $in['post_id'];
		} elseif ( ! empty( $in['url'] ) ) {
			$id = (int) url_to_postid( (string) $in['url'] );
			if ( ! $id && '/' === rtrim( (string) wp_parse_url( (string) $in['url'], PHP_URL_PATH ), '/' ) . '/' ) {
				$id = (int) get_option( 'page_on_front' );
			}
		} else {
			$id = 0;
		}
		return $id && get_post( $id ) ? $id : 0;
	}

	/* ------------------------------------------------------------ Abilities */

	public static function get_page( $in = null ) {
		$id = self::resolve( $in );
		if ( ! $id ) {
			return new WP_Error( 'ssai_agent_page', 'Page not found on this site.' );
		}
		$r     = SSAI_Analyzer::rules( $id, false );
		$d     = $r['data'];
		$items = array();
		foreach ( $r['items'] as $it ) {
			$items[] = array( 'status' => (string) $it['status'], 'message' => wp_strip_all_tags( (string) $it['message'] ) );
		}
		$q = SSAI_Analyzer::search_queries( $id, false );
		return array(
			'post_id'          => $id,
			'url'              => get_permalink( $id ),
			'title'            => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
			'score'            => (int) $r['score'],
			'seo_title'        => isset( $d['seo_title'] ) ? (string) $d['seo_title'] : '',
			'meta_description' => isset( $d['meta_description'] ) ? (string) $d['meta_description'] : '',
			'focus_keyword'    => isset( $d['focus_keyword'] ) ? (string) $d['focus_keyword'] : '',
			'words'            => isset( $d['words'] ) ? (int) $d['words'] : 0,
			'checks'           => $items,
			'search_queries'   => array_slice( $q['rows'], 0, 25 ),
			'search_source'    => '' === $q['source'] ? 'none' : ( 'site' === $q['source'] ? 'site-wide export (positions are for the whole site)' : 'this page' ),
			'pending_proposals' => count( self::proposals( $id ) ),
		);
	}

	public static function list_pages( $in = null ) {
		$in    = is_array( $in ) ? $in : array();
		$max   = isset( $in['max_score'] ) ? max( 0, min( 100, (int) $in['max_score'] ) ) : 100;
		$limit = isset( $in['limit'] ) ? max( 1, min( 200, (int) $in['limit'] ) ) : 50;
		$ids   = get_posts(
			array(
				'post_type'      => SSAI_Admin::post_types(),
				'post_status'    => 'publish',
				'posts_per_page' => 1000,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			if ( ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$row = SSAI_Admin::scan_row( get_post( $id ) );
			if ( $row['score'] <= $max ) {
				$out[] = array(
					'post_id'  => (int) $id,
					'title'    => $row['title'],
					'url'      => $row['url'],
					'keyword'  => $row['kw'],
					'score'    => $row['score'],
					'errors'   => $row['err'],
					'warnings' => $row['wrn'],
				);
			}
		}
		usort( $out, function ( $a, $b ) { return $a['score'] <=> $b['score']; } );
		return array( 'total' => count( $out ), 'pages' => array_slice( $out, 0, $limit ) );
	}

	public static function summary( $in = null ) {
		$rows = class_exists( 'SSAI_History' ) ? SSAI_History::rows( 60 ) : array();
		$cut  = gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS ); // Search Console lags ~2 days.
		$cut0 = gmdate( 'Y-m-d', time() - 58 * DAY_IN_SECONDS );
		$agg  = function ( $from, $to ) use ( $rows ) {
			$sum = array();
			$cnt = array();
			$last = array();
			foreach ( $rows as $day => $m ) {
				if ( $day < $from || $day >= $to ) {
					continue;
				}
				foreach ( $m as $k => $v ) {
					if ( ! is_numeric( $v ) ) {
						continue;
					}
					$sum[ $k ] = ( isset( $sum[ $k ] ) ? $sum[ $k ] : 0 ) + $v;
					$cnt[ $k ] = ( isset( $cnt[ $k ] ) ? $cnt[ $k ] : 0 ) + 1;
					$last[ $k ] = $v;
				}
			}
			$o = array();
			foreach ( array( 'clicks', 'impr', 'leads', 'leads_google', 'ga_organic', 'ga_key_org', 'bing_clicks' ) as $k ) {
				if ( isset( $sum[ $k ] ) ) {
					$o[ $k ] = (int) round( $sum[ $k ] );
				}
			}
			foreach ( array( 'pos', 'ga_engaged' ) as $k ) {
				if ( isset( $sum[ $k ] ) ) {
					$o[ $k ] = round( $sum[ $k ] / $cnt[ $k ], 1 );
				}
			}
			foreach ( array( 'score', 'bad', 'kw_top3', 'kw_top10' ) as $k ) {
				if ( isset( $last[ $k ] ) ) {
					$o[ $k ] = $last[ $k ];
				}
			}
			return $o;
		};
		$labels = array();
		foreach ( SSAI_History::metrics() as $k => $m ) {
			$labels[ $k ] = $m[0];
		}
		return array(
			'period'   => '28 days ending ' . gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ) . ' (Search Console data lags about 2 days)',
			'current'  => $agg( $cut, gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ) ),
			'previous' => $agg( $cut0, $cut ),
			'labels'   => $labels,
			'note'     => 'clicks/impr = Google Search Console; pos = average position (lower is better); score = average Smart SEO AI score; bad = pages scoring under 50; leads = calls, WhatsApp, bookings and forms counted on the site; ga_* = Google Analytics 4.',
		);
	}

	public static function propose( $in = null ) {
		$in    = is_array( $in ) ? $in : array();
		$id    = self::resolve( $in );
		$field = isset( $in['field'] ) ? (string) $in['field'] : '';
		if ( ! $id || ! isset( self::fields()[ $field ] ) ) {
			return new WP_Error( 'ssai_agent_bad', 'Unknown page or field (seo_title, meta_description or focus_keyword).' );
		}
		$value = trim( sanitize_text_field( isset( $in['value'] ) ? (string) $in['value'] : '' ) );
		if ( '' === $value || mb_strlen( $value ) > 400 ) {
			return new WP_Error( 'ssai_agent_bad', 'The value is empty or longer than 400 characters.' );
		}
		$list = self::proposals( $id );
		foreach ( $list as $p ) {
			if ( $p['field'] === $field && $p['value'] === $value ) {
				return array( 'status' => 'already_pending', 'id' => $p['id'], 'post_id' => $id );
			}
		}
		$user   = wp_get_current_user();
		$p      = array(
			'id'     => wp_generate_password( 10, false ),
			'field'  => $field,
			'value'  => $value,
			'reason' => mb_substr( sanitize_text_field( isset( $in['reason'] ) ? (string) $in['reason'] : '' ), 0, 600 ),
			'user'   => $user && $user->exists() ? $user->user_login : '',
			'time'   => time(),
		);
		$list[] = $p;
		update_post_meta( $id, self::META, array_slice( $list, -self::MAX ) );
		return array(
			'status'  => 'pending_review',
			'id'      => $p['id'],
			'post_id' => $id,
			'message' => 'Saved for review. Nothing on the site changed; a person approves or rejects it in Smart SEO AI › پیشنهادهای عامل‌ها.',
		);
	}

	public static function proposals( $post_id ) {
		$l = get_post_meta( $post_id, self::META, true );
		return is_array( $l ) ? array_values( $l ) : array();
	}

	/* ------------------------------------------------------------ Review */

	public static function pending() {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META ) ) as $pid ) { // phpcs:ignore WordPress.DB
			foreach ( self::proposals( (int) $pid ) as $p ) {
				$out[] = $p + array( 'post_id' => (int) $pid );
			}
		}
		usort( $out, function ( $a, $b ) { return $b['time'] <=> $a['time']; } );
		return $out;
	}

	public static function menu() {
		$n = count( self::pending() );
		add_submenu_page( 'smart-seo-ai', 'پیشنهادهای عامل‌های هوش مصنوعی', 'پیشنهادهای عامل‌ها' . ( $n ? ' <span class="awaiting-mod">' . (int) $n . '</span>' : '' ), 'ssai_reports', self::SLUG, array( __CLASS__, 'page' ) );
	}

	public static function decide() {
		check_admin_referer( 'ssai_agent_decide' );
		$pid = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		$pp  = isset( $_POST['pid'] ) ? sanitize_key( wp_unslash( $_POST['pid'] ) ) : '';
		$do  = isset( $_POST['do'] ) && 'approve' === $_POST['do'] ? 'approve' : 'reject';
		if ( ! $pid || ! current_user_can( 'edit_post', $pid ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		$list = self::proposals( $pid );
		$msg  = 'پیشنهاد پیدا نشد (شاید قبلاً بررسی شده).';
		foreach ( $list as $i => $p ) {
			if ( strtolower( $p['id'] ) !== $pp ) {
				continue;
			}
			if ( 'approve' === $do ) {
				$r = SSAI_Applier::apply( $pid, $p['field'], $p['value'], array( 'source' => 'agent' ) );
				if ( is_wp_error( $r ) ) {
					$msg = '✗ ' . $r->get_error_message();
					break;
				}
				$msg = '✓ اعمال شد (در «تاریخچه» صفحه ثبت شد و قابل برگشت است).';
			} else {
				$msg = 'رد شد.';
			}
			unset( $list[ $i ] );
			$list ? update_post_meta( $pid, self::META, array_values( $list ) ) : delete_post_meta( $pid, self::META );
			break;
		}
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'msg' => rawurlencode( $msg ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function page() {
		if ( ! current_user_can( 'ssai_reports' ) ) {
			return;
		}
		$msg = isset( $_GET['msg'] ) ? sanitize_text_field( wp_unslash( $_GET['msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$f   = self::fields();
		echo '<div class="wrap ssai" dir="rtl"><h1>پیشنهادهای عامل‌های هوش مصنوعی</h1>';
		if ( '' !== $msg ) {
			echo '<div class="notice notice-info"><p>' . esc_html( $msg ) . '</p></div>';
		}
		echo '<p class="description">عامل‌های هوش مصنوعی (مثلاً Claude یا ChatGPT از طریق افزونه MCP Adapter یا REST API وردپرس) می‌توانند گزارش‌های سئو را بخوانند و تغییر پیشنهاد کنند، ولی خودشان چیزی را عوض نمی‌کنند. هر پیشنهاد این‌جا می‌ماند تا شما تأیید یا رد کنید؛ تأییدشده‌ها در تاریخچه صفحه ثبت و قابل برگشت‌اند.</p>';
		if ( ! self::supported() ) {
			echo '<div class="notice notice-warning inline"><p>این وردپرس Abilities API ندارد (وردپرس ۶.۹ یا بالاتر لازم است)؛ عامل‌ها فعلاً به افزونه دسترسی ندارند.</p></div>';
		}
		$all = self::pending();
		if ( ! $all ) {
			echo '<div class="ssai-card"><p>پیشنهادی در انتظار نیست.</p>';
			echo '<p class="description">نام قابلیت‌ها برای عامل: <code dir="ltr">smart-seo-ai/get-page-seo</code>، <code dir="ltr">smart-seo-ai/list-pages</code>، <code dir="ltr">smart-seo-ai/site-summary</code>، <code dir="ltr">smart-seo-ai/propose-change</code>. عامل با همان دسترسی کاربری کار می‌کند که با آن وصل شده؛ بهتر است برایش کاربری با نقش «ویرایشگر» و Application Password بسازید، نه مدیر کل.</p></div></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>صفحه</th><th>بخش</th><th>فعلی</th><th>پیشنهاد</th><th>دلیل</th><th>از</th><th></th></tr></thead><tbody>';
		foreach ( $all as $p ) {
			$d   = SSAI_Content::data( $p['post_id'] );
			$cur = is_array( $d ) && isset( $d[ $p['field'] ] ) ? (string) $d[ $p['field'] ] : '';
			echo '<tr><td><a href="' . esc_url( SSAI_Report::url( $p['post_id'] ) ) . '">' . esc_html( get_the_title( $p['post_id'] ) ) . '</a></td>';
			echo '<td>' . esc_html( isset( $f[ $p['field'] ] ) ? $f[ $p['field'] ] : $p['field'] ) . '</td>';
			echo '<td>' . esc_html( '' !== $cur ? $cur : '—' ) . '</td><td><strong>' . esc_html( $p['value'] ) . '</strong>' . ( 'seo_title' === $p['field'] || 'meta_description' === $p['field'] ? '<br><span class="description">' . esc_html( number_format_i18n( mb_strlen( $p['value'] ) ) . ' نویسه' ) . '</span>' : '' ) . '</td>';
			echo '<td>' . esc_html( $p['reason'] ) . '</td><td>' . esc_html( $p['user'] . ' — ' . wp_date( 'Y/m/d H:i', (int) $p['time'] ) ) . '</td><td>';
			foreach ( array( 'approve' => 'تأیید و اعمال', 'reject' => 'رد' ) as $do => $l ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ssai-inline-form"><input type="hidden" name="action" value="ssai_agent_decide"><input type="hidden" name="post_id" value="' . (int) $p['post_id'] . '"><input type="hidden" name="pid" value="' . esc_attr( strtolower( $p['id'] ) ) . '"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
				wp_nonce_field( 'ssai_agent_decide' );
				echo '<button class="button' . ( 'approve' === $do ? ' button-primary' : '' ) . '">' . esc_html( $l ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
