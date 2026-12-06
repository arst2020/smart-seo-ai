<?php
// Graph building of the graphical site map on a small fake site.
foreach ( array( 'gsc-import', 'gsc', 'admin', 'report', 'map' ) as $c ) {
	require_once SSAI_DIR . 'includes/class-ssai-' . $c . '.php';
}
if ( ! function_exists( 'get_post_types' ) ) {
	function get_post_types( $a = array(), $o = 'names' ) {
		$out = array();
		foreach ( array( 'page', 'post' ) as $n ) {
			$x = new stdClass(); $x->exclude_from_search = false; $out[ $n ] = $x;
		}
		return $out;
	}
	function post_type_exists( $p ) { return true; }
	function get_post_type_object( $t ) { $o = new stdClass(); $o->labels = new stdClass(); $o->labels->singular_name = $t; return $o; }
	function get_object_taxonomies( $pt, $o ) {
		$t = new stdClass(); $t->name = 'category'; $t->public = true; $t->hierarchical = true; $t->labels = new stdClass(); $t->labels->singular_name = 'cat';
		return array( 'category' => $t );
	}
	function get_terms( $a ) { $t = new stdClass(); $t->term_id = 101; $t->name = 'News'; $t->slug = 'news'; $t->parent = 0; $t->taxonomy = 'category'; return array( $t ); }
	function get_term_link( $t ) { return home_url( '/category/' . $t->slug ); }
	function get_edit_term_link( $id, $tx ) { return ''; }
	function wp_get_object_terms( $ids, $tx, $a ) {
		$o = array();
		foreach ( $ids as $id ) { if ( $id >= 20 ) { $r = new stdClass(); $r->object_id = $id; $r->term_id = 101; $o[] = $r; } }
		return $o;
	}
	function get_nav_menu_locations() { return array( 'primary' => 7 ); }
	function wp_get_nav_menu_items( $m ) { $i = new stdClass(); $i->ID = 1; $i->url = home_url( '/about/' ); $i->menu_item_parent = 0; return array( $i ); }
	function wp_get_nav_menus() { return array(); }
	function wp_list_pluck( $l, $f ) { return array(); }
}
$k = function ( $p ) { return SSAI_GSC_Import::url_key( home_url( $p ) ); };
$it = function ( $t, $p, $type, $out = array() ) use ( $k ) {
	return array( 'mod' => 'x', 't' => $t, 'u' => $k( $p ), 'pt' => $type, 's' => 70, 'w' => 500, 'ni' => 0, 'out' => array_map( $k, $out ) );
};
update_option( 'show_on_front', 'page' );
update_option( 'page_on_front', 1 );
update_option( 'page_for_posts', 0 );
update_option( SSAI_Map::OPT, array( 'last' => 1, 'items' => array(
	1  => $it( 'Home', '/', 'page', array( '/a' ) ),
	2  => $it( 'About', '/about', 'page' ),
	3  => $it( 'A', '/a', 'page', array( '/b' ) ),
	4  => $it( 'B', '/b', 'page', array( '/c' ) ),
	5  => $it( 'C', '/c', 'page', array( '/d' ) ),
	6  => $it( 'D', '/d', 'page' ),
	7  => $it( 'Lost', '/lost', 'page' ),
	20 => $it( 'Post', '/p', 'post', array( '/about', 'https://other.com/x' ) ),
) ) );
$g = SSAI_Map::graph();
$n = array();
foreach ( $g['nodes'] as $x ) { $n[ $x['id'] ] = $x; }
eq( $g['root'], 'p1', 'front page is the root' );
eq( $n['p2']['d'], 1, 'menu page depth 1' );
eq( $n['p2']['pr'], 'menu', 'menu page reached by menu' );
eq( $n['p6']['d'], 4, 'content chain depth' );
eq( $n['p6']['st'], 'deep', 'deeper than 3 clicks flagged' );
eq( $n['p7']['st'], 'unreach', 'unlinked page unreachable' );
eq( $n['p20']['st'], 'unreach', 'post in an unlinked category is unreachable' );
eq( $n['p2']['i'], 1, 'content inbound counted' );
eq( $g['stats']['unreach'], 3, 'unreachable count (page, post, category)' );
eq( SSAI_Map::links_in( '<a href="/x">1</a><a href="https://www.example.ir/y/?a=1#z">2</a><a href="https://other.com/">3</a><a href="/f.pdf">4</a><a href="mailto:a@b">5</a>' ), array( 'example.ir/x', 'example.ir/y' ), 'internal links extracted' );
