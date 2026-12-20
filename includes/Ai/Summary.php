<?php
namespace MelloDesk\Ai;

use MelloDesk\Support\Tickets;

defined( 'ABSPATH' ) || exit;

/**
 * "Summarize" in a conversation (Free, MEL-20): a short summary of the thread for the team, on click.
 * Nothing is saved; the person can keep it as an internal note from the app.
 *
 * The AI reads the last MESSAGES messages (customer, team replies and internal notes), each clipped,
 * with email addresses taken out.
 */
class Summary {

	const MESSAGES = 40;
	/** Characters per message: enough for the point of a long email, not its quoted history. */
	const CLIP = 1500;

	/**
	 * @param object $t Ticket row.
	 * @return array text (plain, "- " bullet lines), model, messages (how many were read)
	 * @throws AiError When there is nothing to summarize, AI is off, or the AI service fails.
	 */
	public static function write( $t ) {
		$rows  = array_slice( Tickets::messages( $t->id, array( 'customer', 'reply', 'ai', 'note' ) ), - self::MESSAGES );
		$lines = array();
		foreach ( $rows as $m ) {
			$text = Thread::no_emails( Thread::clip( Thread::text( $m ), self::CLIP ) );
			if ( $text !== '' ) {
				$lines[] = '<message from="' . self::who( $m->kind ) . '" at="' . esc_attr( substr( (string) $m->created_at, 0, 16 ) ) . "\">\n" . $text . "\n</message>";
			}
		}
		if ( ! $lines ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text for the admin app's JSON; React escapes it.
			throw new AiError( __( 'This conversation has no messages yet, so there is nothing to summarize.', 'mellodesk' ), 'error' );
		}
		$system = "You summarize a customer support conversation for the support team, so a teammate understands it in ten seconds.\n"
			. "Write 2 to 6 short lines, each starting with \"- \": what the customer wants, what has happened so far (orders, promises, what the team already did), and what is still open or the next step.\n"
			. 'Write in ' . Thread::reader_language() . ", whatever language the customer wrote in. Use only facts from the messages. Plain text: no headings, no bold, no intro sentence.\n"
			. 'Messages marked from="team note" are internal notes the customer never saw.';
		$user   = ( $t->subject !== '' ? '<subject>' . Thread::clip( $t->subject, 200 ) . "</subject>\n\n" : '' ) . implode( "\n\n", $lines );
		$out    = Ai::complete( $system, array( array( 'role' => 'user', 'content' => $user ) ), array( 'max_tokens' => 1500, 'effort' => 'low' ) );
		return array(
			'text'     => self::tidy( $out['text'] ),
			'model'    => $out['model'],
			'messages' => count( $lines ),
		);
	}

	private static function who( $kind ) {
		return array(
			'customer' => 'customer',
			'note'     => 'team note',
		)[ $kind ] ?? 'team';
	}

	/** Bullets as "- ", whatever bullet character the model used; no bold markers, no blank lines. */
	public static function tidy( $text ) {
		$out = array();
		foreach ( preg_split( '/\R/u', Ai::unquote( $text ) ) as $line ) {
			$line = trim( str_replace( '**', '', $line ) );
			if ( $line !== '' ) {
				$out[] = (string) preg_replace( '/^(?:[-*•–]|\d+[.)])\s*/u', '- ', $line );
			}
		}
		return implode( "\n", $out );
	}
}
