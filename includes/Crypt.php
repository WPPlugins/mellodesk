<?php
namespace MelloDesk;

defined( 'ABSPATH' ) || exit;

/**
 * Passwords and tokens we must keep (mailbox password, OAuth refresh tokens) are stored encrypted
 * with a key derived from this site's WordPress salts. A copied database alone does not reveal them.
 *
 * The flip side: when the salts change (site moved, backup restored on a new host, a security plugin
 * rotated the keys) the saved secrets can no longer be read. dec() then returns '' and problems()
 * names each one with the fix, so the owner sees "enter the password again" instead of a login error
 * (MEL-149). Without OpenSSL, enc() stores the text as it is; working() lets Site Health say so.
 */
class Crypt {

	/** Can secrets be encrypted on this server? */
	public static function working() {
		return function_exists( 'openssl_encrypt' );
	}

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

	/** Plain values (saved before encryption existed) pass through unchanged. Unreadable values give ''. */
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

	/** Saved encrypted, but cannot be read with this site's current keys. */
	public static function unreadable( $value ) {
		$value = (string) $value;
		return strpos( $value, 'enc:' ) === 0 && self::dec( $value ) === '';
	}

	/**
	 * Every saved secret that can no longer be read, with what the owner should do.
	 *
	 * @return array[] key, title, fix, to (admin app route)
	 */
	public static function problems() {
		$out  = array();
		$cause = __( 'probably because the WordPress security keys changed (site move, backup restore or a security plugin)', 'mellodesk' );
		$saved = array(
			'imap_pass'           => array( __( 'mailbox password', 'mellodesk' ), '/settings/mailbox' ),
			'smtp_pass'           => array( __( 'SMTP password', 'mellodesk' ), '/settings/mailbox' ),
			'oauth_google_secret' => array( __( 'Google sign-in app secret', 'mellodesk' ), '/settings/mailbox' ),
			'oauth_ms_secret'     => array( __( 'Microsoft sign-in app secret', 'mellodesk' ), '/settings/mailbox' ),
		);
		foreach ( $saved as $key => $what ) {
			if ( self::unreadable( Settings::get( $key ) ) ) {
				/* translators: 1: what was saved, e.g. "mailbox password", 2: the likely cause */
				$out[] = array( 'key' => $key, 'title' => sprintf( __( 'Your saved %1$s can no longer be read, %2$s.', 'mellodesk' ), $what[0], $cause ), 'fix' => __( 'Enter it again in Settings → Mailbox & email.', 'mellodesk' ), 'to' => $what[1] );
			}
		}
		$a = Mail\OAuth::account();
		if ( $a && self::unreadable( $a['refresh'] ) ) {
			/* translators: %s: the likely cause */
			$out[] = array( 'key' => 'oauth', 'title' => sprintf( __( 'The Google or Microsoft sign-in of your mailbox can no longer be read, %s.', 'mellodesk' ), $cause ), 'fix' => __( 'Connect the mailbox again in Settings → Mailbox & email.', 'mellodesk' ), 'to' => '/settings/mailbox' );
		}
		foreach ( Ai\Ai::config()['keys'] as $provider => $key ) {
			if ( self::unreadable( $key ) ) {
				/* translators: %s: the likely cause */
				$out[] = array( 'key' => 'ai_' . sanitize_key( $provider ), 'title' => sprintf( __( 'Your saved AI key can no longer be read, %s.', 'mellodesk' ), $cause ), 'fix' => __( 'Paste the key again in Settings → AI.', 'mellodesk' ), 'to' => '/settings/ai' );
			}
		}
		return $out;
	}

	/** The plain-words message for one saved secret, or '' when it reads fine. For errors where it is used. */
	public static function problem( $key ) {
		foreach ( self::problems() as $p ) {
			if ( $p['key'] === $key ) {
				return $p['title'] . ' ' . $p['fix'];
			}
		}
		return '';
	}
}
