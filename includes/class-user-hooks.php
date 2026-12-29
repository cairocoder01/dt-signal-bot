<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * Unlinks users who are deleted, removed from the site or lose their DT access.
 */
class DT_Signal_Bot_User_Hooks {

    private static $_instance = null;
    public static function instance() {
        if ( is_null( self::$_instance ) ) {
            self::$_instance = new self();
        }
        return self::$_instance;
    }

    public function __construct() {
        add_action( 'delete_user', [ $this, 'delete_user' ], 10, 1 );
        add_action( 'wpmu_delete_user', [ $this, 'wpmu_delete_user' ], 5, 1 );
        add_action( 'remove_user_from_blog', [ $this, 'remove_user_from_blog' ], 10, 2 );
        add_action( 'set_user_role', [ $this, 'roles_changed' ], 20, 1 );
        add_action( 'remove_user_role', [ $this, 'roles_changed' ], 20, 1 );
    }

    public function delete_user( $user_id ) {
        DT_Signal_Bot_Links::unlink( (int) $user_id, get_current_user_id(), DT_Signal_Bot_Link_Events::REASON_USER_DELETED );
    }

    /**
     * Network deletion removes the user from each site before deleting them; unlink everywhere
     * first so the events say "deleted", not "removed".
     */
    public function wpmu_delete_user( $user_id ) {
        foreach ( array_keys( get_blogs_of_user( (int) $user_id ) ) as $blog_id ) {
            switch_to_blog( (int) $blog_id );
            DT_Signal_Bot_Links::unlink( (int) $user_id, get_current_user_id(), DT_Signal_Bot_Link_Events::REASON_USER_DELETED );
            restore_current_blog();
        }
    }

    public function remove_user_from_blog( $user_id, $blog_id = 0 ) {
        $switched = false;
        if ( $blog_id && (int) $blog_id !== get_current_blog_id() ) {
            switch_to_blog( (int) $blog_id );
            $switched = true;
        }
        DT_Signal_Bot_Links::unlink( (int) $user_id, get_current_user_id(), DT_Signal_Bot_Link_Events::REASON_USER_REMOVED );
        if ( $switched ) {
            restore_current_blog();
        }
    }

    public function roles_changed( $user_id ) {
        $user_id = (int) $user_id;
        if ( !DT_Signal_Bot_Links::get_aci( $user_id ) && !DT_Signal_Bot_Codes::get_pending( $user_id ) ) {
            return;
        }
        // Roles are re-read from the database so the check sees the change that just happened.
        clean_user_cache( $user_id );
        if ( !DT_Signal_Bot_Links::is_user_enabled( $user_id ) ) {
            DT_Signal_Bot_Links::unlink( $user_id, get_current_user_id(), DT_Signal_Bot_Link_Events::REASON_ACCESS_LOST );
        }
    }
}
