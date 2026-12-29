<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * Links between DT users and Signal ACIs.
 *
 * The ACI lives in blog-specific user meta that nothing else in DT reads or exposes: it never goes
 * into a contact field or anywhere a user manager can edit it.
 */
class DT_Signal_Bot_Links {

    const ERROR_DISABLED = 'signal_bot_disabled';
    const ERROR_INVALID_REQUEST = 'invalid_request';
    const ERROR_RATE_LIMITED = 'rate_limited';
    const ERROR_ACTIVATION_FAILED = 'activation_failed';
    const ERROR_ACI_ALREADY_LINKED = 'aci_already_linked';

    public static function get_aci( int $user_id ): ?string {
        $aci = get_user_meta( $user_id, DT_Signal_Bot_Settings::user_meta_key( 'aci' ), true );
        return is_string( $aci ) && $aci !== '' ? $aci : null;
    }

    public static function get_link_id( int $user_id ): ?string {
        $link_id = get_user_meta( $user_id, DT_Signal_Bot_Settings::user_meta_key( 'link_id' ), true );
        return is_string( $link_id ) && $link_id !== '' ? $link_id : null;
    }

    public static function find_user_by_aci( string $aci ): ?int {
        global $wpdb;
        $user_id = $wpdb->get_var( $wpdb->prepare(
            "SELECT user_id FROM $wpdb->usermeta WHERE meta_key = %s AND meta_value = %s ORDER BY umeta_id ASC LIMIT 1",
            DT_Signal_Bot_Settings::user_meta_key( 'aci' ),
            $aci
        ) );
        return $user_id ? (int) $user_id : null;
    }

    /**
     * Whether the user may use DT on this site at all: they exist, belong to this site and still
     * have a DT role. Reads the role capabilities directly rather than through current_user_can,
     * because this also runs inside `determine_current_user`, where cap filters that ask for the
     * current user would recurse.
     */
    public static function is_user_enabled( int $user_id ): bool {
        $user = get_userdata( $user_id );
        if ( !$user || !$user->exists() ) {
            return false;
        }
        if ( is_multisite() && !is_user_member_of_blog( $user_id, get_current_blog_id() ) ) {
            return false;
        }
        if ( !empty( $user->spam ) || !empty( $user->deleted ) ) {
            return false;
        }
        $enabled = !empty( $user->allcaps['access_disciple_tools'] );
        return (bool) apply_filters( 'dt_signal_bot_is_user_enabled', $enabled, $user );
    }

    /**
     * The user's active link, if it's usable: linked, and the user is enabled.
     *
     * @return array{user_id:int, aci:string, link_id:string, display_name:string}|null
     */
    public static function get_active_link( int $user_id ): ?array {
        $aci = self::get_aci( $user_id );
        $link_id = self::get_link_id( $user_id );
        if ( !$aci || !$link_id || !self::is_user_enabled( $user_id ) ) {
            return null;
        }
        $user = get_userdata( $user_id );
        return [
            'user_id' => $user_id,
            'aci' => $aci,
            'link_id' => $link_id,
            'display_name' => $user->display_name,
        ];
    }

    /**
     * Link status for the management screens. Never includes the code itself.
     */
    public static function status( int $user_id ): array {
        $meta = function ( $name ) use ( $user_id ) {
            return get_user_meta( $user_id, DT_Signal_Bot_Settings::user_meta_key( $name ), true );
        };
        $user_ref = function ( $id ) {
            $id = (int) $id;
            if ( !$id ) {
                return null;
            }
            $user = get_userdata( $id );
            return [ 'id' => $id, 'name' => $user ? $user->display_name : '' ];
        };

        $aci = self::get_aci( $user_id );
        $pending = DT_Signal_Bot_Codes::get_pending( $user_id );

        if ( $aci ) {
            $status = 'active';
        } elseif ( $pending ) {
            $status = 'pending';
        } elseif ( $meta( 'revoked_at' ) ) {
            $status = 'revoked';
        } else {
            $status = 'none';
        }

        return [
            'user_id' => $user_id,
            'status' => $status,
            'enabled' => self::is_user_enabled( $user_id ),
            'linked_at' => $aci ? (int) $meta( 'linked_at' ) : null,
            'linked_by' => $aci ? $user_ref( $meta( 'linked_by' ) ) : null,
            'revoked_at' => !$aci && $meta( 'revoked_at' ) ? (int) $meta( 'revoked_at' ) : null,
            'revoked_by' => !$aci && $meta( 'revoked_at' ) ? $user_ref( $meta( 'revoked_by' ) ) : null,
            'pending_code' => $pending ? [
                'created_at' => $pending['created_at'],
                'expires_at' => $pending['expires_at'],
                'created_by' => $user_ref( $pending['created_by'] ),
            ] : null,
        ];
    }

