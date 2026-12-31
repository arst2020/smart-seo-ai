<?php
// Chrome extension data: flags per query from Search Console query+page rows.
require_once SSAI_DIR . 'includes/class-ssai-ext.php';
$rows = array(
	array( 'keys' => array( 'near q', 'https://x.ir/a' ), 'clicks' => 3, 'impressions' => 200, 'position' => 12.0 ),
	array( 'keys' => array( 'low ctr', 'https://x.ir/b' ), 'clicks' => 2, 'impressions' => 1000, 'position' => 2.0 ),
	array( 'keys' => array( 'two pages', 'https://x.ir/a' ), 'clicks' => 5, 'impressions' => 60, 'position' => 5.0 ),
	array( 'keys' => array( 'two pages', 'https://x.ir/b' ), 'clicks' => 1, 'impressions' => 40, 'position' => 9.0 ),
	array( 'keys' => array( 'two pages', 'https://x.ir/c' ), 'clicks' => 0, 'impressions' => 2, 'position' => 40.0 ),
	array( 'keys' => array( 'fine', 'https://x.ir/a' ), 'clicks' => 30, 'impressions' => 100, 'position' => 1.5 ),
);
$a = SSAI_Ext::analyze( $rows );
eq( array( 'near' ), $a['queries']['near q']['flags'], 'ext: position 8-20 with impressions = near page one' );
eq( array( 'ctr' ), $a['queries']['low ctr']['flags'], 'ext: CTR far below the usual for its position' );
eq( array( 'cannibal' ), $a['queries']['two pages']['flags'], 'ext: two pages with real impressions on one query' );
eq( 2, count( $a['queries']['two pages']['pages'] ), 'ext: tiny third page not counted as competing' );
eq( 7.3, $a['queries']['two pages']['position'], 'ext: impression-weighted position' );
eq( array(), $a['queries']['fine']['flags'], 'ext: healthy query not flagged' );
eq( array( 'near' => 1, 'ctr' => 1, 'cannibal' => 1 ), $a['counts'], 'ext: counts' );
eq( 'low ctr', key( $a['queries'] ), 'ext: sorted by impressions' );
