<?php
require_once SSAI_DIR . 'includes/class-ssai-decay.php';
ok( false !== strpos( SSAI_Decay::why( array( 'prev_pos' => 4, 'pos' => 9, 'prev_impr' => 1000, 'impr' => 600, 'prev_clicks' => 50, 'clicks' => 20 ) ), 'جایگاه افت' ), 'position drop explained' );
ok( false !== strpos( SSAI_Decay::why( array( 'prev_pos' => 4, 'pos' => 4.5, 'prev_impr' => 1000, 'impr' => 500, 'prev_clicks' => 50, 'clicks' => 25 ) ), 'فصلی' ), 'demand drop explained' );
ok( false !== strpos( SSAI_Decay::why( array( 'prev_pos' => 4, 'pos' => 4.2, 'prev_impr' => 1000, 'impr' => 980, 'prev_clicks' => 50, 'clicks' => 30 ) ), 'عنوان' ), 'CTR drop explained' );
$pages = array( 'a' => array( 80, 900, 3.1, 'u1' ), 'b' => array( 10, 300, 9, 'u2' ) );
ok( false !== strpos( SSAI_Decay::advice( $pages, 90 ), 'برنده' ), 'clear winner advice' );
$pages = array( 'a' => array( 2, 400, 14, 'u1' ), 'b' => array( 1, 300, 18, 'u2' ) );
ok( false !== strpos( SSAI_Decay::advice( $pages, 3 ), 'ادغام' ), 'merge advice when no page on page one' );
