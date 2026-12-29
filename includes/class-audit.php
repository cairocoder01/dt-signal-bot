<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * Writes Signal bot events to the DT activity log. Never pass activation codes or session tokens.
 *
 * Actions: signal_bot_code_created, signal_bot_code_cancelled, signal_bot_activation_succeeded,
 * signal_bot_activation_failed, signal_bot_activation_refused, signal_bot_unlinked,
 * signal_bot_lookup, signal_bot_session_issued, signal_bot_session_refused, signal_bot_settings.
 */
class DT_Signal_Bot_Audit {

    const OBJECT_SUBTYPE = 'signal_bot';

    /**
     * @param string $action Short action name, without the signal_bot_ prefix.
     * @param int $user_id The user the event is about (0 when unknown).
     * @param string $note Human-readable detail. No secrets.
     * @param int $site_link_id The site link post the request came through, if any.
     */
    public static function log( string $action, int $user_id = 0, string $note = '', int $site_link_id = 0 ): void {
        if ( !function_exists( 'dt_activity_insert' ) ) {
            return;
        }
        $user_name = '';
        if ( $user_id ) {
            $user = get_userdata( $user_id );
            $user_name = $user ? $user->display_name : '';
        }
        $args = [
            'action' => 'signal_bot_' . $action,
            'object_type' => 'user',
            'object_subtype' => self::OBJECT_SUBTYPE,
            'object_id' => $user_id,
            'object_name' => $user_name,
            'object_note' => $note,
            'meta_key' => $site_link_id ? 'site_link' : '0',
            'meta_value' => $site_link_id ? (string) $site_link_id : '0',
        ];
        dt_activity_insert( $args );
    }
}
