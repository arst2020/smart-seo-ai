<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Two Search Console reports:
 * - Content decay: pages whose clicks or impressions dropped (last 28 days vs the 28 days before, or
 *   vs the previous imported export).
 * - Keyword cannibalisation: searches for which several pages of the site are shown, splitting clicks.
 */
class SSAI_Decay {

	const SLUG = 'smart-seo-ai-decay';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 47 );
	}

	public static function menu() {
		add_submenu_page( 'smart-seo-ai', 'افت محتوا و رقابت صفحه‌ها', 'افت و رقابت صفحه‌ها', 'ssai_reports', self::SLUG, array( __CLASS__, 'page' ) );
	}

	private static function range( $days, $offset = 0 ) {
		$end = time() - ( 3 + $offset ) * DAY_IN_SECONDS;
		return array( gmdate( 'Y-m-d', $end - ( $days - 1 ) * DAY_IN_SECONDS ), gmdate( 'Y-m-d', $end ) );
	}

	/** url key => [clicks, impressions, position] from the API for one date range. */
	private static function api_pages( $days, $offset ) {
		list( $s, $e ) = self::range( $days, $offset );
		$r             = SSAI_GSC::query( array( 'startDate' => $s, 'endDate' => $e, 'dimensions' => array( 'page' ), 'rowLimit' => 5000 ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$out = array();
		foreach ( isset( $r['rows'] ) ? $r['rows'] : array() as $row ) {
			$out[ SSAI_GSC_Import::url_key( $row['keys'][0] ) ] = array( (int) $row['clicks'], (int) $row['impressions'], (float) $row['position'], $row['keys'][0] );
		}
		return $out;
	}

	/**
	 * Pages that lost clicks or impressions.
	 *
	 * @return array|WP_Error { rows, source, label }
	 */
	public static function decay() {
		$rows = array();
		if ( SSAI_GSC::connected() ) {
			$c = get_transient( 'ssai_decay_api' );
			if ( ! is_array( $c ) ) {
				$now  = self::api_pages( 28, 0 );
				$prev = is_wp_error( $now ) ? $now : self::api_pages( 28, 28 );
				if ( is_wp_error( $prev ) ) {
					return $prev;
				}
				$c = array();
				foreach ( $prev as $k => $p ) {
					$n     = isset( $now[ $k ] ) ? $now[ $k ] : array( 0, 0, 0, $p[3] );
					$c[ $k ] = array( 'url' => $p[3], 'clicks' => $n[0], 'prev_clicks' => $p[0], 'impr' => $n[1], 'prev_impr' => $p[1], 'pos' => $n[2], 'prev_pos' => $p[2] );
				}
				set_transient( 'ssai_decay_api', $c, 12 * HOUR_IN_SECONDS );
			}
			$rows  = $c;
			$label = '۲۸ روز اخیر در برابر ۲۸ روز قبل از آن';
			$src   = 'api';
		} else {
			$site = SSAI_GSC_Import::site();
			if ( ! $site ) {
				return new WP_Error( 'ssai_no_gsc', 'سرچ کنسول وصل نیست و خروجی کل سایت هم وارد نشده است.' );
			}
			foreach ( $site['pages'] as $k => $p ) {
				if ( ! isset( $p['prev_clicks'] ) ) {
					continue;
				}
				$rows[ SSAI_GSC_Import::url_key( $k ) ] = array( 'url' => 'https://' . SSAI_GSC_Import::url_key( $k ), 'clicks' => (int) $p['clicks'], 'prev_clicks' => (int) $p['prev_clicks'], 'impr' => (int) $p['impressions'], 'prev_impr' => isset( $p['prev_impr'] ) ? (int) $p['prev_impr'] : 0, 'pos' => (float) $p['position'], 'prev_pos' => isset( $p['prev'] ) ? (float) $p['prev'] : 0 );
			}
			$label = ! empty( $site['prev_time'] ) ? 'خروجی فعلی در برابر خروجی قبلی (' . wp_date( 'Y/m/d', (int) $site['prev_time'] ) . ')' : 'ستون‌های «مقایسه» خروجی سرچ کنسول';
			$src   = 'import';
			if ( ! $rows ) {
				return new WP_Error( 'ssai_no_prev', 'برای مقایسه، خروجی سرچ کنسول را با گزینه «Compare» بگیرید یا دو بار با فاصله وارد کنید.' );
			}
		}
		$out = array();
		foreach ( $rows as $k => $r ) {
			$lost_c = $r['prev_clicks'] - $r['clicks'];
			$lost_i = $r['prev_impr'] - $r['impr'];
			$by_c   = $r['prev_clicks'] >= 10 && $r['clicks'] <= $r['prev_clicks'] * 0.8;
			$by_i   = $r['prev_impr'] >= 200 && $r['impr'] <= $r['prev_impr'] * 0.7;
			if ( ! $by_c && ! $by_i ) {
				continue;
			}
			$r['key']    = $k;
			$r['lost']   = $lost_c;
			$r['lost_i'] = $lost_i;
			$r['post']   = SSAI_GSC_Import::find_post( $r['url'] );
			$r['why']    = self::why( $r );
			$out[]       = $r;
		}
		usort(
			$out,
			function ( $a, $b ) {
				return ( $b['lost'] * 20 + $b['lost_i'] ) - ( $a['lost'] * 20 + $a['lost_i'] );
			}
		);
		return array( 'rows' => array_slice( $out, 0, 100 ), 'label' => $label, 'source' => $src );
	}

	/** Likely reason and next step, from the numbers. */
	public static function why( $r ) {
		if ( $r['prev_pos'] && $r['pos'] && $r['pos'] - $r['prev_pos'] >= 2 ) {
			return 'جایگاه افت کرده؛ محتوا را به‌روز و کامل‌تر کنید (رقبا جلو افتاده‌اند).';
		}
		if ( $r['prev_impr'] && $r['impr'] < $r['prev_impr'] * 0.7 && ( ! $r['prev_pos'] || abs( $r['pos'] - $r['prev_pos'] ) < 2 ) ) {
			return 'جایگاه ثابت ولی نمایش کمتر؛ احتمالاً جستجوی این موضوع فصلی است یا کم شده.';
		}
		if ( $r['impr'] >= $r['prev_impr'] * 0.9 && $r['clicks'] < $r['prev_clicks'] * 0.8 ) {
			return 'نمایش ثابت ولی کلیک کمتر؛ عنوان و توضیحات متا را جذاب‌تر کنید (یا AI Overview/نتایج ویژه جلوی کلیک را گرفته).';
		}
		return 'محتوا را بازبینی و به‌روز کنید.';
	}

	/**
	 * Searches that show more than one page of the site.
	 *
	 * @return array|WP_Error { rows, source }
	 */
	public static function cannibal() {
		$pairs = array(); // query => url key => [clicks, impressions, position, url].
		if ( SSAI_GSC::connected() ) {
			$c = get_transient( 'ssai_cannibal_api' );
			if ( ! is_array( $c ) ) {
				list( $s, $e ) = self::range( 90 );
				$r             = SSAI_GSC::query( array( 'startDate' => $s, 'endDate' => $e, 'dimensions' => array( 'query', 'page' ), 'rowLimit' => 10000 ) );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
				$c = array();
				foreach ( isset( $r['rows'] ) ? $r['rows'] : array() as $row ) {
					$c[ $row['keys'][0] ][ SSAI_GSC_Import::url_key( $row['keys'][1] ) ] = array( (int) $row['clicks'], (int) $row['impressions'], (float) $row['position'], $row['keys'][1] );
				}
				set_transient( 'ssai_cannibal_api', $c, 12 * HOUR_IN_SECONDS );
			}
			$pairs = $c;
			$src   = 'api';
		} else {
			global $wpdb;
			$metas = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", SSAI_GSC_Import::POSTMETA ) ); // phpcs:ignore WordPress.DB
			foreach ( $metas as $m ) {
				$p = maybe_unserialize( $m->meta_value );
				if ( ! is_array( $p ) || empty( $p['queries'] ) || 'publish' !== get_post_status( (int) $m->post_id ) ) {
					continue;
				}
				$url = get_permalink( (int) $m->post_id );
				foreach ( $p['queries'] as $q ) {
					$pairs[ $q['key'] ][ SSAI_GSC_Import::url_key( $url ) ] = array( (int) $q['clicks'], (int) $q['impressions'], (float) $q['position'], $url );
				}
			}
			$src = 'import';
			if ( ! $pairs ) {
				return new WP_Error( 'ssai_no_pairs', 'برای این گزارش، سرچ کنسول را وصل کنید یا خروجی جداگانه چند صفحه (با فیلتر صفحه) را در گزارش هر صفحه وارد کنید.' );
			}
		}
		$out = array();
		foreach ( $pairs as $q => $pages ) {
			$tot_i = 0;
			$tot_c = 0;
			foreach ( $pages as $p ) {
				$tot_i += $p[1];
				$tot_c += $p[0];
			}
			if ( $tot_i < 30 ) {
				continue;
			}
			$sig = array_filter(
				$pages,
				function ( $p ) use ( $tot_i ) {
					return $p[1] >= max( 10, $tot_i * 0.1 );
				}
			);
			if ( count( $sig ) < 2 ) {
				continue;
			}
			uasort(
				$sig,
				function ( $a, $b ) {
					return ( $b[0] * 1000 + $b[1] ) - ( $a[0] * 1000 + $a[1] );
				}
			);
			$out[] = array( 'q' => $q, 'impr' => $tot_i, 'clicks' => $tot_c, 'pages' => $sig, 'advice' => self::advice( $sig, $tot_c ) );
		}
		usort(
			$out,
			function ( $a, $b ) {
				return $b['impr'] - $a['impr'];
			}
		);
		return array( 'rows' => array_slice( $out, 0, 100 ), 'source' => $src );
	}

	public static function advice( $pages, $tot_c ) {
		$first = reset( $pages );
		$share = $tot_c ? $first[0] / $tot_c : 0;
		$best  = min( array_map( function ( $p ) { return $p[2]; }, $pages ) );
		if ( $share >= 0.7 ) {
			return 'صفحه اول برنده است: از صفحه‌های دیگر با همین عبارت به آن لینک بدهید و تمرکز آن‌ها را روی عبارت دیگری بگذارید.';
		}
		if ( $best > 10 ) {
			return 'هیچ صفحه‌ای در صفحه اول گوگل نیست؛ ادغام محتوای این صفحه‌ها در یک صفحه کامل (و ریدایرکت ۳۰۱ بقیه) معمولاً جایگاه را بالا می‌برد.';
		}
		return 'کلیک‌ها بین صفحه‌ها تقسیم شده؛ یک صفحه را صفحه اصلی این عبارت کنید (کلمه کلیدی، عنوان و لینک‌های داخلی) و هدف بقیه را متفاوت کنید یا ادغام کنید.';
	}

	/* ------------------------------------------------------------ Screen */

	private static function plink( $url, $post ) {
		$t = $post ? get_the_title( $post ) : rawurldecode( preg_replace( '#^https?://[^/]+#', '', $url ) );
		$h = $post ? SSAI_Report::url( $post ) : $url;
		return '<a href="' . esc_url( $h ) . '">' . esc_html( '' !== trim( $t ) ? $t : $url ) . '</a>';
	}

	private static function chg( $a, $b ) {
		if ( ! $a ) {
			return '';
		}
		$p = ( $b - $a ) / $a * 100;
		return ' <small class="' . ( $p < 0 ? 'ssai-down' : 'ssai-up' ) . '">(' . esc_html( sprintf( '%+.0f٪', $p ) ) . ')</small>';
	}

	public static function page() {
		if ( ! current_user_can( 'ssai_reports' ) ) {
			return;
		}
		$tab = isset( $_GET['tab'] ) && 'cannibal' === $_GET['tab'] ? 'cannibal' : 'decay'; // phpcs:ignore WordPress.Security.NonceVerification
		if ( isset( $_GET['refresh'] ) && check_admin_referer( 'ssai_decay_refresh' ) ) {
			delete_transient( 'ssai_decay_api' );
			delete_transient( 'ssai_cannibal_api' );
		}
		$base = admin_url( 'admin.php?page=' . self::SLUG );
		?>
		<div class="wrap ssai ssai-report" dir="rtl">
			<h1>افت محتوا و رقابت صفحه‌ها</h1>
			<hr class="wp-header-end">
			<nav class="nav-tab-wrapper">
				<a class="nav-tab <?php echo 'decay' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( $base ); ?>">افت محتوا</a>
				<a class="nav-tab <?php echo 'cannibal' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'tab', 'cannibal', $base ) ); ?>">رقابت صفحه‌ها روی یک جستجو</a>
			</nav>
			<?php if ( SSAI_GSC::connected() ) : ?>
				<p><a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'tab' => $tab, 'refresh' => 1 ), $base ), 'ssai_decay_refresh' ) ); ?>">دریافت دوباره از سرچ کنسول</a> <span class="description">داده‌ها ۱۲ ساعت نگه داشته می‌شوند.</span></p>
			<?php endif; ?>
			<?php
			if ( 'cannibal' === $tab ) {
				self::render_cannibal();
			} else {
				self::render_decay();
			}
			?>
		</div>
		<?php
	}

	private static function render_decay() {
		$d = self::decay();
		echo '<section class="ssai-card">';
		echo '<p class="description">صفحه‌هایی که کلیکشان دست‌کم ۲۰٪ (و حداقل از ۱۰ کلیک) یا نمایششان دست‌کم ۳۰٪ کم شده است. محتوای قدیمی که کم‌کم دیده نمی‌شود را با به‌روز کردن (اطلاعات تازه، بخش‌های جدید، عنوان بهتر) معمولاً می‌شود برگرداند.</p>';
		if ( is_wp_error( $d ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $d->get_error_message() ) . '</p></div></section>';
			return;
		}
		echo '<p class="description">مقایسه: ' . esc_html( $d['label'] ) . '</p>';
		if ( ! $d['rows'] ) {
			echo '<p>✓ صفحه‌ای با افت محسوس پیدا نشد.</p></section>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>صفحه</th><th>کلیک قبل ← اکنون</th><th>نمایش قبل ← اکنون</th><th>جایگاه</th><th>آخرین ویرایش</th><th>علت احتمالی و اقدام</th><th></th></tr></thead><tbody>';
		foreach ( $d['rows'] as $r ) {
			$mod = $r['post'] ? get_post_field( 'post_modified_gmt', $r['post'] ) : '';
			echo '<tr><td>' . self::plink( $r['url'], $r['post'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<td>' . esc_html( number_format_i18n( $r['prev_clicks'] ) . ' ← ' . number_format_i18n( $r['clicks'] ) ) . self::chg( $r['prev_clicks'], $r['clicks'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<td>' . esc_html( number_format_i18n( $r['prev_impr'] ) . ' ← ' . number_format_i18n( $r['impr'] ) ) . self::chg( $r['prev_impr'], $r['impr'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<td>' . ( $r['prev_pos'] ? esc_html( number_format_i18n( $r['prev_pos'], 1 ) . ' ← ' ) : '' ) . esc_html( $r['pos'] ? number_format_i18n( $r['pos'], 1 ) : '—' ) . '</td>';
			echo '<td>' . ( $mod ? esc_html( wp_date( 'Y/m/d', strtotime( $mod . ' UTC' ) ) ) : '—' ) . '</td>';
			echo '<td>' . esc_html( $r['why'] ) . '</td>';
			echo '<td>' . ( $r['post'] ? '<a class="button button-small" href="' . esc_url( SSAI_Report::url( $r['post'] ) ) . '">بازنویسی با هوش مصنوعی</a>' : '' ) . '</td></tr>';
		}
		echo '</tbody></table></section>';
	}

	private static function render_cannibal() {
		$d = self::cannibal();
		echo '<section class="ssai-card">';
		echo '<p class="description">جستجوهایی که گوگل برایشان چند صفحه از این سایت را نشان داده است (هر صفحه دست‌کم ۱۰٪ نمایش‌ها). وقتی دو صفحه روی یک جستجو رقابت کنند، گوگل نمی‌داند کدام را بالا ببرد و معمولاً هر دو پایین‌تر می‌مانند. بازه: ۹۰ روز اخیر.</p>';
		if ( is_wp_error( $d ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $d->get_error_message() ) . '</p></div></section>';
			return;
		}
		if ( 'import' === $d['source'] ) {
			echo '<p class="description">منبع: خروجی‌های جداگانه صفحه‌ها؛ فقط صفحه‌هایی که خروجی‌شان وارد شده مقایسه می‌شوند.</p>';
		}
		if ( ! $d['rows'] ) {
			echo '<p>✓ رقابت محسوسی بین صفحه‌ها پیدا نشد.</p></section>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>جستجو</th><th>نمایش / کلیک کل</th><th>صفحه‌ها (کلیک، نمایش، جایگاه)</th><th>پیشنهاد</th></tr></thead><tbody>';
		foreach ( $d['rows'] as $r ) {
			$list = array();
			foreach ( $r['pages'] as $p ) {
				$post   = SSAI_GSC_Import::find_post( $p[3] );
				$list[] = '<li>' . self::plink( $p[3], $post ) . ' <span class="description">(' . esc_html( number_format_i18n( $p[0] ) . '، ' . number_format_i18n( $p[1] ) . '، ' . number_format_i18n( $p[2], 1 ) ) . ')</span></li>';
			}
			echo '<tr><td><strong>' . esc_html( $r['q'] ) . '</strong></td><td>' . esc_html( number_format_i18n( $r['impr'] ) . ' / ' . number_format_i18n( $r['clicks'] ) ) . '</td><td><ol style="margin:0">' . implode( '', $list ) . '</ol></td><td>' . esc_html( $r['advice'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tbody></table></section>';
	}
}
