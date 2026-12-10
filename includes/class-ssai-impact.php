<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Effect of each approved change: Search Console clicks, impressions, CTR and position of the page in
 * the weeks before the change against the same number of days after it (the first 3 days after the
 * change are skipped while Google re-crawls). Summary per kind of change, also given to the AI so its
 * suggestions lean towards what has worked on this site.
 */
class SSAI_Impact {

	const SLUG   = 'smart-seo-ai-impact';
	const WINDOW = 28; // Days compared on each side.
	const SKIP   = 3;  // Days after the change that are ignored.
	const LAG    = 3;  // Search Console data is about 3 days behind.
	const SUM    = 'ssai_impact_summary';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 48 );
		if ( '2' !== get_option( 'ssai_impact_v' ) ) {
			// 3.2.1: earlier versions counted days after an imported export as zero clicks; drop that summary.
			delete_option( self::SUM );
			update_option( 'ssai_impact_v', '2', false );
		}
	}

	public static function menu() {
		add_submenu_page( 'smart-seo-ai', 'اثر تغییرات', 'اثر تغییرات', 'ssai_reports', self::SLUG, array( __CLASS__, 'page' ) );
	}

	/** Approved (not undone) changes of the whole site, newest first. */
	public static function changes( $limit = 200 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", SSAI_Applier::META_HISTORY ) ); // phpcs:ignore WordPress.DB
		$out  = array();
		foreach ( $rows as $r ) {
			$h = maybe_unserialize( $r->meta_value );
			if ( ! is_array( $h ) || 'publish' !== get_post_status( (int) $r->post_id ) ) {
				continue;
			}
			foreach ( $h as $e ) {
				if ( is_array( $e ) && empty( $e['undone'] ) && ! empty( $e['time'] ) ) {
					$out[] = array(
						'post'  => (int) $r->post_id,
						'id'    => isset( $e['id'] ) ? $e['id'] : '',
						'field' => $e['field'],
						'time'  => (int) $e['time'],
						'new'   => is_string( $e['new'] ) ? $e['new'] : '',
					);
				}
			}
		}
		usort(
			$out,
			function ( $a, $b ) {
				return $b['time'] - $a['time'];
			}
		);
		return array_slice( $out, 0, $limit );
	}

	/**
	 * Daily metrics of one page: date => [clicks, impressions, position*impressions].
	 * Search Console API if connected (cached 12 h), else the page's imported export.
	 *
	 * @return array|null
	 */
	public static function series( $post_id, $from_ts ) {
		$url = get_permalink( $post_id );
		if ( SSAI_GSC::connected() ) {
			$key = 'ssai_imp_' . md5( $url . '|' . gmdate( 'Y-m-d', $from_ts ) );
			$c   = get_transient( $key );
			if ( is_array( $c ) ) {
				return $c;
			}
			$r = SSAI_GSC::query(
				array(
					'startDate'             => gmdate( 'Y-m-d', max( $from_ts, time() - 480 * DAY_IN_SECONDS ) ),
					'endDate'               => gmdate( 'Y-m-d', time() - self::LAG * DAY_IN_SECONDS ),
					'dimensions'            => array( 'date' ),
					'dimensionFilterGroups' => array( array( 'filters' => array( array( 'dimension' => 'page', 'operator' => 'equals', 'expression' => $url ) ) ) ),
					'rowLimit'              => 1000,
				)
			);
			if ( is_wp_error( $r ) ) {
				return null;
			}
			// Search Console leaves out days without impressions: those are real zeros, so fill the whole range.
			$out = array();
			for ( $t = max( $from_ts, time() - 480 * DAY_IN_SECONDS ); $t <= time() - self::LAG * DAY_IN_SECONDS; $t += DAY_IN_SECONDS ) {
				$out[ gmdate( 'Y-m-d', $t ) ] = array( 0, 0, 0.0 );
			}
			foreach ( isset( $r['rows'] ) ? $r['rows'] : array() as $row ) {
				$out[ $row['keys'][0] ] = array( (int) $row['clicks'], (int) $row['impressions'], (float) $row['position'] * (int) $row['impressions'] );
			}
			set_transient( $key, $out, 12 * HOUR_IN_SECONDS );
			return $out;
		}
		$p = get_post_meta( $post_id, SSAI_GSC_Import::POSTMETA, true );
		if ( ! is_array( $p ) || empty( $p['dates'] ) ) {
			return null;
		}
		$out = array();
		foreach ( $p['dates'] as $d ) {
			$date = SSAI_GSC_Import::norm_date( $d['key'] );
			if ( $date ) {
				$out[ $date ] = array( (int) $d['clicks'], (int) $d['impressions'], (float) $d['position'] * (int) $d['impressions'] );
			}
		}
		return $out;
	}

	/** Sum of a series between two dates (inclusive, Y-m-d). */
	public static function window( $series, $from, $to ) {
		$c = 0;
		$i = 0;
		$p = 0.0;
		$n = 0;
		foreach ( $series as $date => $v ) {
			if ( $date >= $from && $date <= $to ) {
				$c += $v[0];
				$i += $v[1];
				$p += $v[2];
				$n++;
			}
		}
		return array(
			'clicks' => $c,
			'impr'   => $i,
			'ctr'    => $i ? $c / $i : 0,
			'pos'    => $i ? $p / $i : 0,
			'days'   => $n,
		);
	}

	/**
	 * Before / after numbers of one change.
	 *
	 * @return array|null { before, after, days, done }
	 */
	public static function measure( $series, $time, $now = null ) {
		$now   = null === $now ? time() : $now;
		$day   = 86400;
		$time  = strtotime( gmdate( 'Y-m-d', $time ) . ' 00:00 UTC' ); // Whole days.
		$start = $time + self::SKIP * $day;
		if ( ! $series ) {
			return array( 'days' => 0, 'done' => false, 'before' => null, 'after' => null, 'nodata' => true );
		}
		// Only compare days the data really covers (an imported export stops at its own end date;
		// days after it are unknown, not zero).
		$keys   = array_keys( $series );
		$first  = strtotime( min( $keys ) . ' 00:00 UTC' );
		$last   = strtotime( max( $keys ) . ' 00:00 UTC' );
		$end    = min( $now - self::LAG * $day, $last );
		$avail  = (int) floor( ( $end - $start ) / $day ) + 1;
		$before = (int) floor( ( $time - $first ) / $day );
		$n      = min( self::WINDOW, $avail, $before );
		if ( $n < 7 ) {
			return array( 'days' => max( 0, $n ), 'done' => false, 'before' => null, 'after' => null, 'nodata' => $avail < 7 && $last < $now - ( self::LAG + 2 ) * $day );
		}
		$after  = self::window( $series, gmdate( 'Y-m-d', $start ), gmdate( 'Y-m-d', $start + ( $n - 1 ) * $day ) );
		$bef    = self::window( $series, gmdate( 'Y-m-d', $time - $n * $day ), gmdate( 'Y-m-d', $time - $day ) );
		return array( 'days' => $n, 'done' => $n >= self::WINDOW, 'before' => $bef, 'after' => $after );
	}

	/** Percentage change, or null when there is nothing to compare. */
	public static function pct( $a, $b ) {
		return $a > 0 ? ( $b - $a ) / $a * 100 : null;
	}

	/**
	 * All measured changes (limited by a time budget) and a summary per kind of change.
	 */
	public static function report( $budget = 20 ) {
		$t0     = microtime( true );
		$rows   = array();
		$cache  = array();
		$queued = 0;
		foreach ( self::changes() as $ch ) {
			if ( ! isset( $cache[ $ch['post'] ] ) ) {
				if ( microtime( true ) - $t0 > $budget ) {
					$queued++;
					continue;
				}
				$cache[ $ch['post'] ] = self::series( $ch['post'], time() - 480 * DAY_IN_SECONDS );
			}
			$s           = $cache[ $ch['post'] ];
			$ch['m']     = null === $s ? null : self::measure( $s, $ch['time'] );
			$ch['nodata'] = null === $s;
			$rows[]      = $ch;
		}
		$sum = array();
		foreach ( $rows as $r ) {
			if ( empty( $r['m']['before'] ) || $r['m']['days'] < 14 ) {
				continue;
			}
			$f = $r['field'];
			if ( ! isset( $sum[ $f ] ) ) {
				$sum[ $f ] = array( 'n' => 0, 'up' => 0, 'clicks' => array(), 'ctr' => array(), 'pos' => array() );
			}
			$b = $r['m']['before'];
			$a = $r['m']['after'];
			$sum[ $f ]['n']++;
			$sum[ $f ]['up'] += $a['clicks'] > $b['clicks'] ? 1 : 0;
			if ( null !== self::pct( $b['clicks'], $a['clicks'] ) ) {
				$sum[ $f ]['clicks'][] = self::pct( $b['clicks'], $a['clicks'] );
			}
			if ( $b['impr'] && $a['impr'] ) {
				$sum[ $f ]['ctr'][] = ( $a['ctr'] - $b['ctr'] ) * 100;
				$sum[ $f ]['pos'][] = $b['pos'] - $a['pos']; // Positive = moved up.
			}
		}
		$median = function ( $v ) {
			if ( ! $v ) {
				return null;
			}
			sort( $v );
			$m = (int) floor( count( $v ) / 2 );
			return count( $v ) % 2 ? $v[ $m ] : ( $v[ $m - 1 ] + $v[ $m ] ) / 2;
		};
		foreach ( $sum as $f => $s ) {
			$sum[ $f ] = array( 'n' => $s['n'], 'up' => $s['up'], 'clicks' => $median( $s['clicks'] ), 'ctr' => $median( $s['ctr'] ), 'pos' => $median( $s['pos'] ) );
		}
		if ( $sum ) {
			update_option( self::SUM, array( 'time' => time(), 'fields' => $sum ), false );
		}
		return array( 'rows' => $rows, 'summary' => $sum, 'queued' => $queued );
	}

	/** One paragraph for AI prompts: what has worked on this site (from the last report). */
	public static function prompt() {
		$s = get_option( self::SUM );
		if ( ! is_array( $s ) || empty( $s['fields'] ) ) {
			return '';
		}
		$names = array( 'title' => 'page title', 'seo_title' => 'SEO title', 'meta_description' => 'meta description', 'content' => 'content rewrite', 'focus_keyword' => 'focus keywords', 'slug' => 'slug', 'image_alt' => 'image alt', 'elementor_text' => 'Elementor text', 'avada_text' => 'Avada text', 'canonical' => 'canonical' );
		$lines = array();
		foreach ( $s['fields'] as $f => $v ) {
			if ( $v['n'] < 3 ) {
				continue;
			}
			$lines[] = sprintf( '- %s changes (%d measured, %d gained clicks): median clicks %s, CTR %s points, position %s', isset( $names[ $f ] ) ? $names[ $f ] : $f, $v['n'], $v['up'], null === $v['clicks'] ? 'n/a' : sprintf( '%+.0f%%', $v['clicks'] ), null === $v['ctr'] ? 'n/a' : sprintf( '%+.1f', $v['ctr'] ), null === $v['pos'] ? 'n/a' : sprintf( '%+.1f', $v['pos'] ) );
		}
		return $lines ? "Measured effect of earlier approved changes on THIS site (28 days before vs after, Search Console). Prefer the kinds of change that worked here; be careful with those that lost clicks:\n" . implode( "\n", $lines ) : '';
	}

	/* ------------------------------------------------------------ Screen */

	private static function delta( $a, $b, $kind ) {
		if ( 'pos' === $kind ) {
			if ( ! $a || ! $b ) {
				return '—';
			}
			$d   = $a - $b; // Smaller position is better.
			$cls = abs( $d ) < 0.3 ? '' : ( $d > 0 ? 'ssai-up' : 'ssai-down' );
			return '<span class="' . $cls . '">' . esc_html( number_format_i18n( $b, 1 ) ) . ' <small>(' . ( $d > 0 ? '▲' : ( $d < 0 ? '▼' : '' ) ) . esc_html( number_format_i18n( abs( $d ), 1 ) ) . ')</small></span>';
		}
		if ( 'ctr' === $kind ) {
			$d   = ( $b - $a ) * 100;
			$cls = abs( $d ) < 0.1 ? '' : ( $d > 0 ? 'ssai-up' : 'ssai-down' );
			return '<span class="' . $cls . '">' . esc_html( number_format_i18n( $b * 100, 1 ) ) . '٪ <small>(' . esc_html( sprintf( '%+.1f', $d ) ) . ')</small></span>';
		}
		$p   = self::pct( $a, $b );
		$cls = null === $p || abs( $p ) < 5 ? '' : ( $p > 0 ? 'ssai-up' : 'ssai-down' );
		return '<span class="' . $cls . '">' . esc_html( number_format_i18n( $b ) ) . ' <small>(' . esc_html( null === $p ? ( $b ? 'جدید' : '۰' ) : sprintf( '%+.0f٪', $p ) ) . ')</small></span>';
	}

	public static function page() {
		if ( ! current_user_can( 'ssai_reports' ) ) {
			return;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore
		}
		$src    = SSAI_GSC::connected() ? 'api' : ( SSAI_GSC_Import::has_any() ? 'import' : '' );
		$rep    = $src ? self::report() : array( 'rows' => array(), 'summary' => array(), 'queued' => 0 );
		$fields = SSAI_Applier::fields();
		?>
		<div class="wrap ssai ssai-report" dir="rtl">
			<h1>اثر تغییرات</h1>
			<hr class="wp-header-end">
			<section class="ssai-card">
				<p class="description">برای هر تغییری که تأیید کرده‌اید، کلیک، نمایش، CTR و جایگاه همان صفحه در <?php echo esc_html( number_format_i18n( self::WINDOW ) ); ?> روز قبل از تغییر با همان تعداد روز بعد از آن مقایسه می‌شود (۳ روز اول بعد از تغییر حساب نمی‌شود تا گوگل صفحه را دوباره بخزد). تغییرهای تازه‌تر با روزهای موجود سنجیده می‌شوند و کامل نشده‌اند. فصل، آپدیت‌های گوگل و رقبا هم روی عددها اثر دارند؛ نتیجه‌ای را جدی بگیرید که در چند صفحه تکرار شده باشد.</p>
				<?php if ( ! $src ) : ?>
					<div class="notice notice-warning inline"><p>سرچ کنسول وصل نیست و خروجی آن هم وارد نشده است. از منوی «سرچ کنسول» وصل کنید یا خروجی هر صفحه را وارد کنید.</p></div>
				<?php elseif ( 'import' === $src ) : ?>
					<p class="description">منبع: خروجی‌های واردشده سرچ کنسول (فقط صفحه‌هایی که خروجی جداگانه با نمودار روزانه دارند).</p>
				<?php endif; ?>
			</section>
			<?php if ( $rep['summary'] ) : ?>
				<section class="ssai-card">
					<h2>خلاصه بر اساس نوع تغییر</h2>
					<p class="description">میانه تغییرها (تغییرهایی با دست‌کم ۱۴ روز داده). این خلاصه به هوش مصنوعی هم داده می‌شود تا پیشنهادهایی را ترجیح دهد که در همین سایت جواب داده‌اند.</p>
					<table class="widefat striped">
						<thead><tr><th>نوع تغییر</th><th>تعداد</th><th>کلیک بیشتر شد</th><th>میانه تغییر کلیک</th><th>میانه تغییر CTR</th><th>میانه تغییر جایگاه</th></tr></thead>
						<tbody>
						<?php foreach ( $rep['summary'] as $f => $s ) : ?>
							<tr>
								<td><?php echo esc_html( isset( $fields[ $f ] ) ? $fields[ $f ] : $f ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $s['n'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $s['up'] ) . ' از ' . number_format_i18n( $s['n'] ) ); ?></td>
								<td class="<?php echo null === $s['clicks'] ? '' : ( $s['clicks'] >= 0 ? 'ssai-up' : 'ssai-down' ); ?>"><?php echo null === $s['clicks'] ? '—' : esc_html( sprintf( '%+.0f٪', $s['clicks'] ) ); ?></td>
								<td><?php echo null === $s['ctr'] ? '—' : esc_html( sprintf( '%+.1f', $s['ctr'] ) ); ?></td>
								<td><?php echo null === $s['pos'] ? '—' : esc_html( ( $s['pos'] > 0 ? '▲ ' : ( $s['pos'] < 0 ? '▼ ' : '' ) ) . number_format_i18n( abs( $s['pos'] ), 1 ) ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</section>
			<?php endif; ?>
			<section class="ssai-card">
				<h2>همه تغییرهای تأییدشده</h2>
				<?php if ( ! $rep['rows'] ) : ?>
					<p>هنوز تغییری تأیید نشده است (یا همه برگردانده شده‌اند).</p>
				<?php else : ?>
					<?php if ( $rep['queued'] ) : ?>
						<div class="notice notice-info inline"><p><?php echo esc_html( sprintf( 'برای سرعت، %s تغییر دیگر در این نوبت سنجیده نشد؛ صفحه را دوباره باز کنید.', number_format_i18n( $rep['queued'] ) ) ); ?></p></div>
					<?php endif; ?>
					<table class="widefat striped">
						<thead><tr><th>تاریخ</th><th>صفحه</th><th>تغییر</th><th>روزهای سنجش</th><th>کلیک قبل ← بعد</th><th>نمایش</th><th>CTR</th><th>جایگاه</th></tr></thead>
						<tbody>
						<?php foreach ( $rep['rows'] as $r ) : ?>
							<?php $m = $r['m']; ?>
							<tr>
								<td><?php echo esc_html( SSAI_Persian::date( 'Y/m/d', $r['time'] ) ); ?></td>
								<td><a href="<?php echo esc_url( SSAI_Report::url( $r['post'] ) ); ?>"><?php echo esc_html( get_the_title( $r['post'] ) ); ?></a></td>
								<td title="<?php echo esc_attr( mb_substr( wp_strip_all_tags( $r['new'] ), 0, 200 ) ); ?>"><?php echo esc_html( isset( $fields[ $r['field'] ] ) ? $fields[ $r['field'] ] : $r['field'] ); ?></td>
								<?php if ( $r['nodata'] ) : ?>
									<td colspan="5" class="description">داده سرچ کنسول برای این صفحه نیست</td>
								<?php elseif ( ! $m['before'] && ! empty( $m['nodata'] ) ) : ?>
									<td colspan="5" class="description">داده سرچ کنسول برای بعد از این تغییر نیست (خروجی واردشده قدیمی‌تر از تغییر است؛ خروجی تازه وارد کنید یا سرچ کنسول را وصل کنید)</td>
								<?php elseif ( ! $m['before'] ) : ?>
									<td colspan="5" class="description"><?php echo esc_html( sprintf( 'هنوز زود است (%s روز داده؛ دست‌کم ۷ روز لازم است)', number_format_i18n( $m['days'] ) ) ); ?></td>
								<?php else : ?>
									<td><?php echo esc_html( number_format_i18n( $m['days'] ) ) . ( $m['done'] ? '' : ' <small class="description">(ناقص)</small>' ); // phpcs:ignore ?></td>
									<td><?php echo esc_html( number_format_i18n( $m['before']['clicks'] ) ) . ' ← ' . self::delta( $m['before']['clicks'], $m['after']['clicks'], 'n' ); // phpcs:ignore ?></td>
									<td><?php echo self::delta( $m['before']['impr'], $m['after']['impr'], 'n' ); // phpcs:ignore ?></td>
									<td><?php echo self::delta( $m['before']['ctr'], $m['after']['ctr'], 'ctr' ); // phpcs:ignore ?></td>
									<td><?php echo self::delta( $m['before']['pos'], $m['after']['pos'], 'pos' ); // phpcs:ignore ?></td>
								<?php endif; ?>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</section>
		</div>
		<?php
	}
}
