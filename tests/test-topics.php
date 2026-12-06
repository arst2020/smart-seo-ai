<?php
require_once SSAI_DIR . 'includes/class-ssai-topics.php';
require_once SSAI_DIR . 'includes/class-ssai-content.php';
if ( ! function_exists( 'html_entity_decode_x' ) ) {
	function html_entity_decode_x() {}
}
$q     = array( array( 'لمینت دندان', 10, 500, 6.0 ), array( 'هزینه لمینت', 5, 300, 9.0 ), array( 'ایمپلنت', 1, 200, 15.0 ) );
$pages = array( array( 'id' => 5, 'url' => '/laminate/', 'title' => 'L', 'kw' => '' ), array( 'id' => 6, 'url' => '/price/', 'title' => 'P', 'kw' => '' ) );
$ai    = array(
	array( 'name' => 'لمینت', 'queries' => array( 'لمینت دندان', 'هزينه لمینت', 'ساختگی' ), 'pillar' => 'https://www.example.ir/laminate', 'members' => array( '/price/', '/laminate/', '/nope/' ), 'gaps' => array( array( 'title' => 'مراقبت بعد از لمینت', 'query' => 'مراقبت لمینت' ) ), 'links' => array( array( 'from' => '/price/', 'to' => '/laminate/', 'anchor' => 'لمینت' ), array( 'from' => '/x/', 'to' => '/laminate/' ) ) ),
	array( 'name' => 'تکراری', 'queries' => array( 'لمینت دندان' ) ),
);
$t = SSAI_Topics::clean( $ai, $q, $pages );
eq( count( $t ), 1, 'topic with only already-used queries dropped' );
eq( count( $t[0]['queries'] ), 2, 'invented query removed, Arabic ي matched' );
eq( $t[0]['impr'], 800, 'topic impressions summed' );
eq( $t[0]['pillar'], 5, 'pillar resolved from full URL' );
eq( $t[0]['members'], array( 6 ), 'members exclude pillar and unknown urls' );
eq( count( $t[0]['links'] ), 1, 'links to unknown pages removed' );
