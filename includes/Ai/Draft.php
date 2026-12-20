<?php
namespace MelloDesk\Ai;

use MelloDesk\Db;
use MelloDesk\Settings;
use MelloDesk\Knowledge\Search;
use MelloDesk\Support\Context;
use MelloDesk\Support\Docs;
use MelloDesk\Support\Rich;
use MelloDesk\Support\Tickets;

defined( 'ABSPATH' ) || exit;

/**
 * "Draft with AI" in a conversation (Free, MEL-16). Writes a reply suggestion and returns it.
 * It never saves or sends anything: the person reads it in the reply box, edits it and presses Send.
 *
 * What the AI sees: the conversation (last MESSAGES public messages), this customer's facts and
 * orders (Support\Context), the pieces of help center articles and saved replies that match the
 * question (knowledge index, MEL-22), and the team's most used saved replies as examples of its tone.
 * Email addresses are taken out first; the AI does not need them to write a reply.
 */
class Draft {

	const MESSAGES = 12;
	/** Knowledge pieces (help center sections and saved replies) that match the question. */
	const KNOWLEDGE = 6;
	/** Most used saved replies, added as examples of how this team writes. */
	const TONE = 3;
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
		$knowledge = Search::run( $t->subject . ' ' . self::last_customer_text( $messages ), array( 'limit' => self::KNOWLEDGE ) );
		$out       = Ai::complete( self::system( $t, $knowledge ), $messages, array( 'max_tokens' => 4000, 'effort' => 'medium' ) );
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
			$text = Thread::clip( Thread::text( $m ) );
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
	public static function system( $t, array $knowledge ) {
		$shop  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$lines = array(
			'You write a reply for the support team of the online shop "' . $shop . '". A person on the team reads your text, may change it, and sends it.',
			'Write only the reply text: plain text, no subject line, no markdown headings, no notes to the team.',
			'Answer in the language the customer wrote in. Be warm, short and clear. Use the customer\'s first name when you know it.',
			$t->channel === 'chat' && ( $t->chat_state ?? '' ) === 'live' ? 'This is a live chat: one to three short sentences, no greeting line, no signature.' : 'This is an email: greet, answer, and end with a short sign-off from "' . Settings::get( 'support_from_name' ) . '".',
			'Use only the facts below. Never invent order details, prices, dates, tracking numbers, links or policies. If something needed is missing, say the team will check and come back, and ask the customer for what is missing.',
			'Never promise refunds, discounts or exceptions unless a saved reply or article below says so.',
		);
		$facts = array_map( array( Thread::class, 'no_emails' ), Context::for_ticket( $t )['lines'] );
		$out   = implode( "\n", $lines ) . "\n\n<customer>\n" . implode( "\n", $facts ) . "\n</customer>";
		if ( $t->subject !== '' ) {
			$out .= "\n\n<subject>" . Thread::clip( $t->subject ) . '</subject>';
		}
		$used = array();
		$urls = self::article_urls( $knowledge );
		foreach ( $knowledge as $k ) {
			if ( $k->source === 'macro' ) {
				$used[] = (int) $k->source_id;
				$out   .= "\n\n<saved_reply title=\"" . esc_attr( $k->title ) . "\">\n" . Thread::clip( $k->body ) . "\n</saved_reply>";
			} else {
				$attrs = ' title="' . esc_attr( $k->title ) . '"';
				$attrs .= $k->heading !== '' ? ' section="' . esc_attr( $k->heading ) . '"' : '';
				$attrs .= ! empty( $urls[ (int) $k->source_id ] ) ? ' url="' . esc_url( $urls[ (int) $k->source_id ] ) . '"' : '';
				$out   .= "\n\n<help_article" . $attrs . ">\n" . Thread::clip( $k->body ) . "\n</help_article>";
			}
		}
		foreach ( self::tone_examples( $used ) as $s ) {
			$out .= "\n\n<saved_reply title=\"" . esc_attr( $s->title ) . "\" use=\"tone example\">\n" . Thread::clip( ( $s->format ?? '' ) === 'html' ? Rich::to_text( $s->body ) : $s->body ) . "\n</saved_reply>";
		}
		return $out . "\n\nWhen an article answers the question, you may add its url on its own line.";
	}

	/** Public addresses of the articles among the hits (internal articles have none: customers cannot open them). */
	private static function article_urls( array $knowledge ) {
		global $wpdb;
		$ids = Db::ids( array_map( function ( $k ) {
			return $k->source === 'article' && (int) $k->is_public ? (int) $k->source_id : 0;
		}, $knowledge ) );
		if ( ! $ids ) {
			return array();
		}
		$urls = array();
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Db::ph() gives only "%d,%d…" placeholders; the ids are in the args.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, slug FROM %i WHERE id IN (' . Db::ph( $ids ) . ')', array_merge( array( Db::t( 'kb_articles' ) ), $ids ) ) );
		// phpcs:enable
		foreach ( $rows as $a ) {
			$urls[ (int) $a->id ] = Docs::article_url( $a );
		}
		return $urls;
	}

	/** The team's most used saved replies (not already sent as a match): the best example of how this shop writes. */
	private static function tone_examples( array $skip ) {
		global $wpdb;
		$skip = $skip ? $skip : array( 0 );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Db::ph() gives only "%d,%d…" placeholders; the ids are in the args.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT title, body, format FROM %i WHERE id NOT IN (' . Db::ph( $skip ) . ') ORDER BY used_count DESC, id LIMIT %d', array_merge( array( Db::t( 'macros' ) ), $skip, array( self::TONE ) ) ) );
		// phpcs:enable
		return $rows;
	}

	private static function last_customer_text( array $turns ) {
		for ( $i = count( $turns ) - 1; $i >= 0; $i-- ) {
			if ( $turns[ $i ]['role'] === 'user' ) {
				return $turns[ $i ]['content'];
			}
		}
		return '';
	}
}
