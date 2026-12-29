<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * Daily housekeeping: expire codes, delete old codes and link events.
 */
class DT_Signal_Bot_Cron {

    const HOOK = 'dt_signal_bot_housekeeping';

    private static $_instance = null;
    public static function instance() {
        if ( is_null( self::$_instance ) ) {
            self::$_instance = new self();
        }
        return self::$_instance;
    }

    public function __construct() {
        add_action( self::HOOK, [ __CLASS__, 'run' ] );
        add_action( 'init', [ __CLASS__, 'schedule' ] );
    }

    public static function schedule(): void {
        if ( !wp_next_scheduled( self::HOOK ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
        }
    }

    public static function unschedule(): void {
        wp_clear_scheduled_hook( self::HOOK );
    }

    public static function run(): void {
        DT_Signal_Bot_Codes::housekeeping();
        DT_Signal_Bot_Link_Events::housekeeping();
    }
}
