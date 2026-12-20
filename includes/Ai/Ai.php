<?php
namespace MelloDesk\Ai;

use MelloDesk\Crypt;

defined( 'ABSPATH' ) || exit;

/**
 * AI with the owner's own key (Free: "AI helps", a person always reads and sends; see claude/free-vs-pro.md).
 * Settings live in their own option `mellodesk_ai`, keys encrypted, never sent back to the browser:
 *   provider: id of the chosen provider ('' = AI off)
 *   models:   provider id => chosen model
 *   keys:     provider id => encrypted key
 * Usage counters (for the note in Settings → AI) live in `mellodesk_ai_usage`, per month.
 */
class Ai {

	const OPTION = 'mellodesk_ai';
	const USAGE  = 'mellodesk_ai_usage';

	/** @var Provider[]|null */
	private static $providers = null;

	/** @return Provider[] id => provider */
	public static function providers() {
		if ( self::$providers === null ) {
			$list = array();
			foreach ( (array) apply_filters( 'mellodesk_ai_providers', self::built_in() ) as $p ) {
				if ( $p instanceof Provider ) {
					$list[ $p->id() ] = $p;
				}
			}
			self::$providers = $list;
		}
		return self::$providers;
	}

	/** Providers that ship with the free plugin. */
	private static function built_in() {
		$out = array();
		foreach ( array( 'MelloDesk\\Ai\\Anthropic', 'MelloDesk\\Ai\\OpenAi' ) as $class ) {
			if ( class_exists( $class ) ) {
				$out[] = new $class();
			}
		}
		return $out;
	}

	/** Forget the provider list (tests, or after a plugin adds one late). */
	public static function reset() {
		self::$providers = null;
	}

	/** @return Provider|null */
	public static function provider( $id = null ) {
		$id = $id ?? self::config()['provider'];
		return self::providers()[ $id ] ?? null;
	}

	public static function config() {
		$c = get_option( self::OPTION );
		$c = is_array( $c ) ? $c : array();
		return array(
			'provider' => (string) ( $c['provider'] ?? '' ),
			'models'   => (array) ( $c['models'] ?? array() ),
			'keys'     => (array) ( $c['keys'] ?? array() ),
		);
	}

	public static function key( $provider_id ) {
		return Crypt::dec( (string) ( self::config()['keys'][ $provider_id ] ?? '' ) );
	}

	public static function model( $provider_id = null ) {
		$p = self::provider( $provider_id );
		if ( ! $p ) {
			return '';
		}
		$chosen = (string) ( self::config()['models'][ $p->id() ] ?? '' );
		$models = $p->models();
		return isset( $models[ $chosen ] ) ? $chosen : (string) array_key_first( $models );
	}

	/** Is AI turned on and does it have a key? Screens show AI buttons only then. */
	public static function ready() {
		$p = self::provider();
		return $p && self::key( $p->id() ) !== '';
	}

	/** Last four characters of a saved key, so the owner can tell which key it is. */
	public static function key_hint( $provider_id ) {
		$k = self::key( $provider_id );
		return $k === '' ? '' : '…' . substr( $k, -4 );
	}

