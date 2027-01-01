<?php
// Images module: page <img> checks and WebP copy detection.
require_once SSAI_DIR . 'includes/class-ssai-images.php';
if ( ! function_exists( 'wp_get_upload_dir' ) ) {
	function wp_get_upload_dir() { return array( 'basedir' => '/nonexistent' ); }
}
$html = '<html><body><header><img src="/logo.png" width="200" height="60" loading="lazy"></header><main>'
	. '<img src="/hero.jpg" loading="lazy" width="1200" height="600">'
	. '<img src="/a.jpg">'
	. '<img src="/icon.png" width="32" height="32">'
	. '<img src="data:image/gif;base64,R0l" data-src="/b.jpg" class="lazyload">'
	. '<img src="/c.svg">'
	. '</main><footer><img src="/f.jpg"></footer></body></html>';
$i = SSAI_Images::page_issues( $html );
eq( '/hero.jpg', $i['lazy_first'], 'images: first content image lazy-loaded (header logo ignored)' );
eq( array( '/a.jpg', '/b.jpg' ), $i['no_size'], 'images: images without width/height (icons, svg, footer ignored; data-src used)' );
eq( 3, $i['imgs'], 'images: content images counted' );
$i = SSAI_Images::page_issues( '<main><img src="/hero.jpg" width="1000" height="500" fetchpriority="high"><img src="/x.jpg" loading="lazy" width="10" height="10"></main>' );
eq( '', $i['lazy_first'], 'images: eager first image is fine' );
$d = sys_get_temp_dir() . '/ssai-img-' . getmypid();
@mkdir( $d );
touch( $d . '/p.jpg' );
touch( $d . '/p.jpg.webp' );
touch( $d . '/q.png' );
touch( $d . '/q.webp' );
touch( $d . '/r.jpg' );
ok( '' !== SSAI_Images::modern_copy( $d . '/p.jpg' ), 'images: EWWW-style file.jpg.webp found' );
ok( '' !== SSAI_Images::modern_copy( $d . '/q.png' ), 'images: file.webp found' );
eq( '', SSAI_Images::modern_copy( $d . '/r.jpg' ), 'images: no copy' );
$GLOBALS['ssai_test_options']['ssai_images'] = array( 'on' => 1, 'format' => 'avif', 'quality' => 70 );
eq( array( 'image/jpeg' => 'image/avif', 'image/png' => 'image/avif' ), SSAI_Images::output_format( array() ), 'images: new uploads to AVIF' );
eq( 70, SSAI_Images::quality( 90, 'image/avif' ), 'images: quality for modern formats' );
eq( 90, SSAI_Images::quality( 90, 'image/jpeg' ), 'images: JPEG quality untouched' );
