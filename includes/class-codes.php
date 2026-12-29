<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * One-time activation codes.
 *
 * A code is 8 characters from a 31-character alphabet without look-alikes (no 0/O, 1/I/L),
 * shown as XXXX-XXXX: about 39.6 bits. It's shown once and stored only as an HMAC keyed with a
 * salt from wp-config.php, so a database dump alone isn't enough to brute-force pending codes.
 * Lookups go by that HMAC, so response time doesn't depend on how close a guess was.
 */
class DT_Signal_Bot_Codes {

    const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    const LENGTH = 8;

    const STATUS_PENDING = 'pending';
    const STATUS_USED = 'used';
    const STATUS_CANCELLED = 'cancelled';
    const STATUS_EXPIRED = 'expired';

    public static function generate(): string {
        $alphabet = self::ALPHABET;
        $max = strlen( $alphabet ) - 1;
        $code = '';
        for ( $i = 0; $i < self::LENGTH; $i++ ) {
            $code .= $alphabet[ random_int( 0, $max ) ];
        }
        return self::format( $code );
    }

    public static function format( string $normalized ): string {
        return substr( $normalized, 0, 4 ) . '-' . substr( $normalized, 4 );
    }

    /**
     * Strips spaces and dashes and upper-cases. Returns null when the result isn't a valid code.
     */
    public static function normalize( $input ): ?string {
        if ( !is_string( $input ) ) {
            return null;
        }
        $code = strtoupper( preg_replace( '/[\s\-]+/u', '', $input ) );
        if ( strlen( $code ) !== self::LENGTH ) {
            return null;
        }
        $pattern = '/^[' . self::ALPHABET . ']{' . self::LENGTH . '}$/';
        return preg_match( $pattern, $code ) ? $code : null;
    }

    public static function hash( string $normalized ): string {
        return hash_hmac( 'sha256', $normalized, wp_salt( 'auth' ) . '|dt-signal-bot-activation-code' );
    }

    /**
     * Creates a code for a user, cancelling that user's previous pending code.
     *
     * @return array{id:int, code:string, expires_at:int}|WP_Error
     */
    public static function create( int $user_id, int $created_by ) {
        global $wpdb;
        $table = DT_Signal_Bot_Schema::codes_table();

        self::cancel_pending( $user_id, $created_by );

        $now = time();
        $expires_at = $now + DT_Signal_Bot_Settings::code_ttl_hours() * HOUR_IN_SECONDS;

        for ( $attempt = 0; $attempt < 3; $attempt++ ) {
            $code = self::generate();
            $inserted = $wpdb->insert( $table, [
                'user_id' => $user_id,
                'code_hash' => self::hash( self::normalize( $code ) ),
                'status' => self::STATUS_PENDING,
                'created_by' => $created_by,
                'created_at' => $now,
                'expires_at' => $expires_at,
            ], [ '%d', '%s', '%s', '%d', '%d', '%d' ] );
            if ( $inserted ) {
                return [
                    'id' => (int) $wpdb->insert_id,
                    'code' => $code,
                    'expires_at' => $expires_at,
                ];
            }
        }
        return new WP_Error( 'code_not_created', 'Could not create an activation code.', [ 'status' => 500 ] );
    }

    /**
     * Cancels the user's pending code, if any. Returns the number of codes cancelled.
     */
    public static function cancel_pending( int $user_id, int $cancelled_by ): int {
        global $wpdb;
        $table = DT_Signal_Bot_Schema::codes_table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $updated = $wpdb->query( $wpdb->prepare( "UPDATE $table SET status = %s, resolved_at = %d, resolved_by = %d WHERE user_id = %d AND status = %s",
            self::STATUS_CANCELLED, time(), $cancelled_by, $user_id, self::STATUS_PENDING
        ) );
        return (int) $updated;
    }

    /**
     * The user's pending, unexpired code (without the code itself), or null.
     */
    public static function get_pending( int $user_id ): ?array {
        global $wpdb;
        $table = DT_Signal_Bot_Schema::codes_table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT id, user_id, created_by, created_at, expires_at FROM $table WHERE user_id = %d AND status = %s AND expires_at > %d ORDER BY id DESC LIMIT 1",
            $user_id, self::STATUS_PENDING, time()
        ), ARRAY_A );
        return $row ? array_map( 'intval', $row ) : null;
    }

    /**
     * Finds a pending, unexpired code by its normalized value.
     */
    public static function find_usable( string $normalized ): ?array {
        global $wpdb;
        $table = DT_Signal_Bot_Schema::codes_table();
        $hash = self::hash( $normalized );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT id, user_id, code_hash, created_by, expires_at FROM $table WHERE code_hash = %s AND status = %s AND expires_at > %d LIMIT 1",
            $hash, self::STATUS_PENDING, time()
        ), ARRAY_A );
        if ( !$row || !hash_equals( $row['code_hash'], $hash ) ) {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'user_id' => (int) $row['user_id'],
            'created_by' => (int) $row['created_by'],
            'expires_at' => (int) $row['expires_at'],
        ];
    }

    /**
     * Marks a code used. Only one caller can win, so a code can't be used twice in a race.
     */
    public static function consume( int $code_id ): bool {
        global $wpdb;
        $table = DT_Signal_Bot_Schema::codes_table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $updated = $wpdb->query( $wpdb->prepare( "UPDATE $table SET status = %s, resolved_at = %d WHERE id = %d AND status = %s AND expires_at > %d",
            self::STATUS_USED, time(), $code_id, self::STATUS_PENDING, time()
        ) );
        return 1 === (int) $updated;
    }

    /**
     * Marks expired codes and deletes finished codes older than the retention period.
     */
    public static function housekeeping(): void {
        global $wpdb;
        $table = DT_Signal_Bot_Schema::codes_table();
        $now = time();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query( $wpdb->prepare( "UPDATE $table SET status = %s, resolved_at = expires_at WHERE status = %s AND expires_at <= %d",
            self::STATUS_EXPIRED, self::STATUS_PENDING, $now
        ) );
        $wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE status <> %s AND resolved_at < %d",
            self::STATUS_PENDING, $now - DT_Signal_Bot_Settings::LINK_EVENT_RETENTION_DAYS * DAY_IN_SECONDS
        ) );
        // phpcs:enable
    }
}
