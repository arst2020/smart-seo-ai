<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Graphical site map for the admin: the site's structure (click depth from the home page) and its
 * internal-link network, drawn with the bundled Cytoscape.js.
 *
 * Pages are read in small batches (only new or changed pages on later runs); the graph itself is put
 * together from the stored links, menus, categories and Search Console clicks when the screen opens.
 */
class SSAI_Map {

	const SLUG      = 'smart-seo-ai-map';
	const OPT       = 'ssai_site_map';
	const MAX_POSTS = 3000;
	const MAX_TERMS = 500;
	const BATCH     = 8;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 16 );
		foreach ( array( 'ids', 'scan' ) as $a ) {
			add_action( 'wp_ajax_ssai_map_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
	}

	public static function menu() {
		add_submenu_page( 'smart-seo-ai', 'نقشه گرافیکی سایت', 'نقشه گرافیکی سایت', 'ssai_site', self::SLUG, array( __CLASS__, 'page' ) );
	}

	public static function url() {
		return add_query_arg( array( 'page' => self::SLUG ), admin_url( 'admin.php' ) );
	}

	public static function data() {
		$d = get_option( self::OPT );
		return wp_parse_args( is_array( $d ) ? $d : array(), array( 'items' => array(), 'last' => 0 ) );
	}

	private static function post_types() {
		return array_values( array_filter( SSAI_Admin::post_types(), 'post_type_exists' ) );
	}

	private static function host() {
		return strtolower( preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
	}

	/** Internal link targets (URL keys) in the HTML of one page. */
	public static function links_in( $html ) {
		$out  = array();
		$host = self::host();
		if ( ! preg_match_all( '/<a\b[^>]*(?<=\s)href=(["\'])(.*?)\1/i', (string) $html, $mm ) ) {
			return $out;
		}
		foreach ( array_unique( $mm[2] ) as $href ) {
			$href = html_entity_decode( trim( $href ) );
			if ( '' === $href || '#' === $href[0] || preg_match( '/^(mailto|tel|javascript|data):/i', $href ) ) {
				continue;
			}
			if ( 0 === strpos( $href, '//' ) ) {
				$href = 'https:' . $href;
			}
			$abs = preg_match( '#^https?://#i', $href ) ? $href : ( '/' === $href[0] ? home_url( $href ) : '' );
			if ( '' === $abs ) {
				continue;
			}
			$h = strtolower( preg_replace( '/^www\./', '', (string) wp_parse_url( $abs, PHP_URL_HOST ) ) );
			if ( $h !== $host || preg_match( '#/wp-(content|admin|includes)/|\.(jpe?g|png|gif|webp|avif|svg|pdf|zip|css|js|xml|txt|mp4|mp3)$#i', $abs ) ) {
				continue;
			}
			$out[] = SSAI_GSC_Import::url_key( preg_replace( '/[?#].*$/', '', $abs ) );
		}
		return array_values( array_unique( $out ) );
	}

	/** Read one page: its links, SEO score and index state. */
	private static function scan_one( $id ) {
		$post = get_post( $id );
		$d    = SSAI_Content::data( $id );
		$row  = SSAI_Admin::scan_row( $post );
		return array(
			'mod' => $post->post_modified_gmt,
			't'   => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
			'u'   => SSAI_GSC_Import::url_key( get_permalink( $post ) ),
			'pt'  => $post->post_type,
			's'   => (int) $row['score'],
			'w'   => $d ? (int) $d['words'] : 0,
			'ni'  => SSAI_SEO::post_noindex( $id ) ? 1 : 0,
			'out' => $d ? self::links_in( $d['html'] ) : array(),
		);
	}

	/** Read all (or only new / changed) pages in one go – used by WP-CLI. @return int pages read. */
	public static function scan_all( $all = false ) {
		$d   = self::data();
		$ids = get_posts( array( 'post_type' => self::post_types(), 'post_status' => 'publish', 'posts_per_page' => self::MAX_POSTS, 'fields' => 'ids', 'has_password' => false, 'no_found_rows' => true ) );
		$n   = 0;
		$d['items'] = array_intersect_key( $d['items'], array_flip( $ids ) );
		foreach ( $ids as $id ) {
			if ( $all || empty( $d['items'][ $id ] ) || $d['items'][ $id ]['mod'] !== get_post_field( 'post_modified_gmt', $id ) ) {
				$d['items'][ $id ] = self::scan_one( $id );
				$n++;
			}
		}
		$d['last'] = time();
		update_option( self::OPT, $d, false );
		return $n;
	}

	/* ------------------------------------------------------------ AJAX (batched scan) */

	private static function guard() {
		check_ajax_referer( 'ssai', 'nonce' );
		if ( ! current_user_can( 'ssai_site' ) ) {
			wp_send_json_error( array( 'message' => 'دسترسی ندارید.' ), 403 );
		}
	}

	/** Pages to read: new or changed since the last run (or all). */
	public static function ajax_ids() {
		self::guard();
		$all = ! empty( $_POST['all'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$d   = self::data();
		$ids = get_posts(
			array(
				'post_type'      => self::post_types(),
				'post_status'    => 'publish',
				'posts_per_page' => self::MAX_POSTS,
				'fields'         => 'ids',
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'has_password'   => false,
				'no_found_rows'  => true,
			)
		);
		$todo = array();
		foreach ( $ids as $id ) {
			$r = isset( $d['items'][ $id ] ) ? $d['items'][ $id ] : null;
			if ( $all || ! $r || $r['mod'] !== get_post_field( 'post_modified_gmt', $id ) ) {
				$todo[] = $id;
			}
		}
		// Forget pages that are no longer published.
		$d['items'] = array_intersect_key( $d['items'], array_flip( $ids ) );
		if ( ! $todo ) {
			$d['last'] = time();
		}
		update_option( self::OPT, $d, false );
		wp_send_json_success( array( 'ids' => $todo, 'total' => count( $ids ), 'batch' => self::BATCH ) );
	}

	public static function ajax_scan() {
		self::guard();
		$ids = isset( $_POST['ids'] ) ? array_slice( array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['ids'] ) ) ) ) ), 0, self::BATCH ) : array(); // phpcs:ignore WordPress.Security.NonceVerification
		$d   = self::data();
		foreach ( $ids as $id ) {
			if ( 'publish' === get_post_status( $id ) && ! post_password_required( $id ) ) {
				$d['items'][ $id ] = self::scan_one( $id );
			}
		}
		$d['last'] = time();
		update_option( self::OPT, $d, false );
		wp_send_json_success( array( 'done' => count( $ids ) ) );
	}

	/* ------------------------------------------------------------ Graph */

	/** Search Console clicks per URL key (API if connected, else the imported export). */
	private static function clicks() {
		$p = SSAI_GSC::connected() ? SSAI_GSC::all_pages() : SSAI_GSC_Import::all_pages();
		$o = array();
		foreach ( (array) $p as $k => $v ) {
			$o[ $k ] = isset( $v['clicks'] ) ? (int) $v['clicks'] : 0;
		}
		return $o;
	}

	/**
	 * Nodes, edges, click depth and status for the whole site.
	 *
	 * Edge types: menu (site menu), tax (category ⇄ page), archive (blog index → post), content (link inside the text).
	 *
	 * @return array|null
	 */
	public static function graph() {
		$d = self::data();
		if ( ! $d['items'] ) {
			return null;
		}
		$types  = array();
		$nodes  = array(); // node id => data.
		$bykey  = array(); // url key => node id.
		$edges  = array(); // "from|to" => [ from, to, type ].
		$clicks = self::clicks();
		$add_e  = function ( $from, $to, $type ) use ( &$edges, &$nodes ) {
			if ( $from === $to || ! isset( $nodes[ $from ], $nodes[ $to ] ) ) {
				return;
			}
			$k = $from . '|' . $to;
			// Keep the strongest reason for one link: menu > tax > archive > content (content is kept apart below).
			if ( ! isset( $edges[ $k ] ) ) {
				$edges[ $k ] = array( $from, $to, $type );
			}
		};

		// Pages.
		foreach ( $d['items'] as $id => $it ) {
			$nid = 'p' . $id;
			if ( ! isset( $types[ $it['pt'] ] ) ) {
				$o                   = get_post_type_object( $it['pt'] );
				$types[ $it['pt'] ] = $o ? $o->labels->singular_name : $it['pt'];
			}
			$nodes[ $nid ]     = array(
				'id' => $nid,
				'l'  => '' !== trim( $it['t'] ) ? $it['t'] : '(بدون عنوان)',
				'u'  => $it['u'],
				'k'  => 'post',
				'pt' => $it['pt'],
				's'  => $it['s'],
				'w'  => $it['w'],
				'ni' => $it['ni'],
				'c'  => isset( $clicks[ $it['u'] ] ) ? $clicks[ $it['u'] ] : null,
				'e'  => (int) $id,
			);
			$bykey[ $it['u'] ] = $nid;
		}

		// Home page: the static front page, or the blog listing.
		$front = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
		$hkey  = SSAI_GSC_Import::url_key( home_url( '/' ) );
		if ( $front && isset( $nodes[ 'p' . $front ] ) ) {
			$root = 'p' . $front;
		} else {
			$root           = 'home';
			$nodes[ $root ] = array( 'id' => $root, 'l' => 'صفحه اصلی', 'u' => $hkey, 'k' => 'home', 'pt' => 'home', 'c' => isset( $clicks[ $hkey ] ) ? $clicks[ $hkey ] : null );
			$bykey[ $hkey ] = $root;
		}
		$nodes[ $root ]['k'] = 'home';
		$blog                = $front ? (int) get_option( 'page_for_posts' ) : 0;
		$blog_node           = $front ? ( $blog && isset( $nodes[ 'p' . $blog ] ) ? 'p' . $blog : null ) : $root;

		// Categories (hierarchical public taxonomies of the scanned post types).
		$post_ids = array_map( 'intval', array_keys( $d['items'] ) );
		$taxes    = array();
		foreach ( get_object_taxonomies( self::post_types(), 'objects' ) as $tx ) {
			if ( $tx->public && $tx->hierarchical && 'post_format' !== $tx->name ) {
				$taxes[ $tx->name ] = $tx->labels->singular_name;
			}
		}
		if ( $taxes ) {
			$terms = get_terms( array( 'taxonomy' => array_keys( $taxes ), 'hide_empty' => true, 'number' => self::MAX_TERMS ) );
			if ( ! is_wp_error( $terms ) ) {
				foreach ( $terms as $t ) {
					$link = get_term_link( $t );
					if ( is_wp_error( $link ) ) {
						continue;
					}
					$nid           = 't' . $t->term_id;
					$key           = SSAI_GSC_Import::url_key( $link );
					$nodes[ $nid ] = array(
						'id'  => $nid,
						'l'   => html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' ),
						'u'   => $key,
						'k'   => 'term',
						'pt'  => 'tax:' . $t->taxonomy,
						'c'   => isset( $clicks[ $key ] ) ? $clicks[ $key ] : null,
						'te'  => (string) get_edit_term_link( $t->term_id, $t->taxonomy ),
						'tp'  => (int) $t->parent,
					);
					$bykey[ $key ] = $nid;
					$types[ 'tax:' . $t->taxonomy ] = $taxes[ $t->taxonomy ];
				}
				foreach ( $terms as $t ) {
					if ( $t->parent ) {
						// A category archive lists its sub-categories (and the sub-category links back via the breadcrumb).
						$add_e( 't' . $t->parent, 't' . $t->term_id, 'tax' );
					}
				}
				if ( $post_ids ) {
					foreach ( array_chunk( $post_ids, 500 ) as $chunk ) {
						$rel = wp_get_object_terms( $chunk, array_keys( $taxes ), array( 'fields' => 'all_with_object_id' ) );
						if ( is_wp_error( $rel ) ) {
							continue;
						}
						foreach ( $rel as $r ) {
							$add_e( 't' . $r->term_id, 'p' . $r->object_id, 'tax' ); // Archive lists the page.
							$add_e( 'p' . $r->object_id, 't' . $r->term_id, 'tax' ); // The page links to its category.
						}
					}
				}
			}
		}

		// Menus (those placed in theme locations; otherwise every menu). Menus show on every page,
		// so top-level items hang from the home page and sub-items from their parent item.
		$menus = array_filter( array_unique( array_values( (array) get_nav_menu_locations() ) ) );
		if ( ! $menus ) {
			$menus = wp_list_pluck( wp_get_nav_menus(), 'term_id' );
		}
		foreach ( $menus as $mid ) {
			$items = wp_get_nav_menu_items( $mid );
			if ( ! $items ) {
				continue;
			}
			$by_item = array();
			foreach ( $items as $mi ) {
				$k = empty( $mi->url ) ? '' : SSAI_GSC_Import::url_key( preg_replace( '/[?#].*$/', '', $mi->url ) );
				if ( isset( $bykey[ $k ] ) ) {
					$by_item[ $mi->ID ] = $bykey[ $k ];
				}
			}
			foreach ( $items as $mi ) {
				if ( ! isset( $by_item[ $mi->ID ] ) ) {
					continue;
				}
				$parent = (int) $mi->menu_item_parent && isset( $by_item[ (int) $mi->menu_item_parent ] ) ? $by_item[ (int) $mi->menu_item_parent ] : $root;
				$add_e( $parent, $by_item[ $mi->ID ], 'menu' );
			}
		}

		// Blog index lists the posts.
		if ( $blog_node ) {
			foreach ( $d['items'] as $id => $it ) {
				if ( 'post' === $it['pt'] ) {
					$add_e( $blog_node, 'p' . $id, 'archive' );
				}
			}
		}

		// Links inside the content.
		$content = array();
		$in      = array();
		$out     = array();
		foreach ( $d['items'] as $id => $it ) {
			$from = 'p' . $id;
			foreach ( $it['out'] as $k ) {
				if ( ! isset( $bykey[ $k ] ) || $bykey[ $k ] === $from ) {
					continue;
				}
				$to                          = $bykey[ $k ];
				$content[ $from . '|' . $to ] = array( $from, $to, 'content' );
				$in[ $to ][ $from ]          = true;
				$out[ $from ][ $to ]         = true;
			}
		}

		// Click depth from the home page (breadth-first over every kind of link). The tree parent of a page is
		// the best reason it is reached at that depth: menu, then category, then blog list, then a content link.
		$prio = array( 'menu' => 0, 'tax' => 1, 'archive' => 2, 'content' => 3 );
		$adj  = array();
		foreach ( array_merge( array_values( $edges ), array_values( $content ) ) as $e ) {
			$adj[ $e[0] ][] = $e;
		}
		$depth    = array( $root => 0 );
		$parent   = array();
		$frontier = array( $root );
		$level    = 0;
		while ( $frontier ) {
			$level++;
			$cand = array();
			foreach ( $frontier as $u ) {
				if ( empty( $adj[ $u ] ) ) {
					continue;
				}
				foreach ( $adj[ $u ] as $e ) {
					$v = $e[1];
					if ( isset( $depth[ $v ] ) ) {
						continue;
					}
					if ( ! isset( $cand[ $v ] ) || $prio[ $e[2] ] < $prio[ $cand[ $v ][1] ] ) {
						$cand[ $v ] = array( $u, $e[2] );
					}
				}
			}
			$frontier = array();
			foreach ( $cand as $v => $c ) {
				$depth[ $v ]  = $level;
				$parent[ $v ] = $c;
				$frontier[]   = $v;
			}
		}

		// Per-node numbers and status.
		$stats = array( 'nodes' => 0, 'pages' => 0, 'terms' => 0, 'max_depth' => 0, 'deep' => 0, 'unreach' => 0, 'no_in' => 0, 'content_links' => count( $content ) );
		foreach ( $nodes as $nid => &$n ) {
			$n['d']  = isset( $depth[ $nid ] ) ? $depth[ $nid ] : null;
			$n['i']  = isset( $in[ $nid ] ) ? count( $in[ $nid ] ) : 0;
			$n['o']  = isset( $out[ $nid ] ) ? count( $out[ $nid ] ) : 0;
			$n['pa'] = isset( $parent[ $nid ] ) ? $parent[ $nid ][0] : null;
			$n['pr'] = isset( $parent[ $nid ] ) ? $parent[ $nid ][1] : null;
			if ( 'home' === $n['k'] ) {
				$n['st'] = 'root';
			} elseif ( null === $n['d'] ) {
				$n['st'] = 'unreach';
			} elseif ( ! empty( $n['ni'] ) ) {
				$n['st'] = 'noindex';
			} elseif ( $n['d'] > 3 ) {
				$n['st'] = 'deep';
			} else {
				$n['st'] = 'ok';
			}
			$stats['nodes']++;
			if ( 'term' === $n['k'] ) {
				$stats['terms']++;
			} else {
				$stats['pages']++;
				if ( 'home' !== $n['k'] && empty( $n['ni'] ) && 0 === $n['i'] ) {
					$stats['no_in']++;
				}
			}
			if ( null !== $n['d'] ) {
				$stats['max_depth'] = max( $stats['max_depth'], $n['d'] );
			}
			if ( 'deep' === $n['st'] ) {
				$stats['deep']++;
			}
			if ( 'unreach' === $n['st'] ) {
				$stats['unreach']++;
			}
		}
		unset( $n );

		$e_out = array();
		foreach ( $edges as $e ) {
			if ( ! isset( $content[ $e[0] . '|' . $e[1] ] ) ) {
				$e_out[] = $e;
			}
		}
		foreach ( $content as $e ) {
			$e_out[] = $e;
		}

		return array(
			'root'  => $root,
			'nodes' => array_values( $nodes ),
			'edges' => $e_out,
			'types' => $types,
			'stats' => $stats,
			'last'  => $d['last'],
		);
	}

	/* ------------------------------------------------------------ Screen */

	public static function page() {
		if ( ! current_user_can( 'ssai_site' ) ) {
			return;
		}
		$g = self::graph();
		wp_enqueue_script( 'ssai-cytoscape', SSAI_URL . 'assets/vendor/cytoscape.min.js', array(), '3.35.0', true );
		wp_enqueue_script( 'ssai-map', SSAI_URL . 'assets/map.js', array( 'ssai-admin', 'ssai-cytoscape' ), SSAI_VERSION, true );
		wp_localize_script(
			'ssai-map',
			'SSAI_MAP',
			array(
				'graph'  => $g,
				'edit'   => admin_url( 'post.php?action=edit&post=' ),
				'report' => SSAI_Report::url( 0 ),
				'origin' => preg_replace( '#^(https?://[^/]+).*$#i', '$1', home_url( '/' ) ),
			)
		);
		$s = $g ? $g['stats'] : null;
		?>
		<div class="wrap ssai ssai-report ssai-map-wrap" dir="rtl">
			<h1>نقشه گرافیکی سایت</h1>
			<hr class="wp-header-end">
			<section class="ssai-card">
				<p class="description">ساختار سایت از صفحه اصلی (منو، دسته‌ها، فهرست نوشته‌ها و لینک‌های داخل محتوا) و شبکه لینک‌های داخلی. «عمق» یعنی با چند کلیک از صفحه اصلی به آن صفحه می‌رسیم؛ صفحه‌های دورتر از ۳ کلیک دیرتر خزیده و کم‌اهمیت‌تر دیده می‌شوند. صفحه‌ها ۸ تا در هر نوبت خوانده می‌شوند و دفعه بعد فقط صفحه‌های جدید یا تغییرکرده.</p>
				<p>
					<button type="button" class="button button-primary" id="ssai-map-run"><?php echo $g ? 'به‌روزرسانی نقشه' : 'ساخت نقشه'; ?></button>
					<?php if ( $g ) : ?><button type="button" class="button" id="ssai-map-all">ساخت دوباره از اول</button><?php endif; ?>
					<span id="ssai-map-progress" class="description"></span>
				</p>
				<?php if ( $g ) : ?>
					<p class="description"><?php echo esc_html( sprintf( 'آخرین به‌روزرسانی: %s پیش — منو، دسته‌ها و کلیک‌های سرچ کنسول هر بار که این صفحه باز شود تازه خوانده می‌شوند.', human_time_diff( (int) $g['last'] ) ) ); ?></p>
				<?php endif; ?>
			</section>
			<?php if ( ! $g ) : ?>
				</div>
				<?php
				return;
			endif;
			?>
			<div class="ssai-tiles">
				<?php
				$tile = function ( $label, $num, $cls, $sub = '', $flt = '' ) {
					echo '<div class="ssai-tile ssai-tile-' . esc_attr( $cls ) . ( $flt ? ' ssai-map-flt" role="button" tabindex="0" data-flt="' . esc_attr( $flt ) : '' ) . '"><span>' . esc_html( $label ) . '</span><strong>' . esc_html( number_format_i18n( $num ) ) . '</strong>' . ( $sub ? '<span class="description">' . esc_html( $sub ) . '</span>' : '' ) . '</div>';
				};
				$tile( 'صفحه‌ها', $s['pages'], 'info', number_format_i18n( $s['terms'] ) . ' دسته/آرشیو' );
				$tile( 'لینک داخلی در محتوا', $s['content_links'], 'info' );
				$tile( 'بیشترین عمق', $s['max_depth'], $s['max_depth'] > 3 ? 'warning' : 'good', 'کلیک از صفحه اصلی' );
				$tile( 'دورتر از ۳ کلیک', $s['deep'], $s['deep'] ? 'warning' : 'good', 'نمایش روی نقشه', 'deep' );
				$tile( 'بدون مسیر از صفحه اصلی', $s['unreach'], $s['unreach'] ? 'error' : 'good', 'نمایش روی نقشه', 'unreach' );
				$tile( 'بدون لینک در محتوای صفحه‌های دیگر', $s['no_in'], $s['no_in'] ? 'warning' : 'good', 'نمایش روی نقشه', 'no_in' );
				?>
			</div>
			<section class="ssai-card ssai-map-card">
				<div class="ssai-map-bar">
					<label>نما
						<select id="ssai-map-view">
							<option value="tree">درختی (ساختار)</option>
							<option value="rings">حلقه‌ای (عمق کلیک)</option>
							<option value="net">شبکه لینک‌های داخلی</option>
						</select>
					</label>
					<label>رنگ
						<select id="ssai-map-color">
							<option value="status">وضعیت</option>
							<option value="score">امتیاز سئو</option>
							<option value="depth">عمق کلیک</option>
							<option value="type">نوع محتوا</option>
						</select>
					</label>
					<label>اندازه
						<select id="ssai-map-size">
							<option value="in">لینک‌های ورودی</option>
							<option value="clicks">کلیک سرچ کنسول</option>
							<option value="none">یکسان</option>
						</select>
					</label>
					<label>نوع
						<select id="ssai-map-type"><option value="">همه</option></select>
					</label>
					<label><input type="checkbox" id="ssai-map-terms" checked> دسته‌ها</label>
					<label><input type="checkbox" id="ssai-map-alllinks"> همه لینک‌ها</label>
					<input type="search" id="ssai-map-search" placeholder="جست‌وجوی صفحه…">
					<span class="ssai-map-btns">
						<button type="button" class="button" id="ssai-map-fit" title="نمایش کل نقشه">⤢ کل نقشه</button>
						<button type="button" class="button" id="ssai-map-png">⬇ تصویر PNG</button>
					</span>
				</div>
				<p id="ssai-map-note" class="description"></p>
				<div class="ssai-map-body">
					<div id="ssai-map-cy" aria-label="نقشه گرافیکی سایت"></div>
					<aside id="ssai-map-side">
						<p class="description">روی یک صفحه کلیک کنید تا جزئیات و لینک‌هایش را ببینید. در نمای درختی با دوبار کلیک، زیرشاخه‌های یک صفحه جمع یا باز می‌شود؛ فهرست‌های خیلی بلند (مثلاً صدها نوشته زیر وبلاگ) اول جمع‌شده با علامت «+تعداد» نمایش داده می‌شوند.</p>
					</aside>
				</div>
				<div id="ssai-map-legend" class="ssai-map-legend"></div>
			</section>
		</div>
		<?php
	}
}
