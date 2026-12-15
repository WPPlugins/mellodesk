<?php
namespace MelloDesk\Support;

use MelloDesk\Db;
use MelloDesk\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * [mellodesk_support] — customer portal on any page. Guests get a contact form. Logged-in customers
 * also see their conversations, can read the whole thread and reply. WooCommerce adds a
 * "Support" tab in My Account with the same view.
 */
class Portal {

	/** HTML the portal prints: post HTML plus its own forms. */
	public static function allowed_html() {
		$a = wp_kses_allowed_html( 'post' );
		$a['form']     = array( 'method' => true, 'action' => true, 'class' => true, 'style' => true, 'enctype' => true );
		$a['input']    = array( 'type' => true, 'name' => true, 'value' => true, 'required' => true, 'tabindex' => true, 'autocomplete' => true, 'class' => true, 'id' => true, 'style' => true );
		$a['textarea'] = array( 'name' => true, 'rows' => true, 'required' => true, 'class' => true, 'id' => true, 'style' => true );
		$a['button']   = array( 'type' => true, 'class' => true, 'style' => true );
		$a['label']    = array( 'for' => true, 'class' => true, 'style' => true );
		$a['div']      = array_merge( (array) ( $a['div'] ?? array() ), array( 'style' => true, 'aria-hidden' => true ) );
		return $a;
	}

	/** My Account → Support address: /my-account/mellodesk-support/ */
	const ENDPOINT = 'mellodesk-support';

