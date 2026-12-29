<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * The `manage_signal_bot` capability and the rules for who may link whom.
 */
class DT_Signal_Bot_Permissions {

    private static $_instance = null;
    public static function instance() {
        if ( is_null( self::$_instance ) ) {
            self::$_instance = new self();
        }
        return self::$_instance;
    }

    public function __construct() {
        add_filter( 'dt_set_roles_and_permissions', [ $this, 'dt_set_roles_and_permissions' ], 20, 1 );
        add_filter( 'dt_capabilities', [ $this, 'dt_capabilities' ], 20, 1 );
    }

    /**
     * Administrators get the capability by default. Other roles (including user managers and
     * dispatchers) only if an admin grants it on the roles screen.
     */
    public function dt_set_roles_and_permissions( $expected_roles ) {
        if ( isset( $expected_roles['administrator'] ) ) {
            $expected_roles['administrator']['permissions'][ DT_Signal_Bot_Settings::CAPABILITY ] = true;
        }
        return $expected_roles;
    }

    public function dt_capabilities( $capabilities ) {
        $capabilities[ DT_Signal_Bot_Settings::CAPABILITY ] = [
            'source' => __( 'Signal Bot', 'dt-signal-bot' ),
            'label' => __( 'Manage Signal Bot links', 'dt-signal-bot' ),
            'description' => __( 'Create Signal activation codes for other users and unlink their Signal accounts. Anyone with this can link their own Signal account to another user and act as them: grant it only to people already trusted with those users\' data.', 'dt-signal-bot' ),
        ];
        return $capabilities;
    }

    /**
     * Whether the current user may manage the given user's Signal link.
     *
     * - Anyone with DT access may manage their own link.
     * - `manage_signal_bot` holders may manage other users on this site, except that only users
     *   who can `manage_options` may manage users who can.
     */
    public static function can_manage_user( int $target_user_id ): bool {
        $current = get_current_user_id();
        if ( !$current || !$target_user_id ) {
            return false;
        }
        if ( $current === $target_user_id ) {
            return current_user_can( 'access_disciple_tools' );
        }
        if ( !current_user_can( DT_Signal_Bot_Settings::CAPABILITY ) ) {
            return false;
        }
        $target = get_userdata( $target_user_id );
        if ( !$target ) {
            return false;
        }
        if ( is_multisite() && !is_user_member_of_blog( $target_user_id, get_current_blog_id() ) ) {
            return false;
        }
        if ( user_can( $target, 'manage_options' ) && !current_user_can( 'manage_options' ) ) {
            return false;
        }
        return true;
    }
}
