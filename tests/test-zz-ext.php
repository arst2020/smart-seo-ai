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

// 3.9.1: flags from the main page's position; several pages already in the top 3 are not competing.
$a = SSAI_Ext::analyze( array(
	array( 'keys' => array( 'drag', 'https://x.ir/main' ), 'clicks' => 20, 'impressions' => 215, 'position' => 2.8 ),
	array( 'keys' => array( 'drag', 'https://x.ir/other' ), 'clicks' => 0, 'impressions' => 80, 'position' => 29.9 ),
	array( 'keys' => array( 'brand', 'https://x.ir/' ), 'clicks' => 20, 'impressions' => 73, 'position' => 1.0 ),
	array( 'keys' => array( 'brand', 'https://x.ir/contact' ), 'clicks' => 5, 'impressions' => 70, 'position' => 1.7 ),
	array( 'keys' => array( 'mid', 'https://x.ir/a' ), 'clicks' => 1, 'impressions' => 190, 'position' => 14.1 ),
	array( 'keys' => array( 'mid', 'https://x.ir/b' ), 'clicks' => 3, 'impressions' => 118, 'position' => 9.2 ),
) );
ok( ! in_array( 'near', $a['queries']['drag']['flags'], true ) && ! in_array( 'cannibal', $a['queries']['drag']['flags'], true ), 'ext: main page at 2.8 is not an opportunity or competition' );
eq( 2.8, $a['queries']['drag']['page_pos'], 'ext: main page position kept' );
eq( array(), $a['queries']['brand']['flags'], 'ext: several pages all in the top 3 are fine' );
ok( in_array( 'cannibal', $a['queries']['mid']['flags'], true ), 'ext: two mid pages still competing' );
eq( 'https://x.ir/b', $a['queries']['mid']['main'], 'ext: suggested main page = more clicks' );
ok( method_exists( 'SSAI_Ext', 'post_id' ), 'ext: post lookup with slug fallback exists' );

// 3.10: pages with Google clicks but no calls.
$n = SSAI_Ext::noleads_pick(
	array( 'https://x.ir/a' => array( 200, 3000 ), 'https://x.ir/b' => array( 100, 900 ), 'https://x.ir/c' => array( 40, 500 ), 'https://x.ir/d' => array( 5, 90 ) ),
	array( '/a' => array( 12, 10 ), '/c' => array( 1, 0 ) )
);
eq( 2.9, $n['rate'], 'ext: site rate = Google calls per Google click (%)' );
eq( array( '/b' ), array_column( $n['pages'], 'path' ), 'ext: page with clicks and no calls flagged; pages with any call or few clicks not' );
eq( 2.9, $n['pages'][0]['expected'], 'ext: expected calls from the site rate' );
