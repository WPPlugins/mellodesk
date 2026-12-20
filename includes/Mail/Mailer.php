<?php
namespace MelloDesk\Mail;

use MelloDesk\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Sends one email through the provider chosen in Settings → Sending.
 * Bulk email never goes through wp_mail on a real site: pick SES, SendGrid, Mailgun, Postmark, Brevo or SMTP.
 * wp_mail stays available for testing (LocalWP catches it in Mailpit) and is capped.
 *
 * $m = [to, to_name, from, from_name, reply_to, subject, html, text, headers => [name => value], message_id, send_id,
 *       layout => customer|team (wrap the HTML in Settings → Email design; leave out for none),
 *       cc => [emails], files => [[path, name, type]] (real attachments; only when attaches() says the provider can)]
 */
class Mailer {

	const DRIVERS = array(
		'wp_mail'  => 'WordPress default (wp_mail) – for testing only',
		'ses'      => 'Amazon SES (API)',
		'sendgrid' => 'SendGrid (API)',
		'mailgun'  => 'Mailgun (API)',
		'postmark' => 'Postmark (API)',
		'brevo'    => 'Brevo (API)',
		'smtp'     => 'Any SMTP server',
		'oauth'    => 'Connected Google / Microsoft account',
	);

	/** Most a campaign may go to with wp_mail. */
	const WP_MAIL_LIMIT = 300;

	private static $smtp = null;
	private static $smtp_oauth = false;

	/** Fake sender for tests: callable(array $m): string message id */
	public static $fake = null;

	public static function driver( $stream = 'marketing' ) {
		$d = $stream === 'support' ? ( Settings::get( 'support_driver' ) ?: Settings::get( 'driver' ) ) : Settings::get( 'driver' );
		return isset( self::DRIVERS[ $d ] ) ? $d : 'wp_mail';
	}

