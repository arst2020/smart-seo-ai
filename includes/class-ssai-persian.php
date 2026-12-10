<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persian language tools: Arabic letters and half-space (ZWNJ) fixes, a light stemmer for keyword
 * matching ("کتاب"، "کتاب‌ها"، "کتابهای" match), a Persian readability score and Jalali dates.
 */
class SSAI_Persian {

	const ZWNJ = "\xE2\x80\x8C";
	const OPT  = 'ssai_persian';

	public static function init() {
		add_filter( 'wp_date', array( __CLASS__, 'filter_wp_date' ), 10, 4 );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'new_slug' ), 10, 2 );
		add_action( 'wp_ajax_ssai_fa_fix', array( __CLASS__, 'ajax_fix' ) );
	}

	public static function settings() {
		$o = get_option( self::OPT );
		return wp_parse_args( is_array( $o ) ? $o : array(), array( 'jalali' => 1, 'slug' => 1, 'checks' => 1 ) );
	}

	/* ------------------------------------------------------------ Text */

	/** True when most letters of the text are Persian/Arabic script. */
	public static function is_persian( $text ) {
		$text = (string) $text;
		$fa   = preg_match_all( '/[\x{0600}-\x{06FF}]/u', $text );
		$lat  = preg_match_all( '/[A-Za-z]/', $text );
		return $fa > 20 && $fa > $lat;
	}

	/** Arabic letters and digits written instead of Persian ones (ي ك ى ٤ ٥ ٦). */
	public static function arabic_count( $text ) {
		return (int) preg_match_all( '/[يكى٤٥٦]/u', (string) $text );
	}

	/**
	 * Places where a half-space is missing: "می شود" / "نمی شود", "کتاب ها", "بزرگ تر" ...
	 *
	 * @return array list of examples (up to 8) and the total count.
	 */
	public static function zwnj_issues( $text ) {
		$text = str_replace( array( 'ي', 'ك', 'ى' ), array( 'ی', 'ک', 'ی' ), (string) $text );
		$pat  = self::zwnj_patterns();
		$n    = 0;
		$ex   = array();
		foreach ( $pat as $p ) {
			if ( preg_match_all( $p[0], $text, $m ) ) {
				$n += count( $m[0] );
				foreach ( $m[0] as $hit ) {
					if ( count( $ex ) < 8 && ! in_array( trim( $hit ), $ex, true ) ) {
						$ex[] = trim( $hit );
					}
				}
			}
		}
		return array( 'count' => $n, 'examples' => $ex );
	}

	private static function zwnj_patterns() {
		$z = self::ZWNJ;
		$w = '[\x{0600}-\x{06FF}]';
		return array(
			// Verb prefixes: "می شود" -> "می‌شود" (not "می" alone at the end of a phrase).
			array( '/(?<![\x{0600}-\x{06FF}])(ن?می) (?=' . $w . '{2,})/u', '$1' . $z ),
			// Plural / comparative / superlative suffixes written with a space.
			array( '/(' . $w . '{2,}) (ها|های|هایی|هایم|هایت|هایش|هایمان|هایتان|هایشان|تر|ترین)(?![\x{0600}-\x{06FF}])/u', '$1' . $z . '$2' ),
			// Ezafe / pronoun after silent he: "خانه ی" -> "خانه‌ی", "نامه ام" -> "نامه‌ام".
			array( '/(' . $w . 'ه) (ی|ای|ام|ات|اش)(?![\x{0600}-\x{06FF}])/u', '$1' . $z . '$2' ),
		);
	}

	/** Fixed text: Persian letters and digits, missing half-spaces, double spaces, Persian comma/question mark. */
	public static function fix_text( $text ) {
		$t = str_replace( array( 'ي', 'ك', 'ى', '٤', '٥', '٦' ), array( 'ی', 'ک', 'ی', '۴', '۵', '۶' ), (string) $text );
		foreach ( self::zwnj_patterns() as $p ) {
			$t = preg_replace( $p[0], $p[1], $t );
		}
		$z = self::ZWNJ;
		$t = preg_replace( '/' . $z . '{2,}/u', $z, $t );
		$t = preg_replace( '/ ' . $z . '|' . $z . ' /u', $z, $t );
		// Latin comma / question mark between Persian words.
		$t = preg_replace( '/(?<=[\x{0600}-\x{06FF}]),(?=\s*[\x{0600}-\x{06FF}])/u', '،', $t );
		$t = preg_replace( '/(?<=[\x{0600}-\x{06FF}])\s?\?/u', '؟', $t );
		$t = preg_replace( '/([^\S\r\n])[^\S\r\n]+/u', '$1', $t );
		return $t;
	}

	/** Same as fix_text() but only inside text nodes of HTML (tags, attributes and block comments untouched). */
	public static function fix_html( $html ) {
		$parts = preg_split( '/(<!--.*?-->|<[^>]+>)/s', (string) $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( $parts as $i => $p ) {
			if ( '' !== $p && '<' !== $p[0] ) {
				$parts[ $i ] = self::fix_text( $p );
			}
		}
		return implode( '', $parts );
	}

	/** Comparison form: SSAI_Content::norm + no diacritics, tatweel or Persian/Arabic digits. */
	public static function norm( $s ) {
		$s = SSAI_Content::norm( $s );
		$s = preg_replace( '/[\x{064B}-\x{0652}\x{0670}\x{0640}]/u', '', $s );
		return strtr( $s, array( '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ؤ' => 'و' ) );
	}

	/** Light stem of one (already normalised) word. */
	public static function stem( $w ) {
		$w = (string) $w;
		if ( ! preg_match( '/[\x{0600}-\x{06FF}]/u', $w ) ) {
			return $w;
		}
		$len = mb_strlen( $w );
		foreach ( array( 'هایی', 'هایم', 'هایت', 'هایش', 'ترین', 'های', 'ها' ) as $suf ) {
			$l = mb_strlen( $suf );
			if ( $len - $l >= 2 && mb_substr( $w, -$l ) === $suf ) {
				return mb_substr( $w, 0, $len - $l );
			}
		}
		foreach ( array( 'ات', 'ای', 'ی' ) as $suf ) {
			$l = mb_strlen( $suf );
			if ( $len - $l >= 3 && mb_substr( $w, -$l ) === $suf ) {
				return mb_substr( $w, 0, $len - $l );
			}
		}
		return $w;
	}

	/** Words (normalised; half-space becomes a word break first so "کتاب‌ها" = "کتاب ها"). */
	private static function tokens( $text ) {
		$t = self::norm( $text );
		// "کتاب ها" (ZWNJ already turned into a space): join a detached suffix to its word.
		$t = preg_replace( '/(?<=[\x{0600}-\x{06FF}]) (ها|های|هایی|ترین|تر)(?![\x{0600}-\x{06FF}])/u', '$1', $t );
		$t = preg_replace( '/(?<![\x{0600}-\x{06FF}])(ن?می) (?=[\x{0600}-\x{06FF}])/u', '$1', $t );
		return SSAI_Content::words( $t );
	}

	private static function stems( $text ) {
		return array_map( array( __CLASS__, 'stem' ), self::tokens( $text ) );
	}

	/** How many times the keyword appears (exact or with Persian suffixes). */
	public static function count( $text, $kw ) {
		$k = self::stems( $kw );
		$n = count( $k );
		if ( ! $n ) {
			return 0;
		}
		$t     = self::stems( $text );
		$count = 0;
		for ( $i = 0, $max = count( $t ) - $n; $i <= $max; $i++ ) {
			if ( array_slice( $t, $i, $n ) === $k ) {
				$count++;
				$i += $n - 1;
			}
		}
		return $count;
	}

	public static function has( $text, $kw ) {
		return false !== mb_strpos( SSAI_Content::norm( $text ), SSAI_Content::norm( $kw ) ) || self::count( $text, $kw ) > 0;
	}

	/**
	 * Readability of Persian text: average words per sentence and letters per word.
	 * Score 0–100 (higher = easier). Calibrated so plain web text scores 60–80.
	 *
	 * @return array|null { score, sentence, word, long, label }
	 */
	public static function readability( $text ) {
		$text  = trim( (string) $text );
		$sents = preg_split( '/[.!؟?\n]+|(?<=[\x{0600}-\x{06FF}])[:؛]\s/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$sl    = array();
		$wl    = array();
		foreach ( $sents as $s ) {
			$w = SSAI_Content::words( str_replace( self::ZWNJ, '', $s ) );
			if ( count( $w ) < 2 ) {
				continue;
			}
			$sl[] = count( $w );
			foreach ( $w as $x ) {
				$wl[] = mb_strlen( $x );
			}
		}
		if ( count( $sl ) < 3 ) {
			return null;
		}
		$as    = array_sum( $sl ) / count( $sl );
		$aw    = array_sum( $wl ) / count( $wl );
		$long  = count( array_filter( $sl, function ( $n ) { return $n > 25; } ) ) / count( $sl ) * 100;
		$score = 100 - max( 0, $as - 12 ) * 2.4 - max( 0, $aw - 4.2 ) * 14 - $long * 0.3;
		$score = (int) round( max( 0, min( 100, $score ) ) );
		return array(
			'score'    => $score,
			'sentence' => round( $as, 1 ),
			'word'     => round( $aw, 1 ),
			'long'     => (int) round( $long ),
			'label'    => $score >= 70 ? 'آسان' : ( $score >= 50 ? 'متوسط' : 'دشوار' ),
		);
	}

	/* ------------------------------------------------------------ Jalali dates */

	/** @return int[] [ year, month, day ] */
	public static function to_jalali( $gy, $gm, $gd ) {
		$g_d_m = array( 0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334 );
		$gy2   = $gm > 2 ? $gy + 1 : $gy;
		$days  = 355666 + 365 * $gy + (int) floor( ( $gy2 + 3 ) / 4 ) - (int) floor( ( $gy2 + 99 ) / 100 ) + (int) floor( ( $gy2 + 399 ) / 400 ) + $gd + $g_d_m[ $gm - 1 ];
		$jy    = -1595 + 33 * (int) floor( $days / 12053 );
		$days %= 12053;
		$jy   += 4 * (int) floor( $days / 1461 );
		$days %= 1461;
		if ( $days > 365 ) {
			$jy  += (int) floor( ( $days - 1 ) / 365 );
			$days = ( $days - 1 ) % 365;
		}
		if ( $days < 186 ) {
			$jm = 1 + (int) floor( $days / 31 );
			$jd = 1 + $days % 31;
		} else {
			$jm = 7 + (int) floor( ( $days - 186 ) / 30 );
			$jd = 1 + ( $days - 186 ) % 30;
		}
		return array( $jy, $jm, $jd );
	}

	/** Jalali date → Unix time (00:00 UTC of that Gregorian day). */
	public static function to_gregorian_ts( $jy, $jm, $jd ) {
		$nowruz = gmmktime( 0, 0, 0, 3, 21, $jy + 621 );
		foreach ( array( 19, 20, 21, 22 ) as $d ) {
			$t = gmmktime( 0, 0, 0, 3, $d, $jy + 621 );
			if ( array( (int) $jy, 1, 1 ) === self::to_jalali( $jy + 621, 3, $d ) ) {
				$nowruz = $t;
				break;
			}
		}
		$offset = $jm <= 6 ? ( $jm - 1 ) * 31 + $jd - 1 : 186 + ( $jm - 7 ) * 30 + $jd - 1;
		return $nowruz + $offset * DAY_IN_SECONDS;
	}

	public static function month_name( $m ) {
		$n = array( 1 => 'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند' );
		return isset( $n[ (int) $m ] ) ? $n[ (int) $m ] : '';
	}

	public static function digits( $s ) {
		return strtr( (string) $s, array( '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹' ) );
	}

	/**
	 * Jalali date in the site's time zone. Supports Y y m n d j F M l D H G i s A.
	 */
	public static function date( $format, $ts = null ) {
		$ts = null === $ts ? time() : (int) $ts;
		$tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		$dt = new DateTime( '@' . $ts );
		$dt->setTimezone( $tz );
		list( $y, $m, $d ) = self::to_jalali( (int) $dt->format( 'Y' ), (int) $dt->format( 'n' ), (int) $dt->format( 'j' ) );
		$months = array( 1 => 'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند' );
		$days   = array( 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه', 'شنبه' );
		$map    = array(
			'Y' => (string) $y,
			'y' => substr( (string) $y, -2 ),
			'm' => sprintf( '%02d', $m ),
			'n' => (string) $m,
			'd' => sprintf( '%02d', $d ),
			'j' => (string) $d,
			'F' => $months[ $m ],
			'M' => $months[ $m ],
			'l' => $days[ (int) $dt->format( 'w' ) ],
			'D' => $days[ (int) $dt->format( 'w' ) ],
			'H' => $dt->format( 'H' ),
			'G' => $dt->format( 'G' ),
			'i' => $dt->format( 'i' ),
			's' => $dt->format( 's' ),
			'A' => (int) $dt->format( 'G' ) < 12 ? 'ق.ظ' : 'ب.ظ',
		);
		$out = '';
		$len = strlen( $format );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $format[ $i ];
			if ( '\\' === $c && $i + 1 < $len ) {
				$out .= $format[ ++$i ];
			} else {
				$out .= isset( $map[ $c ] ) ? $map[ $c ] : $c;
			}
		}
		return self::fa_locale() ? self::digits( $out ) : $out;
	}

	/** Date for reports and messages outside the plugin screens: Jalali when that setting is on. */
	public static function display_date( $format, $ts = null ) {
		return self::settings()['jalali'] ? self::date( $format, $ts ) : wp_date( $format, $ts );
	}

	private static function fa_locale() {
		return 0 === strpos( function_exists( 'get_user_locale' ) ? get_user_locale() : 'fa_IR', 'fa' );
	}

	/**
	 * On the plugin's own screens, show display dates (formats with "/" or a month name) in Jalali.
	 * Machine formats (Y-m-d, c …) and the front end are not touched.
	 */
	public static function filter_wp_date( $date, $format, $ts, $tz ) {
		if ( ! is_admin() || ! class_exists( 'SSAI_UI' ) || ! SSAI_UI::ours() || ! self::settings()['jalali'] ) {
			return $date;
		}
		if ( false === strpos( $format, '/' ) && 'j F Y' !== $format ) {
			return $date;
		}
		return self::date( $format, $ts );
	}

	/**
	 * Persian letters (ی، ک) in the slug of posts that do not have a slug yet. Published URLs are
	 * never changed here (that would break links).
	 */
	public static function new_slug( $data, $postarr ) {
		if ( empty( $data['post_name'] ) || ! self::settings()['slug'] ) {
			return $data;
		}
		if ( ! empty( $postarr['ID'] ) && '' !== (string) get_post_field( 'post_name', (int) $postarr['ID'] ) ) {
			return $data;
		}
		$dec = rawurldecode( $data['post_name'] );
		$fix = str_replace( array( 'ي', 'ك', 'ى' ), array( 'ی', 'ک', 'ی' ), $dec );
		if ( $fix !== $dec ) {
			$data['post_name'] = sanitize_title( $fix );
		}
		return $data;
	}

	/* ------------------------------------------------------------ Fix tool (report page) */

	/** Proposed fixes for one post: field => [ old, new ]. */
	public static function proposals( $post_id ) {
		$d   = SSAI_Content::data( $post_id );
		$out = array();
		if ( ! $d ) {
			return $out;
		}
		$fields = array(
			'title'            => $d['title'],
			'meta_description' => $d['meta_description'],
			'focus_keyword'    => implode( '، ', $d['keywords'] ),
		);
		$raw = SSAI_Content::get_seo_title_raw( $post_id );
		if ( '' !== $raw ) {
			$fields['seo_title'] = $raw;
		}
		foreach ( $fields as $f => $v ) {
			$n = self::fix_text( $v );
			if ( '' !== trim( $v ) && $n !== $v ) {
				$out[ $f ] = array( $v, $n );
			}
		}
		if ( '' === $d['builder'] ) {
			$html = (string) get_post_field( 'post_content', $post_id );
			$n    = self::fix_html( $html );
			if ( $n !== $html ) {
				$out['content'] = array( $html, $n );
			}
		}
		return $out;
	}

	public static function ajax_fix() {
		check_ajax_referer( 'ssai', 'nonce' );
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		if ( ! $post_id || ! SSAI_Applier::can( $post_id ) ) {
			wp_send_json_error( array( 'message' => 'دسترسی ندارید.' ), 403 );
		}
		$want = isset( $_POST['fields'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['fields'] ) ) : array();
		$done = array();
		foreach ( self::proposals( $post_id ) as $f => $p ) {
			if ( ! in_array( $f, $want, true ) ) {
				continue;
			}
			$r = SSAI_Applier::apply( $post_id, $f, $p[1] );
			if ( is_wp_error( $r ) ) {
				wp_send_json_error( array( 'message' => $r->get_error_message() ) );
			}
			$done[] = $f;
		}
		SSAI_Applier::purge_cache( $post_id );
		wp_send_json_success( array( 'done' => $done ) );
	}

	/** Card on the page report: what would change, applied only after the admin ticks and confirms. */
	public static function render_card( $post_id ) {
		$p = self::proposals( $post_id );
		if ( ! $p ) {
			return;
		}
		$labels = SSAI_Applier::fields();
		echo '<section class="ssai-card" id="ssai-fa"><h2>اصلاح نگارش فارسی</h2>';
		echo '<p class="description">حروف عربی (ي، ك)، نیم‌فاصله‌های جاافتاده («می شود»، «کتاب ها»)، فاصله‌های تکراری و ویرگول/علامت سؤال لاتین. هر تغییر در تاریخچه ثبت می‌شود و قابل برگشت است.</p><form id="ssai-fa-form"><table class="widefat striped"><tbody>';
		foreach ( $p as $f => $v ) {
			$old = 'content' === $f ? wp_trim_words( wp_strip_all_tags( $v[0] ), 30, '…' ) : $v[0];
			$new = 'content' === $f ? self::issue_summary( $v[0] ) : $v[1];
			echo '<tr><td style="width:24px"><input type="checkbox" name="fields[]" value="' . esc_attr( $f ) . '" checked></td><th>' . esc_html( isset( $labels[ $f ] ) ? $labels[ $f ] : $f ) . '</th><td><div class="description">' . esc_html( $old ) . '</div><div>' . esc_html( $new ) . '</div></td></tr>';
		}
		echo '</tbody></table><p><button type="button" class="button button-primary" id="ssai-fa-apply" data-post="' . esc_attr( $post_id ) . '">اعمال موارد انتخاب‌شده</button> <span id="ssai-fa-out" role="status"></span></p></form></section>';
		?>
		<script>
		document.getElementById('ssai-fa-apply').addEventListener('click', function () {
			var b = this, out = document.getElementById('ssai-fa-out'), fd = new FormData(document.getElementById('ssai-fa-form'));
			if (!fd.getAll('fields[]').length) { out.textContent = 'موردی انتخاب نشده.'; return; }
			if (!window.confirm('موارد انتخاب‌شده اصلاح و ذخیره می‌شوند (در تاریخچه قابل برگشت است). ادامه؟')) return;
			fd.append('action', 'ssai_fa_fix'); fd.append('nonce', (window.SSAI || {}).nonce || ''); fd.append('post_id', b.getAttribute('data-post'));
			b.disabled = true; out.textContent = 'در حال اعمال…';
			fetch((window.SSAI || {}).ajax || ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); })
				.then(function (j) { if (!j.success) throw new Error(j.data && j.data.message || 'خطا'); out.textContent = '✓ اعمال شد؛ در حال بارگذاری…'; location.reload(); })
				.catch(function (e) { out.textContent = '✗ ' + e.message; b.disabled = false; });
		});
		</script>
		<?php
	}

	/** "3 Arabic letters, 12 missing half-spaces (می شود، کتاب ها …)". */
	public static function issue_summary( $text ) {
		$text = wp_strip_all_tags( (string) $text );
		$a    = self::arabic_count( $text );
		$z    = self::zwnj_issues( $text );
		$out  = array();
		if ( $a ) {
			$out[] = number_format_i18n( $a ) . ' حرف یا عدد عربی';
		}
		if ( $z['count'] ) {
			$out[] = number_format_i18n( $z['count'] ) . ' نیم‌فاصله جاافتاده (' . implode( '، ', array_slice( $z['examples'], 0, 4 ) ) . ')';
		}
		return $out ? implode( '، ', $out ) : 'فاصله‌ها و علامت‌گذاری';
	}
}
