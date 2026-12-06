<?php
require_once SSAI_DIR . 'includes/class-ssai-bing.php';
eq( SSAI_Bing::ts( '/Date(1399014000000-0700)/' ), 1399014000, 'Bing date parsed' );
$now  = 1800000000;
$rows = array(
	array( 'Date' => '/Date(' . ( $now - 86400 * 3 ) . '000)/', 'Query' => 'a', 'Clicks' => 2, 'Impressions' => 10, 'AvgImpressionPosition' => 4 ),
	array( 'Date' => '/Date(' . ( $now - 86400 * 10 ) . '000)/', 'Query' => 'a', 'Clicks' => 1, 'Impressions' => 30, 'AvgImpressionPosition' => 8 ),
	array( 'Date' => '/Date(' . ( $now - 86400 * 40 ) . '000)/', 'Query' => 'a', 'Clicks' => 9, 'Impressions' => 9, 'AvgImpressionPosition' => 1 ),
	array( 'Date' => '/Date(' . ( $now - 86400 * 2 ) . '000)/', 'Query' => 'b', 'Clicks' => 0, 'Impressions' => 50, 'AvgImpressionPosition' => 20 ),
);
$s = SSAI_Bing::sum( $rows, 'Query', $now - 28 * 86400, $now );
eq( $s[0]['key'], 'a', 'sorted by clicks' );
eq( $s[0]['clicks'], 3, 'old rows excluded' );
eq( $s[0]['pos'], 7.0, 'impression-weighted position' );
