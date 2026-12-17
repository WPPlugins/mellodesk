<?php
namespace MelloDesk\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * An AI request that did not work, with a message written for the shop owner (never raw API text alone)
 * and a short reason code the app can react to: no_key, bad_key, quota, rate_limit, timeout,
 * unreachable, refused, cut_off, bad_answer, model, error.
 */
class AiError extends \RuntimeException {

	/** @var string */
	public $reason;

	public function __construct( $message, $reason = 'error' ) {
		parent::__construct( $message );
		$this->reason = $reason;
	}
}
