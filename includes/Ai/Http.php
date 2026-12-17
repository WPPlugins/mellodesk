<?php
namespace MelloDesk\Ai;

defined( 'ABSPATH' ) || exit;

/** The one HTTP call every AI provider makes: JSON over wp_remote_post, errors turned into AiError. */
class Http {

	/**
	 * POST JSON and return the decoded answer of a 2xx response.
	 *
	 * @param string   $service  Name used in messages, e.g. "Anthropic".
	 * @param callable $error_of fn( array $data ): string — the provider's error text from an error body.
	 * @throws AiError
	 */
	public static function post( $service, $url, array $headers, array $body, $timeout, callable $error_of ) {
		$res = wp_remote_post( $url, array(
			'timeout' => (int) $timeout,
			'headers' => array_merge( array( 'content-type' => 'application/json' ), $headers ),
			'body'    => wp_json_encode( $body ),
		) );
		if ( is_wp_error( $res ) ) {
			list( $reason, $message ) = self::network_failure( $service, $res->get_error_message() );
		} else {
			$code = (int) wp_remote_retrieve_response_code( $res );
			$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
			$data = is_array( $data ) ? $data : array();
			if ( $code >= 200 && $code < 300 ) {
				return $data;
			}
			$detail                   = mb_substr( self::redact( trim( (string) call_user_func( $error_of, $data ) ), $headers ), 0, 200 );
			list( $reason, $message ) = self::http_failure( $service, $code, $detail );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text returned to the admin app as JSON and escaped by React when shown; never printed as HTML.
		throw new AiError( $message, $reason );
	}

	/** Some APIs quote the key back in their error text; never pass it on to a screen or a log. */
	private static function redact( $text, array $headers ) {
		foreach ( array( 'x-api-key', 'authorization' ) as $name ) {
			$secret = preg_replace( '/^Bearer\s+/i', '', (string) ( $headers[ $name ] ?? '' ) );
			if ( strlen( $secret ) >= 8 ) {
				$text = str_replace( $secret, '…' . substr( $secret, -4 ), $text );
			}
		}
		return $text;
	}

	/**
	 * Reason code and owner-friendly message for a request that never got an answer.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function network_failure( $service, $error ) {
		if ( stripos( $error, 'timed out' ) !== false || stripos( $error, 'timeout' ) !== false ) {
			/* translators: %s: AI service name, e.g. Anthropic */
			return array( 'timeout', sprintf( __( '%s took too long to answer. Try again in a moment.', 'mellodesk' ), $service ) );
		}
		/* translators: 1: AI service name, 2: technical error */
		return array( 'unreachable', sprintf( __( 'Your site could not reach %1$s (%2$s). If this keeps happening, ask your host whether outgoing connections are blocked.', 'mellodesk' ), $service, $error ) );
	}

	/**
	 * Reason code and owner-friendly message for a non-2xx answer. $detail is the provider's own error text.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function http_failure( $service, $code, $detail ) {
		$suffix = $detail !== '' ? ' (' . $detail . ')' : '';
		if ( $code === 401 || $code === 403 ) {
			/* translators: %s: AI service name */
			return array( 'bad_key', sprintf( __( '%s did not accept the API key. Copy the key again from your account and save it.', 'mellodesk' ), $service ) . $suffix );
		}
		if ( $code === 402 || ( ( $code === 429 || $code === 400 ) && preg_match( '/quota|credit|billing|balance/i', $detail ) ) ) {
			/* translators: %s: AI service name */
			return array( 'quota', sprintf( __( 'Your %s account has no credit left. Add credit or a payment method in your account, then try again.', 'mellodesk' ), $service ) . $suffix );
		}
		if ( $code === 429 ) {
			/* translators: %s: AI service name */
			return array( 'rate_limit', sprintf( __( '%s says too many requests right now. Wait a minute and try again.', 'mellodesk' ), $service ) );
		}
		if ( $code === 404 || ( $code === 400 && preg_match( '/model/i', $detail ) ) ) {
			/* translators: %s: AI service name */
			return array( 'model', sprintf( __( '%s does not offer the chosen model to this key. Pick another model in Settings → AI.', 'mellodesk' ), $service ) . $suffix );
		}
		if ( $code >= 500 ) {
			/* translators: %s: AI service name */
			return array( 'unreachable', sprintf( __( '%s is having trouble right now. Try again in a few minutes.', 'mellodesk' ), $service ) . $suffix );
		}
		/* translators: 1: AI service name, 2: HTTP status code */
		return array( 'error', sprintf( __( '%1$s returned an error (%2$d).', 'mellodesk' ), $service, $code ) . $suffix );
	}
}
