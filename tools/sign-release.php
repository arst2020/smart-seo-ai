<?php
/**
 * Signs a release zip for the plugin's self-updater (run by .github/workflows/release.yml).
 *
 * Usage: SSAI_SIGNING_KEY=<base64 Ed25519 secret key> php tools/sign-release.php <zip> <version>
 * Writes <zip>.sig (JSON). The plugin verifies it with the public key in class-ssai-updater.php
 * before installing; an unsigned or modified zip is refused.
 */
if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
$zip     = isset( $argv[1] ) ? $argv[1] : '';
$version = isset( $argv[2] ) ? $argv[2] : '';
$key     = base64_decode( (string) getenv( 'SSAI_SIGNING_KEY' ), true );
if ( ! is_file( $zip ) || ! preg_match( '/^\d+(\.\d+)+$/', $version ) ) {
	fwrite( STDERR, "usage: sign-release.php <zip> <version>\n" );
	exit( 1 );
}
if ( false === $key || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $key ) ) {
	fwrite( STDERR, "SSAI_SIGNING_KEY secret is missing or invalid (Settings > Secrets and variables > Actions).\n" );
	exit( 1 );
}
$sha = hash_file( 'sha256', $zip );
$msg = "smart-seo-ai\n" . $version . "\n" . $sha;
file_put_contents(
	$zip . '.sig',
	json_encode(
		array(
			'version' => $version,
			'sha256'  => $sha,
			'sig'     => base64_encode( sodium_crypto_sign_detached( $msg, $key ) ),
		),
		JSON_PRETTY_PRINT
	) . "\n"
);
echo "signed {$zip} {$version} {$sha}\n";
