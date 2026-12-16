<?php
namespace MelloDesk\Api;

use MelloDesk\Db;
use MelloDesk\Support\Tickets;

defined( 'ABSPATH' ) || exit;

/** Reports: volume, speed, happiness, busiest times, channels and tags. */
class ReportsApi extends Base {

	public static function routes() {
		self::route( 'GET', '/reports', array( __CLASS__, 'overview' ), 'support' );
		self::route( 'GET', '/reports/export', array( __CLASS__, 'export' ), 'manage' );
	}

	private static function range( \WP_REST_Request $r ) {
		$days = max( 1, min( 365, self::int( $r, 'days', 30 ) ) );
		$to   = time() + 60;
		$from = $to - $days * DAY_IN_SECONDS;
		return array( gmdate( 'Y-m-d H:i:s', $from ), gmdate( 'Y-m-d H:i:s', $to ), $days );
	}

	private static function numbers( $from, $to ) {
		global $wpdb;
		$t = Db::t( 'tickets' );
		$m = Db::t( 'ticket_messages' );
		$new      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE created_at >= %s AND created_at < %s AND status <> 'spam'", $t, $from, $to ) );
		$closed   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE closed_at >= %s AND closed_at < %s AND merged_into IS NULL", $t, $from, $to ) );
		$people   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT email) FROM %i WHERE created_at >= %s AND created_at < %s AND status <> 'spam'", $t, $from, $to ) );
		$replies  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE created_at >= %s AND created_at < %s AND kind IN ('reply','ai')", $m, $from, $to ) );
		$first    = $wpdb->get_var( $wpdb->prepare( "SELECT AVG(TIMESTAMPDIFF(SECOND, created_at, first_responded_at)) FROM %i WHERE created_at >= %s AND created_at < %s AND first_responded_at IS NOT NULL", $t, $from, $to ) );
		$resolve  = $wpdb->get_var( $wpdb->prepare( "SELECT AVG(TIMESTAMPDIFF(SECOND, created_at, closed_at)) FROM %i WHERE closed_at >= %s AND closed_at < %s AND merged_into IS NULL", $t, $from, $to ) );
		$ratings  = $wpdb->get_results( $wpdb->prepare( 'SELECT csat, COUNT(*) n FROM %i WHERE csat_at >= %s AND csat_at < %s GROUP BY csat', $t, $from, $to ), OBJECT_K );
		$great    = (int) ( $ratings['great']->n ?? 0 );
		$okay     = (int) ( $ratings['okay']->n ?? 0 );
		$bad      = (int) ( $ratings['bad']->n ?? 0 );
		$rated    = $great + $okay + $bad;
		return array(
			'new'          => $new,
			'closed'       => $closed,
			'customers'    => $people,
			'replies'      => $replies,
			'first_reply'  => $first === null ? null : (int) $first,
			'resolution'   => $resolve === null ? null : (int) $resolve,
			'ratings'      => array( 'great' => $great, 'okay' => $okay, 'bad' => $bad ),
			'happiness'    => $rated ? (int) round( ( $great - $bad ) / $rated * 100 ) : null,
		);
	}

	public static function overview( \WP_REST_Request $r ) {
		global $wpdb;
		list( $from, $to, $days ) = self::range( $r );
		$prev_from = gmdate( 'Y-m-d H:i:s', strtotime( $from . ' UTC' ) - $days * DAY_IN_SECONDS );
		$t = Db::t( 'tickets' );
		$m = Db::t( 'ticket_messages' );
		$tz = wp_timezone();

		// Daily new vs closed (site time zone).
		$series = array();
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$d                   = wp_date( 'Y-m-d', time() - $i * DAY_IN_SECONDS );
			$series[ $d ]        = array( 'date' => $d, 'new' => 0, 'closed' => 0 );
		}
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT created_at FROM %i WHERE created_at >= %s AND status <> 'spam' LIMIT 50000", $t, $from ) ) as $at ) {
			$d = wp_date( 'Y-m-d', strtotime( $at . ' UTC' ) );
			isset( $series[ $d ] ) && $series[ $d ]['new']++;
		}
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT closed_at FROM %i WHERE closed_at >= %s AND merged_into IS NULL LIMIT 50000', $t, $from ) ) as $at ) {
			$d = wp_date( 'Y-m-d', strtotime( $at . ' UTC' ) );
			isset( $series[ $d ] ) && $series[ $d ]['closed']++;
		}

		// Busiest times: customer messages by weekday × hour.
		$heat = array_fill( 0, 7, array_fill( 0, 24, 0 ) );
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT created_at FROM %i WHERE kind = 'customer' AND created_at >= %s LIMIT 50000", $m, $from ) ) as $at ) {
			$dt = new \DateTime( '@' . strtotime( $at . ' UTC' ) );
			$dt->setTimezone( $tz );
			$heat[ (int) $dt->format( 'N' ) - 1 ][ (int) $dt->format( 'G' ) ]++;
		}

		$channels = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT channel, COUNT(*) n FROM %i WHERE created_at >= %s AND status <> 'spam' GROUP BY channel ORDER BY n DESC", $t, $from ) ) as $x ) {
			$channels[] = array( 'key' => $x->channel, 'label' => Tickets::CHANNELS[ $x->channel ] ?? $x->channel, 'count' => (int) $x->n );
		}
		$tags = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT g.name, COUNT(*) n FROM %i x JOIN %i g ON g.id = x.tag_id JOIN %i t ON t.id = x.ticket_id WHERE t.created_at >= %s GROUP BY g.name ORDER BY n DESC LIMIT 10', Db::t( 'ticket_tags' ), Db::t( 'tags' ), $t, $from ) ) as $x ) {
			$tags[] = array( 'name' => $x->name, 'count' => (int) $x->n );
		}
		$comments = array_map( function ( $x ) {
			return array( 'id' => (int) $x->id, 'subject' => $x->subject, 'rating' => $x->csat, 'comment' => $x->csat_comment, 'name' => $x->name ?: $x->email, 'at' => self::iso( $x->csat_at ) );
		}, $wpdb->get_results( $wpdb->prepare( "SELECT id, subject, csat, csat_comment, name, email, csat_at FROM %i WHERE csat_at >= %s AND csat_comment IS NOT NULL AND csat_comment <> '' ORDER BY csat_at DESC LIMIT 8", $t, $from ) ) );

		$out = array(
			'days'     => $days,
			'now'      => self::numbers( $from, $to ),
			'before'   => self::numbers( $prev_from, $from ),
			'series'   => array_values( $series ),
			'heat'     => $heat,
			'channels' => $channels,
			'tags'     => $tags,
			'comments' => $comments,
			'open'     => array( 'active' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status NOT IN ('closed','spam') AND merged_into IS NULL", $t ) ), 'unassigned' => Tickets::count_folder( 'unassigned' ), 'late' => Tickets::count_late() ),
		);
		return $out;
	}

	public static function export( \WP_REST_Request $r ) {
		global $wpdb;
		list( $from ) = self::range( $r );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE created_at >= %s AND status <> 'spam' ORDER BY id", Db::t( 'tickets' ), $from ) );
		$csv  = "id,subject,customer,email,channel,status,priority,assignee,created_at,first_reply_at,closed_at,rating,tags\n";
		foreach ( $rows as $x ) {
			$line = array( $x->id, $x->subject, $x->name, $x->email, $x->channel, $x->status, $x->priority, self::user_name( $x->assignee_id ), $x->created_at, $x->first_responded_at, $x->closed_at, $x->csat, implode( ', ', Tickets::tags_of( $x->id ) ) );
			$csv .= implode( ',', array_map( function ( $v ) {
				$v = (string) $v;
				if ( preg_match( '/^[=+\-@]/', $v ) ) {
					$v = "'" . $v;
				}
				return '"' . str_replace( '"', '""', $v ) . '"';
			}, $line ) ) . "\n";
		}
		return array( 'filename' => 'conversations-' . gmdate( 'Y-m-d' ) . '.csv', 'csv' => $csv );
	}
}
