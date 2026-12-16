<?php
namespace MelloDesk\Support;

use MelloDesk\Db;
use MelloDesk\Settings;

defined( 'ABSPATH' ) || exit;

/** [mellodesk_docs] — a public help center from the knowledge base: search, categories, articles, "Was this helpful?". */
class Docs {

	public static function hooks() {
		add_shortcode( 'mellodesk_docs', array( __CLASS__, 'render' ) );
		add_action( 'save_post_page', array( __CLASS__, 'remember_page' ), 10, 2 );
	}

	/** A page saved with [mellodesk_docs] becomes the help center when none is set yet. */
	public static function remember_page( $post_id, $post ) {
		if ( self::page_id() || wp_is_post_revision( $post_id ) || $post->post_status !== 'publish' || ! has_shortcode( (string) $post->post_content, 'mellodesk_docs' ) ) {
			return;
		}
		update_option( 'mellodesk_docs_page', (int) $post_id );
	}

	public static function page_id() {
		$id = (int) get_option( 'mellodesk_docs_page', 0 );
		return $id && get_post_status( $id ) === 'publish' ? $id : 0;
	}

	public static function url( array $args = array() ) {
		$id = self::page_id();
		return $id ? add_query_arg( $args, get_permalink( $id ) ) : '';
	}

	public static function article_url( $a ) {
		return self::url( array( 'doc' => $a->slug ?: $a->id ) );
	}

	/** Make (or find) the help center page. */
	public static function ensure_page() {
		$id = self::page_id();
		if ( $id ) {
			return $id;
		}
		$id = wp_insert_post( array( 'post_title' => 'Help center', 'post_name' => 'help', 'post_status' => 'publish', 'post_type' => 'page', 'post_content' => '<!-- wp:shortcode -->[mellodesk_docs]<!-- /wp:shortcode -->' ) );
		if ( $id && ! is_wp_error( $id ) ) {
			update_option( 'mellodesk_docs_page', (int) $id );
			return (int) $id;
		}
		return 0;
	}

	public static function render( $atts = array() ) {
		global $wpdb;
		$color = sanitize_hex_color( (string) Settings::get( 'widget_color', '#1f5c56' ) ) ?: '#1f5c56';
		$base  = get_permalink();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only: only picks which screen or message to show, changes nothing.
		$doc = isset( $_GET['doc'] ) ? sanitize_title( wp_unslash( $_GET['doc'] ) ) : '';
		$cat = isset( $_GET['topic'] ) ? sanitize_title( wp_unslash( $_GET['topic'] ) ) : '';
		$q   = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '';
		// phpcs:enable
		$a = Db::t( 'kb_articles' );
		$c = Db::t( 'kb_categories' );
		ob_start();
		echo '<div class="mellodesk-docs" style="--mello:' . esc_attr( $color ) . '">';
		self::style();
		echo '<form class="mellodesk-search" method="get" action="' . esc_url( $base ) . '"><input type="search" name="q" value="' . esc_attr( $q ) . '" placeholder="Search for answers…" aria-label="Search help articles"><button type="submit">Search</button></form>';

		if ( $doc !== '' ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE (slug = %s OR id = %d) AND status = 'published' AND visibility = 'public'", $a, $doc, (int) $doc ) );
			if ( ! $row ) {
				echo '<p>This article is not available.</p>';
			} else {
				Db::increment( 'kb_articles', $row->id, 'views' );
				$category = $row->category_id ? Db::row( 'kb_categories', $row->category_id ) : null;
				echo '<nav class="mellodesk-crumbs"><a href="' . esc_url( $base ) . '">Help center</a>' . ( $category ? ' › <a href="' . esc_url( add_query_arg( 'topic', $category->slug, $base ) ) . '">' . esc_html( $category->name ) . '</a>' : '' ) . '</nav>';
				echo '<article class="mellodesk-article"><h1>' . esc_html( $row->title ) . '</h1>' . wp_kses_post( Knowledge::render( $row->body ) ) . '</article>';
				echo '<div class="mellodesk-vote" data-id="' . (int) $row->id . '" data-root="' . esc_url( rest_url( 'mellodesk/v1/widget' ) ) . '">Was this helpful? <button type="button" data-v="1">Yes</button> <button type="button" data-v="0">No</button></div>';
				wp_enqueue_script( 'mellodesk-docs', MELLODESK_URL . 'assets/public/docs.js', array(), Form::ver( 'assets/public/docs.js' ), true );
			}
		} elseif ( $q !== '' ) {
			$hits = Knowledge::search( $q, 20, true );
			echo '<h2 class="mellodesk-h">Results for “' . esc_html( $q ) . '”</h2>';
			if ( ! $hits ) {
				echo '<p>No articles match. Try other words, or contact us — we are happy to help.</p>';
			}
			self::list( $hits, $base );
		} elseif ( $cat !== '' ) {
			$category = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE slug = %s', $c, $cat ) );
			if ( $category ) {
				echo '<nav class="mellodesk-crumbs"><a href="' . esc_url( $base ) . '">Help center</a></nav><h2 class="mellodesk-h">' . esc_html( $category->name ) . '</h2>';
				if ( $category->description ) {
					echo '<p class="mellodesk-sub">' . esc_html( $category->description ) . '</p>';
				}
				self::list( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE category_id = %d AND status = 'published' AND visibility = 'public' ORDER BY title", $a, $category->id ) ), $base );
			}
		} else {
			$cats = $wpdb->get_results( $wpdb->prepare( "SELECT c.*, (SELECT COUNT(*) FROM %i x WHERE x.category_id = c.id AND x.status = 'published' AND x.visibility = 'public') n FROM %i c ORDER BY c.sort, c.name", $a, $c ) );
			echo '<div class="mellodesk-grid">';
			foreach ( $cats as $k ) {
				if ( ! (int) $k->n ) {
					continue;
				}
				echo '<a class="mellodesk-card" href="' . esc_url( add_query_arg( 'topic', $k->slug, $base ) ) . '"><strong>' . esc_html( $k->name ) . '</strong><span>' . esc_html( $k->description ?: '' ) . '</span><em>' . (int) $k->n . ' article' . ( (int) $k->n === 1 ? '' : 's' ) . '</em></a>';
			}
			echo '</div>';
			$popular = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'published' AND visibility = 'public' ORDER BY views DESC, id DESC LIMIT 8", $a ) );
			if ( $popular ) {
				echo '<h2 class="mellodesk-h">Popular articles</h2>';
				self::list( $popular, $base );
			}
		}
		echo '</div>';
		return ob_get_clean();
	}

	private static function list( $rows, $base ) {
		echo '<ul class="mellodesk-list">';
		foreach ( $rows as $r ) {
			echo '<li><a href="' . esc_url( add_query_arg( 'doc', $r->slug ?: $r->id, $base ) ) . '">' . esc_html( $r->title ) . '</a><span>' . esc_html( Knowledge::excerpt( $r->body, 140 ) ) . '</span></li>';
		}
		echo '</ul>';
	}

	private static function style() {
		wp_enqueue_style( 'mellodesk-frontend', MELLODESK_URL . 'assets/public/frontend.css', array(), Form::ver( 'assets/public/frontend.css' ) );
	}
}
