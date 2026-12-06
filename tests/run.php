<?php
require __DIR__ . '/bootstrap.php';
foreach ( glob( __DIR__ . '/test-*.php' ) as $f ) {
	echo basename( $f ), "\n";
	require $f;
}
$t = $GLOBALS['ssai_tests'];
echo "\n{$t['pass']} passed, {$t['fail']} failed\n";
exit( $t['fail'] ? 1 : 0 );
