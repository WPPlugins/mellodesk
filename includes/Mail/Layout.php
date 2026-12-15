<?php
namespace MelloDesk\Mail;

use MelloDesk\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The one look every Mello email shares (Settings → Email design): logo, brand color, footer, social links.
 * Support email should read like a person wrote it, so the layout stays light: a logo, the message, a small
 * footer. Nothing is set up by hand at first: logo, color and footer come from WooCommerce and the site.
 *
 * Customer emails get the full layout (footer, address, social links). Emails to the team get the light
 * one (logo and color only). Live chat messages never go through here.
 */
class Layout {

	const SOCIAL = array(
		'facebook'  => 'Facebook',
		'instagram' => 'Instagram',
		'x'         => 'X',
		'youtube'   => 'YouTube',
		'tiktok'    => 'TikTok',
		'linkedin'  => 'LinkedIn',
		'whatsapp'  => 'WhatsApp',
	);

	/** WooCommerce's own default purples: not a brand choice, so we do not copy them. */
	const WOO_PURPLES = array( '#7f54b3', '#720eec', '#96588a', '#8a4baf' );

	const FONT = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";

	/** What Mello fills in before anyone opens the tab. */
	public static function auto() {
		$logo = (string) get_option( 'woocommerce_email_header_image', '' );
		if ( $logo === '' && ( $id = (int) get_theme_mod( 'custom_logo' ) ) ) {
			$logo = (string) wp_get_attachment_image_url( $id, 'medium' );
		}
		if ( $logo === '' && function_exists( 'get_site_icon_url' ) ) {
			$logo = (string) get_site_icon_url( 128 );
		}
		$color = sanitize_hex_color( (string) get_option( 'woocommerce_email_base_color', '' ) );
		if ( ! $color || in_array( strtolower( $color ), self::WOO_PURPLES, true ) ) {
			$color = sanitize_hex_color( (string) Settings::get( 'widget_color' ) ) ?: '#1f5c56';
		}
		return array(
			'header'     => $logo !== '' ? 'logo' : 'name',
			'logo'       => $logo,
			'logo_width' => $logo !== '' && strpos( $logo, 'cropped-' ) !== false ? 48 : 140, // a site icon is square
			'color'      => strtolower( $color ),
			'style'      => 'simple',
			'bg'         => '#f4f2ee',
			'footer'     => self::woo_footer(),
			'address'    => self::store_address(),
			'social'     => array(),
		);
	}

