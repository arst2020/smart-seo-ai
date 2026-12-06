<?php
require_once SSAI_DIR . 'includes/class-ssai-crypt.php';
$v = array( 'api_key' => 'AIzaSECRET', 'model' => 'x', 'backup' => array( 'groq' => array( 'on' => 1, 'key' => 'gsk_1' ) ) );
$e = SSAI_Crypt::on_save( $v, null, 'ssai_settings' );
ok( 0 === strpos( $e['api_key'], SSAI_Crypt::PREFIX ), 'api key is encrypted' );
ok( 0 === strpos( $e['backup']['groq']['key'], SSAI_Crypt::PREFIX ), 'backup key is encrypted' );
eq( $e['model'], 'x', 'non-secret field untouched' );
eq( SSAI_Crypt::on_read( $e, 'ssai_settings' ), $v, 'round trip' );
eq( SSAI_Crypt::on_save( $e, null, 'ssai_settings' ), $e, 'no double encryption' );
eq( SSAI_Crypt::decrypt( 'plain-old' ), 'plain-old', 'old plain values still readable' );
eq( SSAI_Crypt::decrypt( SSAI_Crypt::PREFIX . 'AAAA' ), '', 'broken value gives empty' );