	/**
	 * Save what the owner changed. Blank key = keep the saved one. Returns the new config.
	 *
	 * @param array $in provider, model, key (for the chosen provider), remove_key (provider id).
	 * @throws AiError When the provider or model is unknown.
	 */
	public static function save( array $in ) {
		$c = self::config();
		if ( array_key_exists( 'provider', $in ) ) {
			$id = sanitize_key( (string) $in['provider'] );
			if ( $id !== '' && ! self::provider( $id ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text for the admin app's JSON; React escapes it.
				throw new AiError( __( 'Pick Claude or OpenAI.', 'mellodesk' ), 'error' );
			}
			$c['provider'] = $id;
		}
		$p = self::provider( $c['provider'] );
		if ( $p && ! empty( $in['model'] ) ) {
			$model = sanitize_text_field( (string) $in['model'] );
			if ( ! isset( $p->models()[ $model ] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text for the admin app's JSON; React escapes it.
				throw new AiError( __( 'That model is not in the list. Pick one of the models shown.', 'mellodesk' ), 'model' );
			}
			$c['models'][ $p->id() ] = $model;
		}
		if ( $p && isset( $in['key'] ) ) {
			$key = self::clean_key( $in['key'] );
			if ( $key !== '' ) {
				$c['keys'][ $p->id() ] = Crypt::enc( $key );
			}
		}
		if ( ! empty( $in['remove_key'] ) ) {
			unset( $c['keys'][ sanitize_key( (string) $in['remove_key'] ) ] );
		}
		update_option( self::OPTION, $c, false );
		return $c;
	}

	/** Keys are pasted from a web page: drop spaces, line breaks and quotes around them. */
	public static function clean_key( $key ) {
		return trim( preg_replace( '/[\s\x{00a0}\x{200b}]+/u', '', (string) $key ), "\"'`" );
	}

	/**
	 * Ask the chosen provider. Counts usage. Never sends anything to a customer by itself.
	 *
	 * @throws AiError
	 */
	public static function complete( $system, array $messages, array $opts = array() ) {
		$p = self::provider();
		if ( ! $p ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text for the admin app's JSON; React escapes it.
			throw new AiError( __( 'AI is off. Turn it on in Settings → AI with your own Claude or OpenAI key.', 'mellodesk' ), 'no_key' );
		}
		$key = self::key( $p->id() );
		$why = $key === '' ? Crypt::problem( 'ai_' . $p->id() ) : '';
		if ( $why !== '' ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text for the admin app's JSON; React escapes it.
			throw new AiError( $why, 'no_key' );
		}
		if ( $key === '' ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text for the admin app's JSON; React escapes it.
			throw new AiError( sprintf( /* translators: %s: provider name */ __( 'Add your %s API key in Settings → AI.', 'mellodesk' ), $p->label() ), 'no_key' );
		}
		$out = $p->complete( $key, self::model( $p->id() ), (string) $system, $messages, $opts );
		self::count( $out );
		return $out;
	}

	/**
	 * Connection test: one tiny request. Uses the key typed in the form if there is one, else the saved key.
	 *
	 * @return array ok, message, model, ms
	 */
	public static function test( $provider_id, $key = '', $model = '' ) {
		$p = self::provider( $provider_id );
		if ( ! $p ) {
			return array( 'ok' => false, 'message' => __( 'Pick Claude or OpenAI first.', 'mellodesk' ), 'reason' => 'error' );
		}
		$key   = self::clean_key( $key ) ?: self::key( $p->id() );
		$model = isset( $p->models()[ $model ] ) ? $model : self::model( $p->id() );
		if ( $key === '' ) {
			return array( 'ok' => false, 'message' => __( 'Paste your API key first.', 'mellodesk' ), 'reason' => 'no_key' );
		}
		$t0 = microtime( true );
		try {
			$out = $p->complete( $key, $model, 'You check that a connection works. Answer with the single word OK.', array( array( 'role' => 'user', 'content' => 'Connection test' ) ), array( 'max_tokens' => 64, 'timeout' => 30, 'effort' => 'low' ) );
			self::count( $out );
		} catch ( AiError $e ) {
			// A cut-off answer to a 64-token test still proves the key and model work.
			if ( $e->reason !== 'cut_off' ) {
				return array( 'ok' => false, 'message' => $e->getMessage(), 'reason' => $e->reason );
			}
		}
		$ms = (int) round( ( microtime( true ) - $t0 ) * 1000 );
		return array(
			'ok'      => true,
			/* translators: 1: provider name, 2: model name, 3: seconds */
			'message' => sprintf( __( 'Connected to %1$s (%2$s). It answered in %3$s seconds.', 'mellodesk' ), $p->label(), $p->models()[ $model ] ?? $model, number_format_i18n( $ms / 1000, 1 ) ),
			'model'   => $model,
			'ms'      => $ms,
		);
	}

	/** Models sometimes wrap the whole answer in quotes; the reply box wants the text itself. */
	public static function unquote( $text ) {
		return trim( preg_replace( '/^(["“])(.*)(["”])$/su', '$2', trim( (string) $text ) ) );
	}

	/** Requests and tokens per month, kept for the last 3 months. */
	private static function count( array $out ) {
		$u     = get_option( self::USAGE );
		$u     = is_array( $u ) ? $u : array();
		$month = gmdate( 'Y-m' );
		$row   = $u[ $month ] ?? array( 'requests' => 0, 'input_tokens' => 0, 'output_tokens' => 0 );
		$row['requests']++;
		$row['input_tokens']  += (int) ( $out['input_tokens'] ?? 0 );
		$row['output_tokens'] += (int) ( $out['output_tokens'] ?? 0 );
		$u[ $month ] = $row;
		krsort( $u );
		update_option( self::USAGE, array_slice( $u, 0, 3, true ), false );
	}

	public static function usage() {
		$u = get_option( self::USAGE );
		return ( is_array( $u ) ? $u : array() )[ gmdate( 'Y-m' ) ] ?? array( 'requests' => 0, 'input_tokens' => 0, 'output_tokens' => 0 );
	}
}
