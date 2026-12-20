<?php
namespace MelloDesk\Ai;

use MelloDesk\Support\Rich;
use MelloDesk\Support\Tickets;

defined( 'ABSPATH' ) || exit;

/**
 * Translation on click (Free, MEL-21). Nothing is saved or sent here.
 *  - message(): a customer's message into the language of the person reading it (their WordPress profile language).
 *  - reply():   the text in the reply box into the language the customer writes in (read from their last message).
 *               Like Rewrite, it sends the team's own text as written, addresses included, so none get lost.
 * When the text is already in the wanted language the AI answers SAME and the app says so instead of
 * showing a copy.
 */
class Translate {

	/** Longest text we translate in one go. */
	const MAX = 6000;
	/** What the AI answers when there is nothing to translate. */
	const SAME = 'SAME';

	/**
	 * @return array text (plain; '' when same), same (bool), model
	 * @throws AiError
	 */
	public static function message( $t, $message ) {
		$text = Thread::no_emails( Thread::clip( Thread::text( $message ), self::MAX ) ); // the original, with its addresses, stays on screen
		if ( $text === '' ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text for the admin app's JSON; React escapes it.
			throw new AiError( __( 'This message has no text to translate.', 'mellodesk' ), 'error' );
		}
		$to = Thread::reader_language();
		return self::run( "Translate the customer's support message into " . $to . '.', $to, $text );
	}

	/**
	 * @param object $t    Ticket row.
	 * @param string $text Reply box HTML or text.
	 * @return array text (plain, **bold** kept; '' when same), same (bool), model
	 * @throws AiError
	 */
	public static function reply( $t, $text ) {
		$why = '';
		if ( preg_match( '/<img\b/i', (string) $text ) ) {
			$why = __( 'Translate works on text only. Translate first, then add the images.', 'mellodesk' );
		}
		$plain = Rich::to_text( (string) $text );
		if ( $why === '' && $plain === '' ) {
			$why = __( 'Write something first, then translate it.', 'mellodesk' );
		} elseif ( $why === '' && mb_strlen( $plain ) > self::MAX ) {
			/* translators: %s: number of characters */
			$why = sprintf( __( 'This reply is too long to translate (more than %s characters).', 'mellodesk' ), number_format_i18n( self::MAX ) );
		}
		$sample = $why === '' ? self::customer_sample( $t ) : '';
		if ( $why === '' && $sample === '' ) {
			$why = __( 'The customer has not written yet, so their language is not known.', 'mellodesk' );
		}
		if ( $why !== '' ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text for the admin app's JSON; React escapes it.
			throw new AiError( $why, 'error' );
		}
		$task = "Translate a support reply into the language the customer writes in. This is how the customer writes:\n<customer_sample>\n" . $sample . "\n</customer_sample>";
		return self::run( $task, "the customer's language", $plain );
	}

	/** The customer's last message (up to 400 characters): enough to tell their language. */
	private static function customer_sample( $t ) {
		$m = Tickets::last_message( $t->id, array( 'customer' ) );
		return $m ? Thread::no_emails( Thread::clip( Thread::text( $m ), 400 ) ) : '';
	}

	private static function run( $task, $to, $text ) {
		$system = $task . "\n"
			. 'Keep the meaning, tone, names, numbers, order details, dates and links exactly. Keep paragraphs; **bold** may stay. Do not add or leave out anything.' . "\n"
			. 'If the text is already written in ' . $to . ', answer with the single word ' . self::SAME . ".\n"
			. 'Otherwise answer with the translation only: no quotes, no notes, no name of the language.';
		$out  = Ai::complete( $system, array( array( 'role' => 'user', 'content' => $text ) ), array( 'max_tokens' => 4000, 'effort' => 'low' ) );
		$same = strtoupper( trim( (string) $out['text'], " \t\n\r\0\x0B.\"'" ) ) === self::SAME;
		return array(
			'text'  => $same ? '' : Ai::unquote( $out['text'] ),
			'same'  => $same,
			'model' => $out['model'],
		);
	}
}
