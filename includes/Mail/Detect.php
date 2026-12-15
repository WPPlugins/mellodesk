<?php
namespace MelloDesk\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * From an email address, guess the mail provider and its IMAP/SMTP settings, so the owner only
 * types the address and the password. Looks at the domain first, then at its MX records
 * (a shop on its own domain often uses Google Workspace, Microsoft 365, Zoho or cPanel mail).
 */
class Detect {

	const PRESETS = array(
		'google'    => array( 'label' => 'Gmail / Google Workspace', 'imap' => array( 'imap.gmail.com', 993, 'ssl' ), 'smtp' => array( 'smtp.gmail.com', 587, 'tls' ), 'oauth' => 'google', 'note' => 'Use “Connect Google” (recommended), or turn on 2-step verification and create an app password at myaccount.google.com/apppasswords.' ),
		'microsoft' => array( 'label' => 'Outlook / Microsoft 365', 'imap' => array( 'outlook.office365.com', 993, 'ssl' ), 'smtp' => array( 'smtp.office365.com', 587, 'tls' ), 'oauth' => 'microsoft', 'note' => 'Microsoft blocks passwords for mail apps. Use “Connect Microsoft”.' ),
		'zoho'      => array( 'label' => 'Zoho Mail', 'imap' => array( 'imap.zoho.com', 993, 'ssl' ), 'smtp' => array( 'smtp.zoho.com', 465, 'ssl' ), 'note' => 'Turn on IMAP access in Zoho Mail settings. With 2-factor login, use an app-specific password.' ),
		'zoho_in'   => array( 'label' => 'Zoho Mail (India)', 'imap' => array( 'imap.zoho.in', 993, 'ssl' ), 'smtp' => array( 'smtp.zoho.in', 465, 'ssl' ), 'note' => 'Turn on IMAP access in Zoho Mail settings.' ),
		'zoho_eu'   => array( 'label' => 'Zoho Mail (EU)', 'imap' => array( 'imap.zoho.eu', 993, 'ssl' ), 'smtp' => array( 'smtp.zoho.eu', 465, 'ssl' ), 'note' => 'Turn on IMAP access in Zoho Mail settings.' ),
		'yahoo'     => array( 'label' => 'Yahoo Mail', 'imap' => array( 'imap.mail.yahoo.com', 993, 'ssl' ), 'smtp' => array( 'smtp.mail.yahoo.com', 465, 'ssl' ), 'note' => 'Yahoo needs an app password (Account security → Generate app password).' ),
		'icloud'    => array( 'label' => 'iCloud Mail', 'imap' => array( 'imap.mail.me.com', 993, 'ssl' ), 'smtp' => array( 'smtp.mail.me.com', 587, 'tls' ), 'note' => 'iCloud needs an app-specific password from appleid.apple.com.' ),
		'fastmail'  => array( 'label' => 'Fastmail', 'imap' => array( 'imap.fastmail.com', 993, 'ssl' ), 'smtp' => array( 'smtp.fastmail.com', 465, 'ssl' ), 'note' => 'Fastmail needs an app password.' ),
		'yandex'    => array( 'label' => 'Yandex Mail', 'imap' => array( 'imap.yandex.com', 993, 'ssl' ), 'smtp' => array( 'smtp.yandex.com', 465, 'ssl' ), 'note' => '' ),
		'gmx'       => array( 'label' => 'GMX', 'imap' => array( 'imap.gmx.com', 993, 'ssl' ), 'smtp' => array( 'mail.gmx.com', 587, 'tls' ), 'note' => 'Turn on IMAP in GMX settings.' ),
		'hostinger' => array( 'label' => 'Hostinger Mail', 'imap' => array( 'imap.hostinger.com', 993, 'ssl' ), 'smtp' => array( 'smtp.hostinger.com', 465, 'ssl' ), 'note' => '' ),
	);

