<?php
namespace MelloDesk\Ai;

use MelloDesk\Support\Rich;

defined( 'ABSPATH' ) || exit;

/** Shared text helpers for the AI features: a message as clean plain text, clipped, without email addresses. */
class Thread {

	/** Characters kept per message / article / saved reply, so a long thread cannot make a request huge. */
	const CLIP = 2500;

	/** A stored message (email HTML or plain chat text) as plain text. */
	public static function text( $m ) {
		return Rich::is_html( $m ) ? Rich::to_text( $m->body ) : (string) $m->body;
	}

	/** Tidy line breaks and cut at $max characters. */
	public static function clip( $text, $max = self::CLIP ) {
		$text = trim( (string) preg_replace( "/\n{3,}/", "\n\n", str_replace( "\r", '', (string) $text ) ) );
		return mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max ) . '…' : $text;
	}

	/** The AI never needs an email address to help: replace them with [email]. */
	public static function no_emails( $text ) {
		return (string) preg_replace( '/[^\s<>@·]+@[^\s<>@·]+\.[a-z]{2,}/i', '[email]', (string) $text );
	}

	/** The language of the person using the app (their WordPress profile language), as words for the AI. */
	public static function reader_language() {
		$locale = (string) get_user_locale();
		return strpos( $locale, 'en' ) === 0 || $locale === '' ? 'English' : 'the language of the WordPress locale "' . $locale . '"';
	}
}
