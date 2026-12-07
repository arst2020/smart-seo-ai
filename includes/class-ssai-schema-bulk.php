<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Schema type of many pages at once: list with the current type (own or the post-type default),
 * bulk change, and AI suggestions (article / blog post / news / service / none) that the admin
 * reviews and applies. Products are not listed (they always use Product).
 */
class SSAI_Schema_Bulk {

	const SLUG = 'smart-seo-ai-schema-types';
	const PER  = 100;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 31 );
		add_action( 'wp_ajax_ssai_schema_bulk_set', array( __CLASS__, 'ajax_set' ) );
		add_action( 'wp_ajax_ssai_schema_bulk_ai', array( __CLASS__, 'ajax_ai' ) );
	}

	public static function menu() {
		add_submenu_page( 'smart-seo-ai', 'نوع Schema صفحه‌ها', 'نوع Schema صفحه‌ها', 'ssai_seo_settings', self::SLUG, array( __CLASS__, 'page' ) );
	}

	/** Post types that can be listed (everything public except products and attachments). */
	public static function post_types() {
		return array_values( array_diff( SSAI_Admin::post_types(), array( 'product', 'attachment' ) ) );
	}

	/** Allowed types for this screen: value => label. */
	public static function types() {
		$t = SSAI_SEO::schema_types( 'page' );
		unset( $t['auto'] );
		return $t;
	}

	/** [ type, own? ] — the page's own type or the default of its post type. */
	public static function current( $post_id ) {
		$own = (string) get_post_meta( $post_id, SSAI_SEO::M_SCHEMA, true );
		if ( '' !== $own ) {
			return array( $own, true );
		}
		return array( SSAI_SEO::default_schema( get_post_type( $post_id ) ), false );
	}

	/** Set (or reset to the default with 'auto'). @return bool */
	public static function set( $post_id, $type ) {
		if ( ! current_user_can( 'edit_post', $post_id ) || 'product' === get_post_type( $post_id ) ) {
			return false;
		}
		if ( 'auto' === $type ) {
			delete_post_meta( $post_id, SSAI_SEO::M_SCHEMA );
		} elseif ( array_key_exists( $type, self::types() ) ) {
			update_post_meta( $post_id, SSAI_SEO::M_SCHEMA, $type );
		} else {
			return false;
		}
		if ( class_exists( 'SSAI_Applier' ) ) {
			SSAI_Applier::purge_cache( $post_id );
		}
		return true;
	}

	private static function guard() {
		check_ajax_referer( 'ssai', 'nonce' );
		if ( ! current_user_can( 'ssai_seo_settings' ) ) {
			wp_send_json_error( array( 'message' => 'دسترسی ندارید.' ), 403 );
		}
	}

	/** POST ids[] + type, or items[id] = type. */
	public static function ajax_set() {
		self::guard();
		$pairs = array();
		if ( isset( $_POST['items'] ) && is_array( $_POST['items'] ) ) {
			foreach ( wp_unslash( $_POST['items'] ) as $id => $t ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				$pairs[ absint( $id ) ] = sanitize_text_field( $t );
			}
		} else {
			$type = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : '';
			foreach ( isset( $_POST['ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) : array() as $id ) {
				$pairs[ $id ] = $type;
			}
		}
		$done = array();
		foreach ( array_slice( $pairs, 0, 500, true ) as $id => $t ) {
			if ( $id && self::set( $id, $t ) ) {
				list( $cur, $own ) = self::current( $id );
				$done[ $id ]       = array( 'type' => $cur, 'own' => $own );
			}
		}
		wp_send_json_success( array( 'done' => $done ) );
	}

	/** AI suggestion for up to 15 pages: id => [ type, reason ]. */
	public static function ajax_ai() {
		self::guard();
		$ids = isset( $_POST['ids'] ) ? array_slice( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) ), 0, 15 ) : array();
		if ( ! $ids ) {
			wp_send_json_error( array( 'message' => 'صفحه‌ای انتخاب نشده.' ) );
		}
		$r = self::suggest( $ids );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		wp_send_json_success( array( 'suggest' => $r ) );
	}

	/** @return array|WP_Error id => [ type, reason ] */
	public static function suggest( $ids ) {
		$pages = array();
		foreach ( $ids as $id ) {
			$d = SSAI_Content::data( $id );
			if ( ! $d ) {
				continue;
			}
			$heads = array();
			foreach ( array_slice( $d['headings'], 0, 8 ) as $h ) {
				$heads[] = $h['text'];
			}
			$pages[] = array(
				'id'       => $id,
				'title'    => $d['title'],
				'url'      => rawurldecode( (string) wp_parse_url( $d['url'], PHP_URL_PATH ) ),
				'headings' => $heads,
				'start'    => mb_substr( preg_replace( '/\s+/u', ' ', $d['text'] ), 0, 600 ),
				'words'    => $d['words'],
			);
		}
		if ( ! $pages ) {
			return new WP_Error( 'ssai_empty', 'محتوای این صفحه‌ها خوانده نشد.' );
		}
		$sys = "You choose the schema.org type for each web page from its content. Allowed values:\n"
			. "- Article: informational article, guide, how-to, explanation, comparison (not tied to selling one service).\n"
			. "- BlogPosting: blog-style post, personal or news-like blog entry.\n"
			. "- NewsArticle: dated news report.\n"
			. "- Service: the page presents a service the business offers (what it is, prices, ordering, contact to book).\n"
			. "- none: contact, about us, home, landing/category or listing pages, legal pages (terms, privacy), forms, galleries, or anything that is not one article or one service.\n"
			. "When a page explains a topic in depth AND ends with an offer, choose by its main purpose. Give a short reason in Persian (max 12 words).\n"
			. 'Return JSON {"pages":[{"id":0,"type":"","reason":""}]} with every input id.';
		$res = SSAI_AI_Client::chat_json( $sys, wp_json_encode( $pages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$ok  = self::types();
		$out = array();
		foreach ( isset( $res['pages'] ) ? (array) $res['pages'] : array() as $p ) {
			$id = isset( $p['id'] ) ? (int) $p['id'] : 0;
			$t  = isset( $p['type'] ) ? (string) $p['type'] : '';
			if ( in_array( $id, $ids, true ) && isset( $ok[ $t ] ) ) {
				$out[ $id ] = array( $t, sanitize_text_field( isset( $p['reason'] ) ? $p['reason'] : '' ) );
			}
		}
		if ( ! $out ) {
			return new WP_Error( 'ssai_ai_bad', 'پاسخ هوش مصنوعی قابل استفاده نبود؛ دوباره امتحان کنید.' );
		}
		return $out;
	}

	/* ------------------------------------------------------------ Screen */

	public static function page() {
		if ( ! current_user_can( 'ssai_seo_settings' ) ) {
			return;
		}
		$pts   = self::post_types();
		$pt    = isset( $_GET['pt'] ) && in_array( $_GET['pt'], $pts, true ) ? sanitize_key( $_GET['pt'] ) : ( in_array( 'page', $pts, true ) ? 'page' : reset( $pts ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$paged = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 ); // phpcs:ignore WordPress.Security.NonceVerification
		$filt  = isset( $_GET['st'] ) ? sanitize_text_field( wp_unslash( $_GET['st'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$q     = new WP_Query( array( 'post_type' => $pt, 'post_status' => array( 'publish', 'draft', 'pending', 'future', 'private' ), 'posts_per_page' => -1, 'fields' => 'ids', 'orderby' => 'title', 'order' => 'ASC', 'no_found_rows' => true ) );
		$rows  = array();
		$count = array();
		foreach ( $q->posts as $id ) {
			list( $t, $own ) = self::current( $id );
			$count[ $t ]     = isset( $count[ $t ] ) ? $count[ $t ] + 1 : 1;
			if ( '' === $filt || $filt === $t ) {
				$rows[] = array( $id, $t, $own );
			}
		}
		$total = count( $rows );
		$rows  = array_slice( $rows, ( $paged - 1 ) * self::PER, self::PER );
		$types = self::types();
		$def   = SSAI_SEO::default_schema( $pt );
		$base  = add_query_arg( array( 'page' => self::SLUG, 'pt' => $pt ), admin_url( 'admin.php' ) );
		?>
		<div class="wrap ssai" dir="rtl">
			<h1>نوع Schema صفحه‌ها</h1>
			<hr class="wp-header-end">
			<section class="ssai-card">
				<p class="description">نوع Schema اصلی هر صفحه: مقاله، نوشته وبلاگ، خبر، خدمت یا بدون Schema اضافه (فقط WebPage). صفحه‌ای که نوع خودش را ندارد از «پیش‌فرض» نوع محتوا استفاده می‌کند که در <a href="<?php echo esc_url( admin_url( 'admin.php?page=smart-seo-ai-seo&tab=titles' ) ); ?>">تنظیمات سئو › عنوان‌ها و متا</a> عوض می‌شود. پیشنهادهای هوش مصنوعی تا وقتی «اعمال» نزنید ذخیره نمی‌شوند.</p>
				<p>
					<?php foreach ( $pts as $p ) : ?>
						<?php $o = get_post_type_object( $p ); ?>
						<a class="button <?php echo $p === $pt ? 'button-primary' : ''; ?>" href="<?php echo esc_url( add_query_arg( array( 'page' => self::SLUG, 'pt' => $p ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html( $o ? $o->labels->name : $p ); ?></a>
					<?php endforeach; ?>
				</p>
				<p>
					<strong>پیش‌فرض این نوع محتوا:</strong> <?php echo esc_html( isset( $types[ $def ] ) ? $types[ $def ] : $def ); ?> —
					<a href="<?php echo esc_url( $base ); ?>" <?php echo '' === $filt ? 'style="font-weight:700"' : ''; ?>>همه (<?php echo esc_html( number_format_i18n( array_sum( $count ) ) ); ?>)</a>
					<?php foreach ( $count as $t => $c ) : ?>
						| <a href="<?php echo esc_url( add_query_arg( 'st', $t, $base ) ); ?>" <?php echo $filt === $t ? 'style="font-weight:700"' : ''; ?>><?php echo esc_html( ( isset( $types[ $t ] ) ? $types[ $t ] : $t ) . ' (' . number_format_i18n( $c ) . ')' ); ?></a>
					<?php endforeach; ?>
				</p>
			</section>
			<section class="ssai-card">
				<div class="ssai-sb-bar" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:8px">
					<select id="ssai-sb-type">
						<?php foreach ( $types as $k => $l ) : ?>
							<option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $l ); ?></option>
						<?php endforeach; ?>
						<option value="auto">برگشت به پیش‌فرض</option>
					</select>
					<button type="button" class="button" id="ssai-sb-apply">اعمال روی انتخاب‌شده‌ها</button>
					<span style="width:12px"></span>
					<button type="button" class="button" id="ssai-sb-ai">پیشنهاد هوش مصنوعی برای انتخاب‌شده‌ها</button>
					<button type="button" class="button button-primary" id="ssai-sb-accept" disabled>اعمال پیشنهادهای تیک‌خورده</button>
					<span id="ssai-sb-out" class="description" role="status"></span>
				</div>
				<table class="widefat striped" id="ssai-sb-table">
					<thead><tr><td class="check-column"><input type="checkbox" id="ssai-sb-all" aria-label="انتخاب همه"></td><th>عنوان</th><th>وضعیت</th><th>نوع فعلی</th><th>پیشنهاد هوش مصنوعی</th></tr></thead>
					<tbody>
					<?php if ( ! $rows ) : ?>
						<tr><td colspan="5">موردی نیست.</td></tr>
					<?php endif; ?>
					<?php foreach ( $rows as $r ) : ?>
						<?php list( $id, $t, $own ) = $r; ?>
						<tr data-id="<?php echo (int) $id; ?>">
							<th class="check-column"><input type="checkbox" class="ssai-sb-cb" value="<?php echo (int) $id; ?>"></th>
							<td><a href="<?php echo esc_url( (string) get_edit_post_link( $id ) ); ?>" target="_blank"><?php echo esc_html( '' !== get_the_title( $id ) ? get_the_title( $id ) : '(بدون عنوان)' ); ?></a> <a href="<?php echo esc_url( get_permalink( $id ) ); ?>" target="_blank" class="description">مشاهده</a></td>
							<td><?php echo esc_html( get_post_status_object( get_post_status( $id ) )->label ); ?></td>
							<td class="ssai-sb-cur"><?php echo esc_html( isset( $types[ $t ] ) ? $types[ $t ] : $t ); ?><?php echo $own ? '' : ' <span class="description">(پیش‌فرض)</span>'; ?></td>
							<td class="ssai-sb-sug"></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php
				$pages = (int) ceil( $total / self::PER );
				if ( $pages > 1 ) {
					echo '<p>';
					for ( $i = 1; $i <= $pages; $i++ ) {
						echo $i === $paged ? '<strong>' . (int) $i . '</strong> ' : '<a class="button button-small" href="' . esc_url( add_query_arg( array( 'paged' => $i, 'st' => $filt ), $base ) ) . '">' . (int) $i . '</a> ';
					}
					echo '</p>';
				}
				?>
			</section>
		</div>
		<script>
		(function () {
			var S = window.SSAI || {}, TYPES = <?php echo wp_json_encode( $types, JSON_UNESCAPED_UNICODE ); ?>;
			var out = document.getElementById('ssai-sb-out'), acc = document.getElementById('ssai-sb-accept');
			var picked = function () { return Array.prototype.map.call(document.querySelectorAll('.ssai-sb-cb:checked'), function (c) { return c.value; }); };
			var post = function (action, data) {
				var fd = new FormData(); fd.append('action', action); fd.append('nonce', S.nonce || '');
				Object.keys(data).forEach(function (k) { var v = data[k]; if (Array.isArray(v)) v.forEach(function (x) { fd.append(k + '[]', x); }); else if (v && typeof v === 'object') Object.keys(v).forEach(function (i) { fd.append(k + '[' + i + ']', v[i]); }); else fd.append(k, v); });
				return fetch(S.ajax || ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) { if (!j.success) throw new Error(j.data && j.data.message || 'خطا'); return j.data; });
			};
			var show = function (done) {
				Object.keys(done).forEach(function (id) {
					var row = document.querySelector('tr[data-id="' + id + '"]'); if (!row) return;
					row.querySelector('.ssai-sb-cur').innerHTML = '';
					row.querySelector('.ssai-sb-cur').appendChild(document.createTextNode((TYPES[done[id].type] || done[id].type) + (done[id].own ? '' : ' (پیش‌فرض)')));
					var s = row.querySelector('.ssai-sb-sug'); if (s.getAttribute('data-type') === done[id].type) { s.innerHTML = '✓'; s.removeAttribute('data-type'); }
				});
			};
			document.getElementById('ssai-sb-all').addEventListener('change', function () { var on = this.checked; document.querySelectorAll('.ssai-sb-cb').forEach(function (c) { c.checked = on; }); });
			document.getElementById('ssai-sb-apply').addEventListener('click', function () {
				var ids = picked(), type = document.getElementById('ssai-sb-type').value;
				if (!ids.length) { out.textContent = 'صفحه‌ای انتخاب نشده.'; return; }
				if (!confirm('نوع Schema ' + ids.length + ' صفحه تغییر کند؟')) return;
				out.textContent = 'در حال ذخیره…';
				post('ssai_schema_bulk_set', { ids: ids, type: type }).then(function (d) { show(d.done); out.textContent = '✓ ' + Object.keys(d.done).length + ' صفحه ذخیره شد.'; }).catch(function (e) { out.textContent = '✗ ' + e.message; });
			});
			document.getElementById('ssai-sb-ai').addEventListener('click', function () {
				var ids = picked(), b = this;
				if (!ids.length) { out.textContent = 'اول صفحه‌ها را تیک بزنید.'; return; }
				var parts = []; for (var i = 0; i < ids.length; i += 15) parts.push(ids.slice(i, i + 15));
				var done = 0; b.disabled = true;
				var next = function () {
					if (!parts.length) { b.disabled = false; out.textContent = '✓ پیشنهادها آماده است؛ بررسی کنید و «اعمال پیشنهادهای تیک‌خورده» را بزنید.'; acc.disabled = false; return; }
					var p = parts.shift(); out.textContent = 'در حال بررسی ' + (done + 1) + ' تا ' + (done + p.length) + ' از ' + ids.length + '…';
					post('ssai_schema_bulk_ai', { ids: p }).then(function (d) {
						Object.keys(d.suggest).forEach(function (id) {
							var row = document.querySelector('tr[data-id="' + id + '"]'); if (!row) return;
							var s = row.querySelector('.ssai-sb-sug'), t = d.suggest[id][0];
							s.setAttribute('data-type', t); s.innerHTML = '';
							var strong = document.createElement('strong'); strong.textContent = TYPES[t] || t; s.appendChild(strong);
							var why = document.createElement('div'); why.className = 'description'; why.textContent = d.suggest[id][1]; s.appendChild(why);
						});
						done += p.length; next();
					}).catch(function (e) { b.disabled = false; out.textContent = '✗ ' + e.message; acc.disabled = !document.querySelector('.ssai-sb-sug[data-type]'); });
				};
				next();
			});
			acc.addEventListener('click', function () {
				var items = {};
				document.querySelectorAll('.ssai-sb-cb:checked').forEach(function (c) { var s = c.closest('tr').querySelector('.ssai-sb-sug[data-type]'); if (s) items[c.value] = s.getAttribute('data-type'); });
				var n = Object.keys(items).length;
				if (!n) { out.textContent = 'هیچ صفحه تیک‌خورده‌ای پیشنهاد ندارد.'; return; }
				if (!confirm('پیشنهاد هوش مصنوعی برای ' + n + ' صفحه اعمال شود؟')) return;
				out.textContent = 'در حال ذخیره…';
				post('ssai_schema_bulk_set', { items: items }).then(function (d) { show(d.done); out.textContent = '✓ ' + Object.keys(d.done).length + ' صفحه ذخیره شد.'; }).catch(function (e) { out.textContent = '✗ ' + e.message; });
			});
		})();
		</script>
		<?php
	}
}
