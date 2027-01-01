<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Optional module «عکس‌ها»: finds image problems and does the two safe things WordPress itself can do.
 *
 * - Audit: heavy images in the media library, images without a WebP/AVIF copy, images without alt text;
 *   on the published pages: a lazy-loaded first (LCP) image, images without width/height (layout shift),
 *   oversized images; which image optimizer plugins are active and leftovers of removed ones (Imagify).
 * - New uploads only: WebP or AVIF sub-sizes (WordPress's own image editor) and a maximum width.
 *   The original file stays, nothing already uploaded is touched, turning it off goes back.
 * Compressing the existing library is left to a dedicated plugin (EWWW is suggested).
 */
class SSAI_Images {

	const OPT   = 'ssai_images';
	const SLUG  = 'smart-seo-ai-images';
	const HEAVY = 300; // KB above which an image is "heavy".
	const SCAN  = 3000; // Most recent images checked in the library.

	/** Known image optimizer plugins: file => name. */
	public static function optimizers() {
		return array(
			'ewww-image-optimizer/ewww-image-optimizer.php' => 'EWWW Image Optimizer',
			'webp-converter-for-media/webp-converter-for-media.php' => 'Converter for Media',
			'webp-uploads/load.php'                         => 'Modern Image Formats',
			'imagify/imagify.php'                           => 'Imagify',
			'shortpixel-image-optimiser/wp-shortpixel.php'  => 'ShortPixel',
			'wp-smushit/wp-smush.php'                       => 'Smush',
			'wp-smush-pro/wp-smush.php'                     => 'Smush Pro',
			'optimole-wp/optimole-wp.php'                   => 'Optimole',
			'tiny-compress-images/tiny-compress-images.php' => 'TinyPNG',
			'resmushit-image-optimizer/resmushit.php'       => 'reSmush.it',
			'robin-image-optimizer/robin-image-optimizer.php' => 'Robin Image Optimizer',
			'litespeed-cache/litespeed-cache.php'           => 'LiteSpeed Cache',
		);
	}

	public static function settings() {
		$o = get_option( self::OPT );
		return wp_parse_args(
			is_array( $o ) ? $o : array(),
			array(
				'on'        => 0,
				'format'    => '', // '' | webp | avif
				'quality'   => 82,
				'max_width' => 0, // 0 = WordPress default (2560)
			)
		);
	}

	public static function on() {
		return (bool) self::settings()['on'];
	}

	public static function init() {
		if ( ! self::on() ) {
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 51 );
		add_action( 'admin_post_ssai_images_pages', array( __CLASS__, 'check_pages_action' ) );
		$s = self::settings();
		if ( '' !== $s['format'] && ! self::converter_active() && self::supports( $s['format'] ) ) {
			add_filter( 'image_editor_output_format', array( __CLASS__, 'output_format' ) );
			add_filter( 'wp_editor_set_quality', array( __CLASS__, 'quality' ), 10, 2 );
		}
		if ( (int) $s['max_width'] > 0 ) {
			add_filter( 'big_image_size_threshold', array( __CLASS__, 'threshold' ), 20 );
		}
	}

	/* ------------------------------------------------------------ new uploads */

	public static function supports( $format ) {
		$mime = 'avif' === $format ? 'image/avif' : 'image/webp';
		return function_exists( 'wp_image_editor_supports' ) && wp_image_editor_supports( array( 'mime_type' => $mime ) );
	}

	public static function output_format( $formats ) {
		$to = 'avif' === self::settings()['format'] ? 'image/avif' : 'image/webp';
		$formats['image/jpeg'] = $to;
		$formats['image/png']  = $to;
		return $formats;
	}

	public static function quality( $q, $mime = '' ) {
		return in_array( $mime, array( 'image/webp', 'image/avif' ), true ) ? max( 40, min( 95, (int) self::settings()['quality'] ) ) : $q;
	}

	public static function threshold( $t ) {
		$w = (int) self::settings()['max_width'];
		return $w >= 800 ? $w : $t;
	}

	/** Active image optimizer plugins [file => name]. */
	public static function active_optimizers() {
		$out = array();
		foreach ( self::optimizers() as $file => $name ) {
			if ( function_exists( 'is_plugin_active' ) ? is_plugin_active( $file ) : in_array( $file, (array) get_option( 'active_plugins', array() ), true ) ) {
				$out[ $file ] = $name;
			}
		}
		return $out;
	}

	/** Another plugin already converts images: then this module leaves the format alone. */
	public static function converter_active() {
		$a = self::active_optimizers();
		unset( $a['litespeed-cache/litespeed-cache.php'] ); // Its image module is separate and off by default.
		return ! empty( $a );
	}

	/* ------------------------------------------------------------ audit: library */

	/** WebP/AVIF copy of a file, as made by WordPress, EWWW, Imagify, ShortPixel or Converter for Media. */
	public static function modern_copy( $file ) {
		if ( preg_match( '/\.(webp|avif)$/i', $file ) ) {
			return $file;
		}
		$base = preg_replace( '/\.[^.\/]+$/', '', $file );
		foreach ( array( $file . '.webp', $base . '.webp', $file . '.avif', $base . '.avif' ) as $c ) {
			if ( file_exists( $c ) ) {
				return $c;
			}
		}
		$up = wp_get_upload_dir();
		if ( ! empty( $up['basedir'] ) && 0 === strpos( $file, $up['basedir'] ) ) {
			$rel = substr( $file, strlen( $up['basedir'] ) );
			foreach ( array( '.webp', '.avif' ) as $ext ) {
				$c = dirname( $up['basedir'] ) . '/uploads-webpc/uploads' . $rel . $ext;
				if ( file_exists( $c ) ) {
					return $c;
				}
			}
		}
		return '';
	}

	/**
	 * Library scan (most recent SCAN images; cached 12 hours).
	 *
	 * @return array total, scanned, heavy[], heavy_count, no_modern, no_alt, big_dims, bytes
	 */
	public static function library( $force = false ) {
		$c = $force ? false : get_transient( 'ssai_images_lib' );
		if ( is_array( $c ) ) {
			return $c;
		}
		global $wpdb;
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE 'image/%'" ); // phpcs:ignore WordPress.DB
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ('image/jpeg','image/png','image/webp','image/avif','image/gif') ORDER BY ID DESC LIMIT %d", self::SCAN ) ); // phpcs:ignore WordPress.DB
		$out   = array( 'total' => $total, 'scanned' => count( $ids ), 'heavy' => array(), 'heavy_count' => 0, 'no_modern' => 0, 'no_modern_list' => array(), 'no_alt' => 0, 'big_dims' => 0, 'bytes' => 0, 'time' => time() );
		$alts  = array();
		if ( $ids ) {
			$in = implode( ',', array_map( 'intval', $ids ) );
			foreach ( $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attachment_image_alt' AND post_id IN ($in)" ) as $r ) { // phpcs:ignore WordPress.DB
				$alts[ (int) $r->post_id ] = trim( (string) $r->meta_value );
			}
		}
		foreach ( $ids as $id ) {
			$id   = (int) $id;
			$file = get_attached_file( $id );
			$meta = wp_get_attachment_metadata( $id );
			if ( ! $file ) {
				continue;
			}
			$size = is_array( $meta ) && ! empty( $meta['filesize'] ) ? (int) $meta['filesize'] : ( file_exists( $file ) ? (int) filesize( $file ) : 0 );
			$w    = is_array( $meta ) && isset( $meta['width'] ) ? (int) $meta['width'] : 0;
			$out['bytes'] += $size;
			if ( empty( $alts[ $id ] ) ) {
				$out['no_alt']++;
			}
			if ( $w > 2560 ) {
				$out['big_dims']++;
			}
			if ( $size > self::HEAVY * KB_IN_BYTES ) {
				$out['heavy_count']++;
				if ( count( $out['heavy'] ) < 200 ) {
					$out['heavy'][] = array( 'id' => $id, 'kb' => (int) round( $size / KB_IN_BYTES ), 'w' => $w, 'h' => is_array( $meta ) && isset( $meta['height'] ) ? (int) $meta['height'] : 0, 'parent' => (int) wp_get_post_parent_id( $id ) );
				}
			}
			$mime = get_post_mime_type( $id );
			if ( in_array( $mime, array( 'image/jpeg', 'image/png' ), true ) ) {
				$sub = false;
				foreach ( is_array( $meta ) && ! empty( $meta['sizes'] ) ? $meta['sizes'] : array() as $sz ) {
					if ( isset( $sz['mime-type'] ) && in_array( $sz['mime-type'], array( 'image/webp', 'image/avif' ), true ) ) {
						$sub = true;
						break;
					}
				}
				if ( ! $sub && '' === self::modern_copy( $file ) ) {
					$out['no_modern']++;
					if ( count( $out['no_modern_list'] ) < 50 && $size > 100 * KB_IN_BYTES ) {
						$out['no_modern_list'][] = array( 'id' => $id, 'kb' => (int) round( $size / KB_IN_BYTES ) );
					}
				}
			}
		}
		usort( $out['heavy'], function ( $a, $b ) { return $b['kb'] <=> $a['kb']; } );
		$out['heavy'] = array_slice( $out['heavy'], 0, 60 );
		usort( $out['no_modern_list'], function ( $a, $b ) { return $b['kb'] <=> $a['kb']; } );
		set_transient( 'ssai_images_lib', $out, 12 * HOUR_IN_SECONDS );
		return $out;
	}

	/* ------------------------------------------------------------ audit: published pages */

	/**
	 * <img> problems in a page's HTML (pure, testable).
	 *
	 * @return array lazy_first (src|''), no_size[], imgs (count)
	 */
	public static function page_issues( $html ) {
		$body = preg_replace( '#<(header|nav|footer)\b.*?</\1>#is', '', (string) $html );
		if ( preg_match( '#<main\b[^>]*>(.*)</main>#is', $body, $m ) ) {
			$body = $m[1];
		}
		$out = array( 'lazy_first' => '', 'no_size' => array(), 'imgs' => 0 );
		if ( ! preg_match_all( '#<img\b[^>]*>#i', $body, $all ) ) {
			return $out;
		}
		$first = true;
		foreach ( $all[0] as $tag ) {
			// Lazy-load scripts keep the real address in data-src / data-lazy-src and a placeholder in src.
			$src = preg_match( '#\sdata-(?:lazy-)?src=["\']([^"\']+)#i', $tag, $s ) || preg_match( '#\ssrc=["\']([^"\']+)#i', $tag, $s ) ? html_entity_decode( $s[1] ) : '';
			if ( '' === $src || 0 === strpos( $src, 'data:' ) || preg_match( '#\.svg(\?|$)#i', $src ) ) {
				continue;
			}
			$w = preg_match( '#\swidth=["\']?(\d+)#i', $tag, $x ) ? (int) $x[1] : 0;
			$h = preg_match( '#\sheight=["\']?(\d+)#i', $tag, $y ) ? (int) $y[1] : 0;
			if ( ( $w && $w < 80 ) || ( $h && $h < 80 ) ) {
				continue; // Icons and logos.
			}
			$out['imgs']++;
			if ( $first ) {
				$first = false;
				if ( preg_match( '#\sloading=["\']?lazy#i', $tag ) || preg_match( '#\sclass=["\'][^"\']*\b(lazyload|lazy)\b#i', $tag ) ) {
					$out['lazy_first'] = $src;
				}
			}
			if ( ! $w || ! $h ) {
				$out['no_size'][] = $src;
			}
		}
		$out['no_size'] = array_values( array_unique( $out['no_size'] ) );
		return $out;
	}

	/** Pages checked: home page + pages with most Google clicks (or most recent), up to $n. */
	public static function pages_to_check( $n = 12 ) {
		$ids   = array();
		$front = (int) get_option( 'page_on_front' );
		if ( $front ) {
			$ids[] = $front;
		}
		if ( class_exists( 'SSAI_GSC' ) && SSAI_GSC::connected() && class_exists( 'SSAI_Ext' ) ) {
			$r = SSAI_GSC::query( array( 'startDate' => wp_date( 'Y-m-d', time() - 30 * DAY_IN_SECONDS ), 'endDate' => wp_date( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ), 'dimensions' => array( 'page' ), 'rowLimit' => 40 ) );
			if ( ! is_wp_error( $r ) ) {
				foreach ( isset( $r['rows'] ) ? $r['rows'] : array() as $x ) {
					$id = SSAI_Ext::post_id( $x['keys'][0] );
					if ( $id && ! in_array( $id, $ids, true ) ) {
						$ids[] = $id;
					}
				}
			}
		}
		if ( count( $ids ) < $n ) {
			foreach ( get_posts( array( 'post_type' => SSAI_Admin::post_types(), 'post_status' => 'publish', 'numberposts' => $n, 'fields' => 'ids', 'orderby' => 'modified' ) ) as $id ) {
				if ( ! in_array( (int) $id, $ids, true ) ) {
					$ids[] = (int) $id;
				}
			}
		}
		return array_slice( $ids, 0, $n );
	}

	public static function check_page( $id ) {
		$url = get_permalink( $id );
		$res = wp_remote_get(
			add_query_arg( array( 'ssai_img' => time(), 'nowprocket' => 1, 'nocache' => 1 ), $url ),
			array( 'timeout' => 12, 'redirection' => 2, 'sslverify' => apply_filters( 'https_local_ssl_verify', false ), 'limit_response_size' => 3 * MB_IN_BYTES )
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return array( 'id' => $id, 'error' => is_wp_error( $res ) ? $res->get_error_message() : 'کد ' . (int) wp_remote_retrieve_response_code( $res ) );
		}
		$i = self::page_issues( wp_remote_retrieve_body( $res ) );
		// Heavy images shown on the page (from the media library, no extra downloads).
		$heavy = array();
		if ( preg_match_all( '#<img\b[^>]*\ssrc=["\']([^"\']+)#i', wp_remote_retrieve_body( $res ), $m ) ) {
			foreach ( array_slice( array_unique( $m[1] ), 0, 40 ) as $src ) {
				$aid = attachment_url_to_postid( preg_replace( '#-\d+x\d+(?=\.\w+$)#', '', strtok( $src, '?' ) ) );
				if ( $aid ) {
					$f    = get_attached_file( $aid );
					$file = $f ? dirname( $f ) . '/' . basename( strtok( $src, '?' ) ) : '';
					$kb   = $file && file_exists( $file ) ? (int) round( filesize( $file ) / KB_IN_BYTES ) : 0;
					if ( $kb > self::HEAVY ) {
						$heavy[] = array( 'src' => $src, 'kb' => $kb );
					}
				}
			}
		}
		return array( 'id' => $id, 'lazy_first' => $i['lazy_first'], 'no_size' => array_slice( $i['no_size'], 0, 10 ), 'no_size_count' => count( $i['no_size'] ), 'imgs' => $i['imgs'], 'heavy' => $heavy );
	}

	public static function check_pages_action() {
		check_admin_referer( 'ssai_images_pages' );
		if ( ! current_user_can( 'ssai_reports' ) ) {
			wp_die( 'دسترسی ندارید.' );
		}
		$out = array();
		foreach ( self::pages_to_check( 12 ) as $id ) {
			$out[] = self::check_page( $id );
		}
		set_transient( 'ssai_images_pages', array( 'time' => time(), 'pages' => $out ), DAY_IN_SECONDS );
		if ( ! empty( $_POST['lib'] ) ) {
			self::library( true );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/** Lines of a removed Imagify (or other) plugin left in .htaccess files. */
	public static function leftovers() {
		$out   = array();
		$up    = wp_get_upload_dir();
		$files = array( ABSPATH . '.htaccess', ( ! empty( $up['basedir'] ) ? $up['basedir'] : WP_CONTENT_DIR . '/uploads' ) . '/.htaccess' );
		$act   = self::active_optimizers();
		$marks = array(
			'Imagify'             => array( 'imagify/imagify.php', '/#\s*BEGIN Imagify/i' ),
			'ShortPixel'          => array( 'shortpixel-image-optimiser/wp-shortpixel.php', '/#\s*BEGIN ShortPixel/i' ),
			'EWWW Image Optimizer' => array( 'ewww-image-optimizer/ewww-image-optimizer.php', '/#\s*BEGIN EWWWIO/i' ),
			'Converter for Media' => array( 'webp-converter-for-media/webp-converter-for-media.php', '/#\s*BEGIN Converter for Media/i' ),
			'WP Rocket'           => array( 'wp-rocket/wp-rocket.php', '/#\s*BEGIN WP Rocket/i' ),
		);
		foreach ( $files as $f ) {
			if ( ! is_readable( $f ) ) {
				continue;
			}
			$txt = (string) file_get_contents( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			foreach ( $marks as $name => $m ) {
				if ( ! isset( $act[ $m[0] ] ) && ! ( 'WP Rocket' === $name && function_exists( 'is_plugin_active' ) && is_plugin_active( $m[0] ) ) && preg_match( $m[1], $txt ) ) {
					$out[] = array( 'plugin' => $name, 'file' => str_replace( ABSPATH, '', $f ) );
				}
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------ admin page */

	public static function menu() {
		add_submenu_page( 'smart-seo-ai', 'عکس‌ها', 'عکس‌ها', 'ssai_reports', self::SLUG, array( __CLASS__, 'page' ) );
	}

	public static function page() {
		if ( ! current_user_can( 'ssai_reports' ) ) {
			return;
		}
		$s    = self::settings();
		$n    = function ( $x ) { return number_format_i18n( (float) $x ); };
		$lib  = self::library( ! empty( $_GET['rescan'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$act  = self::active_optimizers();
		$left = self::leftovers();
		$edit = function ( $id ) { return admin_url( 'post.php?post=' . (int) $id . '&action=edit' ); };
		echo '<div class="wrap ssai ssai-report ssai-site" dir="rtl"><h1>عکس‌ها</h1>';
		echo '<p class="description">مشکل‌های عکس که سرعت صفحه (LCP و CLS) و سئوی تصویر را خراب می‌کنند. فشرده‌سازی عکس‌های قدیمی کار یک افزونه بهینه‌ساز جداست؛ این بخش فقط عکس‌های تازه را به WebP/AVIF می‌برد و ابعاد را محدود می‌کند.';
		if ( current_user_can( 'ssai_settings' ) ) {
			echo ' <a href="' . esc_url( admin_url( 'admin.php?page=' . SSAI_More::SLUG . '&tab=modules' ) ) . '">تنظیمات</a>';
		}
		echo '</p>';

		// Optimizer plugins.
		$conv = $act;
		unset( $conv['litespeed-cache/litespeed-cache.php'] );
		if ( ! $conv ) {
			echo '<div class="notice notice-warning inline"><p><strong>هیچ افزونه بهینه‌سازی عکس فعال نیست.</strong> برای فشرده کردن عکس‌های موجود، افزونه رایگان «EWWW Image Optimizer» را نصب کنید (روی سرور خودتان کار می‌کند، بی‌حساب و بی‌محدودیت): فشرده‌سازی بدون افت کیفیت، کوچک کردن عکس‌های بزرگ هنگام بارگذاری، تبدیل به WebP، و سپس «Bulk Optimize». <a href="' . esc_url( admin_url( 'plugin-install.php?s=ewww+image+optimizer&tab=search&type=term' ) ) . '">نصب</a></p></div>';
		} elseif ( count( $conv ) > 1 ) {
			echo '<div class="notice notice-error inline"><p><strong>چند افزونه بهینه‌سازی عکس هم‌زمان فعال‌اند:</strong> ' . esc_html( implode( '، ', $conv ) ) . '. فقط یکی را نگه دارید؛ دو افزونه ممکن است یک عکس را دو بار فشرده کنند یا قاعده‌های نمایش WebP هم را خراب کنند.</p></div>';
		} else {
			echo '<div class="notice notice-success inline"><p>افزونه بهینه‌سازی عکس: ' . esc_html( reset( $conv ) ) . '.' . ( '' !== $s['format'] ? ' چون این افزونه فعال است، تبدیل عکس‌های تازه در Smart SEO AI کنار گذاشته شد تا دو بار تبدیل نشوند.' : '' ) . '</p></div>';
		}
		foreach ( $left as $l ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( 'قاعده‌های «%s» هنوز در فایل %s مانده‌اند ولی خود افزونه فعال نیست. اگر فایل‌های WebP آن پاک شده‌اند، بعضی عکس‌ها ممکن است شکسته نمایش داده شوند؛ بخش «# BEGIN %s» تا «# END» را از این فایل پاک کنید (قبلش یک نسخه پشتیبان بگیرید) یا افزونه را یک بار فعال و دوباره غیرفعال کنید تا خودش پاک کند.', $l['plugin'], $l['file'], $l['plugin'] ) ) . '</p></div>';
		}

		// New uploads status.
		$ed = function_exists( '_wp_image_editor_choose' ) ? _wp_image_editor_choose() : '';
		echo '<section class="ssai-card"><h2>عکس‌های تازه</h2><ul>';
		echo '<li>' . esc_html( 'ابزار عکس سرور: ' . ( $ed ? str_replace( 'WP_Image_Editor_', '', $ed ) : 'نامشخص' ) . ' — WebP: ' . ( self::supports( 'webp' ) ? 'پشتیبانی می‌شود' : 'پشتیبانی نمی‌شود' ) . '، AVIF: ' . ( self::supports( 'avif' ) ? 'پشتیبانی می‌شود' : 'پشتیبانی نمی‌شود' ) ) . '</li>';
		if ( '' === $s['format'] ) {
			echo '<li>تبدیل عکس‌های تازه: خاموش</li>';
		} elseif ( self::converter_active() ) {
			echo '<li>تبدیل عکس‌های تازه: کنار گذاشته شد (افزونه بهینه‌ساز دیگری فعال است)</li>';
		} elseif ( ! self::supports( $s['format'] ) ) {
			echo '<li>' . esc_html( 'تبدیل به ' . strtoupper( $s['format'] ) . ' روشن است ولی سرور آن را پشتیبانی نمی‌کند؛ از هاست بخواهید Imagick یا GD را با پشتیبانی ' . strtoupper( $s['format'] ) . ' فعال کنند، یا WebP را انتخاب کنید.' ) . '</li>';
		} else {
			echo '<li>' . esc_html( 'عکس‌های JPEG و PNG تازه: اندازه‌های ساخته‌شده (بندانگشتی، متوسط، بزرگ) ' . strtoupper( $s['format'] ) . ' با کیفیت ' . (int) $s['quality'] . '؛ فایل اصلی همان می‌ماند.' ) . '</li>';
		}
		echo '<li>' . esc_html( 'حداکثر عرض عکس بارگذاری‌شده: ' . ( (int) $s['max_width'] >= 800 ? $n( $s['max_width'] ) . ' پیکسل' : 'پیش‌فرض وردپرس (۲٬۵۶۰ پیکسل)' ) ) . '</li></ul></section>';

		// Library.
		echo '<section class="ssai-card"><h2>کتابخانه رسانه</h2>';
		echo '<div class="ssai-tiles">';
		foreach ( array(
			'عکس‌ها'                           => $n( $lib['total'] ),
			'سنگین‌تر از ' . number_format_i18n( self::HEAVY ) . ' کیلوبایت' => $n( $lib['heavy_count'] ),
			'بدون نسخه WebP/AVIF'              => $n( $lib['no_modern'] ),
			'بدون متن جایگزین (alt)'           => $n( $lib['no_alt'] ),
			'عرض بیشتر از ۲٬۵۶۰ پیکسل'         => $n( $lib['big_dims'] ),
			'حجم کل (مگابایت)'                  => $n( round( $lib['bytes'] / MB_IN_BYTES ) ),
		) as $l => $v ) {
			echo '<div class="ssai-tile"><span>' . esc_html( $l ) . '</span><strong>' . esc_html( $v ) . '</strong></div>';
		}
		echo '</div>';
		if ( $lib['scanned'] < $lib['total'] ) {
			echo '<p class="description">' . esc_html( sprintf( '%s عکس آخر بررسی شد.', $n( $lib['scanned'] ) ) ) . '</p>';
		}
		echo '<p class="description">' . esc_html( 'آخرین بررسی: ' . wp_date( 'Y/m/d H:i', $lib['time'] ) ) . ' — <a href="' . esc_url( add_query_arg( 'rescan', 1 ) ) . '">بررسی دوباره</a></p>';
		if ( $lib['heavy'] ) {
			echo '<details><summary><strong>' . esc_html( 'سنگین‌ترین عکس‌ها (' . $n( count( $lib['heavy'] ) ) . ')' ) . '</strong></summary><p class="description">این فایل‌های اصلی‌اند؛ وردپرس در صفحه معمولاً اندازه کوچک‌تر را نشان می‌دهد، ولی اگر عکسی با «اندازه کامل» در صفحه گذاشته شده، همین فایل دانلود می‌شود. با افزونه بهینه‌ساز فشرده کنید یا عکس کوچک‌تر بارگذاری کنید.</p><table class="widefat striped"><thead><tr><th></th><th>عکس</th><th>حجم</th><th>ابعاد</th><th>پیوست به</th></tr></thead><tbody>';
			foreach ( $lib['heavy'] as $h ) {
				$th = wp_get_attachment_image( $h['id'], array( 48, 48 ) );
				echo '<tr><td>' . $th . '</td><td><a href="' . esc_url( $edit( $h['id'] ) ) . '">' . esc_html( get_the_title( $h['id'] ) ) . '</a></td><td>' . esc_html( $n( $h['kb'] ) . ' KB' ) . '</td><td dir="ltr">' . esc_html( $h['w'] . '×' . $h['h'] ) . '</td><td>' . ( $h['parent'] ? '<a href="' . esc_url( get_permalink( $h['parent'] ) ) . '" target="_blank">' . esc_html( get_the_title( $h['parent'] ) ) . '</a>' : '—' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</tbody></table></details>';
		}
		if ( $lib['no_alt'] ) {
			echo '<p>' . esc_html( $n( $lib['no_alt'] ) . ' عکس متن جایگزین ندارند.' ) . ' <a href="' . esc_url( admin_url( 'upload.php?mode=list' ) ) . '">کتابخانه رسانه</a> — برای عکس‌های داخل هر صفحه، در گزارش همان صفحه (بخش تصاویر) متن جایگزین با هوش مصنوعی ساخته و اعمال می‌شود.</p>';
		}
		echo '</section>';

		// Published pages.
		$pg = get_transient( 'ssai_images_pages' );
		echo '<section class="ssai-card"><h2>صفحه‌های منتشرشده</h2><p class="description">صفحه اصلی و صفحه‌های پربازدید از گوگل (یا آخرین صفحه‌ها) باز می‌شوند و عکس‌هایشان بررسی می‌شود: عکس اول صفحه که معمولاً بزرگ‌ترین بخش بالای صفحه (LCP) است نباید تنبل (lazy) بارگذاری شود؛ عکس بدون width و height باعث جابه‌جایی صفحه هنگام بارگذاری (CLS) می‌شود.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="ssai_images_pages">';
		wp_nonce_field( 'ssai_images_pages' );
		echo '<button class="button button-primary">' . ( is_array( $pg ) ? 'بررسی دوباره صفحه‌ها' : 'بررسی ۱۲ صفحه' ) . '</button></form>';
		if ( is_array( $pg ) ) {
			echo '<p class="description">' . esc_html( 'آخرین بررسی: ' . wp_date( 'Y/m/d H:i', $pg['time'] ) ) . '</p><table class="widefat striped"><thead><tr><th>صفحه</th><th>عکس اول تنبل (LCP)</th><th>بدون width/height</th><th>عکس سنگین در صفحه</th></tr></thead><tbody>';
			foreach ( $pg['pages'] as $p ) {
				echo '<tr><td><a href="' . esc_url( get_permalink( $p['id'] ) ) . '" target="_blank">' . esc_html( get_the_title( $p['id'] ) ) . '</a></td>';
				if ( ! empty( $p['error'] ) ) {
					echo '<td colspan="3">' . esc_html( 'باز نشد: ' . $p['error'] ) . '</td></tr>';
					continue;
				}
				echo '<td>' . ( '' !== $p['lazy_first'] ? '<span style="color:#b32d2e">✗ بله</span><br><code dir="ltr" style="font-size:11px">' . esc_html( basename( strtok( $p['lazy_first'], '?' ) ) ) . '</code><br><span class="description">در المنتور: ویجت عکس › پیشرفته › غیرفعال کردن بارگذاری تنبل؛ یا در افزونه کش/بهینه‌ساز، عکس‌های بالای صفحه را از lazy load مستثنا کنید.</span>' : '<span style="color:#008a20">✓</span>' ) . '</td>';
				echo '<td>' . ( $p['no_size_count'] ? esc_html( $n( $p['no_size_count'] ) . ' عکس' ) . '<br><code dir="ltr" style="font-size:11px">' . esc_html( implode( ', ', array_map( function ( $x ) { return basename( strtok( $x, '?' ) ); }, array_slice( $p['no_size'], 0, 3 ) ) ) ) . '</code>' : '<span style="color:#008a20">✓</span>' ) . '</td>';
				echo '<td>';
				if ( $p['heavy'] ) {
					foreach ( array_slice( $p['heavy'], 0, 3 ) as $h ) {
						echo '<code dir="ltr" style="font-size:11px">' . esc_html( basename( strtok( $h['src'], '?' ) ) ) . '</code> ' . esc_html( $n( $h['kb'] ) . ' KB' ) . '<br>';
					}
				} else {
					echo '<span style="color:#008a20">✓</span>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</section></div>';
	}

	/** Count of problems for the dashboard (from cached data only). */
	public static function summary() {
		$lib = get_transient( 'ssai_images_lib' );
		$pg  = get_transient( 'ssai_images_pages' );
		$lazy = 0;
		foreach ( is_array( $pg ) ? $pg['pages'] : array() as $p ) {
			$lazy += empty( $p['error'] ) && '' !== $p['lazy_first'] ? 1 : 0;
		}
		return array( 'heavy' => is_array( $lib ) ? $lib['heavy_count'] : null, 'no_modern' => is_array( $lib ) ? $lib['no_modern'] : null, 'lazy' => $lazy );
	}
}