	/** WooCommerce's footer text without its "Built with WooCommerce" line. */
	private static function woo_footer() {
		$f = (string) get_option( 'woocommerce_email_footer_text', '' );
		$f = preg_replace( '/\s*(&mdash;|&#8212;|—|–|-)?\s*Built with \{WooCommerce\}\.?/iu', '', $f );
		$f = str_ireplace(
			array( '{site_title}', '{site_url}', '{site_address}', '{store_address}', '{store_email}', '{WooCommerce}' ),
			array( get_bloginfo( 'name' ), wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( home_url(), PHP_URL_HOST ), '', '', 'WooCommerce' ),
			$f
		);
		$f = trim( preg_replace( '/[ \t]+/', ' ', wp_strip_all_tags( html_entity_decode( $f, ENT_QUOTES, 'UTF-8' ) ) ), " \t\n\r—–-" );
		return $f !== '' ? $f : get_bloginfo( 'name' ) . ' · ' . wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/** The shop's address (Mello's company address, else WooCommerce's store address). */
	public static function store_address() {
		$own = trim( (string) Settings::get( 'company_address' ) );
		if ( $own !== '' ) {
			return preg_replace( '/\s*\n\s*/', ', ', $own );
		}
		$parts = array_filter( array_map( 'trim', array(
			(string) get_option( 'woocommerce_store_address', '' ),
			(string) get_option( 'woocommerce_store_address_2', '' ),
			trim( get_option( 'woocommerce_store_city', '' ) . ' ' . get_option( 'woocommerce_store_postcode', '' ) ),
		) ) );
		if ( $parts ) {
			$c = explode( ':', (string) get_option( 'woocommerce_default_country', '' ) )[0];
			if ( $c && function_exists( 'WC' ) && WC()->countries ) {
				$parts[] = WC()->countries->countries[ $c ] ?? $c;
			}
		}
		return implode( ', ', $parts );
	}

	/** The design in use: what the owner saved, on top of what Mello guessed. */
	public static function design() {
		$saved = Settings::get( 'email_design', array() );
		return array_merge( self::auto(), is_array( $saved ) ? self::clean( $saved ) : array() );
	}

	/** Only known keys, safe values. Keys that are missing stay missing (so the guess shows through). */
	public static function clean( $in ) {
		$out = array();
		$in  = (array) $in;
		if ( isset( $in['header'] ) ) {
			$out['header'] = in_array( $in['header'], array( 'logo', 'name', 'none' ), true ) ? $in['header'] : 'logo';
		}
		if ( isset( $in['logo'] ) ) {
			$u           = esc_url_raw( trim( (string) $in['logo'] ), array( 'http', 'https' ) );
			$out['logo'] = $u ?: '';
		}
		if ( isset( $in['logo_width'] ) ) {
			$out['logo_width'] = max( 32, min( 300, (int) $in['logo_width'] ) );
		}
		foreach ( array( 'color', 'bg' ) as $k ) {
			if ( isset( $in[ $k ] ) && ( $c = sanitize_hex_color( (string) $in[ $k ] ) ) ) {
				$out[ $k ] = strtolower( $c );
			}
		}
		if ( isset( $in['style'] ) ) {
			$out['style'] = $in['style'] === 'card' ? 'card' : 'simple';
		}
		if ( isset( $in['footer'] ) ) {
			$out['footer'] = mb_substr( sanitize_textarea_field( (string) $in['footer'] ), 0, 500 );
		}
		if ( isset( $in['address'] ) ) {
			$out['address'] = mb_substr( sanitize_text_field( (string) $in['address'] ), 0, 300 );
		}
		if ( isset( $in['social'] ) ) {
			$out['social'] = array();
			foreach ( (array) $in['social'] as $k => $u ) {
				$u = trim( (string) $u );
				if ( ! isset( self::SOCIAL[ $k ] ) || $u === '' ) {
					continue;
				}
				if ( $k === 'whatsapp' && preg_match( '/^\+?[\d\s()-]{6,}$/', $u ) ) {
					$u = 'https://wa.me/' . preg_replace( '/\D/', '', $u );
				} elseif ( ! preg_match( '#^https?://#i', $u ) ) {
					$u = 'https://' . ltrim( $u, '/' );
				}
				if ( $u = esc_url_raw( $u, array( 'http', 'https' ) ) ) {
					$out['social'][ $k ] = $u;
				}
			}
		}
		return $out;
	}

	/** Dark text on a light brand color, white text on a dark one. */
	public static function ink( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( strlen( $hex ) !== 6 ) {
			return '#ffffff';
		}
		list( $r, $g, $b ) = array_map( 'hexdec', str_split( $hex, 2 ) );
		return ( 0.299 * $r + 0.587 * $g + 0.114 * $b ) / 255 > 0.62 ? '#1c1b1a' : '#ffffff';
	}

	/**
	 * Put a message into the layout.
	 * @param string $inner     the message HTML (already safe)
	 * @param string $text      the plain-text version
	 * @param string $audience  customer | team
	 * @param array  $o         subject, preheader, design (an unsaved design, for the preview)
	 * @return array [html, text]
	 */
	public static function wrap( $inner, $text, $audience = 'customer', array $o = array() ) {
		$d        = isset( $o['design'] ) ? array_merge( self::design(), self::clean( $o['design'] ) ) : self::design();
		$customer = $audience !== 'team';
		$card     = $d['style'] === 'card';
		$bg       = $card ? $d['bg'] : '#ffffff';
		$site     = get_bloginfo( 'name' );
		$color    = $d['color'];

		$head = '';
		if ( $d['header'] === 'logo' && $d['logo'] !== '' ) {
			$head = '<a href="' . esc_url( home_url( '/' ) ) . '" style="text-decoration:none"><img src="' . esc_url( $d['logo'] ) . '" width="' . (int) $d['logo_width'] . '" alt="' . esc_attr( $site ) . '" style="display:block;border:0;outline:none;width:' . (int) $d['logo_width'] . 'px;max-width:100%;height:auto"></a>';
		} elseif ( $d['header'] !== 'none' ) {
			$head = '<span style="font-family:' . self::FONT . ';font-size:17px;font-weight:700;color:' . esc_attr( $color ) . '">' . esc_html( $site ) . '</span>';
		}

		$foot      = '';
		$foot_text = '';
		if ( $customer ) {
			$links = array();
			$plain = array();
			foreach ( (array) $d['social'] as $k => $u ) {
				if ( isset( self::SOCIAL[ $k ] ) && $u ) {
					$links[] = '<a href="' . esc_url( $u ) . '" style="color:' . esc_attr( $color ) . ';text-decoration:none;font-weight:600">' . esc_html( self::SOCIAL[ $k ] ) . '</a>';
					$plain[] = self::SOCIAL[ $k ] . ': ' . $u;
				}
			}
			$rows = array();
			if ( $links ) {
				$rows[] = implode( ' &nbsp;·&nbsp; ', $links );
			}
			if ( trim( $d['footer'] ) !== '' ) {
				$rows[] = nl2br( make_clickable( esc_html( $d['footer'] ) ) );
			}
			if ( trim( $d['address'] ) !== '' ) {
				$rows[] = esc_html( $d['address'] );
			}
			if ( $rows ) {
				$foot = '<tr><td style="padding:18px ' . ( $card ? '8' : '0' ) . 'px 0;font-family:' . self::FONT . ';font-size:12px;line-height:1.7;color:#8a837c">' . implode( '<br>', $rows ) . '</td></tr>';
			}
			$foot_text = trim( implode( "\n", array_filter( array( trim( $d['footer'] ), trim( $d['address'] ), implode( "\n", $plain ) ) ) ) );
		}

		$body_style = $card
			? 'background:#ffffff;border:1px solid #e7e2da;border-radius:12px;padding:28px 32px'
			: 'padding:4px 0 0' . ( $head !== '' ? ';border-top:3px solid ' . esc_attr( $color ) . ';padding-top:22px' : '' );
		// Links in the message take the brand color.
		$inner = preg_replace( '/color:#0f6e56/i', 'color:' . $color, (string) $inner );

		$pre  = trim( (string) ( $o['preheader'] ?? '' ) );
		$html = '<!DOCTYPE html><html lang="' . esc_attr( str_replace( '_', '-', get_locale() ) ) . '"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light only"><meta name="supported-color-schemes" content="light">'
			. '<title>' . esc_html( (string) ( $o['subject'] ?? $site ) ) . '</title>'
			. '<style>a{color:' . esc_attr( $color ) . '}@media (max-width:620px){.mellodesk-outer{padding:16px 12px!important}.mellodesk-card{padding:20px 18px!important;border-radius:10px!important}}</style>'
			. '</head><body style="margin:0;padding:0;background:' . esc_attr( $bg ) . ';-webkit-text-size-adjust:100%">'
			. ( $pre !== '' ? '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent">' . esc_html( mb_substr( $pre, 0, 140 ) ) . '</div>' : '' )
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:' . esc_attr( $bg ) . '"><tr><td align="center" class="mellodesk-outer" style="padding:28px 16px">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px">'
			. ( $head !== '' ? '<tr><td align="left" style="padding:0 ' . ( $card ? '8' : '0' ) . 'px 16px">' . $head . '</td></tr>' : '' )
			. '<tr><td' . ( $card ? ' class="mellodesk-card"' : '' ) . ' style="' . $body_style . ';font-family:' . self::FONT . ';font-size:15px;line-height:1.6;color:#1c1b1a;text-align:left">' . $inner . '</td></tr>'
			. $foot
			. '</table></td></tr></table></body></html>';

		$text = rtrim( (string) $text );
		if ( $foot_text !== '' ) {
			$text .= "\n\n--\n" . $foot_text;
		}
		return array( $html, $text );
	}

	/** What a teammate gets (assigned, mentioned), for the "To your team" preview. */
	public static function team_sample( $color = null ) {
		$color = $color ?: self::design()['color'];
		$url   = admin_url( 'admin.php?page=mellodesk#/conversations' );
		$inner = '<p style="margin:0 0 12px">You were assigned #1042: Where is my order?</p><p style="margin:0 0 12px;color:#57534e">Sara Ahmed: “Hi, I ordered 4 days ago and it has not arrived yet. Can you check?”</p>'
			. '<p style="margin:0"><a href="' . esc_url( $url ) . '" style="display:inline-block;background:' . $color . ';color:' . self::ink( $color ) . ';padding:10px 16px;border-radius:6px;text-decoration:none;font-weight:600">Open the conversation</a></p>';
		return array( $inner, "You were assigned #1042: Where is my order?\n\n" . $url );
	}

	/** A real-looking support reply, for the preview and the test email. */
	public static function sample( $body_html = null, $color = null ) {
		$u     = wp_get_current_user();
		$agent = $u && $u->exists() ? ( $u->first_name ?: $u->display_name ) : 'Sam';
		if ( $body_html === null ) {
			$body_html = '<p>Hi Sara,</p><p>Thanks for your patience! Your order <strong>#1042</strong> left our warehouse this morning and should reach you in 2–3 days.</p>'
				. '<p><a class="mellodesk-btn" href="' . esc_url( home_url( '/' ) ) . '">Track my parcel</a></p>'
				. '<p>If anything looks wrong when it arrives, just reply to this email and I will sort it out.</p>'
				. '<p>Best,<br>' . esc_html( $agent ) . '<br>' . esc_html( Settings::get( 'support_from_name' ) ) . '</p>';
		}
		$inner = '<div>' . \MelloDesk\Support\Rich::email( $body_html, $color ) . '</div>'
			. ( Settings::get( 'csat_enabled', 1 ) ? \MelloDesk\Support\Replies::rating_row( null ) : '' )
			. '<p style="font-size:12px;color:#8a837c;margin-top:24px">[Ticket #1042] · Just reply to this email.</p>';
		return array( $inner, \MelloDesk\Support\Rich::to_text( $body_html ) . "\n\n-- \n[Ticket #1042] · Just reply to this email." );
	}
}
