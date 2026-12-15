<?php
namespace MelloDesk;

defined( 'ABSPATH' ) || exit;

/**
 * Passwords and tokens we must keep (mailbox password, OAuth refresh tokens) are stored encrypted
 * with a key derived from this site's WordPress salts. A copied database alone does not reveal them.
 */
class Crypt {

	private static function key() {
		return hash( 'sha256', wp_salt( 'auth' ) . '|mello', true );
	}

	public static function enc( $plain ) {
		$plain = (string) $plain;
		if ( $plain === '' || ! function_exists( 'openssl_encrypt' ) ) {
			return $plain;
		}
		$iv  = random_bytes( 12 );
		$tag = '';
		$ct  = openssl_encrypt( $plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag );
		return $ct === false ? $plain : 'enc:' . base64_encode( $iv . $tag . $ct ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- stores the encrypted bytes as text in an option, not hiding code.
	}

	/** Plain values (saved before encryption existed) pass through unchanged. */
	public static function dec( $value ) {
		$value = (string) $value;
		if ( strpos( $value, 'enc:' ) !== 0 || ! function_exists( 'openssl_decrypt' ) ) {
			return $value;
		}
		$raw = base64_decode( substr( $value, 4 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes our own encrypted setting (a stored secret), never code.
		if ( strlen( $raw ) < 29 ) {
			return '';
		}
		$out = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return $out === false ? '' : $out;
	}
}
