<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps the plugin's secrets (AI keys, Search Console credentials, tokens) encrypted in the database.
 *
 * Encryption happens when the option is saved and decryption when it is read, so the rest of the
 * plugin keeps working with plain values. Key: SSAI_ENCRYPTION_KEY from wp-config.php if defined,
 * otherwise derived from the site's WordPress salts. A database dump or backup alone does not reveal
 * the keys. If the salts (or the constant) change, saved secrets cannot be read and must be entered
 * again.
 */
class SSAI_Crypt {

	const PREFIX = 'ssai:enc1:';
	const VER    = 'ssai_crypt_ver';

	/** option => secret fields ("a.*.b" = field b of every item in array a). */
	public static function fields() {
		return array(
			'ssai_settings' => array( 'api_key', 'psi_key', 'opr_key', 'moz_token', 'backup.*.key' ),
			'ssai_gsc'      => array( 'sa_json', 'client_secret', 'refresh_token', 'relay_key' ),
			'ssai_weekly'   => array( 'tg_token' ),
			'ssai_bing'     => array( 'key' ),
		);
	}

	public static function init() {
		if ( ! self::available() ) {
			return;
		}
		foreach ( array_keys( self::fields() ) as $opt ) {
			add_filter( 'option_' . $opt, array( __CLASS__, 'on_read' ), 1, 2 );
			add_filter( 'pre_update_option_' . $opt, array( __CLASS__, 'on_save' ), 99, 3 );
		}
		add_action( 'admin_init', array( __CLASS__, 'migrate' ) );
	}

	public static function available() {
		return function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'wp_salt' );
	}

	private static function key() {
		$base = defined( 'SSAI_ENCRYPTION_KEY' ) && SSAI_ENCRYPTION_KEY ? (string) SSAI_ENCRYPTION_KEY : wp_salt( 'auth' ) . wp_salt( 'secure_auth' );
		return sodium_crypto_generichash( 'smart-seo-ai|' . $base, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain || 0 === strpos( $plain, self::PREFIX ) ) {
			return $plain;
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
	}

	/** Plain value; '' when the value was encrypted with another key. */
	public static function decrypt( $value ) {
		$value = (string) $value;
		if ( 0 !== strpos( $value, self::PREFIX ) ) {
			return $value; // Not encrypted (older data): used as is, encrypted on the next save.
		}
		$raw = base64_decode( substr( $value, strlen( self::PREFIX ) ), true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
		return false === $plain ? '' : $plain;
	}

	private static function walk( $data, $paths, $fn ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		foreach ( $paths as $path ) {
			$p = explode( '.', $path );
			if ( 1 === count( $p ) ) {
				if ( isset( $data[ $p[0] ] ) && is_string( $data[ $p[0] ] ) ) {
					$data[ $p[0] ] = call_user_func( $fn, $data[ $p[0] ] );
				}
			} elseif ( 3 === count( $p ) && '*' === $p[1] && isset( $data[ $p[0] ] ) && is_array( $data[ $p[0] ] ) ) {
				foreach ( $data[ $p[0] ] as $k => $row ) {
					if ( is_array( $row ) && isset( $row[ $p[2] ] ) && is_string( $row[ $p[2] ] ) ) {
						$data[ $p[0] ][ $k ][ $p[2] ] = call_user_func( $fn, $row[ $p[2] ] );
					}
				}
			}
		}
		return $data;
	}

	public static function on_read( $value, $option ) {
		$f = self::fields();
		return isset( $f[ $option ] ) ? self::walk( $value, $f[ $option ], array( __CLASS__, 'decrypt' ) ) : $value;
	}

	public static function on_save( $value, $old, $option ) {
		$f = self::fields();
		return isset( $f[ $option ] ) ? self::walk( $value, $f[ $option ], array( __CLASS__, 'encrypt' ) ) : $value;
	}

	/** Encrypt secrets that were saved by older versions in plain text (once). */
	public static function migrate() {
		if ( '1' === (string) get_option( self::VER ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $wpdb;
		foreach ( array_keys( self::fields() ) as $opt ) {
			$v = get_option( $opt );
			if ( is_array( $v ) ) {
				// Write the encrypted value directly (no sanitizer, no "unchanged" short-cut).
				$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( self::on_save( $v, null, $opt ) ) ), array( 'option_name' => $opt ) ); // phpcs:ignore WordPress.DB
				wp_cache_delete( $opt, 'options' );
				wp_cache_delete( 'alloptions', 'options' );
			}
		}
		update_option( self::VER, '1', false );
	}
}
