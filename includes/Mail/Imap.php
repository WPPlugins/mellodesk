<?php
namespace MelloDesk\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * A small IMAP client in plain PHP (no imap extension needed, many hosts do not have it).
 * Enough for a support mailbox: log in (password or XOAUTH2), open a folder, find new messages
 * by UID, download them whole, mark them read.
 */
class Imap {

	private $s     = null;
	private $tag   = 0;
	public $greeting = '';
	public $log    = array(); // last lines, for error messages

	/** @param string $secure ssl | tls (STARTTLS) | none */
	public function connect( $host, $port = 993, $secure = 'ssl', $timeout = 20 ) {
		$host   = trim( (string) $host );
		$ctx    = stream_context_create( array( 'ssl' => array( 'verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $host ) ) );
		$scheme = $secure === 'ssl' ? 'ssl://' : 'tcp://';
		$errno  = 0;
		$errstr = '';
		$this->s = @stream_socket_client( $scheme . $host . ':' . (int) $port, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- IMAP needs a socket (the WordPress HTTP API only speaks HTTP); a failed connection is reported to the owner below.
		if ( ! $this->s ) {
			throw new \RuntimeException( sprintf( 'Could not reach %s:%d (%s). Check the server name and port.', $host, $port, $errstr ?: 'no answer' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text message for a REST error or log, never printed as HTML.
		}
		stream_set_timeout( $this->s, $timeout );
		$this->greeting = $this->line();
		if ( stripos( $this->greeting, '* OK' ) !== 0 && stripos( $this->greeting, '* PREAUTH' ) !== 0 ) {
			throw new \RuntimeException( 'This does not look like an IMAP server: ' . mb_substr( $this->greeting, 0, 80 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text message for a REST error or log, never printed as HTML.
		}
		if ( $secure === 'tls' ) {
			$this->cmd( 'STARTTLS' );
			if ( ! @stream_socket_enable_crypto( $this->s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- STARTTLS on the IMAP socket; failure is reported below.
				throw new \RuntimeException( 'The server would not start a secure (TLS) connection.' );
			}
		}
		return $this;
	}

	public function login( $user, $pass ) {
		try {
			$this->cmd( 'LOGIN ' . $this->quote( $user ) . ' ' . $this->quote( $pass ) );
		} catch ( \RuntimeException $e ) {
			throw new \RuntimeException( 'The mailbox refused the login. Check the email and password (Gmail, Yahoo and iCloud need an "app password"). Server said: ' . $e->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text message for a REST error or log, never printed as HTML.
		}
		return $this;
	}

	public function login_oauth( $user, $token ) {
		$b64 = base64_encode( "user={$user}\x01auth=Bearer {$token}\x01\x01" ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- XOAUTH2 login string (RFC 7628), not hiding code.
		try {
			$this->cmd( 'AUTHENTICATE XOAUTH2 ' . $b64 );
		} catch ( \RuntimeException $e ) {
			throw new \RuntimeException( 'The mailbox refused the connection. Connect the account again. Server said: ' . $e->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text message for a REST error or log, never printed as HTML.
		}
		return $this;
	}

	/** Open a folder. Returns [exists, uidvalidity, uidnext]. */
	public function select( $folder = 'INBOX' ) {
		$lines = $this->cmd( 'SELECT ' . $this->quote( $folder ) );
		$out   = array( 'exists' => 0, 'uidvalidity' => 0, 'uidnext' => 0 );
		foreach ( $lines as $l ) {
			if ( preg_match( '/^\* (\d+) EXISTS/i', $l, $m ) ) {
				$out['exists'] = (int) $m[1];
			} elseif ( preg_match( '/UIDVALIDITY (\d+)/i', $l, $m ) ) {
				$out['uidvalidity'] = (int) $m[1];
			} elseif ( preg_match( '/UIDNEXT (\d+)/i', $l, $m ) ) {
				$out['uidnext'] = (int) $m[1];
			}
		}
		return $out;
	}

	/** UIDs above $after (oldest first). */
	public function uids_after( $after ) {
		$lines = $this->cmd( 'UID SEARCH UID ' . ( (int) $after + 1 ) . ':*' );
		$ids   = array();
		foreach ( $lines as $l ) {
			if ( stripos( $l, '* SEARCH' ) === 0 ) {
				foreach ( preg_split( '/\s+/', trim( substr( $l, 8 ) ) ) as $x ) {
					if ( ctype_digit( $x ) && (int) $x > $after ) {
						$ids[] = (int) $x; // "n:*" always returns the last message, even if older
					}
				}
			}
		}
		sort( $ids );
		return $ids;
	}

	/** UIDs of messages that arrived since a date (for "import the last N days"). */
	public function uids_since( $timestamp ) {
		$lines = $this->cmd( 'UID SEARCH SINCE ' . gmdate( 'j-M-Y', $timestamp ) );
		$ids   = array();
		foreach ( $lines as $l ) {
			if ( stripos( $l, '* SEARCH' ) === 0 ) {
				foreach ( preg_split( '/\s+/', trim( substr( $l, 8 ) ) ) as $x ) {
					if ( ctype_digit( $x ) ) {
						$ids[] = (int) $x;
					}
				}
			}
		}
		sort( $ids );
		return $ids;
	}

	/** The whole message (headers + body) without marking it read. */
	public function fetch_raw( $uid ) {
		$t = $this->send( 'UID FETCH ' . (int) $uid . ' (BODY.PEEK[])' );
		$raw = null;
		while ( true ) {
			$l = $this->line();
			if ( preg_match( '/\{(\d+)\}$/', $l, $m ) ) {
				$raw = $this->read_bytes( (int) $m[1] );
				continue;
			}
			if ( strpos( $l, $t . ' ' ) === 0 ) {
				if ( stripos( $l, $t . ' OK' ) !== 0 ) {
					throw new \RuntimeException( trim( substr( $l, strlen( $t ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text message for a REST error or log, never printed as HTML.
				}
				break;
			}
		}
		return $raw;
	}

	public function mark_seen( $uid ) {
		$this->cmd( 'UID STORE ' . (int) $uid . ' +FLAGS.SILENT (\\Seen)' );
	}

	public function folders() {
		$out = array();
		foreach ( $this->cmd( 'LIST "" "*"' ) as $l ) {
			if ( preg_match( '/^\* LIST \([^)]*\) (?:"[^"]*"|NIL) (.+)$/i', $l, $m ) ) {
				$out[] = trim( $m[1], '"' );
			}
		}
		return $out;
	}

	public function logout() {
		if ( $this->s ) {
			try {
				$this->cmd( 'LOGOUT' );
			} catch ( \Throwable $e ) { // already closed
			}
			fclose( $this->s ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- an IMAP network socket, not a file.
			$this->s = null;
		}
	}

	public function __destruct() {
		if ( $this->s ) {
			@fclose( $this->s ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the IMAP socket (not a file).
		}
	}

	/* ---------- protocol ---------- */

	private function quote( $v ) {
		return '"' . str_replace( array( '\\', '"' ), array( '\\\\', '\\"' ), (string) $v ) . '"';
	}

	private function send( $command ) {
		$t = 'M' . ( ++$this->tag );
		if ( ! $this->s || fwrite( $this->s, $t . ' ' . $command . "\r\n" ) === false ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- an IMAP network socket, not a file.
			throw new \RuntimeException( 'The connection to the mailbox was lost.' );
		}
		return $t;
	}

	/** Run a command, return the untagged lines; throw when the server says NO/BAD. */
	public function cmd( $command ) {
		$t     = $this->send( $command );
		$lines = array();
		while ( true ) {
			$l = $this->line();
			if ( $l === '+' || strpos( $l, '+ ' ) === 0 ) {
				// The server wants more (e.g. an XOAUTH2 error detail): answer with an empty line.
				fwrite( $this->s, "\r\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- an IMAP network socket, not a file.
				continue;
			}
			if ( preg_match( '/\{(\d+)\}$/', $l, $m ) ) {
				$l .= $this->read_bytes( (int) $m[1] ) . $this->line();
			}
			if ( strpos( $l, $t . ' ' ) === 0 ) {
				$rest = trim( substr( $l, strlen( $t ) ) );
				if ( stripos( $rest, 'OK' ) !== 0 ) {
					throw new \RuntimeException( mb_substr( preg_replace( '/^(NO|BAD)\s*/i', '', $rest ), 0, 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text message for a REST error or log, never printed as HTML.
				}
				return $lines;
			}
			$lines[] = $l;
		}
	}

	private function line() {
		$l = fgets( $this->s, 65536 );
		if ( $l === false ) {
			$meta = stream_get_meta_data( $this->s );
			throw new \RuntimeException( ! empty( $meta['timed_out'] ) ? 'The mailbox did not answer in time.' : 'The mailbox closed the connection.' );
		}
		$l = rtrim( $l, "\r\n" );
		$this->log[] = mb_substr( $l, 0, 200 );
		if ( count( $this->log ) > 20 ) {
			array_shift( $this->log );
		}
		return $l;
	}

	private function read_bytes( $n ) {
		$buf  = '';
		$left = $n;
		while ( $left > 0 ) {
			$chunk = fread( $this->s, min( 65536, $left ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- an IMAP network socket, not a file.
			if ( $chunk === false || $chunk === '' ) {
				$meta = stream_get_meta_data( $this->s );
				if ( ! empty( $meta['timed_out'] ) || feof( $this->s ) ) {
					throw new \RuntimeException( 'The message download stopped half way.' );
				}
			}
			$buf  .= $chunk;
			$left -= strlen( (string) $chunk );
		}
		return $buf;
	}
}
