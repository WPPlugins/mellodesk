<?php
namespace MelloDesk\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * OpenAI, through the Chat Completions API (https://platform.openai.com/docs/api-reference/chat).
 * One non-streaming request over wp_remote_post (wordpress.org rule: no raw cURL).
 */
class OpenAi extends Client {

	const ENDPOINT = 'https://api.openai.com/v1/chat/completions';

	public function id() {
		return 'openai';
	}

	public function label() {
		return 'OpenAI';
	}

	public function models() {
		return array(
			'gpt-6.2-sol'   => __( 'GPT-6.2 Sol (everyday work)', 'mellodesk' ),
			'gpt-6.3-astra' => __( 'GPT-6.3 Astra (best answers, higher cost)', 'mellodesk' ),
			'gpt-6.1-terra' => __( 'GPT-6.1 Terra (fast, lower cost)', 'mellodesk' ),
			'gpt-6-luna'    => __( 'GPT-6 Luna (fastest, lowest cost)', 'mellodesk' ),
		);
	}

	public function key_help() {
		return array( 'url' => 'https://platform.openai.com/api-keys', 'prefix' => 'sk-' );
	}

	/** Effort is left to the model's default: not every OpenAI model accepts every reasoning_effort value. */
	public function complete( $key, $model, $system, array $messages, array $opts = array() ) {
		$turns = self::turns( $messages );
		if ( $system !== '' ) {
			array_unshift( $turns, array( 'role' => 'system', 'content' => $system ) );
		}
		$body = array(
			'model'                 => $model,
			'messages'              => $turns,
			'max_completion_tokens' => (int) ( $opts['max_tokens'] ?? 16000 ),
		);
		$data = Http::post( 'OpenAI', self::ENDPOINT, array( 'authorization' => 'Bearer ' . $key ), $body, (int) ( $opts['timeout'] ?? 120 ), array( __CLASS__, 'error_text' ) );
		return self::answer( $data, $model );
	}

	/** Turn a 2xx response into the Provider answer shape, or explain why there is no usable answer. */
	public static function answer( array $data, $model ) {
		$choice = (array) ( $data['choices'][0] ?? array() );
		$msg    = (array) ( $choice['message'] ?? array() );
		$text   = trim( (string) ( $msg['content'] ?? '' ) );
		$finish = (string) ( $choice['finish_reason'] ?? '' );
		self::check( 'OpenAI', ! empty( $msg['refusal'] ) || $finish === 'content_filter', $finish === 'length', $text );
		return array(
			'text'          => $text,
			'input_tokens'  => (int) ( $data['usage']['prompt_tokens'] ?? 0 ),
			'output_tokens' => (int) ( $data['usage']['completion_tokens'] ?? 0 ),
			'model'         => (string) ( $data['model'] ?? $model ),
		);
	}
}