	public static function hooks() {
		add_shortcode( 'mellodesk_support', array( __CLASS__, 'render' ) );
		add_action( 'admin_post_nopriv_mellodesk_support', array( __CLASS__, 'submit' ) );
		add_action( 'admin_post_mellodesk_support', array( __CLASS__, 'submit' ) );
		add_action( 'admin_post_mellodesk_portal_reply', array( __CLASS__, 'reply' ) );
		if ( class_exists( 'WooCommerce' ) ) {
			add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'menu' ) );
			add_action( 'init', function () {
				// Pages only (My Account), never the site root, so a /support page keeps working.
				add_rewrite_endpoint( self::ENDPOINT, EP_PAGES );
				if ( get_option( 'mellodesk_flush_rewrite' ) ) {
					delete_option( 'mellodesk_flush_rewrite' );
					flush_rewrite_rules( false );
				}
			} );
			add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', function () {
				echo wp_kses( self::render( array() ), self::allowed_html() );
			} );
		}
	}

	public static function menu( $items ) {
		$out = array();
		foreach ( $items as $k => $v ) {
			if ( $k === 'customer-logout' ) {
				$out[ self::ENDPOINT ] = 'Support';
			}
			$out[ $k ] = $v;
		}
		return $out;
	}

	private static function here() {
		return remove_query_arg( array( 'mellodesk_ticket', 'mellodesk_err', 'mellodesk_sent' ), \MelloDesk\Request::current_url() );
	}

	/**
	 * A conversation this account may read and answer: only one it opened itself while signed in.
	 * Never "same email as the account": an account email can be changed without proving it.
	 */
	private static function mine( $id ) {
		$t    = Tickets::get( $id );
		$user = wp_get_current_user();
		return $t && $user->exists() && (int) $t->customer_user_id === (int) $user->ID && $t->status !== 'spam' && ! $t->merged_into ? $t : null;
	}

	public static function render( $atts ) {
		$a     = shortcode_atts( array( 'title' => 'Contact support', 'thanks' => 'Thanks! We got your message and will reply by email soon.' ), $atts );
		$user  = wp_get_current_user();
		$color = sanitize_hex_color( (string) Settings::get( 'widget_color', '#1f5c56' ) ) ?: '#1f5c56';
		ob_start();
		echo '<div class="mellodesk-portal" style="--mello:' . esc_attr( $color ) . '">';
		wp_enqueue_style( 'mellodesk-frontend', MELLODESK_URL . 'assets/public/frontend.css', array(), MELLODESK_VERSION );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only: only picks which screen or message to show, changes nothing.
		if ( isset( $_GET['mellodesk_ticket'] ) ) {
			echo '<p class="mellodesk-note">' . esc_html( $a['thanks'] ) . ' (#' . absint( wp_unslash( $_GET['mellodesk_ticket'] ) ) . ')</p>';
		}
		if ( isset( $_GET['mellodesk_sent'] ) ) {
			echo '<p class="mellodesk-note">Your reply was sent.</p>';
		}
		if ( isset( $_GET['mellodesk_err'] ) ) {
			echo '<p class="mellodesk-note mellodesk-err">' . esc_html( sanitize_text_field( wp_unslash( $_GET['mellodesk_err'] ) ) ) . '</p>';
		}
		$view = isset( $_GET['conversation'] ) ? absint( wp_unslash( $_GET['conversation'] ) ) : 0;
		// phpcs:enable
		if ( $view && ( $t = self::mine( $view ) ) ) {
			self::thread( $t );
			echo '</div>';
			return ob_get_clean();
		}
		if ( $user->exists() ) {
			global $wpdb;
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, subject, status, last_activity_at, updated_at FROM %i WHERE customer_user_id = %d AND status <> 'spam' AND merged_into IS NULL ORDER BY id DESC LIMIT 20", Db::t( 'tickets' ), (int) $user->ID ) );
			if ( $rows ) {
				echo '<h3>Your conversations</h3><table><thead><tr><th>#</th><th>Subject</th><th>Status</th><th>Last update</th></tr></thead><tbody>';
				foreach ( $rows as $r ) {
					$open = $r->status !== 'closed';
					echo '<tr><td>' . (int) $r->id . '</td><td><a href="' . esc_url( add_query_arg( 'conversation', $r->id, self::here() ) ) . '">' . esc_html( $r->subject ) . '</a></td><td><span class="mellodesk-badge' . ( $open ? ' mellodesk-open' : '' ) . '">' . ( $open ? 'Open' : 'Closed' ) . '</span></td><td>' . esc_html( Db::local( $r->last_activity_at ?: $r->updated_at, get_option( 'date_format' ) ) ) . '</td></tr>';
				}
				echo '</tbody></table>';
			}
		}
		?>
		<h3><?php echo esc_html( $a['title'] ); ?></h3>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="mellodesk_support">
			<input type="hidden" name="back" value="<?php echo esc_url( self::here() ); ?>">
			<?php wp_nonce_field( 'mellodesk_support', '_mellodesk_nonce' ); ?>
			<div style="position:absolute;left:-9999px" aria-hidden="true"><input type="text" name="website" tabindex="-1" autocomplete="off"></div>
			<label>Your name<input type="text" name="name" value="<?php echo esc_attr( $user->exists() ? $user->display_name : '' ); ?>"></label>
			<label>Email<input type="email" name="email" required value="<?php echo esc_attr( $user->exists() ? $user->user_email : '' ); ?>"></label>
			<?php if ( class_exists( 'WooCommerce' ) ) : ?>
				<label>Order number (if it is about an order)<input type="text" name="order"></label>
			<?php endif; ?>
			<label>Subject<input type="text" name="subject" required></label>
			<label>How can we help?<textarea name="message" rows="6" required></textarea></label>
			<p><button type="submit">Send</button></p>
		</form>
		<?php
		echo '</div>';
		return ob_get_clean();
	}

	private static function thread( $t ) {
		$back = remove_query_arg( 'conversation', self::here() );
		echo '<p><a href="' . esc_url( $back ) . '">← All conversations</a></p>';
		echo '<h3>' . esc_html( $t->subject ) . ' <span class="mellodesk-badge' . ( $t->status !== 'closed' ? ' mellodesk-open' : '' ) . '">' . ( $t->status !== 'closed' ? 'Open' : 'Closed' ) . '</span></h3>';
		foreach ( Tickets::messages( $t->id, Tickets::PUBLIC_KINDS ) as $m ) {
			$us = $m->kind !== 'customer';
			$u  = $m->user_id ? get_userdata( $m->user_id ) : null;
			echo '<div class="mellodesk-msg' . ( $us ? ' mellodesk-us' : '' ) . '"><div class="mellodesk-meta">' . esc_html( $us ? ( $u && Chat::public_name( $u ) !== '' ? Chat::public_name( $u ) : Settings::get( 'support_from_name' ) ) : 'You' ) . ' · ' . esc_html( Db::local( $m->created_at ) ) . '</div>' . wp_kses_post( Rich::html_of( $m ) );
			foreach ( Db::unjson( $m->attachments ) as $f ) {
				echo ! empty( $f['private'] ) ? '<div>📎 ' . esc_html( $f['name'] ) . '</div>' : '<div>📎 <a href="' . esc_url( $f['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $f['name'] ) . '</a></div>';
			}
			echo '</div>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:16px">
			<input type="hidden" name="action" value="mellodesk_portal_reply">
			<input type="hidden" name="ticket" value="<?php echo (int) $t->id; ?>">
			<input type="hidden" name="back" value="<?php echo esc_url( self::here() ); ?>">
			<?php wp_nonce_field( 'mellodesk_portal_reply_' . $t->id, '_mellodesk_nonce' ); ?>
			<label>Reply<textarea name="message" rows="5" required></textarea></label>
			<p><button type="submit">Send reply</button></p>
		</form>
		<?php
	}

	public static function reply() {
		$back = esc_url_raw( wp_unslash( $_POST['back'] ?? home_url( '/' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only the address to go back to; the nonce is checked right below before anything is saved.
		$tid  = absint( wp_unslash( $_POST['ticket'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce for this ticket is checked on the next line.
		$t    = self::mine( $tid );
		if ( ! $t || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_mellodesk_nonce'] ?? '' ) ), 'mellodesk_portal_reply_' . $tid ) ) {
			wp_safe_redirect( add_query_arg( 'mellodesk_err', rawurlencode( 'Could not send. Please try again.' ), $back ) );
			exit;
		}
		$body = sanitize_textarea_field( wp_unslash( $_POST['message'] ?? '' ) );
		if ( trim( $body ) !== '' ) {
			Desk::customer_wrote( $t, mb_substr( $body, 0, 20000 ) );
		}
		wp_safe_redirect( add_query_arg( 'mellodesk_sent', 1, $back ) );
		exit;
	}

	public static function submit() {
		$back = esc_url_raw( wp_unslash( $_POST['back'] ?? home_url( '/' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only the address to go back to; the nonce is checked right below before anything is saved.
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_mellodesk_nonce'] ?? '' ) ), 'mellodesk_support' ) || '' !== sanitize_text_field( wp_unslash( $_POST['website'] ?? '' ) ) ) { // "website" is a hidden trap field only bots fill in
			wp_safe_redirect( $back );
			exit;
		}
		$ip  = md5( \MelloDesk\Request::ip() );
		$hit = (int) get_transient( 'mellodesk_sup_' . $ip );
		if ( $hit >= 5 ) {
			wp_die( 'Too many messages. Please wait a few minutes.', 'Slow down', array( 'response' => 429 ) );
		}
		set_transient( 'mellodesk_sup_' . $ip, $hit + 1, 10 * MINUTE_IN_SECONDS );

		$t = Inbox::receive( array(
			'email'     => sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ),
			'name'      => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
			'subject'   => sanitize_text_field( wp_unslash( $_POST['subject'] ?? '' ) ),
			'body'      => sanitize_textarea_field( wp_unslash( $_POST['message'] ?? '' ) ),
			'order_ref' => sanitize_text_field( wp_unslash( $_POST['order'] ?? '' ) ),
			'channel'   => is_user_logged_in() ? 'portal' : 'form',
			'force_new' => true,
		) );
		wp_safe_redirect( $t ? add_query_arg( 'mellodesk_ticket', $t->id, $back ) : add_query_arg( 'mellodesk_err', rawurlencode( 'Please fill in your email and message.' ), $back ) );
		exit;
	}
}
