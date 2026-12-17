<?php
namespace MelloDesk\Ai;

use MelloDesk\Support\Rich;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrite and tone tools for the reply box (Free, MEL-17). The person's own text goes in, a better
 * version comes back into the editor. Nothing is saved or sent here.
 */
class Rewrite {

	/** Longest reply we rewrite; longer text would be slow and costly, and is rarely one reply. */
	const MAX = 6000;

	/** Tone id => what the AI is asked to do. The app shows the labels from tones(). */
	private static function instructions() {
		return array(
			'fix'        => 'Fix spelling, grammar and punctuation only. Keep the wording, tone and length.',
			'clearer'    => 'Make it clearer and easier to read: short sentences, one idea per paragraph. Keep every fact.',
			'friendlier' => 'Make it warmer and friendlier, like a helpful person in a small shop. Keep every fact.',
			'formal'     => 'Make it more formal and professional. Keep every fact.',
			'shorter'    => 'Make it shorter: keep only what the customer needs. Keep every fact that matters.',
		);
	}

	/** For the app: id => label. */
	public static function tones() {
		return array(
			'fix'        => __( 'Fix spelling and grammar', 'mellodesk' ),
			'clearer'    => __( 'Make it clearer', 'mellodesk' ),
			'friendlier' => __( 'Make it friendlier', 'mellodesk' ),
			'formal'     => __( 'Make it more formal', 'mellodesk' ),
			'shorter'    => __( 'Make it shorter', 'mellodesk' ),
		);
	}

	/**
	 * @param string $text Reply as editor HTML or plain text.
	 * @return array text (plain, **bold** kept), model
	 * @throws AiError
	 */
	public static function run( $text, $tone ) {
		$task = self::instructions()[ $tone ] ?? null;
		$why  = '';
		if ( ! $task ) {
			$why = __( 'Pick one of the rewrite options.', 'mellodesk' );
		} elseif ( preg_match( '/<img\b/i', (string) $text ) ) {
			$why = __( 'Rewrite works on text only. Rewrite first, then add the images.', 'mellodesk' );
		}
		$plain = Rich::to_text( (string) $text ); // the reply box sends HTML
		if ( $why === '' && $plain === '' ) {
			$why = __( 'Write something first, then rewrite it.', 'mellodesk' );
		} elseif ( $why === '' && mb_strlen( $plain ) > self::MAX ) {
			/* translators: %s: number of characters */
			$why = sprintf( __( 'This reply is too long to rewrite (more than %s characters).', 'mellodesk' ), number_format_i18n( self::MAX ) );
		}
		if ( $why !== '' ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text for the admin app's JSON; React escapes it.
			throw new AiError( $why, 'error' );
		}
		$system = "You edit a reply that a support person wrote to a customer.\n" . $task . "\n"
			. "Write in the same language as the reply. Keep names, numbers, order details, dates and links exactly as they are. Do not add facts, promises or a signature that is not there.\n"
			. 'Answer with the edited reply only: plain text, paragraphs separated by a blank line, **bold** allowed, no quotes around it, no comments.';
		$out = Ai::complete( $system, array( array( 'role' => 'user', 'content' => $plain ) ), array( 'max_tokens' => 4000, 'effort' => 'low' ) );
		return array(
			'text'  => Ai::unquote( $out['text'] ),
			'model' => $out['model'],
		);
	}
}