    /**
     * Links an ACI to the user an activation code was issued for.
     *
     * Every way a code can fail (wrong, expired, used, cancelled, user disabled) returns the same
     * error, so the response says nothing about which one it was.
     *
     * @return array{user_id:int, display_name:string, previous_aci:?string}|WP_Error
     */
    public static function activate( $raw_aci, $raw_code, int $site_link_id ) {
        if ( !DT_Signal_Bot_Settings::is_enabled() ) {
            return new WP_Error( self::ERROR_DISABLED, 'The Signal bot is turned off on this site.', [ 'status' => 503 ] );
        }

        $limits = DT_Signal_Bot_Settings::rate_limits();
        $link_bucket = 'activation_link:' . $site_link_id;

        $aci = DT_Signal_Bot_Aci::normalize( $raw_aci );
        if ( !$aci ) {
            return new WP_Error( self::ERROR_INVALID_REQUEST, 'A valid ACI is required.', [ 'status' => 400 ] );
        }
        $aci_bucket = 'activation_aci:' . $aci;

        if ( DT_Signal_Bot_Throttle::is_blocked( $aci_bucket ) || DT_Signal_Bot_Throttle::is_blocked( $link_bucket ) ) {
            DT_Signal_Bot_Audit::log( 'activation_refused', 0, 'Rate limited. ACI ' . DT_Signal_Bot_Aci::short( $aci ), $site_link_id );
            return new WP_Error( self::ERROR_RATE_LIMITED, 'Too many attempts. Try again later.', [ 'status' => 429 ] );
        }

        $fail = function ( string $why, int $user_id = 0 ) use ( $aci, $aci_bucket, $link_bucket, $limits, $site_link_id ) {
            DT_Signal_Bot_Throttle::record_failure( $aci_bucket, $limits['activation_aci'] );
            DT_Signal_Bot_Throttle::record_failure( $link_bucket, $limits['activation_link'] );
            DT_Signal_Bot_Audit::log( 'activation_failed', $user_id, $why . '. ACI ' . DT_Signal_Bot_Aci::short( $aci ), $site_link_id );
            return new WP_Error( self::ERROR_ACTIVATION_FAILED, 'That code did not work.', [ 'status' => 403 ] );
        };

        $code = DT_Signal_Bot_Codes::normalize( $raw_code );
        if ( !$code ) {
            return $fail( 'Malformed code' );
        }
        $row = DT_Signal_Bot_Codes::find_usable( $code );
        if ( !$row ) {
            return $fail( 'Unknown, expired, used or cancelled code' );
        }
        $user_id = $row['user_id'];
        if ( !self::is_user_enabled( $user_id ) ) {
            return $fail( 'User is not enabled', $user_id );
        }

        $existing_user = self::find_user_by_aci( $aci );
        if ( $existing_user && $existing_user !== $user_id ) {
            DT_Signal_Bot_Audit::log( 'activation_refused', $user_id, 'ACI ' . DT_Signal_Bot_Aci::short( $aci ) . ' is already linked to user ' . $existing_user, $site_link_id );
            return new WP_Error( self::ERROR_ACI_ALREADY_LINKED, 'This Signal account is already linked to another user on this site.', [ 'status' => 409 ] );
        }

        if ( !DT_Signal_Bot_Codes::consume( $row['id'] ) ) {
            return $fail( 'Code was used concurrently', $user_id );
        }

        $previous_aci = self::get_aci( $user_id );
        if ( $previous_aci === $aci ) {
            $previous_aci = null;
        }
        if ( $previous_aci ) {
            DT_Signal_Bot_Link_Events::record( DT_Signal_Bot_Link_Events::EVENT_UNLINKED, $user_id, $previous_aci, $row['created_by'], DT_Signal_Bot_Link_Events::REASON_REPLACED );
        }

        self::write_link( $user_id, $aci, $row['created_by'] );
        DT_Signal_Bot_Link_Events::record( DT_Signal_Bot_Link_Events::EVENT_LINKED, $user_id, $aci, $row['created_by'], DT_Signal_Bot_Link_Events::REASON_ACTIVATION );
        DT_Signal_Bot_Throttle::clear( $aci_bucket );

        $note = 'Linked ACI ' . DT_Signal_Bot_Aci::short( $aci );
        if ( $previous_aci ) {
            $note .= ', replacing ' . DT_Signal_Bot_Aci::short( $previous_aci );
        }
        DT_Signal_Bot_Audit::log( 'activation_succeeded', $user_id, $note, $site_link_id );

        $user = get_userdata( $user_id );
        return [
            'user_id' => $user_id,
            'display_name' => $user->display_name,
            'previous_aci' => $previous_aci,
        ];
    }

