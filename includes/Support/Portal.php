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
				echo self::render( array( 'layout' => 'compact' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes every part (esc_html/esc_url/esc_attr, wp_kses for icons and message HTML); same output as the [mellodesk_support] shortcode.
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

	public static function here() {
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

	/** The account's latest requests (newest first): only conversations it opened while signed in (see mine()). */
	public static function requests( $user_id, $limit = 20 ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE customer_user_id = %d AND status <> 'spam' AND merged_into IS NULL ORDER BY COALESCE(last_activity_at, updated_at) DESC, id DESC LIMIT %d", Db::t( 'tickets' ), (int) $user_id, (int) $limit ) );
	}

	private static function pill( $t ) {
		$open = $t->status !== 'closed';
		return '<span class="mellodesk-pill' . ( $open ? ' is-open' : '' ) . '">' . ( $open ? esc_html__( 'Open', 'mellodesk' ) : esc_html__( 'Closed', 'mellodesk' ) ) . '</span>';
	}

	public static function request_row( $r ) {
		return '<li><a href="' . esc_url( add_query_arg( 'conversation', $r->id, remove_query_arg( 'requests', self::here() ) ) ) . '"><span class="mellodesk-req-sub">' . esc_html( $r->subject ) . '</span><span class="mellodesk-req-meta">' . esc_html( Tickets::ref( $r ) ) . ' · ' . esc_html( Db::local( $r->last_activity_at ?: $r->updated_at, get_option( 'date_format' ) ) ) . '</span>' . self::pill( $r ) . '</a></li>';
	}

	public static function render( $atts ) {
		$fs    = Form::get()['settings'];
		$a     = shortcode_atts( array( 'title' => $fs['title'], 'thanks' => $fs['thanks'], 'conversations' => $fs['conversations'], 'layout' => 'page' ), $atts );
		$user  = wp_get_current_user();
		$color = sanitize_hex_color( (string) Settings::get( 'widget_color', '#1f5c56' ) ) ?: '#1f5c56';
		$kses  = Icons::kses();
		wp_enqueue_style( 'mellodesk-frontend', MELLODESK_URL . 'assets/public/frontend.css', array(), Form::ver( 'assets/public/frontend.css' ) );
		ob_start();
		echo '<div class="mellodesk-portal mellodesk-layout-' . esc_attr( $a['layout'] === 'compact' ? 'compact' : 'page' ) . '" style="--mello:' . esc_attr( $color ) . '">';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only: only picks which screen or message to show, changes nothing.
		if ( isset( $_GET['mellodesk_ticket'] ) ) {
			// Details (reference, email, link) only for the account that opened it; anyone else sees just the number from the address.
			$done_id = absint( wp_unslash( $_GET['mellodesk_ticket'] ) );
			$done    = self::mine( $done_id );
			echo '<div class="mellodesk-panel mellodesk-thanks"><span class="mellodesk-thanks-ic">' . wp_kses( Icons::svg( 'check' ), $kses ) . '</span>';
			echo '<h2 class="mellodesk-title">' . esc_html__( 'Request received', 'mellodesk' ) . ( $done_id ? ' <span class="mellodesk-ref">' . esc_html( $done ? Tickets::ref( $done ) : '#' . $done_id ) . '</span>' : '' ) . '</h2>';
			echo '<p>' . esc_html( $a['thanks'] ) . '</p>';
			if ( $done && $done->email ) {
				/* translators: %s: email address */
				echo '<p class="mellodesk-muted">' . esc_html( sprintf( __( 'Replies go to %s. Keep the reference handy if you write again.', 'mellodesk' ), $done->email ) ) . '</p>';
			}
			if ( $fs['reply_time'] !== '' ) {
				echo '<p class="mellodesk-row mellodesk-muted">' . wp_kses( Icons::svg( 'clock' ), $kses ) . '<span>' . esc_html( $fs['reply_time'] ) . '</span></p>';
			}
			echo '<div class="mellodesk-thanks-actions">';
			if ( $done ) {
				echo '<a class="mellodesk-btn" href="' . esc_url( add_query_arg( 'conversation', $done->id, self::here() ) ) . '">' . esc_html__( 'View your request', 'mellodesk' ) . '</a>';
			}
			echo '<a class="mellodesk-btn mellodesk-btn-ghost" href="' . esc_url( self::here() ) . '">' . esc_html__( 'Send another request', 'mellodesk' ) . '</a></div></div></div>';
			return ob_get_clean();
		}
		if ( isset( $_GET['mellodesk_sent'] ) ) {
			echo '<p class="mellodesk-note">' . esc_html__( 'Your reply was sent.', 'mellodesk' ) . '</p>';
		}
		if ( isset( $_GET['mellodesk_err'] ) ) {
			echo '<p class="mellodesk-note is-err" role="alert">' . esc_html( sanitize_text_field( wp_unslash( $_GET['mellodesk_err'] ) ) ) . '</p>';
		}
		$view = isset( $_GET['conversation'] ) ? absint( wp_unslash( $_GET['conversation'] ) ) : 0;
		$all  = isset( $_GET['requests'] ) && 'all' === sanitize_key( wp_unslash( $_GET['requests'] ) );
		// phpcs:enable
		if ( $view && ( $t = self::mine( $view ) ) ) {
			self::thread( $t );
			echo '</div>';
			return ob_get_clean();
		}
		$rows = $user->exists() && $a['conversations'] ? self::requests( $user->ID, $all ? 100 : 20 ) : array();
		if ( $all && $rows ) {
			echo '<a class="mellodesk-back" href="' . esc_url( remove_query_arg( 'requests', self::here() ) ) . '">' . wp_kses( Icons::svg( 'back', 'mellodesk-ic mellodesk-ic-sm' ), $kses ) . esc_html__( 'Back to support', 'mellodesk' ) . '</a>';
			echo '<h2 class="mellodesk-title">' . esc_html__( 'Your requests', 'mellodesk' ) . '</h2><ul class="mellodesk-req-list mellodesk-panel">';
			foreach ( $rows as $r ) {
				echo self::request_row( $r ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in request_row().
			}
			echo '</ul></div>';
			return ob_get_clean();
		}
		if ( $rows && $a['layout'] === 'compact' ) {
			echo '<section class="mellodesk-requests"><h3 class="mellodesk-box-h">' . esc_html__( 'Your requests', 'mellodesk' ) . '</h3><ul class="mellodesk-req-list mellodesk-panel">';
			foreach ( $rows as $r ) {
				echo self::request_row( $r ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in request_row().
			}
			echo '</ul></section>';
		}
		echo Form::render( array( 'title' => $a['title'], 'layout' => $a['layout'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Form::render escapes every part.
		echo '</div>';
		return ob_get_clean();
	}

	private static function thread( $t ) {
		$kses = Icons::kses();
		$back = remove_query_arg( 'conversation', self::here() );
		echo '<a class="mellodesk-back" href="' . esc_url( $back ) . '">' . wp_kses( Icons::svg( 'back', 'mellodesk-ic mellodesk-ic-sm' ), $kses ) . esc_html__( 'All requests', 'mellodesk' ) . '</a>';
		echo '<div class="mellodesk-thread-head"><h2 class="mellodesk-title">' . esc_html( $t->subject ) . '</h2><p class="mellodesk-muted">' . esc_html( Tickets::ref( $t ) ) . ' · ' . esc_html( Db::local( $t->created_at, get_option( 'date_format' ) ) ) . ' ' . self::pill( $t ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pill() escapes.
		echo '<div class="mellodesk-thread">';
		foreach ( Tickets::messages( $t->id, Tickets::PUBLIC_KINDS ) as $m ) {
			$us   = $m->kind !== 'customer';
			$u    = $m->user_id ? get_userdata( $m->user_id ) : null;
			$who  = $us ? ( $u && Chat::public_name( $u ) !== '' ? Chat::public_name( $u ) : Settings::get( 'support_from_name' ) ) : __( 'You', 'mellodesk' );
			echo '<article class="mellodesk-msg' . ( $us ? ' is-us' : '' ) . '"><header><span class="mellodesk-avatar" aria-hidden="true">' . esc_html( mb_strtoupper( mb_substr( (string) $who, 0, 1 ) ) ) . '</span><strong>' . esc_html( $who ) . '</strong><time>' . esc_html( Db::local( $m->created_at ) ) . '</time></header><div class="mellodesk-msg-body">' . wp_kses_post( Rich::html_of( $m ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part escaped: esc_html for text, wp_kses_post for the message.
			$files = Db::unjson( $m->attachments );
			if ( $files ) {
				echo '<ul class="mellodesk-msg-files">';
				foreach ( $files as $f ) {
					echo '<li>' . wp_kses( Icons::svg( 'clip', 'mellodesk-ic mellodesk-ic-sm' ), $kses ) . ( ! empty( $f['private'] ) ? esc_html( $f['name'] ) : '<a href="' . esc_url( $f['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $f['name'] ) . '</a>' ) . '</li>';
				}
				echo '</ul>';
			}
			echo '</article>';
		}
		echo '</div>';
		?>
		<form class="mellodesk-form mellodesk-reply" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="mellodesk_portal_reply">
			<input type="hidden" name="ticket" value="<?php echo (int) $t->id; ?>">
			<input type="hidden" name="back" value="<?php echo esc_url( self::here() ); ?>">
			<?php wp_nonce_field( 'mellodesk_portal_reply_' . $t->id, '_mellodesk_nonce' ); ?>
			<label class="mellodesk-label" for="mellodesk-reply-<?php echo (int) $t->id; ?>"><?php echo $t->status === 'closed' ? esc_html__( 'Write again — this reopens the request', 'mellodesk' ) : esc_html__( 'Add a reply', 'mellodesk' ); ?></label>
			<textarea id="mellodesk-reply-<?php echo (int) $t->id; ?>" name="message" rows="5" required></textarea>
			<div class="mellodesk-actions"><button type="submit" class="mellodesk-btn"><?php esc_html_e( 'Send reply', 'mellodesk' ); ?></button></div>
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

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked at the top of this function.
		$values = isset( $_POST['f'] ) && is_array( $_POST['f'] ) ? map_deep( wp_unslash( $_POST['f'] ), 'sanitize_textarea_field' ) : array();
		$values['topic'] = isset( $_POST['topic'] ) ? sanitize_key( wp_unslash( $_POST['topic'] ) ) : '';
		$values['page']  = isset( $_POST['page'] ) ? esc_url_raw( wp_unslash( $_POST['page'] ) ) : '';
		// phpcs:enable
		$files = isset( $_FILES['files'] ) && is_array( $_FILES['files'] ) ? array( 'files' => $_FILES['files'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- handed to wp_handle_upload(), which checks type and name.
		try {
			$r        = Form::submit( $values, $files, 'form' );
			$redirect = Form::get()['settings']['redirect'];
			wp_safe_redirect( $redirect ? add_query_arg( 'ticket', $r['ticket_id'], $redirect ) : add_query_arg( 'mellodesk_ticket', $r['ticket_id'], $back ) );
		} catch ( \RuntimeException $e ) {
			wp_safe_redirect( add_query_arg( 'mellodesk_err', rawurlencode( $e->getMessage() ), $back ) );
		}
		exit;
	}
}
