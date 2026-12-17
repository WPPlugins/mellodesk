<?php
namespace MelloDesk\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * One AI service (Anthropic, OpenAI…). The store owner brings their own key; we never host AI.
 * Built-in providers are added in Ai::providers(); the Pro add-on can add more with the
 * `mellodesk_ai_providers` filter. Every provider talks HTTP through wp_remote_post (wordpress.org rule).
 */
interface Provider {

	/** Short id stored in settings, e.g. "anthropic". */
	public function id();

	/** Name shown to the owner, e.g. "Claude (Anthropic)". */
	public function label();

	/** Models the owner can pick: id => label. The first one is the default. */
	public function models();

	/** Where the owner creates a key, and what a key starts with (for a friendly typo check). */
	public function key_help();

	/**
	 * Ask once and wait for the whole answer (no streaming).
	 *
	 * @param string $key      The owner's API key.
	 * @param string $model    One of models().
	 * @param string $system   Instructions for the AI.
	 * @param array  $messages List of [ 'role' => 'user'|'assistant', 'content' => string ].
	 * @param array  $opts     max_tokens (int), timeout (seconds), effort ('low', 'medium' or 'high'; providers without it ignore it).
	 * @return array [ 'text' => string, 'input_tokens' => int, 'output_tokens' => int, 'model' => string ]
	 * @throws AiError With a plain-language message the owner can act on.
	 */
	public function complete( $key, $model, $system, array $messages, array $opts = array() );
}