    private static function write_link( int $user_id, string $aci, int $linked_by ): void {
        $key = [ DT_Signal_Bot_Settings::class, 'user_meta_key' ];
        update_user_meta( $user_id, $key( 'aci' ), $aci );
        update_user_meta( $user_id, $key( 'link_id' ), wp_generate_password( 24, false ) );
        update_user_meta( $user_id, $key( 'linked_at' ), time() );
        update_user_meta( $user_id, $key( 'linked_by' ), $linked_by );
        delete_user_meta( $user_id, $key( 'revoked_at' ) );
        delete_user_meta( $user_id, $key( 'revoked_by' ) );
    }

    /**
     * Removes a user's link. Session tokens issued for it stop working immediately, because they
     * carry the link id this deletes.
     *
     * @param int $user_id
     * @param int $actor_id Who unlinked (0 for the system).
     * @param string $reason One of the DT_Signal_Bot_Link_Events::REASON_* constants.
     * @return bool Whether there was a link to remove.
     */
    public static function unlink( int $user_id, int $actor_id, string $reason ): bool {
        $aci = self::get_aci( $user_id );
        if ( in_array( $reason, [ DT_Signal_Bot_Link_Events::REASON_USER_REMOVED, DT_Signal_Bot_Link_Events::REASON_USER_DELETED, DT_Signal_Bot_Link_Events::REASON_ACCESS_LOST ], true ) ) {
            DT_Signal_Bot_Codes::cancel_pending( $user_id, $actor_id );
        }
        if ( !$aci ) {
            return false;
        }

        $key = [ DT_Signal_Bot_Settings::class, 'user_meta_key' ];
        delete_user_meta( $user_id, $key( 'aci' ) );
        delete_user_meta( $user_id, $key( 'link_id' ) );
        delete_user_meta( $user_id, $key( 'linked_at' ) );
        delete_user_meta( $user_id, $key( 'linked_by' ) );
        if ( $reason !== DT_Signal_Bot_Link_Events::REASON_USER_DELETED ) {
            update_user_meta( $user_id, $key( 'revoked_at' ), time() );
            update_user_meta( $user_id, $key( 'revoked_by' ), $actor_id );
        }

        DT_Signal_Bot_Link_Events::record( DT_Signal_Bot_Link_Events::EVENT_UNLINKED, $user_id, $aci, $actor_id, $reason );
        DT_Signal_Bot_Audit::log( 'unlinked', $user_id, 'Unlinked ACI ' . DT_Signal_Bot_Aci::short( $aci ) . ' (' . $reason . ') by user ' . $actor_id );
        return true;
    }

    /**
     * Users with a link on this site, for the admin screen.
     *
     * @return int[]
     */
    public static function linked_user_ids(): array {
        global $wpdb;
        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM $wpdb->usermeta WHERE meta_key = %s ORDER BY user_id ASC",
            DT_Signal_Bot_Settings::user_meta_key( 'aci' )
        ) );
        return array_map( 'intval', $ids );
    }
}
