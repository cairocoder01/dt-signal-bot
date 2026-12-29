<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * An append-only list of link changes. The bot polls it (GET /dt-signal-bot/v1/link-events) to
 * drop cached mappings and sessions and to tell the ACI that lost access.
 */
class DT_Signal_Bot_Link_Events {

    const EVENT_LINKED = 'linked';
    const EVENT_UNLINKED = 'unlinked';

    /** Reasons for an unlinked event. */
    const REASON_ACTIVATION = 'activation';
    const REASON_REPLACED = 'replaced';
    const REASON_MANUAL = 'manual';
    const REASON_SELF = 'self';
    const REASON_USER_REMOVED = 'user_removed';
    const REASON_USER_DELETED = 'user_deleted';
    const REASON_ACCESS_LOST = 'access_lost';

    public static function record( string $event, int $user_id, string $aci, int $actor_id, string $reason ): int {
        global $wpdb;
        $wpdb->insert( DT_Signal_Bot_Schema::link_events_table(), [
            'event' => $event,
            'reason' => $reason,
            'user_id' => $user_id,
            'aci' => $aci,
            'actor_id' => $actor_id,
            'created_at' => time(),
        ], [ '%s', '%s', '%d', '%s', '%d', '%d' ] );
        return (int) $wpdb->insert_id;
    }

    /**
     * Events with an id greater than $since, oldest first.
     *
     * @return array<int, array{id:int, event:string, reason:string, user_id:int, aci:string, created_at:int}>
     */
    public static function since( int $since, int $limit = 100 ): array {
        global $wpdb;
        $table = DT_Signal_Bot_Schema::link_events_table();
        $limit = max( 1, min( $limit, 500 ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, event, reason, user_id, aci, created_at FROM $table WHERE id > %d ORDER BY id ASC LIMIT %d",
            $since, $limit
        ), ARRAY_A );
        return array_map( function ( $row ) {
            return [
                'id' => (int) $row['id'],
                'event' => $row['event'],
                'reason' => $row['reason'],
                'user_id' => (int) $row['user_id'],
                'aci' => $row['aci'],
                'created_at' => (int) $row['created_at'],
            ];
        }, $rows ?: [] );
    }

    public static function latest_id(): int {
        global $wpdb;
        $table = DT_Signal_Bot_Schema::link_events_table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return (int) $wpdb->get_var( "SELECT MAX(id) FROM $table" );
    }

    /**
     * Deletes old events, but always keeps the newest one. Before MySQL 8.0 and MariaDB 10.2.4,
     * restarting the database with an empty table starts the ids at 1 again, and a bot holding a
     * higher cursor would miss every event until the ids passed it.
     */
    public static function housekeeping(): void {
        global $wpdb;
        $table = DT_Signal_Bot_Schema::link_events_table();
        $cutoff = time() - DT_Signal_Bot_Settings::LINK_EVENT_RETENTION_DAYS * DAY_IN_SECONDS;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE created_at < %d AND id < %d", $cutoff, self::latest_id() ) );
    }
}
