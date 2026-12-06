<?php
require_once SSAI_DIR . 'includes/class-ssai-weekly.php';
if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $f, $t = null ) { return gmdate( $f, null === $t ? time() : $t ); }
}
$d = array(
	'site' => 'Test', 'url' => 'https://example.ir/',
	'gsc'  => array( 'now' => array( 'clicks' => 120, 'impr' => 4000, 'pos' => 8.2 ), 'prev' => array( 'clicks' => 100, 'impr' => 4100, 'pos' => 8.9 ) ),
	'up'   => array( 'https://example.ir/a/' => array( 15, 5, 20 ) ),
	'down' => array( 'https://example.ir/%D8%A8/' => array( -9, 12, 3 ) ),
	'gone' => array( 'https://example.ir/old/' ),
	'404'  => array( (object) array( 'uri' => '/missing', 'hits' => 7 ) ),
	'changes' => 3,
	'audit' => array( 'score' => 74, 'errors' => 5, 'orphans' => 2, 'broken' => 1, 'time' => time() ),
);
$l    = SSAI_Weekly::lines( $d );
$text = implode( "\n", array_map( function ( $x ) { return $x[0]; }, $l ) );
ok( false !== strpos( $text, '+20٪' ), 'click change percent' );
ok( false !== strpos( $text, '/ب/' ), 'Persian path decoded' );
ok( false !== strpos( $text, '/missing' ), '404 listed' );
ok( false !== strpos( SSAI_Weekly::telegram_text( $l ), '<b>' ), 'Telegram text has bold headings' );
ok( false !== strpos( SSAI_Weekly::html( $l ), 'dir="rtl"' ), 'email is RTL HTML' );
ok( mb_strlen( SSAI_Weekly::telegram_text( array_fill( 0, 900, array( 'خط طولانی برای آزمایش محدودیت', '' ) ) ) ) <= 4000, 'Telegram message within limit' );
