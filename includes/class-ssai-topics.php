<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Topical map: the AI groups the site's real Google searches into topics, picks the existing page that
 * should be the pillar of each topic, lists the sub-topics that have no good page yet (content gaps)
 * and suggests internal links from member pages to the pillar. Nothing is changed on the site.
 */
class SSAI_Topics {

	const SLUG = 'smart-seo-ai-topics';
	const OPT  = 'ssai_topics';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 49 );
		add_action( 'wp_ajax_ssai_topics_build', array( __CLASS__, 'ajax_build' ) );
	}

	public static function menu() {
		add_submenu_page( 'smart-seo-ai', 'نقشه موضوعی', 'نقشه موضوعی', 'ssai_reports', self::SLUG, array( __CLASS__, 'page' ) );
	}

	/** Real searches: [ query, clicks, impressions, position ] (top by impressions). */
	public static function queries( $max = 300 ) {
		$rows = array();
		if ( SSAI_GSC::connected() ) {
			$q = SSAI_GSC::site_queries();
			if ( ! is_wp_error( $q ) ) {
				foreach ( $q as $r ) {
					$rows[] = array( $r['query'], $r['clicks'], $r['impressions'], $r['position'] );
				}
			}
		} else {
			$s = SSAI_GSC_Import::site();
			foreach ( $s && ! empty( $s['queries'] ) ? $s['queries'] : array() as $r ) {
				$rows[] = array( $r['key'], (int) $r['clicks'], (int) $r['impressions'], (float) $r['position'] );
			}
		}
		usort( $rows, function ( $a, $b ) { return $b[2] - $a[2]; } );
		return array_slice( $rows, 0, $max );
	}

	/** Published pages: id, title, url path, main keyword. */
	public static function pages( $max = 250 ) {
		$out = array();
		foreach ( get_posts( array( 'post_type' => SSAI_Admin::post_types(), 'post_status' => 'publish', 'posts_per_page' => $max, 'orderby' => 'comment_count modified', 'order' => 'DESC' ) ) as $p ) {
			$out[] = array(
				'id'    => $p->ID,
				'title' => html_entity_decode( get_the_title( $p ), ENT_QUOTES, 'UTF-8' ),
				'url'   => rawurldecode( (string) wp_parse_url( get_permalink( $p ), PHP_URL_PATH ) ),
				'kw'    => SSAI_Content::get_focus_keyword( $p->ID ),
			);
		}
		return $out;
	}

	/** @return array|WP_Error */
	public static function build() {
		$q = self::queries();
		if ( count( $q ) < 15 ) {
			return new WP_Error( 'ssai_topics_data', 'دست‌کم ۱۵ جستجوی واقعی از سرچ کنسول لازم است (سرچ کنسول را وصل کنید یا خروجی کل سایت را وارد کنید).' );
		}
		$pages = self::pages();
		$lang  = 'en' === SSAI_Settings::get( 'language' ) ? 'English' : 'Persian (Farsi)';
		$sys   = "You are an SEO content strategist. Build a topical map for one website from its real Google Search Console queries and its existing pages.\n"
			. "Rules:\n- Group the queries into 4-15 topics by search intent and subject (not by single words). Every topic must contain only queries from the input list, copied exactly.\n"
			. "- pillar: the existing page (its url from the pages list, exactly) that should be the main page of the topic, or \"\" if no page fits.\n"
			. "- members: up to 8 other existing page urls that belong to the topic.\n"
			. "- gaps: 0-5 new articles the site is missing for this topic, each with a title and the main query it targets (a query from the list that no page answers well). No invented facts or numbers.\n"
			. "- links: up to 6 internal links to add: from (existing url) -> to (existing url, usually the pillar) with a natural anchor text.\n"
			. '- Write topic names, titles and anchors in ' . $lang . ".\n"
			. 'Return JSON: {"topics":[{"name":"","queries":[""],"pillar":"","members":[""],"gaps":[{"title":"","query":""}],"links":[{"from":"","to":"","anchor":""}]}]}';
		$user  = "Queries (query | clicks | impressions | avg position):\n";
		foreach ( $q as $r ) {
			$user .= $r[0] . ' | ' . $r[1] . ' | ' . $r[2] . ' | ' . round( $r[3], 1 ) . "\n";
		}
		$user .= "\nPages (url | title | focus keyword):\n";
		foreach ( $pages as $p ) {
			$user .= $p['url'] . ' | ' . $p['title'] . ' | ' . $p['kw'] . "\n";
		}
		SSAI_AI_Client::$min_timeout = 180;
		$r = SSAI_AI_Client::chat_json( $sys, $user );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$topics = self::clean( isset( $r['topics'] ) ? (array) $r['topics'] : array(), $q, $pages );
		if ( ! $topics ) {
			return new WP_Error( 'ssai_topics_empty', 'هوش مصنوعی خوشه معتبری برنگرداند؛ دوباره امتحان کنید یا مدل قوی‌تری انتخاب کنید.' );
		}
		$out = array( 'time' => time(), 'topics' => $topics, 'by' => SSAI_AI_Client::$used, 'queries' => count( $q ) );
		update_option( self::OPT, $out, false );
		return $out;
	}

	/** Keep only queries and urls that really exist; add the numbers of each topic. */
	public static function clean( $topics, $queries, $pages ) {
		$qmap = array();
		foreach ( $queries as $r ) {
			$qmap[ SSAI_Content::norm( $r[0] ) ] = $r;
		}
		$pmap = array();
		foreach ( $pages as $p ) {
			$pmap[ untrailingslashit( $p['url'] ) ] = $p['id'];
		}
		$page_id = function ( $u ) use ( $pmap ) {
			$u = untrailingslashit( rawurldecode( (string) wp_parse_url( (string) $u, PHP_URL_PATH ) ) );
			return isset( $pmap[ $u ] ) ? $pmap[ $u ] : ( '' === $u && isset( $pmap[''] ) ? $pmap[''] : 0 );
		};
		$out  = array();
		$seen = array();
		foreach ( $topics as $t ) {
			if ( ! is_array( $t ) || empty( $t['name'] ) ) {
				continue;
			}
			$qs = array();
			$c  = 0;
			$i  = 0;
			$pw = 0.0;
			foreach ( isset( $t['queries'] ) ? (array) $t['queries'] : array() as $qq ) {
				$k = SSAI_Content::norm( $qq );
				if ( isset( $qmap[ $k ] ) && ! isset( $seen[ $k ] ) ) {
					$seen[ $k ] = 1;
					$r          = $qmap[ $k ];
					$qs[]       = $r;
					$c         += $r[1];
					$i         += $r[2];
					$pw        += $r[3] * $r[2];
				}
			}
			if ( ! $qs ) {
				continue;
			}
			$members = array();
			foreach ( isset( $t['members'] ) ? (array) $t['members'] : array() as $m ) {
				$id = $page_id( $m );
				if ( $id && ! in_array( $id, $members, true ) ) {
					$members[] = $id;
				}
			}
			$pillar  = $page_id( isset( $t['pillar'] ) ? $t['pillar'] : '' );
			$members = array_values( array_diff( $members, array( $pillar ) ) );
			$gaps    = array();
			foreach ( isset( $t['gaps'] ) ? (array) $t['gaps'] : array() as $g ) {
				if ( is_array( $g ) && ! empty( $g['title'] ) ) {
					$gaps[] = array( 'title' => sanitize_text_field( $g['title'] ), 'query' => sanitize_text_field( isset( $g['query'] ) ? $g['query'] : '' ) );
				}
			}
			$links = array();
			foreach ( isset( $t['links'] ) ? (array) $t['links'] : array() as $l ) {
				$f  = is_array( $l ) ? $page_id( isset( $l['from'] ) ? $l['from'] : '' ) : 0;
				$to = is_array( $l ) ? $page_id( isset( $l['to'] ) ? $l['to'] : '' ) : 0;
				if ( $f && $to && $f !== $to ) {
					$links[] = array( 'from' => $f, 'to' => $to, 'anchor' => sanitize_text_field( isset( $l['anchor'] ) ? $l['anchor'] : '' ) );
				}
			}
			usort( $qs, function ( $a, $b ) { return $b[2] - $a[2]; } );
			$out[] = array(
				'name'    => sanitize_text_field( $t['name'] ),
				'queries' => $qs,
				'clicks'  => $c,
				'impr'    => $i,
				'pos'     => $i ? $pw / $i : 0,
				'pillar'  => $pillar,
				'members' => array_slice( $members, 0, 8 ),
				'gaps'    => array_slice( $gaps, 0, 5 ),
				'links'   => array_slice( $links, 0, 6 ),
			);
		}
		usort( $out, function ( $a, $b ) { return $b['impr'] - $a['impr']; } );
		return $out;
	}

	public static function ajax_build() {
		check_ajax_referer( 'ssai', 'nonce' );
		if ( ! current_user_can( 'ssai_reports' ) ) {
			wp_send_json_error( array( 'message' => 'دسترسی ندارید.' ), 403 );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
		$r = self::build();
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		wp_send_json_success( array( 'topics' => count( $r['topics'] ) ) );
	}

	/* ------------------------------------------------------------ Screen */

	private static function plink( $id ) {
		return '<a href="' . esc_url( SSAI_Report::url( $id ) ) . '">' . esc_html( get_the_title( $id ) ) . '</a>';
	}

	public static function page() {
		if ( ! current_user_can( 'ssai_reports' ) ) {
			return;
		}
		$d = get_option( self::OPT );
		?>
		<div class="wrap ssai ssai-report" dir="rtl">
			<h1>نقشه موضوعی</h1>
			<hr class="wp-header-end">
			<section class="ssai-card">
				<p class="description">هوش مصنوعی جستجوهای واقعی سایت در گوگل (سرچ کنسول) را بر اساس موضوع و نیت جستجو گروه‌بندی می‌کند، برای هر موضوع صفحه اصلی (Pillar) را از بین صفحه‌های موجود انتخاب می‌کند، زیرموضوع‌هایی را که هنوز صفحه خوبی ندارند پیشنهاد می‌دهد و لینک‌های داخلی لازم بین صفحه‌های هر موضوع را می‌گوید. هیچ تغییری روی سایت اعمال نمی‌شود.</p>
				<p>
					<button type="button" class="button button-primary" id="ssai-topics-build"><?php echo $d ? 'ساخت دوباره' : 'ساخت نقشه موضوعی'; ?></button>
					<span id="ssai-topics-out" class="description" role="status"></span>
				</p>
				<?php if ( $d ) : ?>
					<p class="description"><?php echo esc_html( sprintf( 'ساخته‌شده: %s — از %s جستجو%s', wp_date( 'Y/m/d H:i', $d['time'] ), number_format_i18n( $d['queries'] ), $d['by'] ? '، با ' . $d['by'] : '' ) ); ?></p>
				<?php endif; ?>
			</section>
			<?php if ( $d && ! empty( $d['topics'] ) ) : ?>
				<div class="ssai-topics">
				<?php foreach ( $d['topics'] as $t ) : ?>
					<section class="ssai-card ssai-topic">
						<h2><?php echo esc_html( $t['name'] ); ?> <span class="description"><?php echo esc_html( sprintf( '%s نمایش، %s کلیک، جایگاه %s', number_format_i18n( $t['impr'] ), number_format_i18n( $t['clicks'] ), number_format_i18n( $t['pos'], 1 ) ) ); ?></span></h2>
						<p><strong>صفحه اصلی:</strong> <?php echo $t['pillar'] ? self::plink( $t['pillar'] ) : '<span class="ssai-down">هنوز صفحه اصلی ندارد — یک صفحه جامع برای این موضوع بسازید.</span>'; // phpcs:ignore ?></p>
						<?php if ( $t['members'] ) : ?>
							<p><strong>صفحه‌های این موضوع:</strong> <?php echo implode( '، ', array_map( array( __CLASS__, 'plink' ), $t['members'] ) ); // phpcs:ignore ?></p>
						<?php endif; ?>
						<details><summary><?php echo esc_html( sprintf( '%s جستجو', number_format_i18n( count( $t['queries'] ) ) ) ); ?></summary>
							<ul class="ssai-topic-q">
							<?php foreach ( array_slice( $t['queries'], 0, 40 ) as $q ) : ?>
								<li><?php echo esc_html( $q[0] ); ?> <span class="description">(<?php echo esc_html( number_format_i18n( $q[2] ) . ' نمایش، جایگاه ' . number_format_i18n( $q[3], 1 ) ); ?>)</span></li>
							<?php endforeach; ?>
							</ul>
						</details>
						<?php if ( $t['gaps'] ) : ?>
							<h3>محتوای جاافتاده</h3>
							<ul>
							<?php foreach ( $t['gaps'] as $g ) : ?>
								<li><?php echo esc_html( $g['title'] ); ?><?php echo $g['query'] ? ' <span class="description">(' . esc_html( $g['query'] ) . ')</span>' : ''; ?> — <a href="<?php echo esc_url( SSAI_Studio::url( '', array( 'topic' => $g['title'], 'keyword' => $g['query'] ) ) ); ?>">نوشتن در استودیو</a></li>
							<?php endforeach; ?>
							</ul>
						<?php endif; ?>
						<?php if ( $t['links'] ) : ?>
							<h3>لینک‌های داخلی پیشنهادی</h3>
							<ul>
							<?php foreach ( $t['links'] as $l ) : ?>
								<li><?php echo self::plink( $l['from'] ) . ' ← ' . self::plink( $l['to'] ) . ( $l['anchor'] ? ' <span class="description">(متن لینک: «' . esc_html( $l['anchor'] ) . '»)</span>' : '' ); // phpcs:ignore ?></li>
							<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					</section>
				<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<script>
		document.getElementById('ssai-topics-build').addEventListener('click', function () {
			var b = this, out = document.getElementById('ssai-topics-out'), fd = new FormData();
			fd.append('action', 'ssai_topics_build'); fd.append('nonce', (window.SSAI || {}).nonce || '');
			b.disabled = true; out.textContent = 'در حال ساخت با هوش مصنوعی… (ممکن است یکی دو دقیقه طول بکشد)';
			fetch((window.SSAI || {}).ajax || ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); })
				.then(function (j) { if (!j.success) throw new Error(j.data && j.data.message || 'خطا'); out.textContent = '✓ ' + j.data.topics + ' موضوع ساخته شد؛ در حال بارگذاری…'; location.reload(); })
				.catch(function (e) { out.textContent = '✗ ' + e.message; b.disabled = false; });
		});
		</script>
		<?php
	}
}
