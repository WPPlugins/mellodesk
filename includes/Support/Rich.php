<?php
namespace MelloDesk\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Messages written in the editor are stored as a small, safe subset of HTML (format = 'html').
 * Customer emails and older messages stay plain text. Everything that reads a message goes
 * through here: the thread, emails, chat, the portal, and the AI (which always gets plain text).
 */
class Rich {

	const TAGS = array(
		'p'          => array(),
		'br'         => array(),
		'strong'     => array(),
		'b'          => array(),
		'em'         => array(),
		'i'          => array(),
		'u'          => array(),
		's'          => array(),
		'code'       => array(),
		'pre'        => array(),
		'blockquote' => array(),
		'ul'         => array(),
		'ol'         => array(),
		'li'         => array(),
		'h3'         => array(),
		'a'          => array( 'href' => true, 'class' => true ),
		'img'        => array( 'src' => true, 'alt' => true, 'width' => true, 'height' => true ),
	);

	public static function is_html( $m ) {
		return is_object( $m ) && ( $m->format ?? '' ) === 'html';
	}

	/** Clean HTML from the editor: only the tags above, only http(s)/mailto links and http(s) images. */
	public static function clean( $html ) {
		$html = (string) $html;
		$html = preg_replace( '#<(script|style|iframe|object|embed)[^>]*>.*?</\1>#is', '', $html );
		$html = wp_kses( $html, self::TAGS, array( 'http', 'https', 'mailto' ) );
		$html = preg_replace_callback( '#<img\b[^>]*>#i', function ( $m ) {
			return preg_match( '#\ssrc="https?://#i', $m[0] ) ? $m[0] : '';
		}, $html );
		// The only class kept is mellodesk-btn: a link shown as a button (saved replies, emails).
		$html = preg_replace_callback( '#\sclass="([^"]*)"#i', function ( $m ) {
			return preg_match( '/(^|\s)mellodesk-btn(\s|$)/', $m[1] ) ? ' class="mellodesk-btn"' : '';
		}, $html );
		$html = preg_replace( '#<a\s#i', '<a target="_blank" rel="noopener noreferrer" ', $html );
		$html = preg_replace( '#(<p>\s*(<br\s*/?>)?\s*</p>\s*)+$#i', '', trim( $html ) ); // trailing empty lines
		return trim( $html );
	}

	/** Is there anything in it (text or a picture)? */
	public static function is_empty( $html ) {
		return trim( wp_strip_all_tags( (string) $html ) ) === '' && stripos( (string) $html, '<img' ) === false;
	}

	/** HTML → readable plain text (for the AI, plain-text email part, previews, forwarding). */
	public static function to_text( $html ) {
		$h = (string) $html;
		$h = preg_replace_callback( '#<a\b[^>]*href="([^"]*)"[^>]*>(.*?)</a>#is', function ( $m ) {
			$label = trim( wp_strip_all_tags( $m[2] ) );
			$url   = html_entity_decode( $m[1], ENT_QUOTES );
			return $label === '' || $label === $url || rtrim( $label, '/' ) === rtrim( preg_replace( '#^https?://#', '', $url ), '/' ) ? $url : $label . ' (' . $url . ')';
		}, $h );
		$h = preg_replace( '#<img\b[^>]*src="([^"]*)"[^>]*>#i', '[image: $1]', $h );
		$h = preg_replace( '#<li[^>]*>#i', "\n- ", $h );
		$h = preg_replace( '#<br\s*/?>#i', "\n", $h );
		$h = preg_replace( '#</(p|h3|blockquote|pre|ul|ol)>#i', "\n\n", $h );
		$h = preg_replace( '#<(strong|b)>(.*?)</\1>#is', '**$2**', $h );
		$h = html_entity_decode( wp_strip_all_tags( $h ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$h = preg_replace( "/[ \t]+\n/", "\n", $h );
		$h = preg_replace( "/\n{3,}/", "\n\n", $h );
		return trim( $h );
	}

	/** The text of any message, whatever its format. */
	public static function text_of( $m ) {
		return self::is_html( $m ) ? self::to_text( $m->body ) : (string) $m->body;
	}

	/** Safe HTML of any message (plain text gets links and line breaks). */
	public static function html_of( $m ) {
		return self::is_html( $m ) ? self::clean( $m->body ) : Replies::html_body( (string) $m->body );
	}

	/** HTML for an email: inline styles, because mail apps ignore style sheets. Links and buttons take the brand color. */
	public static function email( $html, $color = null ) {
		$color = $color ?: \MelloDesk\Mail\Layout::design()['color'];
		$s     = array(
			'p'          => 'margin:0 0 12px',
			'ul'         => 'margin:0 0 12px;padding-left:22px',
			'ol'         => 'margin:0 0 12px;padding-left:22px',
			'li'         => 'margin:0 0 4px',
			'blockquote' => 'margin:0 0 12px;padding:2px 0 2px 12px;border-left:3px solid #d6d3d1;color:#57534e',
			'pre'        => 'margin:0 0 12px;padding:10px 12px;background:#f5f5f4;border-radius:6px;font-family:Menlo,Consolas,monospace;font-size:13px;white-space:pre-wrap',
			'code'       => 'font-family:Menlo,Consolas,monospace;font-size:13px;background:#f5f5f4;padding:1px 4px;border-radius:4px',
			'h3'         => 'margin:0 0 10px;font-size:17px',
			'img'        => 'max-width:100%;height:auto;border-radius:6px',
		);
		$html = self::clean( $html );
		foreach ( $s as $tag => $style ) {
			$html = preg_replace( '#<' . $tag . '(\s|>|/)#i', '<' . $tag . ' style="' . $style . '"$1', $html );
		}
		$btn  = 'display:inline-block;background:' . $color . ';color:' . \MelloDesk\Mail\Layout::ink( $color ) . ';padding:11px 22px;border-radius:8px;text-decoration:none;font-weight:600;line-height:1.2';
		$html = preg_replace_callback( '#<a\b([^>]*)>#i', function ( $m ) use ( $btn, $color ) {
			$attrs = $m[1];
			if ( preg_match( '#\sclass="mellodesk-btn"#', $attrs ) ) {
				return '<a' . $attrs . ' style="' . $btn . '">';
			}
			return '<a' . $attrs . ' style="color:' . $color . '">';
		}, $html );
		return $html;
	}
}
