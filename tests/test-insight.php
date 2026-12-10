<?php
require_once SSAI_DIR . 'includes/class-ssai-insight.php';
$now  = array( 'a' => array( 30, 500, 4.0 ), 'b' => array( 2, 300, 12.0 ), 'c' => array( 10, 100, 3.0 ) );
$prev = array( 'a' => array( 10, 450, 6.0 ), 'b' => array( 9, 310, 8.0 ), 'd' => array( 5, 80, 9.0 ) );
$m    = SSAI_Insight::movers( $now, $prev, 5, 'page' );
eq( $m['up'][0]['page'], 'a', 'biggest gain first' );
eq( $m['down'][0]['page'], 'b', 'biggest loss first' );
ok( ! isset( $m['up'][0]['diff'] ), 'helper field removed' );
$t = SSAI_Insight::totals( $now );
eq( $t['clicks'], 42, 'total clicks' );
eq( $t['ctr_pct'], 4.67, 'CTR percent' );
$r = SSAI_Insight::clean(
	array(
		'summary'  => '<b>خلاصه</b>',
		'happened' => array( array( 'what' => 'افت', 'confidence' => 'sure' ), array( 'why' => 'no what' ) ),
		'actions'  => array( array( 'priority' => 2, 'title' => 'دوم', 'tool' => 'hack', 'page' => 'http://x' ), array( 'priority' => 1, 'title' => 'اول', 'tool' => 'decay', 'page' => '/a/' ) ),
		'watch'    => 'not a list',
	)
);
eq( $r['summary'], 'خلاصه', 'tags stripped' );
eq( count( $r['happened'] ), 1, 'item without text dropped' );
eq( $r['happened'][0]['confidence'], 'medium', 'unknown confidence normalised' );
eq( $r['actions'][0]['title'], 'اول', 'actions sorted by priority' );
eq( $r['actions'][1]['tool'], '', 'unknown tool removed' );
eq( $r['actions'][1]['page'], '', 'non-path page removed' );
eq( $r['watch'], array(), 'bad list becomes empty' );
eq( SSAI_Insight::brief( $r, 1 ), array( 'خلاصه', '1. اول (/a/)' ), 'brief for weekly report' );
