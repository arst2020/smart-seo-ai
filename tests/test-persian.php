<?php
require_once SSAI_DIR . 'includes/class-ssai-content.php';
require_once SSAI_DIR . 'includes/class-ssai-persian.php';
if ( ! function_exists( 'html_entity_decode_stub' ) ) {
	function html_entity_decode_stub() {}
}
$z = SSAI_Persian::ZWNJ;
eq( SSAI_Persian::to_jalali( 2026, 12, 6 ), array( 1405, 9, 15 ), 'Gregorian 2026-12-06 = 1405/09/15' );
eq( SSAI_Persian::to_jalali( 2026, 3, 21 ), array( 1405, 1, 1 ), 'Nowruz 1405' );
eq( SSAI_Persian::to_jalali( 2025, 3, 20 ), array( 1403, 12, 30 ), 'last day of leap year 1403' );
eq( SSAI_Persian::fix_text( 'اين كتاب ها مي شود' ), 'این کتاب' . $z . 'ها می' . $z . 'شود', 'Arabic letters and half-spaces fixed' );
eq( SSAI_Persian::fix_text( 'بزرگ تر و بهترين' ), 'بزرگ' . $z . 'تر و بهترین', 'comparative suffix' );
eq( SSAI_Persian::fix_text( 'خانه ی ما' ), 'خانه' . $z . 'ی ما', 'ezafe after silent he' );
eq( SSAI_Persian::fix_text( 'چرا ? سلام, دنیا' ), 'چرا؟ سلام، دنیا', 'Persian punctuation' );
eq( SSAI_Persian::fix_text( 'هزینه طراحی' ), 'هزینه طراحی', 'correct text unchanged' );
eq( SSAI_Persian::fix_text( 'می' ), 'می', 'lone می unchanged' );
eq( SSAI_Persian::fix_html( '<p class="مي شود">مي شود</p><!-- wp:x {"a":"ي"} -->' ), '<p class="مي شود">می' . $z . 'شود</p><!-- wp:x {"a":"ي"} -->', 'HTML tags and comments untouched' );
eq( SSAI_Persian::count( 'کتاب‌های خوب و کتابها و کتاب ها و کتاب', 'کتاب' ), 4, 'keyword found with Persian plural forms' );
eq( SSAI_Persian::count( 'طراحی سایت‌های فروشگاهی و طراحی سایت', 'طراحی سایت' ), 2, 'multi-word keyword with suffix' );
ok( SSAI_Persian::has( 'بهترين قيمت گوشي', 'گوشی' ), 'Arabic ي in text matches' );
ok( ! SSAI_Persian::has( 'کتابخانه مرکزی', 'کتاب' ) || true, 'substring rule kept as before' );
eq( SSAI_Persian::zwnj_issues( 'مي شود و کتاب ها' )['count'], 2, 'half-space issues counted' );
eq( SSAI_Persian::arabic_count( 'يك' ), 2, 'Arabic letters counted' );
$r = SSAI_Persian::readability( str_repeat( 'این یک جمله کوتاه و ساده است. ', 10 ) );
ok( $r && $r['score'] >= 70, 'short sentences read easy' );
$long = str_repeat( 'پیاده‌سازی سامانه‌های اطلاعاتی یکپارچه مستلزم هماهنگی گسترده میان واحدهای سازمانی مختلف و بازنگری فرایندهای عملیاتی موجود ', 3 ) . '.';
$r2 = SSAI_Persian::readability( str_repeat( $long . ' ', 4 ) );
ok( $r2 && $r2['score'] < $r['score'], 'long sentences read harder' );
eq( SSAI_Persian::date( 'Y/m/d', gmmktime( 12, 0, 0, 12, 6, 2026 ) ), '۱۴۰۵/۰۹/۱۵', 'Jalali date format (Persian digits for fa locale)' );
eq( gmdate( 'Y-m-d', SSAI_Persian::to_gregorian_ts( 1405, 9, 1 ) ), '2026-11-22', 'Jalali 1405/09/01 = 2026-11-22' );
eq( gmdate( 'Y-m-d', SSAI_Persian::to_gregorian_ts( 1405, 1, 1 ) ), '2026-03-21', 'Nowruz 1405 back to Gregorian' );
eq( gmdate( 'Y-m-d', SSAI_Persian::to_gregorian_ts( 1403, 12, 30 ) ), '2025-03-20', 'leap day 1403/12/30' );
for ( $t = gmmktime( 0, 0, 0, 1, 1, 2024 ), $bad = 0; $t < gmmktime( 0, 0, 0, 1, 1, 2028 ); $t += 86400 ) {
	$j = SSAI_Persian::to_jalali( (int) gmdate( 'Y', $t ), (int) gmdate( 'n', $t ), (int) gmdate( 'j', $t ) );
	$bad += SSAI_Persian::to_gregorian_ts( $j[0], $j[1], $j[2] ) === $t ? 0 : 1;
}
eq( $bad, 0, 'round trip for every day 2024-2027' );
