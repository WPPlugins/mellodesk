<?php
namespace MelloDesk\Mail;

defined( 'ABSPATH' ) || exit;

// PHPMailer's OAuthTokenProvider interface ships with WordPress (since 6.9); load core's copy.
if ( ! interface_exists( '\PHPMailer\PHPMailer\OAuthTokenProvider' ) ) {
	require_once ABSPATH . WPINC . '/PHPMailer/OAuthTokenProvider.php';
}

/** Gives PHPMailer the XOAUTH2 string for SMTP, fresh at send time. */
class XOAuth implements \PHPMailer\PHPMailer\OAuthTokenProvider {
	private $email;

	public function __construct( $email ) {
		$this->email = $email;
	}

	public function getOauth64() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- name fixed by PHPMailer's interface.
		return OAuth::xoauth2( $this->email, OAuth::access_token() );
	}
}
