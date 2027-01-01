<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "More settings" screen (Persian tools, WooCommerce, weekly report, AI usage, brand / white-label),
 * the white-label filters and the printable client report.
 */
class SSAI_More {

	const SLUG = 'smart-seo-ai-more';
	const WL   = 'ssai_whitelabel';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 55 );
		add_action( 'admin_menu', array( __CLASS__, 'rename_menu' ), 999 );
		add_action( 'admin_post_ssai_more', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_ssai_weekly_test', array( __CLASS__, 'weekly_test' ) );
		add_action( 'admin_post_ssai_client_report', array( __CLASS__, 'client_report' ) );
		add_filter( 'all_plugins', array( __CLASS__, 'plugin_row' ) );
	}

	public static function menu() {
		add_submenu_page( 'smart-seo-ai', 'تنظیمات بیشتر', 'تنظیمات بیشتر', 'ssai_settings', self::SLUG, array( __CLASS__, 'page' ) );
	}

	/* ------------------------------------------------------------ White label */

	public static function wl() {
		$o = get_option( self::WL );
		return wp_parse_args( is_array( $o ) ? $o : array(), array( 'on' => 0, 'name' => '', 'author' => '', 'logo' => '', 'color' => '#2271b1', 'agency' => '', 'agency_url' => '' ) );
	}

	/** Plugin name shown in the admin. */
	public static function brand() {
		$w = self::wl();
		return $w['on'] && '' !== trim( $w['name'] ) ? trim( $w['name'] ) : 'Smart SEO AI';
	}

	public static function rename_menu() {
		global $menu;
		$w = self::wl();
		if ( ! $w['on'] || '' === trim( $w['name'] ) || ! is_array( $menu ) ) {
			return;
		}
		foreach ( $menu as $i => $m ) {
			if ( isset( $m[2] ) && 'smart-seo-ai' === $m[2] ) {
				$menu[ $i ][0] = esc_html( $w['name'] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			}
		}
	}

	public static function plugin_row( $plugins ) {
		$w  = self::wl();
		$bn = plugin_basename( SSAI_FILE );
		if ( ! $w['on'] || ! isset( $plugins[ $bn ] ) ) {
			return $plugins;
		}
		if ( '' !== trim( $w['name'] ) ) {
			$plugins[ $bn ]['Name']        = $w['name'];
			$plugins[ $bn ]['Title']       = $w['name'];
			$plugins[ $bn ]['Description'] = 'افزونه سئو با هوش مصنوعی.';
		}
		if ( '' !== trim( $w['author'] ) ) {
			$plugins[ $bn ]['Author']     = $w['author'];
			$plugins[ $bn ]['AuthorName'] = $w['author'];
			$plugins[ $bn ]['AuthorURI']  = $w['agency_url'];
		}
		return $plugins;
	}

	/* ------------------------------------------------------------ Save */

	private static function tabs() {
		return array(
			'persian' => 'فارسی',
			'woo'     => 'ووکامرس',
			'weekly'  => 'گزارش هفتگی',
			'ai'      => 'مصرف و دستورهای هوش مصنوعی',
			'brand'   => 'برند و گزارش مشتری',
			'modules' => 'بخش‌های اختیاری',
		);
	}

	public static function save() {
		check_admin_referer( 'ssai_more' );
		if ( ! current_user_can( 'ssai_settings' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'persian';
		$in  = isset( $_POST['s'] ) && is_array( $_POST['s'] ) ? wp_unslash( $_POST['s'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$on  = function ( $k ) use ( $in ) {
			return empty( $in[ $k ] ) ? 0 : 1;
		};
		if ( 'persian' === $tab ) {
			update_option( SSAI_Persian::OPT, array( 'jalali' => $on( 'jalali' ), 'slug' => $on( 'slug' ), 'checks' => $on( 'checks' ) ), false );
		} elseif ( 'woo' === $tab ) {
			$oos = isset( $in['oos'] ) && in_array( $in['oos'], array( 'keep', 'noindex', 'redirect', 'gone' ), true ) ? $in['oos'] : 'keep';
			update_option( SSAI_Woo::OPT, array( 'variants' => $on( 'variants' ), 'oos' => $oos, 'oos_days' => max( 7, min( 730, absint( isset( $in['oos_days'] ) ? $in['oos_days'] : 60 ) ) ) ), false );
		} elseif ( 'weekly' === $tab ) {
			$old = SSAI_Weekly::settings();
			$tok = isset( $in['tg_token'] ) ? preg_replace( '/[^A-Za-z0-9:_\-]/', '', (string) $in['tg_token'] ) : '';
			update_option(
				SSAI_Weekly::OPT,
				array(
					'on'       => $on( 'on' ),
					'email'    => $on( 'email' ),
					'emails'   => isset( $in['emails'] ) ? sanitize_text_field( $in['emails'] ) : '',
					'ai'       => $on( 'ai' ),
					'tg'       => $on( 'tg' ),
					'tg_token' => '' === $tok ? ( empty( $in['tg_clear'] ) ? $old['tg_token'] : '' ) : $tok,
					'tg_chat'  => isset( $in['tg_chat'] ) ? preg_replace( '/[^0-9@A-Za-z_\-]/', '', (string) $in['tg_chat'] ) : '',
					'day'      => isset( $in['day'] ) ? min( 6, absint( $in['day'] ) ) : 6,
					'hour'     => isset( $in['hour'] ) ? min( 23, absint( $in['hour'] ) ) : 9,
				),
				false
			);
		} elseif ( 'ai' === $tab ) {
			$extra = array();
			foreach ( array_keys( SSAI_AI_Usage::tasks() ) as $t ) {
				$extra[ $t ] = isset( $in['extra'][ $t ] ) ? mb_substr( sanitize_textarea_field( $in['extra'][ $t ] ), 0, 2000 ) : '';
			}
			update_option( SSAI_AI_Usage::OPT, array( 'daily_max' => absint( isset( $in['daily_max'] ) ? $in['daily_max'] : 0 ), 'cache_hours' => min( 168, absint( isset( $in['cache_hours'] ) ? $in['cache_hours'] : 0 ) ), 'extra' => $extra ), false );
		} elseif ( 'modules' === $tab ) {
			$types = isset( $in['rev_types'] ) && is_array( $in['rev_types'] ) ? array_values( array_intersect( array_map( 'sanitize_key', $in['rev_types'] ), SSAI_Admin::post_types() ) ) : array();
			update_option(
				SSAI_Leads::OPT,
				array(
					'on'       => $on( 'leads_on' ),
					'tel'      => $on( 'leads_tel' ),
					'whatsapp' => $on( 'leads_whatsapp' ),
					'telegram' => $on( 'leads_telegram' ),
					'email'    => $on( 'leads_email' ),
					'forms'    => $on( 'leads_forms' ),
					'booking'  => isset( $in['leads_booking'] ) ? sanitize_textarea_field( $in['leads_booking'] ) : '',
					'form_css' => isset( $in['leads_form_css'] ) ? sanitize_text_field( $in['leads_form_css'] ) : '',
					'session'  => $on( 'leads_session' ),
				),
				false
			);
			$ga = SSAI_GA4::settings();
			if ( $on( 'ga_on' ) && ! $ga['on'] ) {
				delete_transient( 'ssai_gsc_token' ); // A new token that also carries the Analytics permission.
			}
			$ga['on'] = $on( 'ga_on' );
			update_option( SSAI_GA4::OPT, $ga, false );
			update_option( SSAI_Agents::OPT, array( 'on' => $on( 'agents_on' ) ), false );
			$fmt = isset( $in['img_format'] ) && in_array( $in['img_format'], array( 'webp', 'avif' ), true ) ? $in['img_format'] : '';
			$mw  = absint( isset( $in['img_max'] ) ? $in['img_max'] : 0 );
			update_option(
				SSAI_Images::OPT,
				array(
					'on'        => $on( 'img_on' ),
					'format'    => $fmt,
					'quality'   => max( 40, min( 95, absint( isset( $in['img_quality'] ) ? $in['img_quality'] : 82 ) ) ),
					'max_width' => $mw >= 800 ? min( 6000, $mw ) : 0,
				),
				false
			);
			delete_transient( 'ssai_images_lib' );
			update_option(
				SSAI_Review::OPT,
				array(
					'on'        => $on( 'rev_on' ),
					'types'     => $types,
					'page_type' => isset( $in['rev_page_type'] ) && 'MedicalWebPage' === $in['rev_page_type'] ? 'MedicalWebPage' : 'WebPage',
					'box'       => isset( $in['rev_box'] ) && in_array( $in['rev_box'], array( 'after', 'before', 'none' ), true ) ? $in['rev_box'] : 'after',
					'label'     => isset( $in['rev_label'] ) && '' !== trim( $in['rev_label'] ) ? sanitize_text_field( $in['rev_label'] ) : 'بازبینی علمی',
					'months'    => max( 1, min( 60, absint( isset( $in['rev_months'] ) ? $in['rev_months'] : 12 ) ) ),
				),
				false
			);
		} elseif ( 'brand' === $tab ) {
			$color = isset( $in['color'] ) ? sanitize_hex_color( $in['color'] ) : '';
			update_option(
				self::WL,
				array(
					'on'         => $on( 'on' ),
					'name'       => isset( $in['name'] ) ? sanitize_text_field( $in['name'] ) : '',
					'author'     => isset( $in['author'] ) ? sanitize_text_field( $in['author'] ) : '',
					'logo'       => isset( $in['logo'] ) ? esc_url_raw( $in['logo'] ) : '',
					'color'      => $color ? $color : '#2271b1',
					'agency'     => isset( $in['agency'] ) ? sanitize_text_field( $in['agency'] ) : '',
					'agency_url' => isset( $in['agency_url'] ) ? esc_url_raw( $in['agency_url'] ) : '',
				),
				false
			);
		}
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'tab' => $tab, 'saved' => 1 ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function weekly_test() {
		check_admin_referer( 'ssai_weekly_test' );
		if ( ! current_user_can( 'ssai_settings' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		$r   = SSAI_Weekly::send( true );
		$msg = is_wp_error( $r ) ? '✗ ' . $r->get_error_message() : '✓ گزارش ارسال شد.';
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'weekly', 'msg' => rawurlencode( $msg ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/* ------------------------------------------------------------ Screen */

	private static function cb( $name, $checked, $label ) {
		return '<label><input type="checkbox" name="s[' . esc_attr( $name ) . ']" value="1" ' . checked( $checked, true, false ) . '> ' . esc_html( $label ) . '</label>';
	}

	public static function page() {
		if ( ! current_user_can( 'ssai_settings' ) ) {
			return;
		}
		$tabs = self::tabs();
		$tab  = isset( $_GET['tab'] ) && isset( $tabs[ $_GET['tab'] ] ) ? sanitize_key( $_GET['tab'] ) : 'persian'; // phpcs:ignore WordPress.Security.NonceVerification
		$msg  = isset( $_GET['msg'] ) ? sanitize_text_field( wp_unslash( $_GET['msg'] ) ) : ( isset( $_GET['saved'] ) ? 'ذخیره شد.' : '' ); // phpcs:ignore WordPress.Security.NonceVerification
		?>
		<div class="wrap ssai" dir="rtl">
			<h1>تنظیمات بیشتر</h1>
			<hr class="wp-header-end">
			<?php if ( '' !== $msg ) : ?><div class="notice notice-info is-dismissible"><p><?php echo esc_html( $msg ); ?></p></div><?php endif; ?>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $k => $label ) : ?>
					<a class="nav-tab <?php echo $k === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( array( 'page' => self::SLUG, 'tab' => $k ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ssai_more">
				<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>">
				<?php wp_nonce_field( 'ssai_more' ); ?>
				<table class="form-table" role="presentation">
				<?php call_user_func( array( __CLASS__, 'tab_' . $tab ) ); ?>
				</table>
				<?php submit_button( 'ذخیره' ); ?>
			</form>
			<?php if ( 'weekly' === $tab ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="ssai_weekly_test">
					<?php wp_nonce_field( 'ssai_weekly_test' ); ?>
					<p><button class="button">ارسال آزمایشی همین حالا</button> <span class="description">با تنظیمات ذخیره‌شده (حتی اگر گزارش خاموش باشد).</span></p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function tab_persian() {
		$s = SSAI_Persian::settings();
		echo '<tr><th>تاریخ شمسی</th><td>' . self::cb( 'jalali', (bool) $s['jalali'], 'تاریخ‌های صفحه‌های افزونه به شمسی نمایش داده شوند' ) . '</td></tr>'; // phpcs:ignore
		echo '<tr><th>نامک (URL) فارسی</th><td>' . self::cb( 'slug', (bool) $s['slug'], 'در نامک نوشته‌های جدید «ي» و «ك» عربی به «ی» و «ک» فارسی تبدیل شود' ) . '<p class="description">آدرس صفحه‌های منتشرشده هرگز تغییر نمی‌کند.</p></td></tr>'; // phpcs:ignore
		echo '<tr><th>بررسی نگارش</th><td>' . self::cb( 'checks', (bool) $s['checks'], 'بررسی حروف عربی، نیم‌فاصله و خوانایی متن فارسی در امتیاز سئو' ) . '<p class="description">تطبیق کلمه کلیدی با پسوندهای فارسی («کتاب‌ها»، «کتابهای») همیشه فعال است. اصلاح خودکار در «گزارش سئوی صفحه» › «اصلاح نگارش فارسی».</p></td></tr>'; // phpcs:ignore
	}

	private static function tab_woo() {
		$s = SSAI_Woo::settings();
		if ( ! class_exists( 'WooCommerce' ) ) {
			echo '<tr><td colspan="2"><div class="notice notice-info inline"><p>ووکامرس روی این سایت فعال نیست؛ این تنظیمات وقتی ووکامرس فعال شود اثر دارد.</p></div></td></tr>';
		}
		echo '<tr><th>محصولات متغیر</th><td>' . self::cb( 'variants', (bool) $s['variants'], 'Schema به شکل ProductGroup با hasVariant (هر متغیر با قیمت، موجودی، رنگ و سایز خودش)' ) . '<p class="description">برای محصولات بیشتر از ۵۰ متغیر همان AggregateOffer می‌ماند. Product.category، تاریخ شروع و پایان حراج و قیمت خط‌خورده همیشه اضافه می‌شوند.</p></td></tr>'; // phpcs:ignore
		$opts = array(
			'keep'     => 'در ایندکس بماند (Schema: ناموجود) — پیشنهادی برای ناموجودی موقت',
			'noindex'  => 'noindex شود (از نقشه سایت هم حذف می‌شود)',
			'redirect' => 'ریدایرکت ۳۰۱ به دسته اصلی محصول',
			'gone'     => 'کد ۴۱۰ (محصول برای همیشه حذف شده)',
		);
		echo '<tr><th>محصول ناموجود</th><td>';
		foreach ( $opts as $k => $l ) {
			echo '<label style="display:block"><input type="radio" name="s[oos]" value="' . esc_attr( $k ) . '" ' . checked( $s['oos'], $k, false ) . '> ' . esc_html( $l ) . '</label>';
		}
		echo '<p>بعد از <input type="number" name="s[oos_days]" min="7" max="730" value="' . esc_attr( $s['oos_days'] ) . '" class="small-text"> روز ناموجود بودن. <span class="description">مدیران سایت همچنان صفحه را می‌بینند. شمارش برای محصولاتی که از قبل ناموجود بودند از امروز شروع می‌شود.</span></p></td></tr>';
	}

	private static function tab_weekly() {
		$s    = SSAI_Weekly::settings();
		$last = get_option( SSAI_Weekly::LAST );
		$days = array( 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه', 'شنبه' );
		echo '<tr><th>گزارش هفتگی</th><td>' . self::cb( 'on', (bool) $s['on'], 'هر هفته گزارش سئو فرستاده شود' ) . ' <select name="s[day]">'; // phpcs:ignore
		foreach ( $days as $i => $d ) {
			echo '<option value="' . (int) $i . '" ' . selected( (int) $s['day'], $i, false ) . '>' . esc_html( $d ) . '</option>';
		}
		echo '</select> ساعت <input type="number" name="s[hour]" min="0" max="23" value="' . esc_attr( $s['hour'] ) . '" class="small-text">';
		if ( is_array( $last ) && ! empty( $last['time'] ) ) {
			echo '<p class="description">' . esc_html( 'آخرین ارسال: ' . wp_date( 'Y/m/d H:i', $last['time'] ) . ( $last['errors'] ? ' — ' . implode( ' ', $last['errors'] ) : '' ) ) . '</p>';
		}
		echo '</td></tr>';
		echo '<tr><th>تحلیل هوش مصنوعی</th><td>' . self::cb( 'ai', (bool) $s['ai'], 'خلاصه «گزارش تحلیلی هوشمند» ۷ روز اخیر و ۳ کار مهم در گزارش بیاید' ) . '<p class="description">هر هفته یک درخواست به سرویس هوش مصنوعی فرستاده می‌شود.</p></td></tr>'; // phpcs:ignore
		echo '<tr><th>ایمیل</th><td>' . self::cb( 'email', (bool) $s['email'], 'ارسال با ایمیل' ) . '<br><input type="text" name="s[emails]" class="large-text" dir="ltr" value="' . esc_attr( $s['emails'] ) . '" placeholder="' . esc_attr( get_option( 'admin_email' ) ) . '"><p class="description">چند ایمیل را با ویرگول جدا کنید؛ خالی = ایمیل مدیر سایت.</p></td></tr>'; // phpcs:ignore
		echo '<tr><th>تلگرام</th><td>' . self::cb( 'tg', (bool) $s['tg'], 'ارسال به تلگرام' ) . '<p><input type="password" name="s[tg_token]" class="regular-text" dir="ltr" autocomplete="off" placeholder="' . ( '' !== $s['tg_token'] ? '•••••••• (ذخیره شده)' : 'توکن ربات از ‎@BotFather' ) . '"> ' . ( '' !== $s['tg_token'] ? self::cb( 'tg_clear', false, 'حذف توکن' ) : '' ) . '</p><p><input type="text" name="s[tg_chat]" class="regular-text" dir="ltr" value="' . esc_attr( $s['tg_chat'] ) . '" placeholder="Chat ID یا ‎@channel"></p><p class="description">یک ربات با ‎@BotFather بسازید، به آن پیام بدهید (یا در کانال مدیرش کنید) و شناسه چت را وارد کنید. اگر سرور سایت در ایران است، به api.telegram.org دسترسی ندارد.</p></td></tr>'; // phpcs:ignore
	}

	private static function tab_ai() {
		$s = SSAI_AI_Usage::settings();
		$t = SSAI_AI_Usage::totals( 30 );
		echo '<tr><th>مصرف ۳۰ روز اخیر</th><td>';
		if ( ! $t ) {
			echo '<p class="description">هنوز درخواستی ثبت نشده است.</p>';
		} else {
			echo '<table class="widefat striped" style="max-width:640px"><thead><tr><th>سرویس</th><th>درخواست</th><th>خطا</th><th>توکن ورودی</th><th>توکن خروجی</th></tr></thead><tbody>';
			foreach ( $t as $p => $r ) {
				echo '<tr><td>' . esc_html( $p ) . '</td><td>' . esc_html( number_format_i18n( $r[0] ) ) . '</td><td>' . esc_html( number_format_i18n( $r[1] ) ) . '</td><td>' . esc_html( number_format_i18n( $r[2] ) ) . '</td><td>' . esc_html( number_format_i18n( $r[3] ) ) . '</td></tr>';
			}
			echo '</tbody></table><p class="description">' . esc_html( 'امروز: ' . number_format_i18n( SSAI_AI_Usage::today() ) . ' درخواست.' ) . ' بعضی سرویس‌ها تعداد توکن را برنمی‌گردانند.</p>';
		}
		echo '</td></tr>';
		echo '<tr><th>سقف روزانه</th><td><input type="number" name="s[daily_max]" min="0" value="' . esc_attr( $s['daily_max'] ) . '" class="small-text"> درخواست در روز <span class="description">(۰ = بدون سقف؛ برای جلوگیری از هزینه سرویس‌های پولی)</span></td></tr>';
		echo '<tr><th>کش پاسخ‌ها</th><td><input type="number" name="s[cache_hours]" min="0" max="168" value="' . esc_attr( $s['cache_hours'] ) . '" class="small-text"> ساعت <p class="description">درخواست کاملاً یکسان در این مدت دوباره به سرویس فرستاده نمی‌شود و همان پاسخ قبلی برمی‌گردد (صرفه‌جویی در سهمیه). در این مدت «دوباره امتحان کن» هم همان پاسخ را می‌دهد. ۰ = خاموش.</p></td></tr>';
		echo '<tr><th>دستورهای خودتان</th><td><p class="description">این متن‌ها به دستورهای افزونه اضافه می‌شوند (جایگزین نمی‌شوند)؛ مثلاً «لحن رسمی»، «نام برند را در عنوان نیاور»، «برای مخاطب متخصص بنویس».</p>';
		foreach ( SSAI_AI_Usage::tasks() as $k => $label ) {
			$v = isset( $s['extra'][ $k ] ) ? $s['extra'][ $k ] : '';
			echo '<p><label><strong>' . esc_html( $label ) . '</strong><br><textarea name="s[extra][' . esc_attr( $k ) . ']" rows="2" class="large-text">' . esc_textarea( $v ) . '</textarea></label></p>';
		}
		echo '</td></tr>';
	}

	private static function tab_modules() {
		$l = SSAI_Leads::settings();
		$r = SSAI_Review::settings();
		echo '<tr><td colspan="2"><p class="description">این بخش‌ها پیش‌فرض خاموش‌اند؛ هر کدام را که برای این سایت لازم است روشن کنید. با خاموش کردن، داده‌های قبلی پاک نمی‌شود.</p></td></tr>';
		echo '<tr><th>تماس و نوبت</th><td>' . self::cb( 'leads_on', (bool) $l['on'], 'کلیک روی تلفن، واتس‌اپ، ایمیل، دکمه نوبت و فرم‌های ارسال‌شده شمرده شود (به تفکیک صفحه و منبع بازدید)' ); // phpcs:ignore
		echo '<p class="description">بدون کوکی و بدون ذخیره IP؛ مدیران و نویسندگان سایت شمرده نمی‌شوند. گزارش: Smart SEO AI › تماس و نوبت.</p>';
		echo '<p>' . self::cb( 'leads_tel', (bool) $l['tel'], 'تلفن (tel:)' ) . '&nbsp; ' . self::cb( 'leads_whatsapp', (bool) $l['whatsapp'], 'واتس‌اپ' ) . '&nbsp; ' . self::cb( 'leads_telegram', (bool) $l['telegram'], 'تلگرام' ) . '&nbsp; ' . self::cb( 'leads_email', (bool) $l['email'], 'ایمیل (mailto:)' ) . '&nbsp; ' . self::cb( 'leads_forms', (bool) $l['forms'], 'فرم‌های ارسال‌شده (Contact Form 7، المنتور، WPForms، Gravity Forms)' ) . '</p>'; // phpcs:ignore
		echo '<p><label>دکمه یا صفحه نوبت/رزرو (هر خط یکی: بخشی از آدرس لینک مثل <code dir="ltr">/nobat</code> یا انتخابگر CSS مثل <code dir="ltr">.booking-btn</code>)<br><textarea name="s[leads_booking]" rows="3" class="large-text" dir="ltr">' . esc_textarea( $l['booking'] ) . '</textarea></label></p>';
		echo '<p><label>فرم‌های دیگر (انتخابگر CSS؛ با ارسال شمرده می‌شوند، حتی اگر خطا بدهند) <input type="text" name="s[leads_form_css]" class="regular-text" dir="ltr" value="' . esc_attr( $l['form_css'] ) . '" placeholder="#my-form, .order-form"></label></p>';
		echo '<p>' . self::cb( 'leads_session', (bool) $l['session'], 'به خاطر سپردن منبع بازدید تا وقتی تب باز است (sessionStorage)' ) . '<br><span class="description">دقیق‌تر است (اگر بازدیدکننده از گوگل آمده و در صفحه دوم تماس گرفته، باز «گوگل» حساب می‌شود)، ولی در بعضی کشورها (مثل اتحادیه اروپا) ذخیره هر چیزی در مرورگر ممکن است رضایت کاربر لازم داشته باشد. اگر مطمئن نیستید خاموش بگذارید.</span></p></td></tr>'; // phpcs:ignore
		$g = SSAI_GA4::settings();
		echo '<tr><th>Google Analytics 4</th><td>' . self::cb( 'ga_on', (bool) $g['on'], 'بازدید، درگیری کاربر، رویدادهای کلیدی و درآمد هر صفحه از Analytics، کنار سرچ کنسول' ); // phpcs:ignore
		echo '<p class="description">از همان اتصال گوگلِ سرچ کنسول استفاده می‌کند (فقط خواندنی). حساب سرویس: ایمیلش را در Analytics با نقش Viewer اضافه کنید. ورود با گوگل: بعد از روشن کردن یک بار دیگر «اتصال به حساب گوگل» را بزنید. سرور واسط: نسخه ۱.۲.۰ لازم است و یک بار ورود دوباره. در Google Cloud «Google Analytics Data API» و «Google Analytics Admin API» را فعال کنید. گزارش: Smart SEO AI › Google Analytics 4.</p></td></tr>';
		echo '<tr><th>عامل‌های هوش مصنوعی (MCP)</th><td>' . self::cb( 'agents_on', SSAI_Agents::on(), 'عامل‌های هوش مصنوعی گزارش‌های سئو را بخوانند و تغییر پیشنهاد کنند' ); // phpcs:ignore
		echo '<p class="description">با Abilities API وردپرس (۶.۹ به بعد)' . ( SSAI_Agents::supported() ? '' : ' — <strong>این وردپرس آن را ندارد</strong>' ) . '. با افزونه رسمی «MCP Adapter» همین قابلیت‌ها ابزار MCP می‌شوند و Claude، ChatGPT و عامل‌های دیگر به آن وصل می‌شوند. خواندن: امتیاز و بررسی‌های هر صفحه، جستجوهای سرچ کنسول، صفحه‌های ضعیف، خلاصه سایت. نوشتن: فقط «پیشنهاد» عنوان سئو، توضیحات متا یا کلمه کلیدی — هیچ چیز خودکار عوض نمی‌شود و هر پیشنهاد در «پیشنهادهای عامل‌ها» منتظر تأیید شما می‌ماند. عامل با دسترسی همان کاربری کار می‌کند که با آن وصل شده.</p></td></tr>';
		$im = SSAI_Images::settings();
		echo '<tr><th>عکس‌ها</th><td>' . self::cb( 'img_on', (bool) $im['on'], 'بررسی عکس‌ها و بهینه کردن عکس‌های تازه' ); // phpcs:ignore
		echo '<p class="description">گزارش Smart SEO AI › عکس‌ها: عکس‌های سنگین، بدون WebP، بدون alt؛ در صفحه‌های منتشرشده عکس اول تنبل (LCP) و عکس بدون ابعاد (CLS)؛ افزونه‌های بهینه‌ساز فعال و باقی‌مانده‌های افزونه‌های حذف‌شده. عکس‌های قبلی دست نمی‌خورند؛ فشرده کردنشان کار افزونه‌ای مثل EWWW است.</p>';
		echo '<p><label>عکس‌های تازه JPEG/PNG <select name="s[img_format]"><option value="" ' . selected( $im['format'], '', false ) . '>همان قالب اصلی</option><option value="webp" ' . selected( $im['format'], 'webp', false ) . '>WebP' . ( SSAI_Images::supports( 'webp' ) ? '' : ' (سرور پشتیبانی نمی‌کند)' ) . '</option><option value="avif" ' . selected( $im['format'], 'avif', false ) . '>AVIF' . ( SSAI_Images::supports( 'avif' ) ? '' : ' (سرور پشتیبانی نمی‌کند)' ) . '</option></select></label>';
		echo ' &nbsp;<label>کیفیت <input type="number" name="s[img_quality]" min="40" max="95" value="' . esc_attr( $im['quality'] ) . '" class="small-text"></label>';
		echo ' &nbsp;<label>حداکثر عرض <input type="number" name="s[img_max]" min="0" max="6000" step="10" value="' . esc_attr( $im['max_width'] ) . '" class="small-text"> پیکسل (۰ = پیش‌فرض وردپرس ۲٬۵۶۰)</label></p>';
		echo '<p class="description">اندازه‌هایی که وردپرس از هر عکس تازه می‌سازد (بندانگشتی، متوسط، بزرگ) در این قالب ساخته می‌شوند و فایل اصلی همان می‌ماند. اگر افزونه بهینه‌ساز دیگری فعال باشد، این تبدیل خودکار کنار گذاشته می‌شود تا عکس دو بار تبدیل نشود. پیشنهاد: WebP، کیفیت ۸۲، حداکثر عرض ۱۹۲۰.</p></td></tr>';
		echo '<tr><th>بازبینی تخصصی (E-E-A-T)</th><td>' . self::cb( 'rev_on', (bool) $r['on'], 'برای صفحه‌ها «بازبینی‌شده توسط متخصص» و تاریخ بازبینی ثبت شود' ); // phpcs:ignore
		echo '<p class="description">برای سایت‌های پزشکی، حقوقی و مالی. نام بازبین، عنوان و مدرکش روی صفحه و در Schema (reviewedBy، lastReviewed) می‌آید. بازبین‌ها کاربران وردپرس‌اند: در پروفایلشان «عنوان تخصصی» را پر کنید.</p><p>';
		foreach ( SSAI_Admin::post_types() as $pt ) {
			$obj = get_post_type_object( $pt );
			echo '<label style="margin-left:12px"><input type="checkbox" name="s[rev_types][]" value="' . esc_attr( $pt ) . '" ' . checked( in_array( $pt, (array) $r['types'], true ), true, false ) . '> ' . esc_html( $obj ? $obj->labels->name : $pt ) . '</label>';
		}
		echo '</p><p><label>نوع صفحه در Schema <select name="s[rev_page_type]"><option value="WebPage" ' . selected( $r['page_type'], 'WebPage', false ) . '>WebPage (عمومی)</option><option value="MedicalWebPage" ' . selected( $r['page_type'], 'MedicalWebPage', false ) . '>MedicalWebPage (پزشکی و سلامت)</option></select></label></p>';
		echo '<p><label>نمایش روی صفحه <select name="s[rev_box]"><option value="after" ' . selected( $r['box'], 'after', false ) . '>پایان متن</option><option value="before" ' . selected( $r['box'], 'before', false ) . '>ابتدای متن</option><option value="none" ' . selected( $r['box'], 'none', false ) . '>فقط با کد کوتاه [ssai_reviewed]</option></select></label>';
		echo ' &nbsp;<label>برچسب <input type="text" name="s[rev_label]" value="' . esc_attr( $r['label'] ) . '" class="regular-text"></label></p>';
		echo '<p><label>بازبینی دوباره بعد از <input type="number" name="s[rev_months]" min="1" max="60" value="' . esc_attr( $r['months'] ) . '" class="small-text"> ماه</label></p>';
		echo '<p class="description">گوگل می‌خواهد Schema با چیزی که روی صفحه دیده می‌شود یکی باشد؛ اگر «فقط با کد کوتاه» را انتخاب کردید، کد کوتاه را در همه صفحه‌های بازبینی‌شده بگذارید.</p></td></tr>';
	}

	private static function tab_brand() {
		$w = self::wl();
		echo '<tr><th>نام و برند دلخواه</th><td>' . self::cb( 'on', (bool) $w['on'], 'نام افزونه در پیشخوان و فهرست افزونه‌ها عوض شود (White label)' ) . '</td></tr>'; // phpcs:ignore
		echo '<tr><th>نام افزونه</th><td><input type="text" name="s[name]" class="regular-text" value="' . esc_attr( $w['name'] ) . '" placeholder="Smart SEO AI"></td></tr>';
		echo '<tr><th>نام سازنده</th><td><input type="text" name="s[author]" class="regular-text" value="' . esc_attr( $w['author'] ) . '" placeholder="ARST (NFPSMART)"></td></tr>';
		echo '<tr><th>نام شرکت / آژانس</th><td><input type="text" name="s[agency]" class="regular-text" value="' . esc_attr( $w['agency'] ) . '"> <input type="url" name="s[agency_url]" class="regular-text" dir="ltr" value="' . esc_attr( $w['agency_url'] ) . '" placeholder="https://"><p class="description">در سربرگ گزارش مشتری نمایش داده می‌شود.</p></td></tr>';
		echo '<tr><th>لوگو</th><td><input type="url" name="s[logo]" class="large-text" dir="ltr" value="' . esc_attr( $w['logo'] ) . '" placeholder="https://…/logo.png"><p class="description">آدرس تصویر از کتابخانه رسانه.</p></td></tr>';
		echo '<tr><th>رنگ اصلی گزارش</th><td><input type="color" name="s[color]" value="' . esc_attr( $w['color'] ) . '"></td></tr>';
		echo '<tr><th>گزارش کارفرما</th><td><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=smart-seo-ai-employer' ) ) . '">رفتن به «گزارش کارفرما»</a><p class="description">برند، لوگو و رنگ این صفحه در گزارش کارفرما استفاده می‌شود. اول تنظیمات را ذخیره کنید.</p></td></tr>';
	}

	/* ------------------------------------------------------------ Client report */

	public static function report_data() {
		$d = array( 'gsc' => null, 'queries' => array(), 'pages' => array(), 'bing' => null, 'audit' => SSAI_Site::cached_audit(), 'map' => null, 'impact' => get_option( SSAI_Impact::SUM ), 'changes' => 0 );
		if ( SSAI_GSC::connected() ) {
			$c = get_transient( 'ssai_decay_api' );
			if ( ! is_array( $c ) && class_exists( 'SSAI_Decay' ) ) {
				SSAI_Decay::decay();
				$c = get_transient( 'ssai_decay_api' );
			}
			if ( is_array( $c ) ) {
				$t = array( 'clicks' => 0, 'prev_clicks' => 0, 'impr' => 0, 'prev_impr' => 0 );
				foreach ( $c as $k => $r ) {
					foreach ( $t as $f => $v ) {
						$t[ $f ] += $r[ $f ];
					}
				}
				$d['gsc'] = $t;
				uasort( $c, function ( $a, $b ) { return $b['clicks'] - $a['clicks']; } );
				$d['pages'] = array_slice( $c, 0, 10, true );
			}
			$q = SSAI_GSC::site_queries();
			if ( ! is_wp_error( $q ) ) {
				usort( $q, function ( $a, $b ) { return $b['clicks'] - $a['clicks']; } );
				$d['queries'] = array_slice( $q, 0, 10 );
			}
		} else {
			$s = SSAI_GSC_Import::site();
			if ( $s ) {
				$d['gsc']     = array( 'clicks' => (int) $s['totals']['clicks'], 'prev_clicks' => ! empty( $s['prev_totals'] ) ? (int) $s['prev_totals']['clicks'] : 0, 'impr' => (int) $s['totals']['impressions'], 'prev_impr' => ! empty( $s['prev_totals'] ) ? (int) $s['prev_totals']['impressions'] : 0 );
				$q            = $s['queries'];
				usort( $q, function ( $a, $b ) { return $b['clicks'] - $a['clicks']; } );
				foreach ( array_slice( $q, 0, 10 ) as $r ) {
					$d['queries'][] = array( 'query' => $r['key'], 'clicks' => $r['clicks'], 'impressions' => $r['impressions'], 'position' => $r['position'] );
				}
			}
		}
		if ( SSAI_Bing::connected() ) {
			$b = SSAI_Bing::data();
			$d['bing'] = is_wp_error( $b ) ? null : $b['totals'];
		}
		$g        = SSAI_Map::graph();
		$d['map'] = $g ? $g['stats'] : null;
		$ins = SSAI_Insight::latest( 28 );
		if ( ( ! $ins || $ins['time'] < time() - 7 * DAY_IN_SECONDS ) && SSAI_Settings::chain() ) {
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 300 ); // phpcs:ignore
			}
			$new = SSAI_Insight::generate( 28 );
			$ins = is_wp_error( $new ) ? $ins : $new;
		}
		$d['insight'] = $ins;
		foreach ( SSAI_Impact::changes( 1000 ) as $c ) {
			$d['changes'] += $c['time'] >= time() - 28 * DAY_IN_SECONDS ? 1 : 0;
		}
		return $d;
	}

	public static function client_report() {
		check_admin_referer( 'ssai_client_report' );
		if ( ! current_user_can( 'ssai_reports' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		$w   = self::wl();
		$d   = self::report_data();
		$n   = function ( $x, $dec = 0 ) { return esc_html( number_format_i18n( $x, $dec ) ); };
		$pct = function ( $a, $b ) { return $a ? sprintf( '%+.0f٪', ( $b - $a ) / $a * 100 ) : '—'; };
		$c   = $w['color'];
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!DOCTYPE html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"><title><?php echo esc_html( 'گزارش سئو — ' . get_bloginfo( 'name' ) ); ?></title>
<style>
@font-face { font-family: Vazirmatn; src: url(<?php echo esc_url( SSAI_URL . 'assets/fonts/Vazirmatn.woff2' ); ?>) format("woff2"); font-weight: 100 900; }
body { font-family: Vazirmatn, Tahoma, sans-serif; color: #1d2327; margin: 0; background: #f4f6fb; }
.page { max-width: 820px; margin: 24px auto; background: #fff; padding: 32px 40px; border-radius: 12px; box-shadow: 0 2px 12px rgba(0,0,0,.06); }
header { display: flex; align-items: center; justify-content: space-between; border-bottom: 3px solid <?php echo esc_attr( $c ); ?>; padding-bottom: 14px; margin-bottom: 20px; }
header img { max-height: 54px; max-width: 220px; }
h1 { font-size: 22px; margin: 0; } h2 { font-size: 16px; color: <?php echo esc_attr( $c ); ?>; margin: 26px 0 10px; }
.muted { color: #646970; font-size: 13px; }
.kpis { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; }
.kpi { border: 1px solid #e2e4e7; border-radius: 10px; padding: 12px; } .kpi b { display: block; font-size: 22px; } .kpi span { font-size: 12px; color: #646970; }
.up { color: #1e7e34; } .down { color: #b32d2e; }
table { width: 100%; border-collapse: collapse; font-size: 13px; } th, td { text-align: right; padding: 6px 8px; border-bottom: 1px solid #eef0f2; } th { background: #f6f7f7; }
.bar { display: flex; gap: 8px; justify-content: center; margin: 16px; } .bar button { font: inherit; padding: 8px 18px; border-radius: 8px; border: 0; background: <?php echo esc_attr( $c ); ?>; color: #fff; cursor: pointer; }
.ssai-insight h3 { font-size: 14px; margin: 14px 0 6px; } .ssai-insight-sum { background: #f6f7fb; border-radius: 8px; padding: 10px 12px; font-size: 14px; line-height: 1.9; }
.ssai-insight-item { margin: 0 0 8px; font-size: 13px; line-height: 1.8; } .ssai-insight-conf { font-size: 11px; border: 1px solid; border-radius: 99px; padding: 0 6px; }
.ssai-insight-ev { color: #646970; font-size: 12px; } .ssai-insight-actions li { margin-bottom: 8px; font-size: 13px; line-height: 1.8; } .ssai-insight .button { display: none; }
footer { margin-top: 28px; font-size: 12px; color: #8c8f94; text-align: center; }
@media print { body { background: #fff; } .page { box-shadow: none; margin: 0; max-width: none; } .bar { display: none; } }
</style></head><body>
<div class="bar"><button onclick="window.print()">چاپ / ذخیره به‌صورت PDF</button></div>
<div class="page">
	<header>
		<div><h1><?php echo esc_html( 'گزارش سئو — ' . get_bloginfo( 'name' ) ); ?></h1><div class="muted"><?php echo esc_html( home_url( '/' ) . ' — ۲۸ روز منتهی به ' . SSAI_Persian::display_date( 'Y/m/d' ) ); ?></div></div>
		<div><?php if ( $w['logo'] ) : ?><img src="<?php echo esc_url( $w['logo'] ); ?>" alt=""><?php elseif ( $w['agency'] ) : ?><strong><?php echo esc_html( $w['agency'] ); ?></strong><?php endif; ?></div>
	</header>
	<?php if ( $d['gsc'] ) : $g = $d['gsc']; ?>
		<h2>عملکرد در گوگل</h2>
		<div class="kpis">
			<div class="kpi"><span>کلیک</span><b><?php echo $n( $g['clicks'] ); // phpcs:ignore ?></b><span class="<?php echo $g['clicks'] >= $g['prev_clicks'] ? 'up' : 'down'; ?>"><?php echo esc_html( $pct( $g['prev_clicks'], $g['clicks'] ) . ' نسبت به دوره قبل' ); ?></span></div>
			<div class="kpi"><span>نمایش</span><b><?php echo $n( $g['impr'] ); // phpcs:ignore ?></b><span class="<?php echo $g['impr'] >= $g['prev_impr'] ? 'up' : 'down'; ?>"><?php echo esc_html( $pct( $g['prev_impr'], $g['impr'] ) . ' نسبت به دوره قبل' ); ?></span></div>
			<div class="kpi"><span>نرخ کلیک (CTR)</span><b><?php echo $g['impr'] ? $n( $g['clicks'] / $g['impr'] * 100, 1 ) . '٪' : '—'; // phpcs:ignore ?></b></div>
			<div class="kpi"><span>تغییرهای سئوی انجام‌شده</span><b><?php echo $n( $d['changes'] ); // phpcs:ignore ?></b></div>
		</div>
	<?php else : ?>
		<p class="muted">سرچ کنسول وصل نیست؛ آمار گوگل در این گزارش نیست.</p>
	<?php endif; ?>
	<?php if ( $d['bing'] ) : ?>
		<p class="muted"><?php echo esc_html( sprintf( 'بینگ: %s کلیک و %s نمایش (%s / %s)', number_format_i18n( $d['bing']['now'][0] ), number_format_i18n( $d['bing']['now'][1] ), $pct( $d['bing']['prev'][0], $d['bing']['now'][0] ), $pct( $d['bing']['prev'][1], $d['bing']['now'][1] ) ) ); ?></p>
	<?php endif; ?>
	<?php if ( $d['queries'] ) : ?>
		<h2>پرکلیک‌ترین جستجوها</h2>
		<table><thead><tr><th>جستجو</th><th>کلیک</th><th>نمایش</th><th>جایگاه</th></tr></thead><tbody>
		<?php foreach ( $d['queries'] as $q ) : ?>
			<tr><td><?php echo esc_html( $q['query'] ); ?></td><td><?php echo $n( $q['clicks'] ); // phpcs:ignore ?></td><td><?php echo $n( $q['impressions'] ); // phpcs:ignore ?></td><td><?php echo $n( $q['position'], 1 ); // phpcs:ignore ?></td></tr>
		<?php endforeach; ?>
		</tbody></table>
	<?php endif; ?>
	<?php if ( $d['pages'] ) : ?>
		<h2>پربازدیدترین صفحه‌ها</h2>
		<table><thead><tr><th>صفحه</th><th>کلیک</th><th>تغییر</th></tr></thead><tbody>
		<?php foreach ( $d['pages'] as $p ) : ?>
			<tr><td><?php echo esc_html( rawurldecode( (string) wp_parse_url( $p['url'], PHP_URL_PATH ) ) ); ?></td><td><?php echo $n( $p['clicks'] ); // phpcs:ignore ?></td><td class="<?php echo $p['clicks'] >= $p['prev_clicks'] ? 'up' : 'down'; ?>"><?php echo esc_html( $pct( $p['prev_clicks'], $p['clicks'] ) ); ?></td></tr>
		<?php endforeach; ?>
		</tbody></table>
	<?php endif; ?>
	<?php if ( ! empty( $d['insight'] ) ) : ?>
		<h2>تحلیل و پیشنهاد</h2>
		<?php echo SSAI_Insight::render( $d['insight'], false ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
	<?php endif; ?>
	<?php if ( $d['audit'] || $d['map'] ) : ?>
		<h2>سلامت سئوی سایت</h2>
		<table><tbody>
			<?php if ( $d['audit'] ) : ?>
				<tr><th>میانگین امتیاز سئوی صفحه‌ها</th><td><?php echo $n( $d['audit']['avg_score'] ); // phpcs:ignore ?> از ۱۰۰</td></tr>
				<tr><th>صفحه‌های دارای خطا</th><td><?php echo $n( $d['audit']['with_err'] ); // phpcs:ignore ?> از <?php echo $n( $d['audit']['pages'] ); // phpcs:ignore ?></td></tr>
				<tr><th>لینک خراب داخلی</th><td><?php echo $n( count( $d['audit']['broken'] ) ); // phpcs:ignore ?></td></tr>
			<?php endif; ?>
			<?php if ( $d['map'] ) : ?>
				<tr><th>بیشترین عمق کلیک از صفحه اصلی</th><td><?php echo $n( $d['map']['max_depth'] ); // phpcs:ignore ?></td></tr>
				<tr><th>صفحه‌های بدون مسیر از صفحه اصلی</th><td><?php echo $n( $d['map']['unreach'] ); // phpcs:ignore ?></td></tr>
			<?php endif; ?>
		</tbody></table>
	<?php endif; ?>
	<footer><?php echo esc_html( ( $w['agency'] ? $w['agency'] . ' — ' : '' ) . 'تهیه‌شده در ' . SSAI_Persian::display_date( 'Y/m/d' ) ); ?><?php echo $w['agency_url'] ? ' — ' . esc_html( $w['agency_url'] ) : ''; ?></footer>
</div></body></html>
		<?php
		exit;
	}
}
