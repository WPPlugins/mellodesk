<?php
namespace MelloDesk\Support;

use MelloDesk\Log;
use MelloDesk\Crm\Contacts;
use MelloDesk\Db;
use MelloDesk\Settings;
use MelloDesk\Store\Orders;
use MelloDesk\Store\SelfService;

defined( 'ABSPATH' ) || exit;

/**
 * The support form: the one form customers use to open a ticket, on the support page, in the
 * Gutenberg block, the [mellodesk_support] shortcode, My Account and the help widget.
 *
 * The owner builds it in Settings → Support form: topics ("What do you need help with?") with their
 * own routing, and fields of 15 types that can show for some topics only and save to the ticket
 * or the customer profile.
 */
class Form {

	const OPTION = 'mellodesk_form';
	const PAGE   = 'mellodesk_support_page';

	/** Field types: [label, has options]. "System" types map to the ticket itself. */
	const TYPES = array(
		'name'      => array( 'Name', false ),
		'email'     => array( 'Email', false ),
		'subject'   => array( 'Subject', false ),
		'message'   => array( 'Message', false ),
		'order'     => array( 'Order', false ),
		'product'   => array( 'Product', false ),
		'files'     => array( 'File upload', false ),
		'text'      => array( 'Short text', false ),
		'textarea'  => array( 'Long text', false ),
		'phone'     => array( 'Phone', false ),
		'number'    => array( 'Number', false ),
		'url'       => array( 'Website link', false ),
		'date'      => array( 'Date', false ),
		'select'    => array( 'Dropdown', true ),
		'radio'     => array( 'Choose one', true ),
		'checkbox'  => array( 'Checkboxes', true ),
		'consent'   => array( 'Agree checkbox', false ),
		'hidden'    => array( 'Hidden value', false ),
		'heading'   => array( 'Heading', false ),
		'paragraph' => array( 'Text block', false ),
	);

	/** Each of these can be on the form only once. */
	const SINGLE = array( 'name', 'email', 'subject', 'message', 'order', 'product', 'files' );