	/** @return string the message id to match bounces and replies. Throws on failure. */
	public static function send( array $m, $stream = 'marketing' ) {
		$m = array_merge( array(
			'to_name'   => '',
			'from'      => Settings::get( 'from_email' ),
			'from_name' => Settings::get( 'from_name' ),
			'reply_to'  => '',
			'text'      => '',
			'headers'   => array(),
			'cc'        => array(),
			'files'     => array(),
		), $m );
		$m['cc'] = array_values( array_filter( array_unique( array_map( 'strtolower', array_map( 'trim', (array) $m['cc'] ) ) ), function ( $e ) use ( $m ) {
			return is_email( $e ) && $e !== strtolower( (string) $m['to'] );
		} ) );
		unset( $m['headers']['Cc'], $m['headers']['cc'] ); // copies go in the envelope, not only a header nobody delivers
		if ( empty( $m['message_id'] ) ) {
			$m['message_id'] = self::new_message_id( $m['from'] );
		}
		if ( ! is_email( $m['to'] ) ) {
			throw new \RuntimeException( 'Not a valid email address: ' . $m['to'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text message for a REST error or log, never printed as HTML.
		}
		if ( ! empty( $m['layout'] ) ) {
			list( $m['html'], $m['text'] ) = Layout::wrap( $m['html'], $m['text'] !== '' ? $m['text'] : \MelloDesk\Support\Rich::to_text( $m['html'] ), $m['layout'], array( 'subject' => $m['subject'], 'preheader' => $m['preheader'] ?? '' ) );
		}
		unset( $m['layout'], $m['preheader'] );
		if ( self::$fake ) {
			return (string) call_user_func( self::$fake, $m, $stream );
		}
		$driver = self::driver( $stream );
		$m      = apply_filters( 'mellodesk_mail_before_send', $m, $driver, $stream );
		switch ( $driver ) {
			case 'ses':
				return self::ses( $m );
			case 'sendgrid':
				return self::sendgrid( $m );
			case 'mailgun':
				return self::mailgun( $m );
			case 'postmark':
				return self::postmark( $m, $stream );
			case 'brevo':
				return self::brevo( $m );
			case 'smtp':
				return self::smtp( $m );
			case 'oauth':
				return self::smtp( $m, true );
			default:
				return self::wp_mail( $m );
		}
	}

	/** Providers we send real attached files through (the others get links). */
	const ATTACHES = array( 'smtp', 'oauth', 'wp_mail', 'postmark', 'sendgrid', 'brevo' );

	/** Most bytes we attach to one email; bigger sets go as links. */
	const ATTACH_MAX = 10485760;

	public static function attaches( $stream = 'support' ) {
		return self::$fake ? true : in_array( self::driver( $stream ), self::ATTACHES, true );
	}

	/** [[path, name, type]] → base64 parts for the JSON APIs. */
	private static function b64_files( array $files ) {
		$out = array();
		foreach ( $files as $f ) {
			if ( ! empty( $f['path'] ) && is_readable( $f['path'] ) ) {
				$out[] = array( 'name' => (string) $f['name'], 'type' => (string) ( $f['type'] ?: 'application/octet-stream' ), 'data' => base64_encode( (string) file_get_contents( $f['path'] ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the email API needs attachments base64-encoded; the file is a local upload, not a URL.
			}
		}
		return $out;
	}

	public static function new_message_id( $from ) {
		$domain = substr( strrchr( (string) $from, '@' ), 1 ) ?: ( wp_parse_url( home_url(), PHP_URL_HOST ) ?: 'localhost' );
		return '<mellodesk.' . bin2hex( random_bytes( 10 ) ) . '@' . $domain . '>';
	}

	private static function address( $email, $name ) {
		$name = trim( str_replace( array( '"', "\r", "\n" ), '', (string) $name ) );
		if ( $name === '' ) {
			return $email;
		}
		if ( preg_match( '/[^\x20-\x7E]/', $name ) ) {
			$name = mb_encode_mimeheader( $name, 'UTF-8', 'B' );
			return $name . ' <' . $email . '>';
		}
		return '"' . $name . '" <' . $email . '>';
	}

	private static function http( $url, array $args ) {
		$args = array_merge( array( 'timeout' => 20, 'method' => 'POST' ), $args );
		$res  = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			throw new \RuntimeException( $res->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text message for a REST error or log, never printed as HTML.
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = (string) wp_remote_retrieve_body( $res );
		if ( $code < 200 || $code >= 300 ) {
			throw new \RuntimeException( 'Provider said ' . $code . ': ' . mb_substr( wp_strip_all_tags( $body ), 0, 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text message for a REST error or log, never printed as HTML.
		}
		return $res;
	}

	/* ---------- Amazon SES v2 (signed with AWS Signature V4) ---------- */

	private static function ses( array $m ) {
		$region  = preg_replace( '/[^a-z0-9-]/', '', Settings::get( 'ses_region', 'us-east-1' ) );
		$host    = 'email.' . $region . '.amazonaws.com'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- the Amazon SES API endpoint the owner chose for sending, not offloaded assets.
		$path    = '/v2/email/outbound-emails';
		$headers = array();
		foreach ( $m['headers'] as $k => $v ) {
			$headers[] = array( 'Name' => $k, 'Value' => $v );
		}
		$payload = array(
			'FromEmailAddress' => self::address( $m['from'], $m['from_name'] ),
			'Destination'      => array_filter( array( 'ToAddresses' => array( self::address( $m['to'], $m['to_name'] ) ), 'CcAddresses' => $m['cc'] ) ),
			'Content'          => array( 'Simple' => array(
				'Subject' => array( 'Data' => $m['subject'], 'Charset' => 'UTF-8' ),
				'Body'    => array_filter( array(
					'Html' => array( 'Data' => $m['html'], 'Charset' => 'UTF-8' ),
					'Text' => $m['text'] !== '' ? array( 'Data' => $m['text'], 'Charset' => 'UTF-8' ) : null,
				) ),
				'Headers' => $headers ?: null,
			) ),
		);
		if ( ! $headers ) {
			unset( $payload['Content']['Simple']['Headers'] );
		}
		if ( $m['reply_to'] ) {
			$payload['ReplyToAddresses'] = array( $m['reply_to'] );
		}
		if ( $cs = Settings::get( 'ses_configuration_set' ) ) {
			$payload['ConfigurationSetName'] = $cs;
		}
		if ( ! empty( $m['send_id'] ) ) {
			$payload['EmailTags'] = array( array( 'Name' => 'mellodesk_send', 'Value' => (string) $m['send_id'] ) );
		}
		$body = wp_json_encode( $payload );
		$res  = self::http( 'https://' . $host . $path, array(
			'headers' => self::sigv4( 'POST', $host, $path, $body, $region, 'ses' ),
			'body'    => $body,
		) );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		return (string) ( $data['MessageId'] ?? '' );
	}

	public static function sigv4( $method, $host, $path, $body, $region, $service, $query = '' ) {
		$key    = trim( (string) Settings::get( 'ses_key' ) );
		$secret = trim( (string) Settings::get( 'ses_secret' ) );
		if ( ! $key || ! $secret ) {
			throw new \RuntimeException( 'Amazon SES access key and secret are missing (Settings → Sending).' );
		}
		$amz_date = gmdate( 'Ymd\THis\Z' );
		$date     = gmdate( 'Ymd' );
		$hash     = hash( 'sha256', $body );
		$canon    = "$method\n$path\n$query\ncontent-type:application/json\nhost:$host\nx-amz-date:$amz_date\n\ncontent-type;host;x-amz-date\n$hash";
		$scope    = "$date/$region/$service/aws4_request";
		$to_sign  = "AWS4-HMAC-SHA256\n$amz_date\n$scope\n" . hash( 'sha256', $canon );
		$k        = hash_hmac( 'sha256', 'aws4_request', hash_hmac( 'sha256', $service, hash_hmac( 'sha256', $region, hash_hmac( 'sha256', $date, 'AWS4' . $secret, true ), true ), true ), true );
		$sig      = hash_hmac( 'sha256', $to_sign, $k );
		return array(
			'Content-Type'  => 'application/json',
			'X-Amz-Date'    => $amz_date,
			'Authorization' => "AWS4-HMAC-SHA256 Credential=$key/$scope, SignedHeaders=content-type;host;x-amz-date, Signature=$sig",
		);
	}


	/* ---------- SendGrid ---------- */

	private static function sendgrid( array $m ) {
		$payload = array(
			'personalizations' => array( array_filter( array(
				'to' => array( array_filter( array( 'email' => $m['to'], 'name' => $m['to_name'] ) ) ),
				'cc' => array_map( function ( $e ) { return array( 'email' => $e ); }, $m['cc'] ),
			) ) ),
			'from'             => array_filter( array( 'email' => $m['from'], 'name' => $m['from_name'] ) ),
			'subject'          => $m['subject'],
			'content'          => array_values( array_filter( array(
				$m['text'] !== '' ? array( 'type' => 'text/plain', 'value' => $m['text'] ) : null,
				array( 'type' => 'text/html', 'value' => $m['html'] ),
			) ) ),
			'tracking_settings' => array( 'click_tracking' => array( 'enable' => false ), 'open_tracking' => array( 'enable' => false ) ),
		);
		if ( $m['headers'] ) {
			$payload['headers'] = (object) $m['headers'];
		}
		if ( $m['reply_to'] ) {
			$payload['reply_to'] = array( 'email' => $m['reply_to'] );
		}
		if ( ! empty( $m['send_id'] ) ) {
			$payload['custom_args'] = array( 'mellodesk_send' => (string) $m['send_id'] );
		}
		foreach ( self::b64_files( $m['files'] ) as $f ) {
			$payload['attachments'][] = array( 'content' => $f['data'], 'filename' => $f['name'], 'type' => $f['type'], 'disposition' => 'attachment' );
		}
		$res = self::http( 'https://api.sendgrid.com/v3/mail/send', array(
			'headers' => array( 'Authorization' => 'Bearer ' . trim( Settings::get( 'sendgrid_key' ) ), 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( $payload ),
		) );
		return (string) wp_remote_retrieve_header( $res, 'x-message-id' );
	}

	/* ---------- Mailgun ---------- */

	private static function mailgun( array $m ) {
		$base   = Settings::get( 'mailgun_region' ) === 'eu' ? 'https://api.eu.mailgun.net' : 'https://api.mailgun.net';
		$domain = trim( Settings::get( 'mailgun_domain' ) );
		$fields = array(
			'from'    => self::address( $m['from'], $m['from_name'] ),
			'to'      => self::address( $m['to'], $m['to_name'] ),
			'subject' => $m['subject'],
			'html'    => $m['html'],
			'o:tracking' => 'no',
		);
		if ( $m['text'] !== '' ) {
			$fields['text'] = $m['text'];
		}
		if ( $m['cc'] ) {
			$fields['cc'] = implode( ',', $m['cc'] );
		}
		if ( $m['reply_to'] ) {
			$fields['h:Reply-To'] = $m['reply_to'];
		}
		foreach ( $m['headers'] as $k => $v ) {
			$fields[ 'h:' . $k ] = $v;
		}
		if ( ! empty( $m['send_id'] ) ) {
			$fields['v:mellodesk_send'] = (string) $m['send_id'];
		}
		$res  = self::http( $base . '/v3/' . rawurlencode( $domain ) . '/messages', array(
			'headers' => array( 'Authorization' => 'Basic ' . base64_encode( 'api:' . trim( Settings::get( 'mailgun_key' ) ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth header for the Mailgun API, not hiding code.
			'body'    => $fields,
		) );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		return trim( (string) ( $data['id'] ?? '' ), '<>' );
	}

	/* ---------- Postmark ---------- */

	private static function postmark( array $m, $stream ) {
		$headers = array();
		foreach ( $m['headers'] as $k => $v ) {
			$headers[] = array( 'Name' => $k, 'Value' => $v );
		}
		$payload = array(
			'From'          => self::address( $m['from'], $m['from_name'] ),
			'To'            => self::address( $m['to'], $m['to_name'] ),
			'Subject'       => $m['subject'],
			'HtmlBody'      => $m['html'],
			'TextBody'      => $m['text'],
			'Headers'       => $headers,
			'MessageStream' => $stream === 'support' ? 'outbound' : ( Settings::get( 'postmark_stream' ) ?: 'broadcast' ),
			'TrackOpens'    => false,
		);
		if ( $m['reply_to'] ) {
			$payload['ReplyTo'] = $m['reply_to'];
		}
		if ( $m['cc'] ) {
			$payload['Cc'] = implode( ',', $m['cc'] );
		}
		foreach ( self::b64_files( $m['files'] ) as $f ) {
			$payload['Attachments'][] = array( 'Name' => $f['name'], 'Content' => $f['data'], 'ContentType' => $f['type'] );
		}
		if ( ! empty( $m['send_id'] ) ) {
			$payload['Metadata'] = array( 'mellodesk_send' => (string) $m['send_id'] );
		}
		$res  = self::http( 'https://api.postmarkapp.com/email', array(
			'headers' => array( 'X-Postmark-Server-Token' => trim( Settings::get( 'postmark_token' ) ), 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
			'body'    => wp_json_encode( $payload ),
		) );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		return (string) ( $data['MessageID'] ?? '' );
	}

	/* ---------- Brevo ---------- */

	private static function brevo( array $m ) {
		$headers = $m['headers'];
		if ( ! empty( $m['send_id'] ) ) {
			$headers['X-Mailin-custom'] = 'mellodesk_send:' . $m['send_id'];
		}
		$payload = array(
			'sender'      => array_filter( array( 'email' => $m['from'], 'name' => $m['from_name'] ) ),
			'to'          => array( array_filter( array( 'email' => $m['to'], 'name' => $m['to_name'] ) ) ),
			'subject'     => $m['subject'],
			'htmlContent' => $m['html'],
		);
		if ( $m['text'] !== '' ) {
			$payload['textContent'] = $m['text'];
		}
		if ( $headers ) {
			$payload['headers'] = (object) $headers;
		}
		if ( $m['reply_to'] ) {
			$payload['replyTo'] = array( 'email' => $m['reply_to'] );
		}
		if ( $m['cc'] ) {
			$payload['cc'] = array_map( function ( $e ) { return array( 'email' => $e ); }, $m['cc'] );
		}
		foreach ( self::b64_files( $m['files'] ) as $f ) {
			$payload['attachment'][] = array( 'content' => $f['data'], 'name' => $f['name'] );
		}
		$res  = self::http( 'https://api.brevo.com/v3/smtp/email', array(
			'headers' => array( 'api-key' => trim( Settings::get( 'brevo_key' ) ), 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
			'body'    => wp_json_encode( $payload ),
		) );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		return trim( (string) ( $data['messageId'] ?? '' ), '<>' );
	}

	/* ---------- SMTP (PHPMailer from WordPress core, one connection per batch) ---------- */

	private static function phpmailer() {
		if ( ! class_exists( '\PHPMailer\PHPMailer\PHPMailer' ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
		}
		return new \PHPMailer\PHPMailer\PHPMailer( true );
	}

	/** A ready PHPMailer for SMTP: the saved server, or the connected Google / Microsoft account. */
	public static function smtp_client( $oauth = false, array $over = array() ) {
		$p = self::phpmailer();
		$p->isSMTP();
		if ( $oauth ) {
			$a = OAuth::account();
			if ( ! $a ) {
				throw new \RuntimeException( 'No Google or Microsoft account is connected.' );
			}
			$cfg              = OAuth::PROVIDERS[ $a['provider'] ]['smtp'];
			$p->Host          = $cfg[0];
			$p->Port          = $cfg[1];
			$p->SMTPSecure    = $cfg[2];
			$p->SMTPAuth      = true;
			$p->AuthType      = 'XOAUTH2';
			$p->Username      = $a['email'];
			$p->setOAuth( new XOAuth( $a['email'] ) );
		} else {
			$p->Host          = (string) ( $over['smtp_host'] ?? Settings::get( 'smtp_host' ) );
			$p->Port          = (int) ( $over['smtp_port'] ?? Settings::get( 'smtp_port', 587 ) );
			$secure           = (string) ( $over['smtp_secure'] ?? Settings::get( 'smtp_secure', 'tls' ) );
			$p->SMTPSecure    = in_array( $secure, array( 'tls', 'ssl' ), true ) ? $secure : '';
			$p->SMTPAutoTLS   = $secure !== 'none';
			$user             = (string) ( $over['smtp_user'] ?? Settings::get( 'smtp_user' ) );
			$p->SMTPAuth      = $user !== '';
			$p->Username      = $user;
			$p->Password      = isset( $over['smtp_pass'] ) && $over['smtp_pass'] !== '' ? (string) $over['smtp_pass'] : \MelloDesk\Crypt::dec( Settings::get( 'smtp_pass' ) );
			$why              = $user !== '' && $p->Password === '' ? \MelloDesk\Crypt::problem( 'smtp_pass' ) : '';
			if ( $why !== '' ) {
				// Not a login error: the saved password cannot be read (MEL-149).
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text for the admin app's JSON and the health panel; React escapes it.
				throw new \RuntimeException( $why );
			}
		}
		$p->CharSet = 'UTF-8';
		$p->Timeout = (int) ( $over['timeout'] ?? 20 );
		return $p;
	}

	/** Log in to the SMTP server without sending anything. */
	public static function smtp_test( $oauth = false, array $over = array() ) {
		$p = self::smtp_client( $oauth, $over );
		try {
			if ( ! $p->smtpConnect() ) {
				throw new \RuntimeException( 'Could not log in to the SMTP server.' );
			}
		} catch ( \Throwable $e ) {
			throw new \RuntimeException( 'Sending (SMTP): ' . $e->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text message for a REST error or log, never printed as HTML.
		} finally {
			$p->smtpClose();
		}
		return true;
	}

	private static function smtp( array $m, $oauth = false ) {
		if ( ! self::$smtp || self::$smtp_oauth !== $oauth ) {
			$p                = self::smtp_client( $oauth );
			self::$smtp_oauth = $oauth;
			$p->SMTPKeepAlive = true;
			self::$smtp       = $p;
		}
		$p = self::$smtp;
		$p->clearAllRecipients();
		$p->clearReplyTos();
		$p->clearCustomHeaders();
		$p->clearAttachments();
		$p->setFrom( $m['from'], $m['from_name'], false );
		$p->addAddress( $m['to'], $m['to_name'] );
		foreach ( $m['cc'] as $cc ) {
			$p->addCC( $cc );
		}
		foreach ( $m['files'] as $f ) {
			if ( ! empty( $f['path'] ) && is_readable( $f['path'] ) ) {
				$p->addAttachment( $f['path'], (string) $f['name'], 'base64', (string) ( $f['type'] ?: '' ) );
			}
		}
		if ( $m['reply_to'] ) {
			$p->addReplyTo( $m['reply_to'] );
		}
		$p->Subject   = $m['subject'];
		$p->isHTML( true );
		$p->Body      = $m['html'];
		$p->AltBody   = $m['text'];
		$p->MessageID = $m['message_id'];
		foreach ( $m['headers'] as $k => $v ) {
			$p->addCustomHeader( $k, $v );
		}
		try {
			$p->send();
		} catch ( \Throwable $e ) {
			$p->smtpClose();
			self::$smtp = null;
			throw new \RuntimeException( 'SMTP: ' . $e->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text message for a REST error or log, never printed as HTML.
		}
		return trim( $m['message_id'], '<>' );
	}

	/* ---------- wp_mail (testing) ---------- */

	private static function wp_mail( array $m ) {
		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
			'From: ' . self::address( $m['from'], $m['from_name'] ),
		);
		if ( $m['reply_to'] ) {
			$headers[] = 'Reply-To: ' . $m['reply_to'];
		}
		foreach ( $m['cc'] as $cc ) {
			$headers[] = 'Cc: ' . $cc;
		}
		foreach ( $m['headers'] as $k => $v ) {
			$headers[] = $k . ': ' . $v;
		}
		$init = function ( $phpmailer ) use ( $m ) {
			$phpmailer->MessageID = $m['message_id'];
			$phpmailer->AltBody   = $m['text'];
			foreach ( $m['files'] as $f ) {
				if ( ! empty( $f['path'] ) && is_readable( $f['path'] ) ) {
					$phpmailer->addAttachment( $f['path'], (string) $f['name'] );
				}
			}
		};
		$error = null;
		$fail  = function ( $wp_error ) use ( &$error ) {
			$error = $wp_error->get_error_message();
		};
		add_action( 'phpmailer_init', $init, 999 );
		add_action( 'wp_mail_failed', $fail );
		$ok = wp_mail( self::address( $m['to'], $m['to_name'] ), $m['subject'], $m['html'], $headers );
		remove_action( 'phpmailer_init', $init, 999 );
		remove_action( 'wp_mail_failed', $fail );
		if ( ! $ok ) {
			$why = 'wp_mail could not send' . ( $error ? ': ' . $error : '' );
			if ( $error && stripos( $error, 'instantiate mail function' ) !== false ) {
				$why .= ' Your host does not send email from WordPress. Choose SMTP or an email service under Settings → Mailbox & email → Sending email.';
			}
			throw new \RuntimeException( $why ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text message for a REST error or log, never printed as HTML.
		}
		return trim( $m['message_id'], '<>' );
	}

}
