<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * Adds the `signal_bot` site link connection type.
 *
 * The type grants no post capabilities. A request authenticated with a `signal_bot` site link can
 * reach only this plugin's bot endpoints, which check the connection type themselves.
 */
class DT_Signal_Bot_Site_Link {

    private static $_instance = null;
    public static function instance() {
        if ( is_null( self::$_instance ) ) {
            self::$_instance = new self();
        }
        return self::$_instance;
    }

    public function __construct() {
        add_filter( 'site_link_type', [ $this, 'site_link_type' ], 10, 1 );
        add_filter( 'site_link_type_capabilities', [ $this, 'site_link_capabilities' ], 10, 1 );
    }

    public function site_link_type( $type ) {
        $type[ DT_Signal_Bot_Settings::CONNECTION_TYPE ] = __( 'Signal Bot', 'dt-signal-bot' );
        return $type;
    }

    /**
     * Deliberately adds nothing: the bot works through its own endpoints and, for anything else,
     * through a linked user's session token with that user's own permissions.
     */
    public function site_link_capabilities( $args ) {
        return $args;
    }

    /**
     * The `signal_bot` site link the current request was authenticated with, or null.
     *
     * The theme validates the Bearer transfer token in `rest_authentication_errors` (only for
     * requests with no logged-in user) and records the matching site link in
     * $wp_session['logged_in_as_site_link']. A request with a user, such as one carrying a
     * session token, never counts as a site link request.
     *
     * @return array{post_id:int, label:string}|null
     */
    public static function current(): ?array {
        global $wp_session;
        if ( is_user_logged_in() ) {
            return null;
        }
        $link = is_array( $wp_session ) ? ( $wp_session['logged_in_as_site_link'] ?? null ) : null;
        if ( !is_array( $link ) || empty( $link['post_id'] ) ) {
            return null;
        }
        $post_id = (int) $link['post_id'];
        if ( get_post_meta( $post_id, 'type', true ) !== DT_Signal_Bot_Settings::CONNECTION_TYPE ) {
            return null;
        }
        return [
            'post_id' => $post_id,
            'label' => (string) ( $link['label'] ?? '' ),
        ];
    }
}