	/** These must stay on the form. */
	const LOCKED = array( 'email', 'message' );

	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'register_block' ) );
		add_action( 'save_post_page', array( __CLASS__, 'remember_page' ), 10, 2 );
	}

	/** Version for a public file: plugin version plus file time, so an update never shows an old cached copy. */
	public static function ver( $rel ) {
		$file = MELLODESK_DIR . $rel;
		return MELLODESK_VERSION . '-' . ( file_exists( $file ) ? filemtime( $file ) : '0' );
	}

	/** The "Support form" block: the same view as [mellodesk_support], drawn on the server. */
	public static function register_block() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_script( 'mellodesk-block', MELLODESK_URL . 'assets/block/support-form.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ), self::ver( 'assets/block/support-form.js' ), true );
		register_block_type( 'mellodesk/support-form', array(
			'api_version'     => 3,
			'title'           => 'Support form',
			'category'        => 'widgets',
			'icon'            => 'format-chat',
			'description'     => 'Customers open a ticket here; signed-in customers also see their conversations.',
			'editor_script'   => 'mellodesk-block',
			'supports'        => array( 'align' => array( 'wide', 'full' ), 'html' => false ),
			'attributes'      => array(
				'title'         => array( 'type' => 'string', 'default' => '' ),
				'conversations' => array( 'type' => 'boolean', 'default' => true ),
				'align'         => array( 'type' => 'string', 'default' => '' ),
			),
			'render_callback' => function ( $attrs ) {
				$a = array( 'conversations' => ! empty( $attrs['conversations'] ) ? 1 : 0 );
				if ( isset( $attrs['title'] ) && $attrs['title'] !== '' ) {
					$a['title'] = $attrs['title'];
				}
				$html = Portal::render( $a );
				return function_exists( 'get_block_wrapper_attributes' ) && ! empty( $attrs['align'] ) ? '<div ' . get_block_wrapper_attributes() . '>' . $html . '</div>' : $html;
			},
		) );
	}

	/* ---------- The form ---------- */

	public static function defaults() {
		$woo    = class_exists( 'WooCommerce' );
		$topics = $woo
			? array(
				array( 'id' => 'where', 'label' => 'Where is my order?', 'desc' => 'Tracking, delivery times and order status', 'icon' => 'truck', 'status_first' => 1 ),
				array( 'id' => 'return', 'label' => 'Return or refund', 'desc' => 'Send something back or get your money back', 'icon' => 'return' ),
				array( 'id' => 'problem', 'label' => 'Problem with a product', 'desc' => 'Damaged, faulty or not as described', 'icon' => 'alert' ),
				array( 'id' => 'payment', 'label' => 'Payment or billing', 'desc' => 'Charges, invoices and payment methods', 'icon' => 'card' ),
				array( 'id' => 'other', 'label' => 'Something else', 'desc' => 'Any other question for our team', 'icon' => 'chat' ),
			)
			: array(
				array( 'id' => 'question', 'label' => 'A question', 'desc' => 'How something works, before or after you buy', 'icon' => 'help' ),
				array( 'id' => 'problem', 'label' => 'Something is not working', 'desc' => 'Errors, bugs or unexpected results', 'icon' => 'tool' ),
				array( 'id' => 'billing', 'label' => 'Billing', 'desc' => 'Charges, invoices and refunds', 'icon' => 'card' ),
				array( 'id' => 'other', 'label' => 'Something else', 'desc' => 'Any other question for our team', 'icon' => 'chat' ),
			);
		$fields = array(
			array( 'id' => 'name', 'type' => 'name', 'label' => 'Name', 'width' => 'half' ),
			array( 'id' => 'email', 'type' => 'email', 'label' => 'Email', 'required' => 1, 'width' => 'half' ),
		);
		if ( $woo ) {
			$fields[] = array( 'id' => 'order', 'type' => 'order', 'label' => 'Order', 'topics' => array( 'where', 'return', 'problem', 'payment' ) );
			$fields[] = array( 'id' => 'product', 'type' => 'product', 'label' => 'Product', 'topics' => array( 'return', 'problem' ) );
		}
		$fields[] = array( 'id' => 'subject', 'type' => 'subject', 'label' => 'Subject', 'placeholder' => 'A short summary', 'required' => 1 );
		$fields[] = array( 'id' => 'message', 'type' => 'message', 'label' => 'Message', 'placeholder' => 'What happened, and what did you expect? The more detail, the faster we can help.', 'required' => 1 );
		$fields[] = array( 'id' => 'files', 'type' => 'files', 'label' => 'Photos or files', 'topics' => $woo ? array( 'return', 'problem', 'other' ) : array( 'problem', 'other' ) );
		return array(
			'settings' => array(
				'title'         => 'How can we help?',
				'intro'         => 'Choose a topic and tell us what happened. We reply by email.',
				'topics_on'     => 1,
				'topics_label'  => 'What is it about?',
				'details_label' => 'Tell us more',
				'button'        => 'Send request',
				'thanks'        => 'We got your request and will reply by email soon.',
				'reply_time'    => 'We usually reply within one business day.',
				'aside'         => 1,
				'redirect'      => '',
				'guests'        => 1,
				'suggest'       => 1,
				'conversations' => 1,
			),
			'topics'   => array_map( array( __CLASS__, 'clean_topic' ), $topics ),
			'fields'   => array_map( array( __CLASS__, 'clean_field' ), $fields ),
		);
	}

	public static function get() {
		$saved = get_option( self::OPTION );
		if ( ! is_array( $saved ) || empty( $saved['fields'] ) ) {
			return self::defaults();
		}
		$d = self::defaults();
		return array(
			'settings' => array_merge( $d['settings'], (array) ( $saved['settings'] ?? array() ) ),
			'topics'   => array_values( array_map( function ( $t ) {
				$t         = (array) $t;
				$t['icon'] = Icons::key( $t['icon'] ?? '' );
				$t['desc'] = (string) ( $t['desc'] ?? '' );
				return $t;
			}, (array) ( $saved['topics'] ?? array() ) ) ),
			'fields'   => array_values( (array) $saved['fields'] ),
		);
	}

	/** Clean what the builder sends, keep the must-have fields, and store it. */
	public static function save( array $in ) {
		$d   = self::defaults();
		$set = (array) ( $in['settings'] ?? array() );
		$out = array( 'settings' => array(), 'topics' => array(), 'fields' => array() );
		foreach ( $d['settings'] as $k => $v ) {
			$val = $set[ $k ] ?? $v;
			if ( is_int( $v ) ) {
				$out['settings'][ $k ] = empty( $val ) ? 0 : 1;
			} elseif ( $k === 'redirect' ) {
				// Only an address on this site: wp_safe_redirect() would send customers to the login page otherwise.
				$url = esc_url_raw( (string) $val );
				if ( $url !== '' && wp_validate_redirect( $url, '' ) === '' ) {
					throw new \RuntimeException( 'The page to send customers to after sending must be on this site.' );
				}
				$out['settings'][ $k ] = $url;
			} elseif ( $k === 'intro' || $k === 'thanks' || $k === 'reply_time' ) {
				$out['settings'][ $k ] = mb_substr( sanitize_textarea_field( (string) $val ), 0, 1000 );
			} else {
				$out['settings'][ $k ] = mb_substr( sanitize_text_field( (string) $val ), 0, 150 );
			}
		}
		$ids = array();
		foreach ( array_slice( (array) ( $in['topics'] ?? array() ), 0, 20 ) as $t ) {
			$t = self::clean_topic( (array) $t );
			if ( $t['label'] === '' || isset( $ids[ $t['id'] ] ) ) {
				continue;
			}
			$ids[ $t['id'] ]   = true;
			$out['topics'][] = $t;
		}
		$seen = array();
		foreach ( array_slice( (array) ( $in['fields'] ?? array() ), 0, 40 ) as $f ) {
			$f = self::clean_field( (array) $f, array_keys( $ids ) );
			if ( ! $f || isset( $seen[ $f['id'] ] ) || ( in_array( $f['type'], self::SINGLE, true ) && isset( $seen[ 'type:' . $f['type'] ] ) ) ) {
				continue;
			}
			$seen[ $f['id'] ]             = true;
			$seen[ 'type:' . $f['type'] ] = true;
			$out['fields'][]              = $f;
		}
		foreach ( self::LOCKED as $type ) { // email and message can never be removed
			if ( ! isset( $seen[ 'type:' . $type ] ) ) {
				foreach ( $d['fields'] as $f ) {
					if ( $f['type'] === $type ) {
						$out['fields'][] = $f;
					}
				}
			}
		}
		update_option( self::OPTION, $out, false );
		\MelloDesk\Setup::flush();
		return self::get();
	}

	public static function clean_topic( array $t ) {
		$label = mb_substr( sanitize_text_field( (string) ( $t['label'] ?? '' ) ), 0, 80 );
		$id    = sanitize_key( (string) ( $t['id'] ?? '' ) ) ?: sanitize_key( sanitize_title( $label ) ) ?: 't' . wp_rand( 1000, 9999 );
		return array(
			'id'           => mb_substr( $id, 0, 40 ),
			'label'        => $label,
			'desc'         => mb_substr( sanitize_text_field( (string) ( $t['desc'] ?? '' ) ), 0, 120 ),
			'icon'         => Icons::key( $t['icon'] ?? '' ),
			'assign'       => (int) ( $t['assign'] ?? 0 ),
			'tag'          => mb_substr( sanitize_text_field( (string) ( $t['tag'] ?? '' ) ), 0, 50 ),
			'priority'     => isset( Tickets::PRIORITIES[ $t['priority'] ?? '' ] ) ? $t['priority'] : '',
			'status_first' => empty( $t['status_first'] ) ? 0 : 1,
		);
	}

	public static function clean_field( array $f, ?array $topic_ids = null ) {
		$type = (string) ( $f['type'] ?? '' );
		if ( ! isset( self::TYPES[ $type ] ) ) {
			return null;
		}
		$id   = in_array( $type, self::SINGLE, true ) ? $type : ( sanitize_key( (string) ( $f['id'] ?? '' ) ) ?: 'f' . wp_rand( 10000, 99999 ) );
		$opts = array();
		foreach ( array_slice( (array) ( $f['options'] ?? array() ), 0, 50 ) as $o ) {
			$o = mb_substr( sanitize_text_field( (string) $o ), 0, 120 );
			if ( $o !== '' ) {
				$opts[] = $o;
			}
		}
		$topics = array_values( array_filter( array_map( 'sanitize_key', (array) ( $f['topics'] ?? array() ) ) ) );
		if ( $topic_ids !== null ) {
			$topics = array_values( array_intersect( $topics, $topic_ids ) );
		}
		$save = (string) ( $f['save'] ?? 'answers' );
		if ( ! in_array( $save, array( 'answers', 'phone' ), true ) && ! preg_match( '/^(ticket|contact):[a-z0-9_]{1,40}$/', $save ) ) {
			$save = 'answers';
		}
		return array(
			'id'          => mb_substr( $id, 0, 40 ),
			'type'        => $type,
			'label'       => mb_substr( sanitize_text_field( (string) ( $f['label'] ?? self::TYPES[ $type ][0] ) ), 0, 150 ),
			'placeholder' => mb_substr( sanitize_text_field( (string) ( $f['placeholder'] ?? '' ) ), 0, 150 ),
			'help'        => mb_substr( sanitize_text_field( (string) ( $f['help'] ?? '' ) ), 0, 300 ),
			'required'    => in_array( $type, self::LOCKED, true ) || ! empty( $f['required'] ) ? 1 : 0,
			'options'     => $opts,
			'topics'      => $topics,
			'save'        => $save,
			'param'       => mb_substr( sanitize_text_field( (string) ( $f['param'] ?? '' ) ), 0, 150 ),
			'width'       => ( $f['width'] ?? '' ) === 'half' ? 'half' : 'full',
		);
	}

	/** What the browser may see (no routing rules). */
	public static function public_schema() {
		$f = self::get();
		return array(
			'settings' => $f['settings'],
			'topics'   => $f['settings']['topics_on'] ? array_map( function ( $t ) {
				return array( 'id' => $t['id'], 'label' => $t['label'], 'desc' => $t['desc'], 'icon' => $t['icon'], 'svg' => Icons::svg( $t['icon'] ), 'status_first' => $t['status_first'] );
			}, $f['topics'] ) : array(),
			'fields'   => array_values( array_map( function ( $x ) {
				unset( $x['save'] );
				return $x;
			}, $f['fields'] ) ),
		);
	}

	/* ---------- The support page ---------- */

	public static function page_id() {
		$id = (int) get_option( self::PAGE, 0 );
		if ( $id && get_post_status( $id ) === 'publish' ) {
			return $id;
		}
		// A page that already has the form (added by hand, another builder, or 1.0.0's shortcode) counts too.
		$found = self::find_page();
		if ( $found ) {
			update_option( self::PAGE, $found, false );
		}
		return $found;
	}

	/** The newest published page that has the support form (shortcode or block), or 0. */
	public static function find_page() {
		global $wpdb;
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type = 'page' AND post_status = 'publish' AND (post_content LIKE %s OR post_content LIKE %s) ORDER BY ID DESC LIMIT 1", $wpdb->posts, '%' . $wpdb->esc_like( '[mellodesk_support' ) . '%', '%' . $wpdb->esc_like( '<!-- wp:mellodesk/support-form' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one small lookup, the result is stored in an option.
		return $id && self::has_form( $id ) ? $id : 0;
	}

	/** When a page with the form is published and no support page is set yet, remember it. */
	public static function remember_page( $post_id, $post ) {
		if ( $post->post_type === 'page' && $post->post_status === 'publish' && ! (int) get_option( self::PAGE, 0 ) && self::has_form( $post_id ) ) {
			update_option( self::PAGE, (int) $post_id, false );
		}
	}

	public static function has_form( $post_id ) {
		$c = (string) get_post_field( 'post_content', $post_id );
		return has_shortcode( $c, 'mellodesk_support' ) || strpos( $c, '<!-- wp:mellodesk/support-form' ) !== false;
	}

	/** Pages that look like an existing support page (never changed without asking). */
	public static function candidates() {
		$out = array();
		foreach ( array( 'support', 'contact-support', 'help-desk', 'customer-support' ) as $slug ) {
			$p = get_page_by_path( $slug );
			if ( $p && $p->post_status === 'publish' && (int) $p->ID !== self::page_id() ) {
				$out[ $p->ID ] = array( 'id' => (int) $p->ID, 'title' => get_the_title( $p ), 'url' => get_permalink( $p ), 'has_form' => self::has_form( $p->ID ) );
			}
		}
		return array_values( $out );
	}

	public static function page_status() {
		$id = self::page_id();
		return array(
			'ok'         => $id && self::has_form( $id ),
			'id'         => $id,
			'url'        => $id ? get_permalink( $id ) : '',
			'title'      => $id ? get_the_title( $id ) : '',
			'has_form'   => $id ? self::has_form( $id ) : false,
			'edit'       => $id ? get_edit_post_link( $id, 'raw' ) : '',
			'candidates' => self::candidates(),
		);
	}

	const BLOCK = '<!-- wp:mellodesk/support-form {"align":"wide"} /-->';

	/**
	 * mode: create (a new page; slug optional), existing (add the form under the page's content),
	 * pick (use a page that already has the form). Never replaces what a page already says.
	 */
	public static function setup_page( $mode, $page_id = 0, $slug = '' ) {
		if ( $mode === 'existing' || $mode === 'pick' ) {
			$p = get_post( (int) $page_id );
			if ( ! $p || $p->post_type !== 'page' ) {
				throw new \RuntimeException( 'That page was not found.' );
			}
			if ( $mode === 'existing' && ! current_user_can( 'edit_post', $p->ID ) ) {
				throw new \RuntimeException( 'You are not allowed to edit that page.' );
			}
			if ( ! self::has_form( $p->ID ) ) {
				if ( $mode === 'pick' ) {
					throw new \RuntimeException( 'That page does not have the support form yet.' );
				}
				wp_update_post( wp_slash( array( 'ID' => $p->ID, 'post_content' => rtrim( (string) $p->post_content ) . "\n\n" . self::BLOCK ) ) ); // wp_slash: wp_update_post unslashes, so backslashes in the page (block JSON, code) stay.
			}
			update_option( self::PAGE, (int) $p->ID, false );
		} else {
			if ( ! current_user_can( 'publish_pages' ) ) {
				throw new \RuntimeException( 'You are not allowed to publish pages.' );
			}
			$slug = sanitize_title( $slug ) ?: 'support';
			if ( get_page_by_path( $slug ) ) {
				throw new \RuntimeException( 'A page with the address /' . $slug . ' already exists. Choose another address.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text for a REST error.
			}
			$id = wp_insert_post( array( 'post_title' => 'Support', 'post_name' => $slug, 'post_status' => 'publish', 'post_type' => 'page', 'post_content' => self::BLOCK ) );
			if ( ! $id || is_wp_error( $id ) ) {
				throw new \RuntimeException( 'Could not create the page.' );
			}
			update_option( self::PAGE, (int) $id, false );
		}
		\MelloDesk\Setup::flush();
		return self::page_status();
	}

	/** On activation: make /support only when the site has no support page yet. */
	public static function maybe_create_page() {
		if ( self::page_id() || self::candidates() ) {
			return;
		}
		try {
			self::setup_page( 'create', 0, 'support' );
		} catch ( \Throwable $e ) {
			Log::warning( 'form', 'Could not create the support page: ' . $e->getMessage() );
			return; // the Quick setup page offers it again
		}
	}

	/* ---------- Orders of the signed-in customer ---------- */

	/** Up to 20 recent orders of the signed-in customer: number, date, items, status. */
	public static function my_orders() {
		$uid = get_current_user_id();
		if ( ! $uid || ! class_exists( 'WooCommerce' ) ) {
			return array();
		}
		$out = array();
		foreach ( wc_get_orders( array( 'customer_id' => $uid, 'limit' => 20, 'orderby' => 'date', 'order' => 'DESC', 'type' => 'shop_order' ) ) as $o ) {
			$items = array();
			foreach ( $o->get_items() as $it ) {
				$items[] = array( 'id' => (int) $it->get_product_id(), 'name' => $it->get_name(), 'qty' => (int) $it->get_quantity() );
			}
			$v     = SelfService::view( $o );
			$out[] = array(
				'number'   => (string) $o->get_order_number(),
				'date'     => $o->get_date_created() ? $o->get_date_created()->date_i18n( get_option( 'date_format' ) ) : '',
				'status'   => wc_get_order_status_name( $o->get_status() ),
				'total'    => html_entity_decode( wp_strip_all_tags( $o->get_formatted_order_total() ) ),
				'items'    => $items,
				'tracking' => $v['tracking'],
				'steps'    => $v['steps'],
			);
		}
		return $out;
	}

	/* ---------- Taking a submission ---------- */

	/**
	 * $values: field id => value (plus 'topic', 'page', 'website'). $files: PHP-style file arrays.
	 * Returns [ticket_id, reference]. Throws RuntimeException with a message for the customer.
	 */
	public static function submit( array $values, array $files = array(), $source = 'form' ) {
		$form   = self::get();
		$topics = $form['settings']['topics_on'] ? $form['topics'] : array();
		$topic  = null;
		foreach ( $topics as $t ) {
			if ( $t['id'] === sanitize_key( (string) ( $values['topic'] ?? '' ) ) ) {
				$topic = $t;
			}
		}
		// The form asks for a topic in the browser; a request without one (an older widget, the API) still gets in.
		if ( ! is_user_logged_in() && ! $form['settings']['guests'] && $source !== 'test' ) {
			throw new \RuntimeException( 'Please sign in to contact support.' );
		}
		$email    = sanitize_email( (string) ( $values['email'] ?? '' ) );
		$name     = sanitize_text_field( (string) ( $values['name'] ?? '' ) );
		$subject  = sanitize_text_field( (string) ( $values['subject'] ?? '' ) );
		$message  = sanitize_textarea_field( (string) ( $values['message'] ?? '' ) );
		$order    = ltrim( sanitize_text_field( (string) ( $values['order'] ?? '' ) ), '#' );
		$product  = sanitize_text_field( (string) ( $values['product'] ?? '' ) );
		$answers  = array();
		$ticket   = array();
		$contact  = array();
		foreach ( $form['fields'] as $f ) {
			if ( $f['topics'] && ( ! $topic || ! in_array( $topic['id'], $f['topics'], true ) ) ) {
				continue; // not shown for this topic
			}
			$raw = $values[ $f['id'] ] ?? null;
			$val = self::value( $f, $raw );
			// The Quick setup round-trip test fills only the locked fields; the owner's own required fields are not its business.
			$must = $source !== 'test' || in_array( $f['type'], self::LOCKED, true );
			if ( $must && $f['required'] && ( $val === '' || $val === array() ) && ! in_array( $f['type'], array( 'files', 'heading', 'paragraph', 'hidden' ), true ) ) {
				throw new \RuntimeException( sprintf( 'Please fill in "%s".', $f['label'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text for the customer.
			}
			if ( in_array( $f['type'], self::SINGLE, true ) || in_array( $f['type'], array( 'heading', 'paragraph' ), true ) || $val === '' || $val === array() ) {
				continue;
			}
			$text = is_array( $val ) ? implode( ', ', $val ) : (string) $val;
			if ( $f['save'] === 'phone' ) {
				$contact['phone'] = $text;
			} elseif ( strpos( $f['save'], 'contact:' ) === 0 ) {
				$contact['custom_fields'][ substr( $f['save'], 8 ) ] = $text;
			} elseif ( strpos( $f['save'], 'ticket:' ) === 0 ) {
				$ticket[ substr( $f['save'], 7 ) ] = $text;
			}
			if ( $f['type'] !== 'hidden' || $f['save'] === 'answers' ) {
				$answers[] = array( 'label' => $f['label'], 'value' => $text );
			}
		}
		if ( ! is_email( $email ) ) {
			throw new \RuntimeException( 'Please enter a valid email address.' );
		}
		if ( trim( $message ) === '' ) {
			throw new \RuntimeException( 'Please write your message.' );
		}
		$verified = false;
		if ( $order !== '' && class_exists( 'WooCommerce' ) ) {
			$verified = (bool) Orders::find( $order, $email );
		}
		// Files only when the form has a file field shown for this topic (removing the field stops uploads).
		$takes_files = false;
		foreach ( $form['fields'] as $f ) {
			if ( $f['type'] === 'files' && ( ! $f['topics'] || ( $topic && in_array( $topic['id'], $f['topics'], true ) ) ) ) {
				$takes_files = true;
			}
		}
		$uploads = $files && $takes_files ? Uploads::from_files( $files ) : array();
		$t       = Inbox::receive( array(
			'email'       => $email,
			'name'        => $name,
			'subject'     => $subject !== '' ? $subject : ( $topic ? $topic['label'] : '' ),
			'body'        => $message,
			'order_ref'   => $order,
			'page_url'    => (string) ( $values['page'] ?? '' ),
			'channel'     => $source === 'test' ? 'form' : ( is_user_logged_in() ? 'portal' : 'form' ),
			'attachments' => $uploads,
			'force_new'   => true,
		) );
		if ( ! $t ) {
			throw new \RuntimeException( 'We could not take this message. Please email us instead.' );
		}
		if ( $t->status === 'spam' ) {
			// Blocked sender: stored quietly, no routing, no notifications, no profile changes.
			return array( 'ticket_id' => (int) $t->id, 'reference' => Tickets::ref( $t ) );
		}
		// What the form adds to the ticket: the topic, the answers, routing.
		$cf = Db::unjson( $t->custom_fields );
		$cf = array_merge( $cf, $ticket );
		if ( $topic ) {
			$cf['_topic'] = $topic['label'];
		}
		if ( $product !== '' ) {
			array_unshift( $answers, array( 'label' => 'Product', 'value' => $product ) );
		}
		if ( $order !== '' ) {
			array_unshift( $answers, array( 'label' => 'Order', 'value' => '#' . $order . ( $verified ? '' : ' (not matched to this email)' ) ) );
		}
		if ( $answers ) {
			$cf['_form'] = $answers;
		}
		$save = array( 'custom_fields' => Db::json( $cf ) );
		if ( $topic && $topic['priority'] && $t->priority !== 'urgent' ) {
			$save['priority'] = $topic['priority'];
		}
		Tickets::save( $t->id, $save );
		if ( $topic && $topic['tag'] !== '' ) {
			Tickets::add_tags( $t->id, array( $topic['tag'] ) );
		}
		if ( $topic && $topic['assign'] && in_array( $topic['assign'], Router::team(), true ) ) {
			Desk::assign( Tickets::get( $t->id ), $topic['assign'], null, 'Support form: ' . $topic['label'] );
		}
		if ( $contact ) {
			// The email is not proven unless the sender is signed in with it: then only empty profile fields are filled,
			// so nobody can overwrite another customer's phone or fields by typing their address.
			$me       = wp_get_current_user();
			$verified = $me && $me->ID && strtolower( (string) $me->user_email ) === strtolower( $email );
			$existing = Contacts::by_email( $email );
			if ( $existing && ! $verified ) {
				if ( isset( $contact['phone'] ) && trim( (string) $existing->phone ) !== '' ) {
					unset( $contact['phone'] );
				}
				if ( ! empty( $contact['custom_fields'] ) ) {
					$have                     = Db::unjson( $existing->custom_fields );
					$contact['custom_fields'] = array_diff_key( $contact['custom_fields'], array_filter( $have, fn( $v ) => $v !== '' && $v !== null ) );
					if ( ! $contact['custom_fields'] ) {
						unset( $contact['custom_fields'] );
					}
				}
			}
			if ( $contact ) {
				Contacts::upsert( array_merge( array( 'email' => $email ), $contact ), 'transactional', 'support form' );
			}
		}
		return array( 'ticket_id' => (int) $t->id, 'reference' => Tickets::ref( Tickets::get( $t->id ) ) );
	}

	/** A field's value from the request, cleaned for its type. */
	private static function value( array $f, $raw ) {
		switch ( $f['type'] ) {
			case 'checkbox':
				$list = array_map( 'sanitize_text_field', array_map( 'strval', (array) $raw ) );
				return array_values( array_intersect( $list, $f['options'] ) );
			case 'select':
			case 'radio':
				$v = sanitize_text_field( (string) $raw );
				return in_array( $v, $f['options'], true ) ? $v : '';
			case 'consent':
				return empty( $raw ) ? '' : 'Yes';
			case 'email':
				return sanitize_email( (string) $raw );
			case 'url':
				return esc_url_raw( (string) $raw );
			case 'number':
				return is_numeric( $raw ) ? (string) ( 0 + $raw ) : '';
			case 'date':
				return preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $raw ) ? (string) $raw : '';
			case 'message':
			case 'textarea':
				return mb_substr( sanitize_textarea_field( (string) $raw ), 0, 20000 );
			case 'files':
			case 'heading':
			case 'paragraph':
				return '';
			default:
				return mb_substr( sanitize_text_field( (string) $raw ), 0, 500 );
		}
	}

	/* ---------- The form on a page ---------- */

	/**
	 * The support form. layout "page" adds the side panel (hours, reply time, the customer's requests,
	 * help articles, email); "compact" is the form alone (My Account, narrow places).
	 */
	public static function render( $atts = array() ) {
		$form = self::get();
		$s    = $form['settings'];
		$a    = shortcode_atts( array( 'title' => $s['title'], 'layout' => 'page' ), (array) $atts );
		$user = wp_get_current_user();
		wp_enqueue_style( 'mellodesk-frontend', MELLODESK_URL . 'assets/public/frontend.css', array(), self::ver( 'assets/public/frontend.css' ) );
		if ( ! $user->exists() && ! $s['guests'] ) {
			return '<div class="mellodesk-panel mellodesk-signin"><p>' . esc_html__( 'Please sign in to contact support.', 'mellodesk' ) . '</p><a class="mellodesk-btn" href="' . esc_url( wp_login_url( \MelloDesk\Request::current_url() ) ) . '">' . esc_html__( 'Sign in', 'mellodesk' ) . '</a></div>';
		}
		wp_enqueue_script( 'mellodesk-form', MELLODESK_URL . 'assets/public/form.js', array(), self::ver( 'assets/public/form.js' ), array( 'in_footer' => true, 'strategy' => 'defer' ) );
		$orders = self::my_orders();
		$cfg    = array(
			'rest'     => esc_url_raw( rest_url( 'mellodesk/v1/widget' ) ),
			'nonce'    => $user->exists() ? wp_create_nonce( 'wp_rest' ) : '',
			'suggest'  => (int) $s['suggest'],
			'orders'   => $orders,
			'maxFiles' => Uploads::MAX_FILES,
			'maxSize'  => Uploads::PUBLIC_MAX,
			'topics'   => array_map( function ( $t ) {
				return array( 'id' => $t['id'], 'status_first' => $t['status_first'] );
			}, $form['topics'] ),
		);
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- prefill from the page address only.
		$pre_topic = isset( $_GET['topic'] ) ? sanitize_key( wp_unslash( $_GET['topic'] ) ) : '';
		$pre_order = isset( $_GET['order'] ) ? sanitize_text_field( wp_unslash( $_GET['order'] ) ) : '';
		// phpcs:enable
		$topics = $s['topics_on'] && $form['topics'];
		$kb     = $s['suggest'] && self::article_count() > 0;
		$aside  = $a['layout'] !== 'compact' && $s['aside'] ? self::aside( $s, $user ) : '';
		$kses   = Icons::kses();
		ob_start();
		?>
		<div class="mellodesk-support<?php echo $aside !== '' ? ' mellodesk-with-aside' : ''; ?>">
		<form class="mellodesk-form" method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-mellodesk-form="<?php echo esc_attr( wp_json_encode( $cfg ) ); ?>" novalidate>
			<input type="hidden" name="action" value="mellodesk_support">
			<input type="hidden" name="back" value="<?php echo esc_url( Portal::here() ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_url( \MelloDesk\Request::current_url() ); ?>">
			<?php wp_nonce_field( 'mellodesk_support', '_mellodesk_nonce' ); ?>
			<div class="mellodesk-hp" aria-hidden="true"><input type="text" name="website" tabindex="-1" autocomplete="off"></div>
			<?php if ( $a['title'] !== '' || $s['intro'] !== '' ) : ?>
				<div class="mellodesk-head">
					<?php if ( $a['title'] !== '' ) : ?>
						<h2 class="mellodesk-title"><?php echo esc_html( $a['title'] ); ?></h2>
					<?php endif; ?>
					<?php if ( $s['intro'] !== '' ) : ?>
						<p class="mellodesk-intro"><?php echo esc_html( $s['intro'] ); ?></p>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<?php if ( $kb ) : ?>
				<div class="mellodesk-kb">
					<label class="mellodesk-kb-box">
						<?php echo wp_kses( Icons::svg( 'search' ), $kses ); ?>
						<span class="mellodesk-sr"><?php esc_html_e( 'Search help articles', 'mellodesk' ); ?></span>
						<input type="search" class="mellodesk-kb-input" placeholder="<?php esc_attr_e( 'Search our help articles', 'mellodesk' ); ?>" autocomplete="off">
					</label>
					<div class="mellodesk-kb-out" hidden aria-live="polite"></div>
				</div>
			<?php endif; ?>
			<?php if ( $topics ) : ?>
				<fieldset class="mellodesk-step mellodesk-step-topic">
					<legend class="mellodesk-step-head"><span class="mellodesk-num" aria-hidden="true">1</span><?php echo esc_html( $s['topics_label'] ); ?></legend>
					<div class="mellodesk-topic-grid">
					<?php foreach ( $form['topics'] as $t ) : ?>
						<label class="mellodesk-topic">
							<input type="radio" name="topic" value="<?php echo esc_attr( $t['id'] ); ?>" required <?php checked( $pre_topic === $t['id'] ); ?>>
							<span class="mellodesk-topic-card">
								<?php if ( $t['icon'] !== '' ) : ?>
									<span class="mellodesk-topic-ic"><?php echo wp_kses( Icons::svg( $t['icon'] ), $kses ); ?></span>
								<?php endif; ?>
								<span class="mellodesk-topic-txt"><strong><?php echo esc_html( $t['label'] ); ?></strong><?php echo $t['desc'] !== '' ? '<small>' . esc_html( $t['desc'] ) . '</small>' : ''; ?></span>
								<span class="mellodesk-topic-tick"><?php echo wp_kses( Icons::svg( 'check' ), $kses ); ?></span>
							</span>
						</label>
					<?php endforeach; ?>
					</div>
					<div class="mellodesk-picked" hidden>
						<span class="mellodesk-picked-ic"></span><span class="mellodesk-picked-txt"></span>
						<button type="button" class="mellodesk-link mellodesk-change"><?php esc_html_e( 'Change', 'mellodesk' ); ?></button>
					</div>
				</fieldset>
				<div class="mellodesk-status" hidden></div>
			<?php endif; ?>
			<div class="mellodesk-step mellodesk-step-details">
				<?php if ( $topics ) : ?>
					<p class="mellodesk-step-head"><span class="mellodesk-num" aria-hidden="true">2</span><?php echo esc_html( $s['details_label'] ); ?></p>
				<?php endif; ?>
				<div class="mellodesk-fields">
					<?php
					foreach ( $form['fields'] as $f ) {
						self::field_html( $f, $user, $orders, $pre_order );
					}
					?>
				</div>
				<div class="mellodesk-suggest" hidden></div>
				<div class="mellodesk-error" role="alert" hidden></div>
				<div class="mellodesk-actions">
					<button type="submit" class="mellodesk-btn mellodesk-submit"><?php echo esc_html( $s['button'] ); ?></button>
					<?php if ( $s['reply_time'] !== '' && $aside === '' ) : ?>
						<span class="mellodesk-fine"><?php echo esc_html( $s['reply_time'] ); ?></span>
					<?php endif; ?>
				</div>
			</div>
		</form>
		<?php echo $aside; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by aside(), every part escaped there. ?>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function article_count() {
		global $wpdb;
		static $n = null;
		if ( $n === null ) {
			$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'published' AND visibility = 'public'", \MelloDesk\Db::t( 'kb_articles' ) ) );
		}
		return $n;
	}

	/** The side panel: are we online, how fast we reply, the customer's requests, help articles, email. */
	private static function aside( array $s, $user ) {
		global $wpdb;
		$kses = Icons::kses();
		$out  = '';

		$status = '';
		if ( Hours::enabled() ) {
			$status = Hours::open_now()
				? '<p class="mellodesk-online"><span class="mellodesk-dot is-on"></span>' . esc_html__( 'We are online now', 'mellodesk' ) . '</p>'
				/* translators: %s: day and time, e.g. "Monday 9:00 am" */
				: '<p class="mellodesk-online"><span class="mellodesk-dot"></span>' . esc_html( sprintf( __( 'Back %s', 'mellodesk' ), Hours::next_open_text() ) ) . '</p>';
		}
		if ( $status !== '' || $s['reply_time'] !== '' ) {
			$out .= '<section class="mellodesk-box">' . $status . ( $s['reply_time'] !== '' ? '<p class="mellodesk-row">' . wp_kses( Icons::svg( 'clock' ), $kses ) . '<span>' . esc_html( $s['reply_time'] ) . '</span></p>' : '' ) . '</section>';
		}

		if ( $user->exists() && $s['conversations'] ) {
			$rows = Portal::requests( $user->ID, 5 );
			if ( $rows ) {
				$out .= '<section class="mellodesk-box"><h3 class="mellodesk-box-h">' . esc_html__( 'Your requests', 'mellodesk' ) . '</h3><ul class="mellodesk-req-list">';
				foreach ( array_slice( $rows, 0, 4 ) as $r ) {
					$out .= Portal::request_row( $r );
				}
				$out .= '</ul>';
				if ( count( $rows ) > 4 ) {
					$out .= '<a class="mellodesk-more" href="' . esc_url( add_query_arg( 'requests', 'all', Portal::here() ) ) . '">' . esc_html__( 'See all requests', 'mellodesk' ) . wp_kses( Icons::svg( 'arrow', 'mellodesk-ic mellodesk-ic-sm' ), $kses ) . '</a>';
				}
				$out .= '</section>';
			}
		} elseif ( ! $user->exists() ) {
			$out .= '<section class="mellodesk-box"><h3 class="mellodesk-box-h">' . esc_html__( 'Already wrote to us?', 'mellodesk' ) . '</h3><p class="mellodesk-muted">' . esc_html__( 'Just reply to our email — your message joins the same request.', 'mellodesk' ) . '</p></section>';
		}

		if ( $s['suggest'] && self::article_count() > 0 ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, slug, title FROM %i WHERE status = 'published' AND visibility = 'public' ORDER BY views DESC, id DESC LIMIT 4", \MelloDesk\Db::t( 'kb_articles' ) ) );
			$docs = Docs::page_id() ? Docs::url() : '';
			$out .= '<section class="mellodesk-box"><h3 class="mellodesk-box-h">' . esc_html__( 'Popular answers', 'mellodesk' ) . '</h3><ul class="mellodesk-art-list">';
			foreach ( $rows as $r ) {
				$out .= '<li><a href="' . esc_url( Docs::article_url( $r ) ) . '">' . esc_html( $r->title ) . '</a></li>';
			}
			$out .= '</ul>' . ( $docs ? '<a class="mellodesk-more" href="' . esc_url( $docs ) . '">' . esc_html__( 'Visit the help center', 'mellodesk' ) . wp_kses( Icons::svg( 'arrow', 'mellodesk-ic mellodesk-ic-sm' ), $kses ) . '</a>' : '' ) . '</section>';
		}

		$email = sanitize_email( (string) \MelloDesk\Settings::get( 'support_from_email', '' ) );
		if ( $email ) {
			$out .= '<section class="mellodesk-box"><p class="mellodesk-row">' . wp_kses( Icons::svg( 'mail' ), $kses ) . '<span>' . esc_html__( 'Prefer email?', 'mellodesk' ) . ' <a href="mailto:' . esc_attr( $email ) . '">' . esc_html( $email ) . '</a></span></p></section>';
		}
		return $out !== '' ? '<aside class="mellodesk-aside">' . $out . '</aside>' : '';
	}

	private static function label( array $f, $id, $tag = 'label' ) {
		$opt = ! $f['required'] && ! in_array( $f['type'], array( 'heading', 'paragraph', 'hidden', 'consent' ), true ) ? ' <span class="mellodesk-opt">' . esc_html__( 'Optional', 'mellodesk' ) . '</span>' : '';
		if ( $tag === 'label' ) {
			return '<label class="mellodesk-label" for="' . esc_attr( $id ) . '">' . esc_html( $f['label'] ) . $opt . '</label>';
		}
		return '<' . ( $tag === 'legend' ? 'legend' : 'span' ) . ' class="mellodesk-label">' . esc_html( $f['label'] ) . $opt . '</' . ( $tag === 'legend' ? 'legend' : 'span' ) . '>';
	}

	private static function field_html( array $f, $user, array $orders, $pre_order ) {
		$id    = 'mellodesk-f-' . $f['id'];
		$name  = 'f[' . $f['id'] . ']';
		$req   = $f['required'] ? ' required' : '';
		$ph    = $f['placeholder'] !== '' ? ' placeholder="' . esc_attr( $f['placeholder'] ) . '"' : '';
		$wrap  = 'mellodesk-field mellodesk-t-' . $f['type'] . ( $f['width'] === 'half' ? ' mellodesk-half' : '' );
		$attrs = ' class="' . esc_attr( $wrap ) . '" data-topics="' . esc_attr( implode( ' ', $f['topics'] ) ) . '"';
		$label = self::label( $f, $id );
		$help  = $f['help'] !== '' ? '<small class="mellodesk-help">' . esc_html( $f['help'] ) . '</small>' : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- prefill from the page address only.
		$pre   = $f['param'] !== '' && isset( $_GET[ $f['param'] ] ) ? sanitize_text_field( wp_unslash( $_GET[ $f['param'] ] ) ) : '';
		$out   = '';
		switch ( $f['type'] ) {
			case 'heading':
				$out = '<div' . $attrs . '><h4 class="mellodesk-sub-h">' . esc_html( $f['label'] ) . '</h4>' . $help . '</div>';
				break;
			case 'paragraph':
				$out = '<div' . $attrs . '><p>' . esc_html( $f['label'] ) . '</p></div>';
				break;
			case 'hidden':
				$val = $pre !== '' ? $pre : ( strpos( $f['param'], '=' ) === 0 ? substr( $f['param'], 1 ) : '' );
				$out = '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $val ) . '" data-topics="' . esc_attr( implode( ' ', $f['topics'] ) ) . '">';
				break;
			case 'name':
				$out = '<div' . $attrs . '>' . $label . '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" autocomplete="name" value="' . esc_attr( $user->exists() ? $user->display_name : '' ) . '"' . $req . $ph . '>' . $help . '</div>';
				break;
			case 'email':
				$out = '<div' . $attrs . '>' . $label . '<input type="email" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" autocomplete="email" value="' . esc_attr( $user->exists() ? $user->user_email : '' ) . '" required' . $ph . '>' . $help . '</div>';
				break;
			case 'message':
			case 'textarea':
				$out = '<div' . $attrs . '>' . $label . '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="' . ( $f['type'] === 'message' ? 6 : 4 ) . '"' . $req . $ph . '>' . esc_textarea( $pre ) . '</textarea>' . $help . '</div>';
				break;
			case 'order':
				if ( $orders ) {
					$opts = '<option value="">' . esc_html__( 'Not about an order', 'mellodesk' ) . '</option>';
					foreach ( $orders as $o ) {
						$items = implode( ', ', array_map( function ( $i ) {
							return $i['name'] . ( $i['qty'] > 1 ? ' ×' . $i['qty'] : '' );
						}, array_slice( $o['items'], 0, 3 ) ) );
						$opts .= '<option value="' . esc_attr( $o['number'] ) . '"' . selected( $pre_order, $o['number'], false ) . '>#' . esc_html( $o['number'] . ' · ' . $o['date'] . ' · ' . $items ) . '</option>';
					}
					$out = '<div' . $attrs . '>' . $label . '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $req . '>' . $opts . '</select>' . $help . '</div>';
				} else {
					$out = '<div' . $attrs . '>' . $label . '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" inputmode="numeric" value="' . esc_attr( $pre_order ) . '"' . $req . ( $ph ?: ' placeholder="#1234"' ) . '>' . ( $help ?: '<small class="mellodesk-help">' . esc_html__( 'You find it in your order email.', 'mellodesk' ) . '</small>' ) . '</div>';
				}
				break;
			case 'product':
				$out = '<div' . $attrs . '>' . $label . ( $orders ? '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $req . '><option value="">' . esc_html__( 'Choose the order first', 'mellodesk' ) . '</option></select>' : '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $req . $ph . '>' ) . $help . '</div>';
				break;
			case 'files':
				$kses = Icons::kses();
				$hint = $f['help'] !== '' ? $f['help'] : sprintf( /* translators: 1: number of files, 2: size in MB */ __( 'Up to %1$d files, %2$d MB each', 'mellodesk' ), Uploads::MAX_FILES, (int) ( Uploads::PUBLIC_MAX / 1048576 ) );
				$out  = '<div' . $attrs . '>' . self::label( $f, $id, 'span' )
					. '<label class="mellodesk-drop" for="' . esc_attr( $id ) . '">' . wp_kses( Icons::svg( 'upload' ), $kses )
					. '<span class="mellodesk-drop-txt"><strong>' . esc_html__( 'Choose files', 'mellodesk' ) . '</strong> ' . esc_html__( 'or drag them here', 'mellodesk' ) . '<small>' . esc_html( $hint ) . '</small></span>'
					. '<input type="file" class="mellodesk-file-input" id="' . esc_attr( $id ) . '" name="files[]" multiple accept="image/*,.heic,.pdf,.txt,.log,.csv,.json,.zip,.doc,.docx,.xls,.xlsx,.pptx,.odt,.ods,.rtf"></label>'
					. '<ul class="mellodesk-file-list" hidden></ul></div>';
				break;
			case 'select':
				$opts = '<option value="">' . esc_html( $f['placeholder'] !== '' ? $f['placeholder'] : __( 'Choose…', 'mellodesk' ) ) . '</option>';
				foreach ( $f['options'] as $o ) {
					$opts .= '<option' . selected( $pre, $o, false ) . '>' . esc_html( $o ) . '</option>';
				}
				$out = '<div' . $attrs . '>' . $label . '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $req . '>' . $opts . '</select>' . $help . '</div>';
				break;
			case 'radio':
			case 'checkbox':
				$items = '';
				foreach ( $f['options'] as $i => $o ) {
					$items .= '<label class="mellodesk-choice"><input type="' . ( $f['type'] === 'radio' ? 'radio' : 'checkbox' ) . '" name="' . esc_attr( $name . ( $f['type'] === 'checkbox' ? '[]' : '' ) ) . '" value="' . esc_attr( $o ) . '"' . ( $f['type'] === 'radio' && $i === 0 ? $req : '' ) . checked( $pre, $o, false ) . '> ' . esc_html( $o ) . '</label>';
				}
				$out = '<fieldset' . $attrs . '>' . self::label( $f, $id, 'legend' ) . $items . $help . '</fieldset>';
				break;
			case 'consent':
				$out = '<div' . $attrs . '><label class="mellodesk-choice"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . $req . '> ' . esc_html( $f['label'] ) . '</label>' . $help . '</div>';
				break;
			default:
				$types = array( 'subject' => 'text', 'text' => 'text', 'phone' => 'tel', 'number' => 'number', 'url' => 'url', 'date' => 'date' );
				$auto  = array( 'phone' => ' autocomplete="tel"' );
				$out   = '<div' . $attrs . '>' . $label . '<input type="' . esc_attr( $types[ $f['type'] ] ?? 'text' ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $pre ) . '"' . ( $auto[ $f['type'] ] ?? '' ) . $req . $ph . '>' . $help . '</div>';
		}
		echo $out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part above is escaped where it is built.
	}
}
