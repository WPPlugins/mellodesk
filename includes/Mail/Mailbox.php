<?php
namespace MelloDesk\Mail;

use MelloDesk\Log;
use MelloDesk\Crypt;
use MelloDesk\Settings;
use MelloDesk\Support\Inbox;
use MelloDesk\Support\Mime;

defined( 'ABSPATH' ) || exit;

/**
 * The support mailbox, read every minute: a normal mailbox over IMAP (cPanel, Zoho, any host;
 * Gmail/Yahoo/iCloud with an app password) or a Google / Microsoft account connected with OAuth.
 * New messages become conversations, with their attachments. Replies are sent through the same
 * account (SMTP), so customers see one address and one thread.
 *
 * Modes (Settings mailbox_mode): webhook (provider posts to us), imap, oauth.
 */
class Mailbox {

	const STATE = 'mellodesk_mailbox_state';

	/**
	 * Google, Yahoo and Apple show app passwords in groups ("abcd efgh ijkl mnop") and people paste them
	 * that way. Remove the spaces only when what is left looks like such an app password (16 letters),
	 * so a normal password that really contains a space is left alone. Spaces around any password go.
	 */
	public static function clean_pass( $pass ) {
		$pass  = trim( (string) $pass );
		$joint = (string) preg_replace( '/[\s\x{00A0}\x{2000}-\x{200B}\x{202F}\x{3000}\x{FEFF}]+/u', '', $pass );
		return preg_match( '/^[a-zA-Z]{16}$/', $joint ) ? $joint : $pass;
	}

	public static function mode() {
		$m = Settings::get( 'mailbox_mode', 'webhook' );
		return in_array( $m, array( 'webhook', 'imap', 'oauth' ), true ) ? $m : 'webhook';
	}

	public static function state() {
		$s = get_option( self::STATE );
		return is_array( $s ) ? $s : array();
	}

	private static function put_state( array $patch ) {
		update_option( self::STATE, array_merge( self::state(), $patch ), false );
	}

	/** A new setup (or none): start the health record afresh, so problems of the old setup are not shown. */
	public static function reset_state() {
		delete_option( self::STATE );
		Health::new_setup();
	}

	/** Connection details for the current mode (or the ones being tested). */
	public static function config( array $over = array() ) {
		if ( self::mode() === 'oauth' && empty( $over ) ) {
			$a = OAuth::account();
			$p = $a ? OAuth::PROVIDERS[ $a['provider'] ] : null;
			return $a ? array( 'host' => $p['imap'][0], 'port' => $p['imap'][1], 'secure' => $p['imap'][2], 'user' => $a['email'], 'oauth' => true, 'folder' => Settings::get( 'imap_folder', 'INBOX' ) ?: 'INBOX' ) : null;
		}
		return array(
			'host'   => trim( (string) ( $over['imap_host'] ?? Settings::get( 'imap_host' ) ) ),
			'port'   => (int) ( $over['imap_port'] ?? Settings::get( 'imap_port', 993 ) ),
			'secure' => (string) ( $over['imap_secure'] ?? Settings::get( 'imap_secure', 'ssl' ) ),
			'user'   => trim( (string) ( $over['imap_user'] ?? Settings::get( 'imap_user' ) ) ),
			'pass'   => array_key_exists( 'imap_pass', $over ) && $over['imap_pass'] !== '' ? (string) $over['imap_pass'] : Crypt::dec( Settings::get( 'imap_pass' ) ),
			'folder' => (string) ( ( $over['imap_folder'] ?? Settings::get( 'imap_folder', 'INBOX' ) ) ?: 'INBOX' ),
			'oauth'  => false,
			'timeout' => (int) ( $over['timeout'] ?? 20 ),
		);
	}

	/** Seconds one run may spend bringing mail in. */
	public static $budget = 20;

	/** Tests replace the client: callable(): Imap-like object */
	public static $client = null;

