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
eq( array( 'top3', 'cannibal' ), $a['queries']['two pages']['flags'], 'ext: two pages with real impressions on one query' );
eq( 2, count( $a['queries']['two pages']['pages'] ), 'ext: tiny third page not counted as competing' );
eq( 7.3, $a['queries']['two pages']['position'], 'ext: impression-weighted position' );
eq( array(), $a['queries']['fine']['flags'], 'ext: healthy query not flagged' );
eq( array( 'near' => 1, 'top3' => 1, 'ctr' => 1, 'cannibal' => 1, 'missing' => 0 ), $a['counts'], 'ext: counts' );
eq( 'low ctr', key( $a['queries'] ), 'ext: sorted by impressions' );
// v2: words, coverage, near-top-3 flag, winners/losers.
require_once SSAI_DIR . 'includes/class-ssai-persian.php';
require_once SSAI_DIR . 'includes/class-ssai-content.php';
$w = SSAI_Ext::words( 'قیمت ایمپلنت‌های دندان در کرج' );
ok( in_array( 'کرج', $w, true ) && ! in_array( 'در', $w, true ), 'ext: search words without stop words' );
eq( 1.0, SSAI_Ext::coverage( SSAI_Ext::words( 'ایمپلنت دندان کرج' ), 'بهترین ایمپلنت‌ دندان در کرج با قیمت مناسب' ), 'ext: all words covered (ZWNJ, suffix)' );
eq( 0.5, SSAI_Ext::coverage( SSAI_Ext::words( 'لمینت کرج' ), 'لمینت دندان سرامیکی' ), 'ext: half covered' );
$a = SSAI_Ext::analyze( array( array( 'keys' => array( 'mid', 'https://x.ir/a' ), 'clicks' => 5, 'impressions' => 300, 'position' => 5.5 ) ) );
ok( in_array( 'top3', $a['queries']['mid']['flags'], true ), 'ext: position 4-8 = near top 3' );
$d = SSAI_Ext::diff( array( 'a' => array( 50, 1000, 3.0 ), 'b' => array( 5, 300, 9.0 ), 'n' => array( 7, 50, 6.0 ) ), array( 'a' => array( 20, 900, 3.2 ), 'b' => array( 25, 320, 5.0 ), 'g' => array( 4, 60, 8.0 ) ) );
eq( 'a', $d['winners'][0]['key'], 'ext: biggest winner first' );
eq( 'b', $d['losers'][0]['key'], 'ext: biggest loser first' );
eq( 'rank_down', $d['losers'][0]['why'], 'ext: loser reason = rank dropped' );
eq( 'new', array_column( $d['winners'], 'why', 'key' )['n'], 'ext: new search' );
eq( 'gone', array_column( $d['losers'], 'why', 'key' )['g'], 'ext: lost search' );
eq( array( 62, 49 ), $d['total']['clicks'], 'ext: total clicks now / before' );
