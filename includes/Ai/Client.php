<?php
namespace MelloDesk\Ai;

defined( 'ABSPATH' ) || exit;

/** What every built-in provider shares: cleaning the conversation and checking the answer is usable. */
abstract class Client implements Provider {

	/** Only user/assistant turns with text; APIs reject anything else. */
	protected static function turns( array $messages ) {
		$out = array();
		foreach ( $messages as $m ) {
			$content = trim( (string) ( $m['content'] ?? '' ) );
			if ( $content !== '' ) {
				$out[] = array( 'role' => ( $m['role'] ?? '' ) === 'assistant' ? 'assistant' : 'user', 'content' => $content );
			}
		}
		return $out;
	}

	/**
	 * Stop with an owner-friendly AiError when the answer cannot be used.
	 *
	 * @param string $service Short name in messages, e.g. "Claude".
	 * @throws AiError
	 */
	protected static function check( $service, $refused, $cut_off, $text ) {
		if ( $refused ) {
			/* translators: %s: AI service name, e.g. Claude */
			list( $reason, $message ) = array( 'refused', sprintf( __( '%s would not write an answer for this conversation. Write this reply yourself.', 'mellodesk' ), $service ) );
		} elseif ( $cut_off ) {
			/* translators: %s: AI service name, e.g. Claude */
			list( $reason, $message ) = array( 'cut_off', sprintf( __( 'The %s answer was too long and got cut off. Try again, or ask for a shorter reply.', 'mellodesk' ), $service ) );
		} elseif ( trim( $text ) === '' ) {
			/* translators: %s: AI service name, e.g. Claude */
			list( $reason, $message ) = array( 'bad_answer', sprintf( __( '%s sent back an empty answer. Try again.', 'mellodesk' ), $service ) );
		} else {
			return;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text for the admin app's JSON; React escapes it.
		throw new AiError( $message, $reason );
	}

	/** The API's own error text from an error body (both built-in APIs use error.message). */
	public static function error_text( array $data ) {
		return (string) ( $data['error']['message'] ?? '' );
	}
}