	public static function open( array $c ) {
		if ( ! $c || $c['host'] === '' || $c['user'] === '' ) {
			throw new \RuntimeException( 'The mailbox is not set up yet.' );
		}
		$imap = self::$client ? call_user_func( self::$client ) : new Imap();
		$imap->connect( $c['host'], $c['port'], $c['secure'], $c['timeout'] ?? 20 );
		if ( $c['oauth'] ) {
			$imap->login_oauth( $c['user'], OAuth::access_token() );
		} else {
			if ( (string) $c['pass'] === '' ) {
				// A saved password that cannot be read is not a wrong password: say what happened (MEL-149).
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text for the admin app's JSON and the health panel; React escapes it.
				throw new \RuntimeException( Crypt::problem( 'imap_pass' ) ?: __( 'Type the mailbox password.', 'mellodesk' ) );
			}
			$imap->login( $c['user'], $c['pass'] );
		}
		return $imap;
	}

	/** "Test connection": log in, open the folder, count messages. Saves nothing. */
	public static function test( array $over = array() ) {
		$c    = self::config( $over );
		$imap = self::open( $c );
		try {
			$sel = $imap->select( $c['folder'] );
			try {
				$folders = $imap->folders();
			} catch ( \Throwable $e ) {
				$folders = array();
			}
		} finally {
			$imap->logout();
		}
		return array( 'ok' => true, 'messages' => $sel['exists'], 'folders' => array_slice( $folders, 0, 50 ) );
	}

	/** Called every minute. */
	public static function tick() {
		if ( self::mode() === 'webhook' ) {
			return 0;
		}
		$st = self::state();
		if ( ! empty( $st['last_check'] ) && $st['last_check'] > time() - 50 ) {
			return 0;
		}
		try {
			return self::fetch();
		} catch ( \Throwable $e ) {
			return 0; // fetch() recorded the error for the health check
		}
	}

	/** Bring in new messages. Returns how many conversations were created or continued. */
	public static function fetch( $limit = 25 ) {
		if ( get_transient( 'mellodesk_mailbox_lock' ) ) {
			return 0;
		}
		set_transient( 'mellodesk_mailbox_lock', 1, 120 );
		$n = 0;
		try {
			$c    = self::config();
			$imap = self::open( $c );
			$sel  = $imap->select( $c['folder'] );
			$st   = self::state();
			if ( empty( $st['uidvalidity'] ) || (int) $st['uidvalidity'] !== (int) $sel['uidvalidity'] || ! isset( $st['last_uid'] ) ) {
				// First run (or the server renumbered the folder): start from now, or from N days back.
				$days = (int) Settings::get( 'imap_import_days', 0 );
				$last = max( 0, (int) $sel['uidnext'] - 1 );
				if ( $days > 0 ) {
					$since = $imap->uids_since( time() - $days * DAY_IN_SECONDS );
					$last  = $since ? max( 0, min( $since ) - 1 ) : $last;
				} elseif ( ! $sel['uidnext'] ) {
					$all  = $imap->uids_after( 0 );
					$last = $all ? max( $all ) : 0;
				}
				$st = array_merge( $st, array( 'uidvalidity' => (int) $sel['uidvalidity'], 'last_uid' => $last, 'started' => time() ) );
				self::put_state( $st );
			}
			$uids  = array_slice( $imap->uids_after( (int) $st['last_uid'] ), 0, $limit );
			$start = microtime( true );
			$done  = 0;
			$odd   = 0;
			foreach ( $uids as $uid ) {
				if ( $done && microtime( true ) - $start > self::$budget ) {
					break; // hosts stop PHP after ~30 s: the rest comes in the next run, a moment later
				}
				$done++;
				$raw = $imap->fetch_raw( $uid );
				if ( $raw !== null && $raw !== '' ) {
					try {
						if ( self::take( $raw ) ) {
							$n++;
						}
					} catch ( \Throwable $e ) {
						// One odd email must never block the mailbox: note it and move on.
						$odd++;
						Log::warning( 'mailbox', 'Skipped one email that could not be read: ' . $e->getMessage(), array( 'uid' => (int) $uid ) );
						self::put_state( array( 'last_skipped' => array( 'uid' => (int) $uid, 'at' => time(), 'error' => mb_substr( $e->getMessage(), 0, 200 ) ) ) );
					}
					if ( Settings::get( 'imap_mark_seen', 1 ) ) {
						try {
							$imap->mark_seen( $uid );
						} catch ( \Throwable $e ) { // read-only mailbox: fine
						}
					}
				}
				self::put_state( array( 'last_uid' => (int) $uid ) ); // move on even if one message was odd
			}
			$imap->logout();
			self::put_state( array( 'last_check' => time(), 'last_ok' => time(), 'last_error' => '', 'error_since' => 0, 'fetched_total' => (int) ( self::state()['fetched_total'] ?? 0 ) + $n, 'skipped_total' => (int) ( self::state()['skipped_total'] ?? 0 ) + $odd ) );
			if ( ( count( $uids ) === $limit || $done < count( $uids ) ) && function_exists( 'as_enqueue_async_action' ) ) {
				\MelloDesk\Queue::now( 'mellodesk_mailbox_fetch' ); // more waiting: keep going
			}
		} catch ( \Throwable $e ) {
			$st = self::state();
			Log::error( 'mailbox', 'Could not check the mailbox: ' . $e->getMessage() );
			self::put_state( array( 'last_check' => time(), 'last_error' => mb_substr( $e->getMessage(), 0, 300 ), 'error_since' => ! empty( $st['error_since'] ) ? $st['error_since'] : time() ) );
			delete_transient( 'mellodesk_mailbox_lock' );
			throw $e;
		}
		delete_transient( 'mellodesk_mailbox_lock' );
		return $n;
	}

