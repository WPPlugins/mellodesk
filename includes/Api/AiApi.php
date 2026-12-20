<?php
namespace MelloDesk\Api;

use MelloDesk\Log;
use MelloDesk\Ai\Ai;
use MelloDesk\Ai\AiError;
use MelloDesk\Ai\Draft;
use MelloDesk\Ai\Rewrite;
use MelloDesk\Ai\Summary;
use MelloDesk\Ai\Translate;
use MelloDesk\Db;
use MelloDesk\Support\Tickets;

defined( 'ABSPATH' ) || exit;

/** Settings → AI (managers): own key for Claude or OpenAI, model, connection test, usage. AI helpers in a conversation (team). */
class AiApi extends Base {

	public static function routes() {
		self::route( 'GET', '/ai', array( __CLASS__, 'show' ), 'manage' );
		self::route( 'PUT', '/ai', array( __CLASS__, 'save' ), 'manage' );
		self::route( 'POST', '/ai/test', array( __CLASS__, 'test' ), 'manage' );
		self::route( 'POST', '/conversations/(?P<id>\d+)/ai-draft', array( __CLASS__, 'draft' ), 'support' );
		self::route( 'POST', '/ai/rewrite', array( __CLASS__, 'rewrite' ), 'support' );
		self::route( 'POST', '/conversations/(?P<id>\d+)/ai-summary', array( __CLASS__, 'summary' ), 'support' );
		self::route( 'POST', '/conversations/(?P<id>\d+)/messages/(?P<mid>\d+)/ai-translate', array( __CLASS__, 'translate_message' ), 'support' );
		self::route( 'POST', '/conversations/(?P<id>\d+)/ai-translate-reply', array( __CLASS__, 'translate_reply' ), 'support' );
	}

	/** Everything the screen needs. Keys never leave the server: only "has a key" and its last 4 characters. */
	public static function show() {
		$c         = Ai::config();
		$providers = array();
		foreach ( Ai::providers() as $id => $p ) {
			$models = array();
			foreach ( $p->models() as $mid => $label ) {
				$models[] = array( 'value' => $mid, 'label' => $label );
			}
			$providers[] = array(
				'id'       => $id,
				'label'    => $p->label(),
				'models'   => $models,
				'model'    => Ai::model( $id ),
				'has_key'  => Ai::key( $id ) !== '',
				'key_hint' => Ai::key_hint( $id ),
				'help'     => $p->key_help(),
			);
		}
		return array(
			'provider'  => $c['provider'],
			'ready'     => Ai::ready(),
			'providers' => $providers,
			'usage'     => Ai::usage(),
		);
	}

	public static function save( \WP_REST_Request $r ) {
		$in = array();
		foreach ( array( 'provider', 'model', 'key', 'remove_key' ) as $k ) {
			if ( $r->get_param( $k ) !== null ) {
				$in[ $k ] = (string) $r->get_param( $k ); // sanitized in Ai::save (keys are not text: only spaces are removed)
			}
		}
		try {
			Ai::save( $in );
		} catch ( AiError $e ) {
			return self::fail( $e->getMessage() );
		}
		$out            = self::show();
		$out['message'] = ! empty( $in['remove_key'] ) ? __( 'Key removed.', 'mellodesk' ) : ( Ai::ready() ? __( 'AI settings saved. AI is on.', 'mellodesk' ) : __( 'AI settings saved.', 'mellodesk' ) );
		return $out;
	}

	/** Test a key before (or after) saving it. Nothing is saved here. */
	public static function test( \WP_REST_Request $r ) {
		return Ai::test( sanitize_key( (string) $r->get_param( 'provider' ) ), (string) $r->get_param( 'key' ), sanitize_text_field( (string) $r->get_param( 'model' ) ) );
	}

	/** A reply suggestion for the reply box. Saves and sends nothing. */
	public static function draft( \WP_REST_Request $r ) {
		$t = Tickets::get( (int) $r['id'] );
		if ( ! $t ) {
			return self::fail( __( 'Conversation not found.', 'mellodesk' ), 404 );
		}
		try {
			return Draft::write( $t );
		} catch ( AiError $e ) {
			return self::ai_error( $e );
		}
	}

	/** A short summary of the conversation for the team (MEL-20). Saves nothing. */
	public static function summary( \WP_REST_Request $r ) {
		$t = Tickets::get( (int) $r['id'] );
		if ( ! $t ) {
			return self::fail( __( 'Conversation not found.', 'mellodesk' ), 404 );
		}
		try {
			return Summary::write( $t );
		} catch ( AiError $e ) {
			return self::ai_error( $e );
		}
	}

	/** A message of this conversation in the reader's language (MEL-21). Saves nothing. */
	public static function translate_message( \WP_REST_Request $r ) {
		$t = Tickets::get( (int) $r['id'] );
		$m = $t ? Db::row( 'ticket_messages', (int) $r['mid'] ) : null;
		if ( ! $m || (int) $m->ticket_id !== (int) $t->id || ! in_array( $m->kind, array( 'customer', 'reply', 'ai', 'note' ), true ) ) {
			return self::fail( __( 'Message not found.', 'mellodesk' ), 404 );
		}
		try {
			return Translate::message( $t, $m );
		} catch ( AiError $e ) {
			return self::ai_error( $e );
		}
	}

	/** The reply box text in the customer's language (MEL-21). Saves and sends nothing. */
	public static function translate_reply( \WP_REST_Request $r ) {
		$t = Tickets::get( (int) $r['id'] );
		if ( ! $t ) {
			return self::fail( __( 'Conversation not found.', 'mellodesk' ), 404 );
		}
		try {
			return Translate::reply( $t, (string) $r->get_param( 'text' ) ); // only read, never stored or printed
		} catch ( AiError $e ) {
			return self::ai_error( $e );
		}
	}

	/** Rewrite the text in the reply box (fix, clearer, friendlier, formal, shorter). Saves and sends nothing. */
	public static function rewrite( \WP_REST_Request $r ) {
		try {
			return Rewrite::run( (string) $r->get_param( 'text' ), sanitize_key( (string) $r->get_param( 'tone' ) ) ); // text is only read, never stored or printed
		} catch ( AiError $e ) {
			return self::ai_error( $e );
		}
	}

	private static function ai_error( AiError $e ) {
		if ( $e->reason !== 'no_key' ) { // a missing key is a setting, not a failure
			Log::warning( 'ai', $e->getMessage(), array( 'reason' => $e->reason ) );
		}
		return new \WP_Error( 'mellodesk_ai_' . $e->reason, $e->getMessage(), array( 'status' => 400, 'reason' => $e->reason ) );
	}
}
