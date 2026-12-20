<?php
namespace MelloDesk\Api;

use MelloDesk\Db;
use MelloDesk\Support\Knowledge;
use MelloDesk\Support\Docs;

defined( 'ABSPATH' ) || exit;

/** Help articles, categories and the questions nobody answered yet. */
class KbApi extends Base {

	public static function routes() {
		self::route( 'GET', '/kb', array( __CLASS__, 'articles' ), 'support' );
		self::route( 'GET', '/kb/(?P<id>\d+)', array( __CLASS__, 'article' ), 'support' );
		self::route( 'POST', '/kb', array( __CLASS__, 'article_save' ), 'support' );
		self::route( 'PUT', '/kb/(?P<id>\d+)', array( __CLASS__, 'article_save' ), 'support' );
		self::route( 'DELETE', '/kb/(?P<id>\d+)', array( __CLASS__, 'article_delete' ), 'support' );
		self::route( 'GET', '/kb-search', array( __CLASS__, 'search' ), 'support' );

		self::route( 'GET', '/kb-categories', array( __CLASS__, 'categories' ), 'support' );
		self::route( 'POST', '/kb-categories', array( __CLASS__, 'category_save' ), 'support' );
		self::route( 'PUT', '/kb-categories/(?P<id>\d+)', array( __CLASS__, 'category_save' ), 'support' );
		self::route( 'DELETE', '/kb-categories/(?P<id>\d+)', array( __CLASS__, 'category_delete' ), 'support' );

	}

	private static function out( $a, $full = false ) {
		$o = array(
			'id'          => (int) $a->id,
			'title'       => $a->title,
			'slug'        => $a->slug,
			'status'      => $a->status,
			'visibility'  => $a->visibility,
			'category_id' => $a->category_id ? (int) $a->category_id : null,
			'excerpt'     => Knowledge::excerpt( $a->body, 140 ),
			'used'        => (int) $a->used_count,
			'views'       => (int) $a->views,
			'helpful'     => array( 'yes' => (int) $a->helpful_yes, 'no' => (int) $a->helpful_no ),
			'updated_at'  => self::iso( $a->updated_at ),
			'url'         => $a->status === 'published' && $a->visibility === 'public' ? Docs::article_url( $a ) : '',
		);
		if ( $full ) {
			$o['body'] = $a->body;
		}
		return $o;
	}

	public static function articles( \WP_REST_Request $r ) {
		global $wpdb;
		$q    = self::str( $r, 's' );
		$like = '%' . $wpdb->esc_like( $q ) . '%';
		$cat  = self::str( $r, 'category' );
		$st   = self::str( $r, 'status' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE (%s = '' OR title LIKE %s OR body LIKE %s) AND (%s = '' OR (%s = 'none' AND category_id IS NULL) OR (%s <> 'none' AND category_id = %d)) AND (%s = '' OR status = %s) ORDER BY updated_at DESC", Db::t( 'kb_articles' ), $q, $like, $like, $cat, $cat, $cat, (int) $cat, $st, $st ) );
		return array( 'items' => array_map( array( __CLASS__, 'out' ), $rows ), 'docs_url' => Docs::url() );
	}

	public static function search( \WP_REST_Request $r ) {
		return array_map( function ( $a ) {
			return array( 'id' => (int) $a->id, 'title' => $a->title, 'url' => Docs::article_url( $a ), 'excerpt' => Knowledge::excerpt( $a->body, 100 ) );
		}, Knowledge::search( self::str( $r, 'q' ), 6 ) );
	}

	public static function article( \WP_REST_Request $r ) {
		$a = Db::row( 'kb_articles', (int) $r['id'] );
		return $a ? self::out( $a, true ) : self::fail( 'Article not found.', 404 );
	}

	public static function article_save( \WP_REST_Request $r ) {
		$id    = (int) ( $r['id'] ?? 0 );
		$title = self::str( $r, 'title' );
		$body  = (string) $r->get_param( 'body' );
		$body  = wp_kses( $body, array() ) === $body ? sanitize_textarea_field( $body ) : wp_strip_all_tags( $body );
		if ( $title === '' || trim( $body ) === '' ) {
			return self::fail( 'An article needs a title and some text.' );
		}
		$data = array(
			'title'       => mb_substr( $title, 0, 190 ),
			'body'        => $body,
			'status'      => self::str( $r, 'status' ) === 'draft' ? 'draft' : 'published',
			'visibility'  => self::str( $r, 'visibility' ) === 'internal' ? 'internal' : 'public',
			'category_id' => self::int( $r, 'category_id' ) ?: null,
			'slug'        => Knowledge::slug( self::str( $r, 'slug' ) ?: $title, $id ),
			'updated_at'  => Db::now(),
		);
		if ( $id ) {
			Db::update( 'kb_articles', $id, $data );
		} else {
			$id = Db::insert( 'kb_articles', $data + array( 'created_at' => Db::now() ) );
		}
		do_action( 'mellodesk_article_saved', (int) $id );
		return array( 'ok' => true, 'id' => $id, 'message' => $data['status'] === 'published' ? 'Article published.' : 'Draft saved.' );
	}

	public static function article_delete( \WP_REST_Request $r ) {
		global $wpdb;
		$wpdb->delete( Db::t( 'kb_articles' ), array( 'id' => (int) $r['id'] ) );
		do_action( 'mellodesk_article_deleted', (int) $r['id'] );
		return array( 'ok' => true, 'message' => 'Article deleted.' );
	}

	public static function categories() {
		global $wpdb;
		$a = Db::t( 'kb_articles' );
		return array_map( function ( $c ) {
			return array( 'id' => (int) $c->id, 'name' => $c->name, 'slug' => $c->slug, 'description' => (string) $c->description, 'sort' => (int) $c->sort, 'articles' => (int) $c->n );
		}, $wpdb->get_results( $wpdb->prepare( 'SELECT c.*, (SELECT COUNT(*) FROM %i x WHERE x.category_id = c.id) n FROM %i c ORDER BY c.sort, c.name', $a, Db::t( 'kb_categories' ) ) ) );
	}

	public static function category_save( \WP_REST_Request $r ) {
		global $wpdb;
		$id   = (int) ( $r['id'] ?? 0 );
		$name = self::str( $r, 'name' );
		if ( $name === '' ) {
			return self::fail( 'Give the category a name.' );
		}
		$slug = sanitize_title( self::str( $r, 'slug' ) ?: $name ) ?: 'category';
		$base = $slug;
		$i    = 2;
		while ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE slug = %s AND id <> %d', Db::t( 'kb_categories' ), $slug, $id ) ) ) {
			$slug = $base . '-' . ( $i++ );
		}
		$data = array( 'name' => mb_substr( $name, 0, 150 ), 'slug' => $slug, 'description' => self::text( $r, 'description' ), 'sort' => self::int( $r, 'sort' ) );
		if ( $id ) {
			Db::update( 'kb_categories', $id, $data );
		} else {
			$id = Db::insert( 'kb_categories', $data + array( 'created_at' => Db::now() ) );
		}
		return array( 'ok' => true, 'id' => $id, 'message' => 'Category saved.' );
	}

	public static function category_delete( \WP_REST_Request $r ) {
		global $wpdb;
		$id = (int) $r['id'];
		$wpdb->update( Db::t( 'kb_articles' ), array( 'category_id' => null ), array( 'category_id' => $id ) );
		$wpdb->delete( Db::t( 'kb_categories' ), array( 'id' => $id ) );
		return array( 'ok' => true, 'message' => 'Category deleted. Its articles are now uncategorized.' );
	}
}