	/** One raw email → a conversation (or the answer to a mailbox test). */
	public static function take( $raw ) {
		$in = \MelloDesk\Support\Inbound::clean( Mime::parse( $raw ) );
		if ( ! empty( $in['bounce'] ) ) {
			Inbox::bounce( $in['bounce'] );
			return false;
		}
		$test = get_option( 'mellodesk_mailbox_test' );
		if ( is_array( $test ) && ! empty( $test['code'] ) && strpos( (string) $in['subject'], $test['code'] ) !== false ) {
			$test['received'] = time();
			update_option( 'mellodesk_mailbox_test', $test, false );
			return false;
		}
		if ( ! empty( $in['auto'] ) ) {
			return false;
		}
		$files = (array) ( $in['files'] ?? array() );
		unset( $in['files'] );
		if ( $files ) {
			$in['email_files'] = $files;
		}
		$t = Inbox::receive( $in + array( 'channel' => 'email' ) );
		if ( $t ) {
			update_option( 'mellodesk_inbound_last_at', time(), false );
			self::put_state( array( 'last_mail_at' => time() ) );
		}
		return (bool) $t;
	}

	/** Save the wizard's settings. Passwords are stored encrypted. */
	public static function save_imap( array $in ) {
		$put = array(
			'mailbox_mode' => 'imap',
			'imap_host'    => sanitize_text_field( (string) ( $in['imap_host'] ?? '' ) ),
			'imap_port'    => max( 1, (int) ( $in['imap_port'] ?? 993 ) ),
			'imap_secure'  => in_array( $in['imap_secure'] ?? 'ssl', array( 'ssl', 'tls', 'none' ), true ) ? $in['imap_secure'] : 'ssl',
			'imap_user'    => sanitize_text_field( (string) ( $in['imap_user'] ?? '' ) ),
			'imap_folder'  => sanitize_text_field( (string) ( $in['imap_folder'] ?? 'INBOX' ) ) ?: 'INBOX',
			'imap_import_days' => max( 0, min( 30, (int) ( $in['imap_import_days'] ?? 0 ) ) ),
		);
		if ( ! empty( $in['imap_pass'] ) ) {
			$put['imap_pass'] = Crypt::enc( (string) $in['imap_pass'] );
		}
		if ( ! empty( $in['use_smtp'] ) ) {
			$put['support_driver'] = 'smtp';
			$put['smtp_host']      = sanitize_text_field( (string) ( $in['smtp_host'] ?? '' ) );
			$put['smtp_port']      = (string) max( 1, (int) ( $in['smtp_port'] ?? 587 ) );
			$put['smtp_secure']    = in_array( $in['smtp_secure'] ?? 'tls', array( 'ssl', 'tls', 'none' ), true ) ? $in['smtp_secure'] : 'tls';
			$put['smtp_user']      = sanitize_text_field( (string) ( $in['smtp_user'] ?? $put['imap_user'] ) );
			$pass                  = (string) ( $in['smtp_pass'] ?? '' ) ?: (string) ( $in['imap_pass'] ?? '' );
			if ( $pass !== '' ) {
				$put['smtp_pass'] = Crypt::enc( $pass );
			}
		}
		if ( is_email( $put['imap_user'] ) && ! empty( $in['set_from'] ) ) {
			$put['support_from_email'] = $put['imap_user'];
		}
		Settings::put( $put );
		self::reset_state();
	}

