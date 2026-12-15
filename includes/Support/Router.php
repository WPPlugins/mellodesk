<?php
namespace MelloDesk\Support;

use MelloDesk\Db;
use MelloDesk\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Who takes a new conversation.
 *  - round_robin: next person in line, skipping anyone who set themselves "Away".
 *  - balanced:    the available person with the fewest active conversations.
 */
class Router {

	const MODES = array(
		'off'         => 'Off: conversations wait in Unassigned',
		'round_robin' => 'Round robin: take turns',
		'balanced'    => 'Balanced: whoever has the fewest active conversations',
	);

	/** Everyone who can answer support. */
	public static function team() {
		$ids = get_users( array( 'capability__in' => array( 'mellodesk_support', 'mellodesk_manage' ), 'fields' => 'ID' ) );
		return array_map( 'intval', $ids );
	}

	public static function people() {
		$pick = array_map( 'intval', (array) Settings::get( 'routing_people', array() ) );
		$team = self::team();
		$ids  = $pick ? array_values( array_intersect( $pick, $team ) ) : $team;
		if ( Settings::get( 'routing_skip_away', 1 ) ) {
			$here = array_values( array_filter( $ids, array( __CLASS__, 'available' ) ) );
			$ids  = $here ?: array();
		}
		sort( $ids );
		return $ids;
	}

	public static function available( $user_id ) {
		return get_user_meta( $user_id, 'mellodesk_status', true ) !== 'away';
	}

	/** Anyone on the team looked at the inbox in the last 3 minutes and is not away (for live chat). */
	public static function online() {
		$out = array();
		foreach ( self::team() as $id ) {
			$seen = (int) get_user_meta( $id, 'mellodesk_seen', true );
			if ( $seen > time() - 180 && self::available( $id ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	public static function route( $t ) {
		if ( $t->assignee_id ) {
			return (int) $t->assignee_id;
		}
		$mode = Settings::get( 'routing', 'off' );
		if ( $mode === 'off' ) {
			return null;
		}
		$people = self::people();
		if ( $t->channel === 'chat' ) {
			$online = array_values( array_intersect( $people, self::online() ) );
			$people = $online ?: $people;
		}
		if ( ! $people ) {
			return null;
		}
		$who = $mode === 'round_robin' ? self::next_in_line( $people ) : self::least_busy( $people );
		Desk::assign( $t, $who, null, $mode === 'round_robin' ? 'round robin' : 'balanced routing' );
		return $who;
	}

	private static function next_in_line( array $people ) {
		$last = (int) get_option( 'mellodesk_rr_last', 0 );
		foreach ( $people as $id ) {
			if ( $id > $last ) {
				update_option( 'mellodesk_rr_last', $id, false );
				return $id;
			}
		}
		update_option( 'mellodesk_rr_last', $people[0], false );
		return $people[0];
	}

	public static function least_busy( array $people ) {
		global $wpdb;
		$load = array();
		$ids = Db::ids( $people );
		$ph  = Db::ph( $ids );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $ph is only "%d,%d…" placeholders.
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT assignee_id, COUNT(*) n FROM %i WHERE status = 'open' AND assignee_id IN ($ph) GROUP BY assignee_id", array_merge( array( Db::t( 'tickets' ) ), $ids ) ) ) as $r ) {
			$load[ (int) $r->assignee_id ] = (int) $r->n;
		}
		usort( $people, function ( $a, $b ) use ( $load ) {
			return array( $load[ $a ] ?? 0, $a ) <=> array( $load[ $b ] ?? 0, $b );
		} );
		return $people[0];
	}

	/** Used by the AI hand-off: route if routing is on, else leave it for the team. */
	public static function assign( $t ) {
		if ( $t->assignee_id || Settings::get( 'routing', 'off' ) === 'off' ) {
			return $t->assignee_id ? (int) $t->assignee_id : null;
		}
		return self::route( $t );
	}
}
