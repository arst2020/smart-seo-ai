<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Optional module: expert review (E-E-A-T) for sensitive topics – medical, legal, financial.
 * Each page can name the expert who reviewed it and when; shown on the page and in the schema
 * (reviewedBy, lastReviewed), with a list of pages that are overdue for a new review.
 */
class SSAI_Review {

	const OPT     = 'ssai_review';
	const SLUG    = 'smart-seo-ai-review';
	const M_BY    = '_ssai_reviewed_by';
	const M_ON    = '_ssai_reviewed_on';
	const U_TITLE = 'ssai_job_title';
	const U_CRED  = 'ssai_credential';
	const U_URL   = 'ssai_profile_url';
	const U_SAME  = 'ssai_same_as';

	public static function settings() {
		$o = get_option( self::OPT );
		return wp_parse_args(
			is_array( $o ) ? $o : array(),
			array(
				'on'        => 0,
				'types'     => array( 'page', 'post' ),
				'page_type' => 'WebPage', // WebPage | MedicalWebPage.
				'box'       => 'after',   // after | before | none (use the [ssai_reviewed] shortcode).
				'label'     => 'بازبینی علمی',
				'months'    => 12,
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
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_box' ) );
		add_action( 'save_post', array( __CLASS__, 'save_post' ), 10, 2 );
		add_filter( 'the_content', array( __CLASS__, 'content' ), 20 );
		add_shortcode( 'ssai_reviewed', array( __CLASS__, 'shortcode' ) );
		add_filter( 'ssai_schema_graph', array( __CLASS__, 'schema' ), 20, 2 );
		add_action( 'show_user_profile', array( __CLASS__, 'user_fields' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'user_fields' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_user' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_user' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 49 );
	}

	/** Users who can be chosen as reviewers: anyone with a job title filled in. */
	public static function reviewers() {
		return get_users( array( 'meta_key' => self::U_TITLE, 'meta_compare' => '!=', 'meta_value' => '', 'orderby' => 'display_name' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
	}

	/** [ user, date ] for a post, or null. */
	public static function of( $post_id ) {
		$by = (int) get_post_meta( $post_id, self::M_BY, true );
		$on = (string) get_post_meta( $post_id, self::M_ON, true );
		$u  = $by ? get_userdata( $by ) : null;
		return $u ? array( $u, preg_match( '/^\d{4}-\d{2}-\d{2}$/', $on ) ? $on : '' ) : null;
	}

	public static function covered( $post ) {
		return in_array( get_post_type( $post ), (array) self::settings()['types'], true );
	}

	/* ------------------------------------------------------------ Editor */

	public static function meta_box() {
		foreach ( (array) self::settings()['types'] as $pt ) {
			add_meta_box( 'ssai-review', 'بازبینی تخصصی (E-E-A-T)', array( __CLASS__, 'box' ), $pt, 'side' );
		}
	}

	public static function box( $post ) {
		$r   = self::of( $post->ID );
		$all = self::reviewers();
		wp_nonce_field( 'ssai_review_' . $post->ID, 'ssai_review_nonce' );
		if ( ! $all ) {
			echo '<p>هنوز بازبین تعریف نشده. در <a href="' . esc_url( admin_url( 'users.php' ) ) . '">کاربران</a> برای متخصص «عنوان تخصصی» را پر کنید.</p>';
			return;
		}
		echo '<p><label for="ssai-rev-by">بازبین</label><br><select id="ssai-rev-by" name="ssai_review_by" style="width:100%"><option value="0">— بدون بازبینی —</option>';
		foreach ( $all as $u ) {
			echo '<option value="' . (int) $u->ID . '" ' . selected( $r && $r[0]->ID === $u->ID, true, false ) . '>' . esc_html( $u->display_name . ' — ' . get_user_meta( $u->ID, self::U_TITLE, true ) ) . '</option>';
		}
		echo '</select></p>';
		echo '<p><label for="ssai-rev-on">تاریخ آخرین بازبینی</label><br><input type="date" id="ssai-rev-on" name="ssai_review_on" value="' . esc_attr( $r ? $r[1] : '' ) . '" dir="ltr"></p>';
		echo '<p><label><input type="checkbox" name="ssai_review_today" value="1"> همین الان بازبینی شد (تاریخ امروز)</label></p>';
		echo '<p class="description">فقط وقتی ثبت کنید که متخصص واقعاً متن را خوانده و تأیید کرده است؛ این اطلاعات روی صفحه و در Schema نمایش داده می‌شود.</p>';
	}

	public static function save_post( $post_id, $post ) {
		if ( ! isset( $_POST['ssai_review_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['ssai_review_nonce'] ) ), 'ssai_review_' . $post_id ) || ! current_user_can( 'edit_post', $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$by = isset( $_POST['ssai_review_by'] ) ? absint( $_POST['ssai_review_by'] ) : 0;
		if ( ! $by ) {
			delete_post_meta( $post_id, self::M_BY );
			delete_post_meta( $post_id, self::M_ON );
			return;
		}
		$on = ! empty( $_POST['ssai_review_today'] ) ? wp_date( 'Y-m-d' ) : ( isset( $_POST['ssai_review_on'] ) ? sanitize_text_field( wp_unslash( $_POST['ssai_review_on'] ) ) : '' );
		update_post_meta( $post_id, self::M_BY, $by );
		update_post_meta( $post_id, self::M_ON, preg_match( '/^\d{4}-\d{2}-\d{2}$/', $on ) ? $on : wp_date( 'Y-m-d' ) );
	}

	/* ------------------------------------------------------------ Reviewer profile */

	public static function user_fields( $user ) {
		if ( ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}
		$f = array(
			self::U_TITLE => array( 'عنوان تخصصی', 'مثلاً «جراح و دندانپزشک»، «وکیل پایه یک دادگستری» — با پر کردن این، کاربر در فهرست بازبین‌ها می‌آید', '' ),
			self::U_CRED  => array( 'مدرک / شماره پروانه', 'مثلاً «شماره نظام پزشکی ۱۲۳۴۵»', '' ),
			self::U_URL   => array( 'صفحه معرفی', 'آدرس صفحه «درباره» یا رزومه این شخص در سایت', 'ltr' ),
			self::U_SAME  => array( 'پروفایل‌های دیگر', 'آدرس‌های LinkedIn، پروفایل نظام پزشکی، ویکی‌پدیا و… (هر خط یکی)', 'ltr' ),
		);
		echo '<h2>بازبینی تخصصی (Smart SEO AI)</h2><table class="form-table" role="presentation">';
		wp_nonce_field( 'ssai_review_user', 'ssai_review_user_nonce' );
		foreach ( $f as $k => $x ) {
			$v = (string) get_user_meta( $user->ID, $k, true );
			echo '<tr><th><label for="' . esc_attr( $k ) . '">' . esc_html( $x[0] ) . '</label></th><td>';
			if ( self::U_SAME === $k ) {
				echo '<textarea id="' . esc_attr( $k ) . '" name="' . esc_attr( $k ) . '" rows="3" class="regular-text" dir="ltr">' . esc_textarea( $v ) . '</textarea>';
			} else {
				echo '<input type="text" id="' . esc_attr( $k ) . '" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '" class="regular-text"' . ( $x[2] ? ' dir="ltr"' : '' ) . '>';
			}
			echo '<p class="description">' . esc_html( $x[1] ) . '</p></td></tr>';
		}
		echo '</table>';
	}

	public static function save_user( $user_id ) {
		if ( ! isset( $_POST['ssai_review_user_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['ssai_review_user_nonce'] ) ), 'ssai_review_user' ) || ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		foreach ( array( self::U_TITLE, self::U_CRED ) as $k ) {
			update_user_meta( $user_id, $k, isset( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : '' );
		}
		update_user_meta( $user_id, self::U_URL, isset( $_POST[ self::U_URL ] ) ? esc_url_raw( wp_unslash( $_POST[ self::U_URL ] ) ) : '' );
		$same = isset( $_POST[ self::U_SAME ] ) ? preg_split( '/\s+/', sanitize_textarea_field( wp_unslash( $_POST[ self::U_SAME ] ) ) ) : array();
		update_user_meta( $user_id, self::U_SAME, implode( "\n", array_filter( array_map( 'esc_url_raw', $same ) ) ) );
	}

	/* ------------------------------------------------------------ Front end */

	public static function box_html( $post_id ) {
		$r = self::of( $post_id );
		if ( ! $r ) {
			return '';
		}
		list( $u, $on ) = $r;
		$s     = self::settings();
		$title = (string) get_user_meta( $u->ID, self::U_TITLE, true );
		$cred  = (string) get_user_meta( $u->ID, self::U_CRED, true );
		$url   = (string) get_user_meta( $u->ID, self::U_URL, true );
		$name  = '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $u->display_name ) . '</a>' : esc_html( $u->display_name );
		return '<aside class="ssai-reviewed" style="border:1px solid #e2e8f0;border-radius:10px;padding:10px 14px;margin:1.5em 0;font-size:.95em">'
			. '<strong>' . esc_html( $s['label'] ) . ':</strong> ' . $name
			. ( '' !== $title ? '، ' . esc_html( $title ) : '' )
			. ( '' !== $cred ? ' <span style="opacity:.75">(' . esc_html( $cred ) . ')</span>' : '' )
			. ( '' !== $on ? '<br><span style="opacity:.75">آخرین بازبینی: <time datetime="' . esc_attr( $on ) . '">' . esc_html( wp_date( get_option( 'date_format' ), strtotime( $on . ' 12:00:00' ) ) ) . '</time></span>' : '' )
			. '</aside>';
	}

	public static function content( $html ) {
		$s = self::settings();
		if ( 'none' === $s['box'] || ! is_singular() || ! in_the_loop() || ! is_main_query() || ! self::covered( get_the_ID() ) || false !== strpos( $html, 'ssai-reviewed' ) ) {
			return $html;
		}
		$box = self::box_html( get_the_ID() );
		return '' === $box ? $html : ( 'before' === $s['box'] ? $box . $html : $html . $box );
	}

	public static function shortcode() {
		return is_singular() ? self::box_html( get_the_ID() ) : '';
	}

	/** reviewedBy / lastReviewed on the page node (and MedicalWebPage when chosen). */
	public static function schema( $g, $ctx ) {
		if ( empty( $ctx['type'] ) || 'post' !== $ctx['type'] || empty( $ctx['id'] ) || ! self::covered( (int) $ctx['id'] ) ) {
			return $g;
		}
		$r = self::of( (int) $ctx['id'] );
		$s = self::settings();
		foreach ( $g as $i => $node ) {
			if ( ! isset( $node['@id'] ) || ! preg_match( '/#webpage$/', (string) $node['@id'] ) ) {
				continue;
			}
			if ( 'MedicalWebPage' === $s['page_type'] && 'WebPage' === $node['@type'] ) {
				$g[ $i ]['@type'] = 'MedicalWebPage';
			}
			if ( $r ) {
				list( $u, $on ) = $r;
				$p = array( '@type' => 'Person', 'name' => $u->display_name );
				$t = (string) get_user_meta( $u->ID, self::U_TITLE, true );
				$c = (string) get_user_meta( $u->ID, self::U_CRED, true );
				$l = (string) get_user_meta( $u->ID, self::U_URL, true );
				$m = array_values( array_filter( preg_split( '/\s+/', (string) get_user_meta( $u->ID, self::U_SAME, true ) ) ) );
				if ( '' !== $t ) {
					$p['jobTitle'] = $t;
				}
				if ( '' !== $c ) {
					$p['hasCredential'] = array( '@type' => 'EducationalOccupationalCredential', 'name' => $c );
				}
				if ( '' !== $l ) {
					$p['url'] = $l;
				}
				if ( $m ) {
					$p['sameAs'] = $m;
				}
				$g[ $i ]['reviewedBy'] = $p;
				if ( '' !== $on ) {
					$g[ $i ]['lastReviewed'] = $on;
				}
			}
			break;
		}
		return $g;
	}

	/* ------------------------------------------------------------ Overview */

	/** Published pages of the covered types: [ never, overdue, ok ] lists of post ids. */
	public static function status() {
		$s      = self::settings();
		$limit  = wp_date( 'Y-m-d', strtotime( '-' . max( 1, (int) $s['months'] ) . ' months' ) );
		$out    = array( 'never' => array(), 'overdue' => array(), 'ok' => array() );
		$ids    = get_posts( array( 'post_type' => (array) $s['types'], 'post_status' => 'publish', 'numberposts' => 2000, 'fields' => 'ids' ) );
		foreach ( $ids as $id ) {
			$r = self::of( $id );
			if ( ! $r ) {
				$out['never'][] = $id;
			} elseif ( '' === $r[1] || $r[1] < $limit ) {
				$out['overdue'][] = $id;
			} else {
				$out['ok'][] = $id;
			}
		}
		return $out;
	}

	public static function menu() {
		add_submenu_page( 'smart-seo-ai', 'بازبینی تخصصی صفحه‌ها', 'بازبینی تخصصی', 'ssai_pages', self::SLUG, array( __CLASS__, 'page' ) );
	}

	public static function page() {
		if ( ! current_user_can( 'ssai_pages' ) ) {
			return;
		}
		$st = self::status();
		$s  = self::settings();
		$n  = function ( $x ) { return number_format_i18n( count( $x ) ); };
		$row = function ( $id ) {
			$r = self::of( $id );
			echo '<tr><td><a href="' . esc_url( get_edit_post_link( $id ) ) . '">' . esc_html( get_the_title( $id ) ) . '</a></td><td>' . esc_html( $r ? $r[0]->display_name : '—' ) . '</td><td dir="ltr" style="text-align:right">' . esc_html( $r && $r[1] ? $r[1] : '—' ) . '</td></tr>';
		};
		?>
		<div class="wrap ssai" dir="rtl">
			<h1>بازبینی تخصصی صفحه‌ها</h1>
			<p class="description">برای موضوع‌های حساس (پزشکی، حقوقی، مالی) گوگل به تخصص و اعتبار نویسنده و بازبین اهمیت زیادی می‌دهد. برای هر صفحه در ویرایشگر، بازبین و تاریخ بازبینی را ثبت کنید؛ روی صفحه نمایش داده می‌شود و در Schema (reviewedBy و lastReviewed) می‌آید. صفحه‌هایی که بیش از <?php echo esc_html( number_format_i18n( $s['months'] ) ); ?> ماه بازبینی نشده‌اند «نیازمند بازبینی» حساب می‌شوند.
				<?php if ( current_user_can( 'ssai_settings' ) ) : ?><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . SSAI_More::SLUG . '&tab=modules' ) ); ?>">تنظیمات</a><?php endif; ?></p>
			<?php if ( ! self::reviewers() ) : ?>
				<div class="notice notice-warning inline"><p>هنوز بازبینی تعریف نشده است. در <a href="<?php echo esc_url( admin_url( 'users.php' ) ); ?>">کاربران</a> پروفایل متخصص را باز کنید و «عنوان تخصصی» را پر کنید.</p></div>
			<?php endif; ?>
			<div class="ssai-tiles" style="margin-bottom:16px">
				<div class="ssai-tile ssai-tile-good"><span class="ssai-tile-label">بازبینی‌شده و به‌روز</span><strong><?php echo esc_html( $n( $st['ok'] ) ); ?></strong></div>
				<div class="ssai-tile ssai-tile-warning"><span class="ssai-tile-label">نیازمند بازبینی دوباره</span><strong><?php echo esc_html( $n( $st['overdue'] ) ); ?></strong></div>
				<div class="ssai-tile"><span class="ssai-tile-label">بدون بازبینی</span><strong><?php echo esc_html( $n( $st['never'] ) ); ?></strong></div>
			</div>
			<?php foreach ( array( 'overdue' => 'نیازمند بازبینی دوباره', 'never' => 'بدون بازبینی', 'ok' => 'بازبینی‌شده' ) as $k => $label ) : ?>
				<?php if ( $st[ $k ] ) : ?>
					<section class="ssai-card"><h2><?php echo esc_html( $label ); ?></h2>
						<table class="widefat striped"><thead><tr><th>صفحه</th><th>بازبین</th><th>تاریخ</th></tr></thead><tbody>
						<?php foreach ( array_slice( $st[ $k ], 0, 200 ) as $id ) { $row( $id ); } ?>
						</tbody></table>
					</section>
				<?php endif; ?>
			<?php endforeach; ?>
		</div>
		<?php
	}
}