	const DOMAINS = array(
		'gmail.com' => 'google', 'googlemail.com' => 'google',
		'outlook.com' => 'microsoft', 'hotmail.com' => 'microsoft', 'live.com' => 'microsoft', 'msn.com' => 'microsoft',
		'zoho.com' => 'zoho', 'zohomail.com' => 'zoho', 'zohomail.in' => 'zoho_in', 'zohomail.eu' => 'zoho_eu',
		'yahoo.com' => 'yahoo', 'ymail.com' => 'yahoo', 'icloud.com' => 'icloud', 'me.com' => 'icloud', 'mac.com' => 'icloud',
		'fastmail.com' => 'fastmail', 'yandex.com' => 'yandex', 'gmx.com' => 'gmx', 'gmx.net' => 'gmx',
	);

	const MX = array(
		'google.com' => 'google', 'googlemail.com' => 'google', 'outlook.com' => 'microsoft', 'zoho.com' => 'zoho', 'zoho.in' => 'zoho_in', 'zoho.eu' => 'zoho_eu',
		'yahoodns.net' => 'yahoo', 'icloud.com' => 'icloud', 'messagingengine.com' => 'fastmail', 'yandex.net' => 'yandex', 'gmx.net' => 'gmx', 'hostinger.com' => 'hostinger',
	);

	/** Tests replace this: callable(domain): list of MX hosts. */
	public static $mx = null;

	public static function guess( $email ) {
		$email  = strtolower( trim( (string) $email ) );
		$domain = substr( strrchr( $email, '@' ) ?: '', 1 );
		if ( ! $domain ) {
			throw new \RuntimeException( 'Type the full email address, like support@yourshop.com.' );
		}
		$key = self::DOMAINS[ $domain ] ?? null;
		$mx  = array();
		if ( ! $key ) {
			$mx = self::mx_hosts( $domain );
			foreach ( $mx as $host ) {
				foreach ( self::MX as $suffix => $k ) {
					if ( substr( $host, -strlen( $suffix ) ) === $suffix ) {
						$key = $k;
						break 2;
					}
				}
			}
		}
		if ( $key ) {
			$p = self::PRESETS[ $key ];
			return array(
				'provider' => $key, 'label' => $p['label'], 'note' => $p['note'], 'oauth' => $p['oauth'] ?? null,
				'imap_host' => $p['imap'][0], 'imap_port' => $p['imap'][1], 'imap_secure' => $p['imap'][2],
				'smtp_host' => $p['smtp'][0], 'smtp_port' => $p['smtp'][1], 'smtp_secure' => $p['smtp'][2],
				'user' => $email, 'mx' => $mx,
			);
		}
		// Own domain on ordinary hosting (cPanel, Plesk, DirectAdmin): mail.<domain> is the usual name.
		$host = 'mail.' . $domain;
		if ( $mx && strpos( $mx[0], $domain ) === false ) {
			$host = $mx[0]; // mail is on another server: its MX name usually has a valid certificate
		}
		return array(
			'provider' => 'other', 'label' => 'Your hosting mail (cPanel, Plesk…)', 'oauth' => null,
			'note' => 'These are the usual settings. Your host’s “Email accounts → Connect devices” page shows the exact ones.',
			'imap_host' => $host, 'imap_port' => 993, 'imap_secure' => 'ssl',
			'smtp_host' => $host, 'smtp_port' => 465, 'smtp_secure' => 'ssl',
			'user' => $email, 'mx' => $mx,
		);
	}

	public static function mx_hosts( $domain ) {
		if ( self::$mx ) {
			return (array) call_user_func( self::$mx, $domain );
		}
		if ( ! function_exists( 'dns_get_record' ) ) {
			return array();
		}
		$recs = @dns_get_record( $domain, DNS_MX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- MX lookup to suggest mail settings; a failed lookup is normal and handled below (no WordPress API for DNS).
		if ( ! $recs ) {
			return array();
		}
		usort( $recs, function ( $a, $b ) {
			return ( $a['pri'] ?? 0 ) <=> ( $b['pri'] ?? 0 );
		} );
		return array_values( array_map( function ( $r ) {
			return strtolower( rtrim( $r['target'], '.' ) );
		}, $recs ) );
	}
}
