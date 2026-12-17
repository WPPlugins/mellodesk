<?php
namespace MelloDesk\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * The one "Connect" button for a password mailbox.
 *
 * The owner gives an address, a password and (when detection was wrong) where the mail is hosted.
 * Mello builds the likely server/port pairs, tries them in order and keeps the first that logs in,
 * so nobody has to know what IMAP, 993 or STARTTLS mean. When nothing works, explain() turns the
 * server's text into a plain sentence with the fix; the raw text goes under "Details".
 *
 * Saving is MailboxApi::connect()'s job: this class only finds settings that work.
 */
class Connect {

	/** Seconds per connection attempt while auto-trying (a dead host must not stall the wizard). */
	const TRY_TIMEOUT = 8;

	/** Seconds all attempts together may take. */
	public static $budget = 45;

	/**
	 * Server/port pairs to try, best first.
	 *
	 * @param array $in email, provider (a Detect key or one of Detect::HOSTED), and for provider "other" the typed servers.
	 * @return array{imap: array<int, array{0:string,1:int,2:string}>, smtp: array<int, array{0:string,1:int,2:string}>}
	 */
	public static function candidates( array $in ) {
		$provider = (string) ( $in['provider'] ?? '' );
		if ( $provider === 'other' ) {
			return array(
				'imap' => array( array( (string) ( $in['imap_host'] ?? '' ), (int) ( $in['imap_port'] ?? 993 ), (string) ( $in['imap_secure'] ?? 'ssl' ) ) ),
				'smtp' => array( array( (string) ( $in['smtp_host'] ?? '' ), (int) ( $in['smtp_port'] ?? 465 ), (string) ( $in['smtp_secure'] ?? 'ssl' ) ) ),
			);
		}
		$g = $provider ? Detect::for_provider( $in['email'] ?? '', $provider ) : Detect::guess( $in['email'] ?? '' );
		if ( $g['provider'] !== 'hosting' ) {
			return array(
				'imap' => array( array( $g['imap_host'], $g['imap_port'], $g['imap_secure'] ) ),
				'smtp' => array( array( $g['smtp_host'], $g['smtp_port'], $g['smtp_secure'] ) ),
			);
		}
		// Web hosting: the server name and port vary, so try the usual ones (secure ports first).
		$domain = substr( strrchr( $g['user'], '@' ), 1 );
		$out    = array( 'imap' => array(), 'smtp' => array() );
		foreach ( Detect::hosting_hosts( $domain, $g['mx'] ) as $host ) {
			$out['imap'][] = array( $host, 993, 'ssl' );
			$out['imap'][] = array( $host, 143, 'tls' );
			$out['smtp'][] = array( $host, 465, 'ssl' );
			$out['smtp'][] = array( $host, 587, 'tls' );
		}
		return $out;
	}

	/**
	 * Find working settings. Never saves.
	 *
	 * @param array $in email, provider, imap_user, imap_pass, imap_folder, use_smtp, smtp_user (default: imap_user), smtp_pass (+ typed servers for "other").
	 * @return array ok, imap/smtp (the pair that worked), messages, tried (every attempt), and on failure step + error (see explain()).
	 */
	public static function find( array $in ) {
		$c     = self::candidates( $in );
		$tried = array();
		$stop  = microtime( true ) + self::$budget;
		$user  = (string) ( ( $in['imap_user'] ?? '' ) ?: ( $in['email'] ?? '' ) );
		$prov  = (string) ( $in['provider'] ?? '' );

		$imap = null;
		$last = '';
		foreach ( $c['imap'] as $pair ) {
			if ( microtime( true ) > $stop ) {
				break;
			}
			try {
				$r       = Mailbox::test( array(
					'imap_host' => $pair[0], 'imap_port' => $pair[1], 'imap_secure' => $pair[2], 'imap_user' => $user,
					'imap_pass' => (string) ( $in['imap_pass'] ?? '' ), 'imap_folder' => (string) ( $in['imap_folder'] ?? 'INBOX' ), 'timeout' => self::TRY_TIMEOUT,
				) );
				$tried[] = self::attempt( 'imap', $pair, true );
				$imap    = $pair + array( 3 => (int) $r['messages'] );
				break;
			} catch ( \Throwable $e ) {
				$last    = $e->getMessage();
				$tried[] = self::attempt( 'imap', $pair, false, $last );
				if ( self::kind( $last ) !== 'unreachable' && self::kind( $last ) !== 'certificate' ) {
					break; // the server answered: the password or the account is the problem, other servers won't help
				}
			}
		}
		if ( ! $imap ) {
			return array( 'ok' => false, 'step' => 'imap', 'error' => self::explain( $last, $prov, $tried ), 'tried' => $tried );
		}
		$out = array( 'ok' => true, 'imap' => array_slice( $imap, 0, 3 ), 'messages' => $imap[3], 'smtp' => null, 'tried' => $tried );
		if ( empty( $in['use_smtp'] ) ) {
			return $out;
		}

		// Sending: the same server first (it almost always sends too), then the other candidates.
		$smtp = $c['smtp'];
		usort( $smtp, function ( $a, $b ) use ( $imap ) {
			return ( $b[0] === $imap[0] ) <=> ( $a[0] === $imap[0] );
		} );
		$pass = (string) ( ( $in['smtp_pass'] ?? '' ) ?: ( $in['imap_pass'] ?? '' ) );
		foreach ( $smtp as $pair ) {
			if ( microtime( true ) > $stop ) {
				break;
			}
			try {
				Mailer::smtp_test( false, array(
					'smtp_host' => $pair[0], 'smtp_port' => $pair[1], 'smtp_secure' => $pair[2],
					'smtp_user' => array_key_exists( 'smtp_user', $in ) ? (string) $in['smtp_user'] : $user, // an empty user = a server without login 'smtp_pass' => $pass, 'timeout' => self::TRY_TIMEOUT,
				) );
				$out['tried'][] = self::attempt( 'smtp', $pair, true );
				$out['smtp']    = $pair;
				return $out;
			} catch ( \Throwable $e ) {
				$last           = $e->getMessage();
				$out['tried'][] = self::attempt( 'smtp', $pair, false, $last );
				if ( self::kind( $last ) === 'password' ) {
					break;
				}
			}
		}
		return array_merge( $out, array( 'ok' => false, 'step' => 'smtp', 'error' => self::explain( $last, $prov, $out['tried'] ) ) );
	}

