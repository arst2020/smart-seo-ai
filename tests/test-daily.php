<?php
require_once SSAI_DIR . 'includes/class-ssai-gsc-import.php';
delete_option( SSAI_GSC_Import::DAILY );
update_option( SSAI_GSC_Import::DAILY, array() );
$rows = function ( $from, $to, $clicks ) {
	$o = array();
	for ( $t = strtotime( $from . ' UTC' ); $t <= strtotime( $to . ' UTC' ); $t += 86400 ) {
		$o[] = array( 'key' => gmdate( 'Y-m-d', $t ), 'clicks' => $clicks, 'impressions' => 100, 'position' => 8.0 );
	}
	return $o;
};
SSAI_GSC_Import::archive_days( $rows( '2026-09-01', '2026-10-31', 10 ) );
SSAI_GSC_Import::archive_days( $rows( '2026-10-15', '2026-11-30', 20 ) ); // Next weekly export overlaps.
$a = SSAI_GSC_Import::daily();
eq( count( $a ), 91, 'overlapping imports keep every day once' );
eq( $a['2026-09-05'][0], 10, 'older days kept after a new import' );
eq( $a['2026-10-20'][0], 20, 'overlapping days refreshed by the newer export' );
$w = SSAI_GSC_Import::daily_window( '2026-11-01', '2026-11-30' );
eq( array( $w['clicks'], $w['days'], $w['total'] ), array( 600, 30, 30 ), 'month total from the archive' );
$w = SSAI_GSC_Import::daily_window( '2026-11-15', '2026-12-14' );
eq( array( $w['days'], $w['total'] ), array( 16, 30 ), 'coverage reported for partly covered range' );
$gap = $rows( '2026-12-01', '2026-12-05', 3 );
unset( $gap[2] ); // GSC leaves out a day without impressions.
SSAI_GSC_Import::archive_days( array_values( $gap ) );
eq( SSAI_GSC_Import::daily()['2026-12-03'], array( 0, 0, 0 ), 'missing day inside an export is a zero day' );
delete_option( SSAI_GSC_Import::DAILY );
