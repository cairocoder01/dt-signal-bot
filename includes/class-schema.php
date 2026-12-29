<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * Custom tables, created per site.
 *
 * - codes: activation codes, stored only as an HMAC.
 * - link_events: every link change, which the bot polls so it can drop cached mappings and tell
 *   the ACI that lost access.
 */
class DT_Signal_Bot_Schema {

    const VERSION = '1';
    const OPTION_VERSION = 'dt_signal_bot_schema_version';

    public static function codes_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'dt_signal_bot_codes';
    }

    public static function link_events_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'dt_signal_bot_link_events';
    }

    public static function maybe_install(): void {
        if ( get_option( self::OPTION_VERSION ) !== self::VERSION ) {
            self::install();
        }
    }

    public static function install(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();
        $codes = self::codes_table();
        $events = self::link_events_table();

        dbDelta( "CREATE TABLE $codes (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            code_hash char(64) NOT NULL,
            status varchar(16) NOT NULL DEFAULT 'pending',
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at bigint(20) unsigned NOT NULL,
            expires_at bigint(20) unsigned NOT NULL,
            resolved_at bigint(20) unsigned DEFAULT NULL,
            resolved_by bigint(20) unsigned DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY code_hash (code_hash),
            KEY user_status (user_id,status)
        ) $charset_collate;" );

        dbDelta( "CREATE TABLE $events (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            event varchar(16) NOT NULL,
            reason varchar(32) NOT NULL DEFAULT '',
            user_id bigint(20) unsigned NOT NULL,
            aci varchar(64) NOT NULL,
            actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            KEY created_at (created_at)
        ) $charset_collate;" );

        update_option( self::OPTION_VERSION, self::VERSION );
    }
}