	/** After "Connect Google / Microsoft". */
	public static function use_oauth( $provider, $email ) {
		Settings::put( array(
			'mailbox_mode'       => 'oauth',
			'support_driver'     => 'oauth',
			'support_from_email' => $email,
			'imap_folder'        => 'INBOX',
		) );
		self::reset_state();
	}

	public static function disconnect() {
		Settings::put( array( 'mailbox_mode' => 'webhook' ) );
		if ( Settings::get( 'support_driver' ) === 'oauth' ) {
			Settings::put( array( 'support_driver' => '' ) );
		}
		OAuth::disconnect();
		self::reset_state();
	}

	/* ---------- Round-trip test: send to ourselves, see it arrive ---------- */

	public static function roundtrip_start() {
		$to   = Settings::get( 'support_from_email' );
		$code = 'MELLODESK-' . strtoupper( wp_generate_password( 8, false ) );
		update_option( 'mellodesk_mailbox_test', array( 'code' => $code, 'sent' => time(), 'to' => $to ), false );
		Mailer::send( array(
			'to'        => $to,
			'from'      => $to,
			'from_name' => 'Mello mailbox test',
			'subject'   => 'Mello mailbox test ' . $code,
			'html'      => '<p>This is a test from Mello. You can delete it.</p>',
			'text'      => 'This is a test from Mello. You can delete it.',
			'headers'   => array( 'X-Mellodesk-Test' => $code ),
		), 'support' );
		return $code;
	}

	/** Check once more; [sent, received, seconds]. */
	public static function roundtrip_check() {
		$t = get_option( 'mellodesk_mailbox_test' );
		if ( ! is_array( $t ) ) {
			return array( 'state' => 'none' );
		}
		if ( empty( $t['received'] ) && self::mode() !== 'webhook' ) {
			try {
				self::put_state( array( 'last_check' => 0 ) );
				self::fetch();
			} catch ( \Throwable $e ) {
				return array( 'state' => 'error', 'error' => $e->getMessage() );
			}
			$t = get_option( 'mellodesk_mailbox_test' );
		}
		if ( ! empty( $t['received'] ) ) {
			return array( 'state' => 'ok', 'seconds' => max( 1, (int) $t['received'] - (int) $t['sent'] ) );
		}
		return array( 'state' => time() - (int) $t['sent'] > 180 ? 'timeout' : 'waiting', 'seconds' => time() - (int) $t['sent'] );
	}
}
