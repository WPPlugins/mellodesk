<?php
namespace MelloDesk\Ai;

use MelloDesk\Db;
use MelloDesk\Settings;
use MelloDesk\Support\Context;
use MelloDesk\Support\Docs;
use MelloDesk\Support\Knowledge;
use MelloDesk\Support\Rich;
use MelloDesk\Support\Tickets;

defined( 'ABSPATH' ) || exit;

/**
 * "Draft with AI" in a conversation (Free, MEL-16). Writes a reply suggestion and returns it.
 * It never saves or sends anything: the person reads it in the reply box, edits it and presses Send.
 *
 * What the AI sees: the conversation (last MESSAGES public messages), this customer's facts and
 * orders (Support\Context), the help center articles that match, and the team's saved replies.
 * Email addresses are taken out first; the AI does not need them to write a reply.
 */
class Draft {

	const MESSAGES = 12;
	const ARTICLES = 3;
	const SAVED    = 8;
	/** Characters kept per message / article / saved reply, so a long thread cannot make the request huge. */
	const CLIP = 2500;

	/**
	 * @return array text (plain), model
	 * @throws AiError When AI is off or the AI service fails (message written for the person).
	 */
	public static function write( $t ) {
		$messages = self::conversation( $t );
		if ( ! $messages ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text for the admin app's JSON; React escapes it.
			throw new AiError( __( 'This conversation has no message from the customer yet, so there is nothing to answer.', 'mellodesk' ), 'error' );
		}
		$articles = Knowledge::search( $t->subject . ' ' . self::last_customer_text( $messages ), self::ARTICLES );
		$out      = Ai::complete( self::system( $t, $articles ), $messages, array( 'max_tokens' => 4000, 'effort' => 'medium' ) );
		return array(
			'text'  => Ai::unquote( $out['text'] ), // **bold** stays: the reply box turns it into bold text
			'model' => $out['model'],
		);
	}

	/**
	 * The thread as alternating user (customer) / assistant (team) turns, oldest first, ending with the customer.
	 * Same-side messages in a row are joined, as both APIs want turns to alternate.
	 */
	public static function conversation( $t ) {
		$rows  = array_slice( Tickets::messages( $t->id, Tickets::PUBLIC_KINDS ), - self::MESSAGES );
		$turns = array();
		foreach ( $rows as $m ) {
			$role = $m->kind === 'customer' ? 'user' : 'assistant';
			$text = self::clip( Rich::is_html( $m ) ? Rich::to_text( $m->body ) : (string) $m->body );
			if ( $text === '' ) {
				continue;
			}
			$last = count( $turns ) - 1;
			if ( $last >= 0 && $turns[ $last ]['role'] === $role ) {
				$turns[ $last ]['content'] .= "\n\n" . $text;
			} else {
				$turns[] = array( 'role' => $role, 'content' => $text );
			}
		}
		while ( $turns && $turns[0]['role'] !== 'user' ) {
			array_shift( $turns ); // a thread can start with our own email; the AI must start from the customer
		}
		if ( $turns && end( $turns )['role'] !== 'user' ) {
			// We answered last: ask for a follow-up instead of leaving the AI nothing to reply to.
			$turns[] = array( 'role' => 'user', 'content' => '[No new message from the customer. Write the next reply from the team, for example a follow-up.]' );
		}
		return $turns;
	}

	/** Instructions + everything the AI may use. Facts go here, not in the turns, so the customer's words stay theirs. */
	public static function system( $t, array $articles ) {
		$shop  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$lines = array(
			'You write a reply for the support team of the online shop "' . $shop . '". A person on the team reads your text, may change it, and sends it.',
			'Write only the reply text: plain text, no subject line, no markdown headings, no notes to the team.',
			'Answer in the language the customer wrote in. Be warm, short and clear. Use the customer\'s first name when you know it.',
			$t->channel === 'chat' && ( $t->chat_state ?? '' ) === 'live' ? 'This is a live chat: one to three short sentences, no greeting line, no signature.' : 'This is an email: greet, answer, and end with a short sign-off from "' . Settings::get( 'support_from_name' ) . '".',
			'Use only the facts below. Never invent order details, prices, dates, tracking numbers, links or policies. If something needed is missing, say the team will check and come back, and ask the customer for what is missing.',
			'Never promise refunds, discounts or exceptions unless a saved reply or article below says so.',
		);
		$facts = array_map( array( __CLASS__, 'no_emails' ), Context::for_ticket( $t )['lines'] );
		$out   = implode( "\n", $lines ) . "\n\n<customer>\n" . implode( "\n", $facts ) . "\n</customer>";
		if ( $t->subject !== '' ) {
			$out .= "\n\n<subject>" . self::clip( $t->subject ) . '</subject>';
		}
		foreach ( $articles as $a ) {
			$out .= "\n\n<help_article title=\"" . esc_attr( $a->title ) . '" url="' . esc_url( Docs::article_url( $a ) ) . "\">\n" . self::clip( wp_strip_all_tags( Knowledge::render( $a->body ) ) ) . "\n</help_article>";
		}
		foreach ( self::saved_replies() as $s ) {
			$out .= "\n\n<saved_reply title=\"" . esc_attr( $s->title ) . "\">\n" . self::clip( ( $s->format ?? '' ) === 'html' ? Rich::to_text( $s->body ) : $s->body ) . "\n</saved_reply>";
		}
		return $out . "\n\nWhen an article answers the question, you may add its url on its own line.";
	}

	/** The team's most used saved replies: their wording and policies are the best example of how this shop answers. */
	private static function saved_replies() {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT title, body, format FROM %i ORDER BY used_count DESC, id LIMIT %d', Db::t( 'macros' ), self::SAVED ) );
	}

	private static function last_customer_text( array $turns ) {
		for ( $i = count( $turns ) - 1; $i >= 0; $i-- ) {
			if ( $turns[ $i ]['role'] === 'user' ) {
				return $turns[ $i ]['content'];
			}
		}
		return '';
	}

	private static function clip( $text ) {
		$text = trim( preg_replace( "/\n{3,}/", "\n\n", str_replace( "\r", '', (string) $text ) ) );
		return mb_strlen( $text ) > self::CLIP ? mb_substr( $text, 0, self::CLIP ) . '…' : $text;
	}

	public static function no_emails( $text ) {
		return preg_replace( '/[^\s<>@·]+@[^\s<>@·]+\.[a-z]{2,}/i', '[email]', (string) $text );
	}
}
