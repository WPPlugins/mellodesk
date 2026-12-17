<?php
namespace MelloDesk\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Incoming support email from any provider:
 *  - Amazon SES receiving → SNS (raw email inside the notification)
 *  - Postmark / Mailgun / SendGrid inbound webhooks (their field names are read below)
 *  - Anything else that posts {from, subject, text, message_id, in_reply_to, to}
 */
class Inbound {

	public static function handle( \WP_REST_Request $r ) {
		$json = json_decode( $r->get_body(), true );
		$type = is_array( $json ) ? ( $json['Type'] ?? null ) : null;

		if ( $type === 'SubscriptionConfirmation' ) {
			$url  = (string) ( $json['SubscribeURL'] ?? '' );
			$host = (string) wp_parse_url( $url, PHP_URL_HOST );
			if ( strpos( $url, 'https://' ) === 0 && preg_match( '/^sns\.[a-z0-9-]+\.amazonaws\.com$/', $host ) ) {
				wp_remote_get( $url, array( 'timeout' => 10 ) );
				update_option( 'mellodesk_inbound_confirmed_at', time(), false );
			}
			return 'ok';
		}
		if ( $type === 'Notification' ) {
			$msg = json_decode( (string) ( $json['Message'] ?? '' ), true ) ?: array();
			$raw = (string) ( $msg['content'] ?? '' );
			if ( strtoupper( (string) ( $msg['receipt']['action']['encoding'] ?? '' ) ) === 'BASE64' ) {
				$raw = (string) base64_decode( $raw ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Amazon SES delivers the raw email base64-encoded; this is email content, never code.
			}
			if ( $raw === '' ) {
				return 'ignored';
			}
			$in = Mime::parse( $raw );
		} elseif ( $r->get_param( 'raw' ) || ( $r->get_param( 'email' ) && strpos( (string) $r->get_param( 'email' ), "\n" ) !== false ) ) {
			$in = Mime::parse( (string) ( $r->get_param( 'raw' ) ?: $r->get_param( 'email' ) ) ); // SendGrid "raw" mode
		} else {
			$in = self::fields( is_array( $json ) ? $json : $r->get_params() );
		}
		$in = self::clean( $in );
		if ( ! empty( $in['bounce'] ) ) {
			Inbox::bounce( $in['bounce'] );
			return 'ok';
		}
		if ( ! empty( $in['auto'] ) ) {
			return 'ignored'; // out-of-office and other robots
		}
		$test = get_option( 'mellodesk_mailbox_test' );
		if ( is_array( $test ) && ! empty( $test['code'] ) && strpos( (string) ( $in['subject'] ?? '' ), $test['code'] ) !== false ) {
			$test['received'] = time();
			update_option( 'mellodesk_mailbox_test', $test, false );
			update_option( 'mellodesk_inbound_last_at', time(), false );
			return 'ok';
		}
		update_option( 'mellodesk_inbound_last_at', time(), false );
		// Files: from the raw email, or the provider's own fields (Postmark JSON, Mailgun/SendGrid uploads).
		$files = array_merge( (array) ( $in['files'] ?? array() ), self::provider_files( $r, is_array( $json ) ? $json : $r->get_params() ) );
		unset( $in['files'] );
		if ( $files ) {
			$in['email_files'] = $files; // saved by Inbox::receive once it knows this is not a duplicate
		}
		$t = Inbox::receive( $in + array( 'channel' => 'email' ) );
		return $t ? 'ok' : 'ignored';
	}

	/** Attachments in the shapes Postmark, Mailgun, SendGrid and plain JSON send them. */
	public static function provider_files( \WP_REST_Request $r, array $p ) {
		$out = array();
		// Postmark: Attachments[{Name, Content (base64), ContentType}]. Plain JSON: attachments[{name, content, type}].
		foreach ( array( 'Attachments', 'attachments' ) as $k ) {
			foreach ( (array) ( $p[ $k ] ?? array() ) as $a ) {
				if ( ! is_array( $a ) ) {
					continue;
				}
				$b64 = (string) ( $a['Content'] ?? $a['content'] ?? '' );
				if ( $b64 === '' ) {
					continue;
				}
				$out[] = array( 'name' => (string) ( $a['Name'] ?? $a['name'] ?? $a['filename'] ?? 'attachment' ), 'type' => (string) ( $a['ContentType'] ?? $a['type'] ?? '' ), 'data' => (string) base64_decode( $b64 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- email attachments arrive base64-encoded from the mail provider; they are stored as files after the type check, never run.
			}
		}
		// Mailgun (attachment-1…) and SendGrid parsed mode (attachment1…): real uploaded files.
		foreach ( $r->get_file_params() as $f ) {
			if ( isset( $f['tmp_name'] ) && is_string( $f['tmp_name'] ) && (int) ( $f['error'] ?? 1 ) === UPLOAD_ERR_OK && is_uploaded_file( $f['tmp_name'] ) ) {
				$out[] = array( 'name' => (string) $f['name'], 'type' => (string) $f['type'], 'data' => (string) file_get_contents( $f['tmp_name'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads an uploaded attachment from PHP's temp folder (a local file, not a URL).
			}
		}
		return $out;
	}

	private static function get( array $p, $key ) {
		foreach ( explode( '|', $key ) as $k ) {
			$v = $p;
			foreach ( explode( '.', $k ) as $part ) {
				$v = is_array( $v ) && array_key_exists( $part, $v ) ? $v[ $part ] : null;
			}
			if ( $v !== null && $v !== '' ) {
				return $v;
			}
		}
		return null;
	}

	/** Every field of an incoming email, sanitized for what it is, before anything else uses it. */
	public static function clean( array $in ) {
		foreach ( array( 'name', 'subject' ) as $k ) {
			if ( isset( $in[ $k ] ) ) {
				$in[ $k ] = sanitize_text_field( (string) $in[ $k ] );
			}
		}
		// Message-IDs look like <id@host>: drop the brackets first, or they would be taken for a tag.
		$mid = function ( $v ) {
			return sanitize_text_field( str_replace( array( '<', '>' ), ' ', (string) $v ) );
		};
		foreach ( array( 'message_id', 'in_reply_to' ) as $k ) {
			if ( isset( $in[ $k ] ) ) {
				$in[ $k ] = $mid( $in[ $k ] );
			}
		}
		if ( isset( $in['email'] ) ) {
			$in['email'] = sanitize_email( (string) $in['email'] );
		}
		if ( isset( $in['body'] ) ) {
			$in['body'] = sanitize_textarea_field( (string) $in['body'] );
		}
		foreach ( array( 'to', 'cc' ) as $k ) {
			if ( isset( $in[ $k ] ) ) {
				$in[ $k ] = array_values( array_filter( array_map( 'sanitize_email', (array) $in[ $k ] ) ) );
			}
		}
		if ( isset( $in['references'] ) ) {
			$in['references'] = array_values( array_filter( array_map( $mid, (array) $in['references'] ) ) );
		}
		$in['auto'] = ! empty( $in['auto'] );
		return $in;
	}

	/** Postmark, Mailgun, SendGrid (parsed) and plain JSON. */
	public static function fields( array $p ) {
		list( $name, $email ) = Mime::address( (string) self::get( $p, 'FromFull.Email|sender|from|From' ) );
		$name    = self::get( $p, 'FromFull.Name|name' ) ?: $name;
		$headers = array();
		foreach ( (array) ( $p['Headers'] ?? array() ) as $h ) {
			if ( is_array( $h ) ) {
				$headers[ strtolower( $h['Name'] ?? '' ) ] = $h['Value'] ?? '';
			}
		}
		$html = (string) self::get( $p, 'HtmlBody|body-html|html' );
		$text = (string) self::get( $p, 'StrippedTextReply|stripped-text|TextBody|body-plain|text|message' );
		$to   = array();
		foreach ( (array) ( $p['ToFull'] ?? array() ) as $x ) {
			$to[] = $x['Email'] ?? '';
		}
		$to   = array_merge( $to, explode( ',', (string) self::get( $p, 'recipient|To|to' ) ) );
		$cc   = array();
		foreach ( (array) ( $p['CcFull'] ?? array() ) as $x ) {
			$cc[] = $x['Email'] ?? '';
		}
		$cc = array_merge( $cc, Mime::addresses( (string) self::get( $p, 'Cc|cc' ) ) );
		// Contact forms send from the site with the customer in Reply-To.
		list( $rname, $remail ) = Mime::address( (string) ( self::get( $p, 'ReplyTo|Reply-To|reply_to' ) ?: ( $headers['reply-to'] ?? '' ) ) );
		if ( $remail !== '' && $remail !== $email && is_email( $remail ) && Mime::robot_sender( $email ) ) {
			$email = $remail;
			$name  = $rname ?: null;
		}
		return array(
			'email'       => $email,
			'name'        => $name,
			'subject'     => (string) self::get( $p, 'Subject|subject' ),
			'body'        => ( $html !== '' ? Mime::html_to_text( $html ) : '' ) ?: Mime::tidy_plain( $text ),
			'message_id'  => self::get( $p, 'MessageID|Message-Id|message_id' ) ?: ( $headers['message-id'] ?? null ),
			'in_reply_to' => self::get( $p, 'In-Reply-To|in_reply_to' ) ?: ( $headers['in-reply-to'] ?? null ),
			'references'  => preg_split( '/\s+/', trim( (string) ( self::get( $p, 'References' ) ?: ( $headers['references'] ?? '' ) ) ), -1, PREG_SPLIT_NO_EMPTY ),
			'to'          => array_values( array_filter( array_map( 'trim', $to ) ) ),
			'cc'          => array_values( array_filter( array_merge( Mime::addresses( implode( ',', $to ) ), $cc ) ) ),
			'auto'        => isset( $headers['auto-submitted'] ) && strtolower( $headers['auto-submitted'] ) !== 'no',
		);
	}
}