	private static function attempt( $kind, array $pair, $ok, $error = '' ) {
		return array( 'kind' => $kind, 'host' => $pair[0], 'port' => $pair[1], 'secure' => $pair[2], 'ok' => $ok, 'error' => $error );
	}

	/** What went wrong, as one of: password, imap_off, unreachable, certificate, unknown. */
	public static function kind( $raw ) {
		$raw = (string) $raw;
		if ( preg_match( '/application-specific password|app password required|InvalidSecondFactor/i', $raw ) ) {
			return 'password';
		}
		if ( preg_match( '/IMAP (access )?(is )?(disabled|not enabled|turned off)|enable IMAP|yet to enable|IMAP use is disabled/i', $raw ) ) {
			return 'imap_off';
		}
		if ( preg_match( '/refused the login|AUTHENTICATIONFAILED|authentication failed|Invalid credentials|LOGIN failed|Username and Password not accepted|\b535\b|incorrect (user|password)|Could not authenticate|BasicAuthBlocked/i', $raw ) ) {
			return 'password';
		}
		if ( preg_match( '/certificate|peer name|SSL operation failed|verify failed|TLS connection/i', $raw ) ) {
			return 'certificate';
		}
		if ( preg_match( '/Could not reach|could not connect|connection refused|timed out|no answer|getaddrinfo|Name or service not known|No route to host|does not look like an IMAP server|SMTP connect\(\) failed/i', $raw ) ) {
			return 'unreachable';
		}
		return 'unknown';
	}

	/**
	 * The server's text → a plain title and the fix. The raw text is kept for "Details".
	 *
	 * @return array{kind: string, title: string, fix: string, details: string}
	 */
	public static function explain( $raw, $provider = '', array $tried = array() ) {
		$kind     = self::kind( $raw );
		$provider = strpos( (string) $provider, 'zoho' ) === 0 ? 'zoho' : (string) $provider;
		$hosts    = implode( ', ', array_unique( array_map( function ( $t ) {
			return $t['host'];
		}, $tried ) ) );
		switch ( $kind ) {
			case 'password':
				$title = 'The password was not accepted';
				$fix   = array(
					'google'    => 'Use an app password, not your normal Google password: turn on 2-Step Verification, then create one at myaccount.google.com/apppasswords. On Google Workspace your admin may need to allow it.',
					'microsoft' => 'Microsoft does not accept passwords from mail apps. Use “Connect Microsoft” instead.',
					'zoho'      => 'Check the password. If you sign in to Zoho with a code (2-factor), create an app-specific password and use that.',
				)[ $provider ] ?? 'Use the same password you use for webmail. Not sure? Set a new one in your hosting panel (Email accounts) and try again.';
				break;
			case 'imap_off':
				$title = 'Mail apps are switched off for this mailbox';
				$fix   = 'zoho' === $provider
					? 'In Zoho Mail open Settings → Mail Accounts → IMAP Access, tick IMAP Access, then press Connect again.'
					: 'Turn on IMAP access in your email settings (on Google Workspace the admin does this), then press Connect again.';
				break;
			case 'certificate':
				$title = 'The mail server’s security certificate is for another name';
				$fix   = 'Choose “Something else” and use the server name your host shows under Email accounts → Connect devices (often like server123.yourhost.com).';
				break;
			case 'unreachable':
				$title = 'Mello could not find your mail server';
				$fix   = ( $hosts ? 'Tried ' . $hosts . '. ' : '' ) . 'Check where this email is hosted (“Not right?”), or choose “Something else” and type the server your provider gives.';
				break;
			default:
				$title = 'Connecting did not work';
				$fix   = 'Check the address and password and try again. If it keeps failing, choose “Something else” and type the settings from your email provider.';
		}
		return array( 'kind' => $kind, 'title' => $title, 'fix' => $fix, 'details' => (string) $raw );
	}
}
