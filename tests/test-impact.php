<?php
require_once SSAI_DIR . 'includes/class-ssai-impact.php';
// 70 days of data: 10 clicks/day before the change, 15 after; position 8 -> 6.
$change = gmmktime( 12, 0, 0, 10, 1, 2026 );
$series = array();
for ( $d = -35; $d <= 40; $d++ ) {
	$t                            = $change + $d * 86400;
	$after                        = $d >= 0;
	$series[ gmdate( 'Y-m-d', $t ) ] = array( $after ? 15 : 10, 100, ( $after ? 6 : 8 ) * 100 );
}
$m = SSAI_Impact::measure( $series, $change, $change + 40 * 86400 );
eq( $m['days'], 28, 'full window when enough data' );
ok( $m['done'], 'measurement complete' );
eq( $m['before']['clicks'], 280, 'clicks before' );
eq( $m['after']['clicks'], 420, 'clicks after (skips 3 days)' );
eq( round( $m['after']['pos'], 1 ), 6.0, 'position after' );
$m = SSAI_Impact::measure( $series, $change, $change + 15 * 86400 );
eq( $m['days'], 10, 'partial window uses equal days on both sides' );
ok( ! $m['done'], 'partial not done' );
eq( $m['before']['clicks'], 100, 'partial before matches length' );
$m = SSAI_Impact::measure( $series, $change, $change + 8 * 86400 );
ok( null === $m['before'], 'too early' );
eq( SSAI_Impact::pct( 0, 5 ), null, 'no percentage from zero' );
// Imported export that ends 5 days after the change: the days after it are unknown, not zero.
$imp = array();
for ( $d = -40; $d <= 5; $d++ ) {
	$imp[ gmdate( 'Y-m-d', $change + $d * 86400 ) ] = array( 12, 100, 500 );
}
$m = SSAI_Impact::measure( $imp, $change, $change + 60 * 86400 );
ok( null === $m['before'] && ! empty( $m['nodata'] ), 'export ending soon after the change is not measured as a drop' );
$m = SSAI_Impact::measure( array(), $change );
ok( null === $m['before'], 'no series, no measurement' );
// Export covering 20 days after the change: compare 17 days on both sides.
$imp = array();
for ( $d = -40; $d <= 20; $d++ ) {
	$imp[ gmdate( 'Y-m-d', $change + $d * 86400 ) ] = array( 10, 100, 500 );
}
$m = SSAI_Impact::measure( $imp, $change, $change + 90 * 86400 );
eq( $m['days'], 18, 'window limited to the days the export covers' );
eq( $m['after']['clicks'], $m['before']['clicks'], 'equal traffic shows no change' );
