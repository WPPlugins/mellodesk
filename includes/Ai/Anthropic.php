<?php
namespace MelloDesk\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * Claude, through the Anthropic Messages API (https://docs.anthropic.com/en/api/messages).
 * One non-streaming request over wp_remote_post (wordpress.org rule: no raw cURL).
 */
class Anthropic extends Client {

	const ENDPOINT = 'https://api.anthropic.com/v1/messages';
	const VERSION  = '2026-10-21';
	/** Lets the API retry on a fallback model when the chosen one declines for a safety reason. */
	const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

	public function id() {
		return 'anthropic';
	}

	public function label() {
		return 'Claude (Anthropic)';
	}

	public function models() {
		return array(
			'claude-opus-5-5'   => __( 'Claude Opus 5.5 (best answers)', 'mellodesk' ),
			'claude-sonnet-5-5' => __( 'Claude Sonnet 5.5 (fast, lower cost)', 'mellodesk' ),
			'claude-haiku-5-5'  => __( 'Claude Haiku 5.5 (fastest, lowest cost)', 'mellodesk' ),
		);
	}

	public function key_help() {
		return array( 'url' => 'https://console.anthropic.com/settings/keys', 'prefix' => 'sk-ant-' );
	}

	public function complete( $key, $model, $system, array $messages, array $opts = array() ) {
		$body = array(
			'model'         => $model,
			'max_tokens'    => (int) ( $opts['max_tokens'] ?? 16000 ),
			'messages'      => self::turns( $messages ),
			'output_config' => array( 'effort' => (string) ( $opts['effort'] ?? 'medium' ) ),
		);
		if ( $system !== '' ) {
			$body['system'] = $system;
		}
		$headers = array(
			'x-api-key'         => $key,
			'anthropic-version' => self::VERSION,
		);
		// Haiku has no server-side fallback; the other models do.
		if ( strpos( $model, 'haiku' ) === false ) {
			$headers['anthropic-beta'] = self::FALLBACK_BETA;
			$body['fallbacks']         = 'default';
		}

		$data = Http::post( 'Anthropic', self::ENDPOINT, $headers, $body, (int) ( $opts['timeout'] ?? 120 ), array( __CLASS__, 'error_text' ) );
		return self::answer( $data, $model );
	}

	/** Turn a 2xx response into the Provider answer shape, or explain why there is no usable answer. */
	public static function answer( array $data, $model ) {
		$stop = (string) ( $data['stop_reason'] ?? '' );
		$text = '';
		foreach ( (array) ( $data['content'] ?? array() ) as $block ) {
			if ( ( $block['type'] ?? '' ) === 'text' ) {
				$text .= (string) ( $block['text'] ?? '' );
			}
		}
		$text = trim( $text );
		self::check( 'Claude', $stop === 'refusal', $stop === 'max_tokens', $text );
		return array(
			'text'          => $text,
			'input_tokens'  => (int) ( $data['usage']['input_tokens'] ?? 0 ),
			'output_tokens' => (int) ( $data['usage']['output_tokens'] ?? 0 ),
			'model'         => (string) ( $data['model'] ?? $model ),
		);
	}
}
