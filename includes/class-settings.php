<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * Site settings for the Signal bot, and the constants the rest of the plugin shares.
 */
class DT_Signal_Bot_Settings {

    /** Site link connection type that grants access to the bot endpoints. */
    const CONNECTION_TYPE = 'signal_bot';

    /** Capability that lets a user link other users to Signal. */
    const CAPABILITY = 'manage_signal_bot';

    /** Header carrying a per-user session token. */
    const SESSION_HEADER = 'X-DT-Signal-Session';

    const OPTION_ENABLED = 'dt_signal_bot_enabled';
    const OPTION_CODE_TTL_HOURS = 'dt_signal_bot_code_ttl_hours';
    const OPTION_BOT_LINK = 'dt_signal_bot_link';
    const OPTION_SESSION_SECRET = 'dt_signal_bot_session_secret';

    const DEFAULT_CODE_TTL_HOURS = 72;
    const MAX_CODE_TTL_HOURS = 168;
    const SESSION_TTL_SECONDS = 900;
    const LINK_EVENT_RETENTION_DAYS = 30;

    /**
     * The admin switch. When off, every bot endpoint refuses and session tokens stop working.
     */
    public static function is_enabled(): bool {
        return (bool) get_option( self::OPTION_ENABLED, true );
    }

    public static function set_enabled( bool $enabled ): void {
        update_option( self::OPTION_ENABLED, $enabled ? 1 : 0 );
    }

    public static function code_ttl_hours(): int {
        $hours = (int) get_option( self::OPTION_CODE_TTL_HOURS, self::DEFAULT_CODE_TTL_HOURS );
        return self::clamp_code_ttl_hours( $hours );
    }

    public static function set_code_ttl_hours( int $hours ): void {
        update_option( self::OPTION_CODE_TTL_HOURS, self::clamp_code_ttl_hours( $hours ) );
    }

    public static function clamp_code_ttl_hours( int $hours ): int {
        if ( $hours < 1 ) {
            return self::DEFAULT_CODE_TTL_HOURS;
        }
        return min( $hours, self::MAX_CODE_TTL_HOURS );
    }

    /**
     * The signal.me link that opens a chat with the bot, or '' when it isn't set.
     */
    public static function bot_link(): string {
        return self::normalize_bot_link( (string) get_option( self::OPTION_BOT_LINK, '' ) ) ?? '';
    }

    /**
     * @return bool False when the link isn't valid; the saved link is then kept.
     */
    public static function set_bot_link( string $link ): bool {
        $link = self::normalize_bot_link( $link );
        if ( $link === null ) {
            return false;
        }
        update_option( self::OPTION_BOT_LINK, $link );
        return true;
    }

    /**
     * Accepts Signal's own chat links only, since people are told to send their activation code to
     * whoever the link opens: a username link (#eu/...) or a phone number link (#p/+...).
     *
     * The part after #eu/ is not the username but 48 bytes Signal generates, always 64 base64url
     * characters. Anything else, such as #eu/name.99, is a link that Signal can't open.
     *
     * @return string|null The link, '' for an empty value, or null when it isn't valid.
     */
    public static function normalize_bot_link( string $link ): ?string {
        $link = trim( $link );
        if ( $link === '' ) {
            return '';
        }
        return preg_match( '~^https://signal\.me/#(eu/[A-Za-z0-9_-]{64}|p/\+[1-9][0-9]{6,14})$~D', $link ) ? $link : null;
    }

    public static function session_ttl_seconds(): int {
        $ttl = (int) apply_filters( 'dt_signal_bot_session_ttl', self::SESSION_TTL_SECONDS );
        return max( 60, min( $ttl, 3600 ) );
    }

    /**
     * Rate limits, all filterable through `dt_signal_bot_rate_limits`.
     *
     * - activation_aci: failed activations allowed per ACI in the window, then the ACI is blocked.
     * - activation_link: failed activations allowed through one site link in the window, then
     *   activation is refused for that site link.
     * - session_link / lookup_link: requests allowed per site link in the window.
     *
     * @return array<string, array{limit:int, window:int, block:int}>
     */
    public static function rate_limits(): array {
        $defaults = [
            'activation_aci' => [ 'limit' => 5, 'window' => 15 * MINUTE_IN_SECONDS, 'block' => HOUR_IN_SECONDS ],
            'activation_link' => [ 'limit' => 50, 'window' => HOUR_IN_SECONDS, 'block' => HOUR_IN_SECONDS ],
            'session_link' => [ 'limit' => 600, 'window' => HOUR_IN_SECONDS, 'block' => 0 ],
            'lookup_link' => [ 'limit' => 3000, 'window' => HOUR_IN_SECONDS, 'block' => 0 ],
        ];
        $limits = apply_filters( 'dt_signal_bot_rate_limits', $defaults );
        return is_array( $limits ) ? array_merge( $defaults, $limits ) : $defaults;
    }

    /**
     * Blog-specific user meta key. Links are per site, so on multisite the same WordPress user
     * can be linked on one site and not on another.
     */
    public static function user_meta_key( string $name ): string {
        global $wpdb;
        return $wpdb->get_blog_prefix() . 'dt_signal_bot_' . $name;
    }
}
