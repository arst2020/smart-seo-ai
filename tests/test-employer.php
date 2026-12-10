<?php
require_once SSAI_DIR . 'includes/class-ssai-persian.php';
require_once SSAI_DIR . 'includes/class-ssai-employer.php';
if ( ! function_exists( 'date_i18n' ) ) {
	function date_i18n( $f, $t ) { return gmdate( $f, $t ); }
}
// Jalali calendar (default setting): Azar 1405 = 2026-11-22 .. 2026-12-21.
$r = SSAI_Employer::range( '1405-09', 'month' );
eq( $r['cur'], array( '2026-11-22', '2026-12-21' ), 'Jalali month range' );
eq( $r['prev'], array( '2026-10-23', '2026-11-21' ), 'previous Jalali month' );
eq( $r['yoy'], array( '2025-11-22', '2025-12-21' ), 'same month last year' );
$q = SSAI_Employer::range( '1405-12', 'quarter' );
eq( $q['cur'][0], gmdate( 'Y-m-d', SSAI_Persian::to_gregorian_ts( 1405, 10, 1 ) ), 'quarter starts two months earlier' );
eq( $q['prev'][1], gmdate( 'Y-m-d', SSAI_Persian::to_gregorian_ts( 1405, 10, 1 ) - 86400 ), 'previous quarter ends the day before' );
eq( SSAI_Employer::month_add( 1405, 1, -1 ), array( 1404, 12 ), 'month arithmetic across years' );
update_option( SSAI_Persian::OPT, array( 'jalali' => 0, 'slug' => 1, 'checks' => 1 ) );
$g = SSAI_Employer::range( '2026-02', 'month' );
eq( $g['cur'], array( '2026-02-01', '2026-02-28' ), 'Gregorian February' );
eq( $g['prev'], array( '2026-01-01', '2026-01-31' ), 'Gregorian previous month' );
delete_option( SSAI_Persian::OPT );
$ai = SSAI_Employer::clean_ai( array( 'status' => 'great', 'summary' => '<i>ok</i>', 'happened' => array( array( 'text' => 'a', 'reason' => 'b' ), 'bad' ), 'plan' => array( array( 'task' => 't' ) ), 'client_tasks' => array( 'x', '' ) ) );
eq( $ai['status'], 'flat', 'unknown status becomes flat' );
eq( $ai['summary'], 'ok', 'tags stripped' );
eq( count( $ai['happened'] ), 1, 'invalid item dropped' );
eq( $ai['client_tasks'], array( 'x' ), 'empty task dropped' );
$svg = SSAI_Employer::chart( array( 'a' => array( 'label' => 'آذر', 'clicks' => 10, 'days' => 30 ), 'b' => array( 'label' => 'دی', 'clicks' => 20, 'days' => 30 ) ), '#2271b1' );
ok( 0 === strpos( $svg, '<svg' ) && false !== strpos( $svg, 'آذر' ), 'trend chart drawn' );
