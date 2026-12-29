<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * Endpoints for the DT screens (logged-in users, cookie + nonce):
 *
 * GET    /dt-signal-bot/v1/users/<id>        link status
 * POST   /dt-signal-bot/v1/users/<id>/code   create an activation code (shown once)
 * DELETE /dt-signal-bot/v1/users/<id>/code   cancel the pending code
 * DELETE /dt-signal-bot/v1/users/<id>/link   unlink
 *
 * Allowed for the user themselves, or for `manage_signal_bot` holders (see
 * DT_Signal_Bot_Permissions::can_manage_user). Session tokens can't reach these: a request made by
 * the bot as a user must not be able to mint codes or relink accounts.
 */
class DT_Signal_Bot_Manage_Endpoints {

    const NAMESPACE = 'dt-signal-bot/v1';

    private static $_instance = null;
    public static function instance() {
        if ( is_null( self::$_instance ) ) {
            self::$_instance = new self();
        }
        return self::$_instance;
    }

    public function __construct() {
        add_action( 'rest_api_init', [ $this, 'add_api_routes' ] );
    }

    public function add_api_routes() {
        $args = [
            'user_id' => [
                'type' => 'integer',
                'required' => true,
            ],
        ];
        $permission = [ $this, 'permission_check' ];

        register_rest_route( self::NAMESPACE, '/users/(?P<user_id>\d+)', [
            'methods' => 'GET',
            'callback' => [ $this, 'get_status' ],
            'permission_callback' => $permission,
            'args' => $args,
        ] );
        register_rest_route( self::NAMESPACE, '/users/(?P<user_id>\d+)/code', [
            [
                'methods' => 'POST',
                'callback' => [ $this, 'create_code' ],
                'permission_callback' => $permission,
                'args' => $args,
            ],
            [
                'methods' => 'DELETE',
                'callback' => [ $this, 'cancel_code' ],
                'permission_callback' => $permission,
                'args' => $args,
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/users/(?P<user_id>\d+)/link', [
            'methods' => 'DELETE',
            'callback' => [ $this, 'unlink' ],
            'permission_callback' => $permission,
            'args' => $args,
        ] );
    }

    public function permission_check( WP_REST_Request $request ) {
        if ( DT_Signal_Bot_Session_Auth::header_token() !== null ) {
            return new WP_Error( 'rest_forbidden', 'Not available with a Signal session.', [ 'status' => 403 ] );
        }
        if ( !DT_Signal_Bot_Permissions::can_manage_user( (int) $request->get_param( 'user_id' ) ) ) {
            return new WP_Error( 'rest_forbidden', 'You are not allowed to manage this user\'s Signal link.', [ 'status' => 403 ] );
        }
        return true;
    }

    private function status( int $user_id ): array {
        $status = DT_Signal_Bot_Links::status( $user_id );
        $status['feature_enabled'] = DT_Signal_Bot_Settings::is_enabled();
        return $status;
    }

    public function get_status( WP_REST_Request $request ) {
        return $this->status( (int) $request->get_param( 'user_id' ) );
    }

    public function create_code( WP_REST_Request $request ) {
        if ( !DT_Signal_Bot_Settings::is_enabled() ) {
            return new WP_Error( DT_Signal_Bot_Links::ERROR_DISABLED, 'The Signal bot is turned off on this site.', [ 'status' => 503 ] );
        }
        $user_id = (int) $request->get_param( 'user_id' );
        if ( !DT_Signal_Bot_Links::is_user_enabled( $user_id ) ) {
            return new WP_Error( 'user_not_enabled', 'This user does not have access to Disciple.Tools on this site.', [ 'status' => 400 ] );
        }
        $actor = get_current_user_id();
        $result = DT_Signal_Bot_Codes::create( $user_id, $actor );
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        DT_Signal_Bot_Audit::log( 'code_created', $user_id, 'Created by user ' . $actor . ', expires ' . gmdate( 'c', $result['expires_at'] ) );

        $response = new WP_REST_Response( [
            'code' => $result['code'],
            'expires_at' => $result['expires_at'],
            'status' => $this->status( $user_id ),
        ] );
        $response->header( 'Cache-Control', 'no-store' );
        return $response;
    }

    public function cancel_code( WP_REST_Request $request ) {
        $user_id = (int) $request->get_param( 'user_id' );
        $actor = get_current_user_id();
        $cancelled = DT_Signal_Bot_Codes::cancel_pending( $user_id, $actor );
        if ( $cancelled ) {
            DT_Signal_Bot_Audit::log( 'code_cancelled', $user_id, 'Cancelled by user ' . $actor );
        }
        return [
            'cancelled' => $cancelled > 0,
            'status' => $this->status( $user_id ),
        ];
    }

    public function unlink( WP_REST_Request $request ) {
        $user_id = (int) $request->get_param( 'user_id' );
        $actor = get_current_user_id();
        $reason = $actor === $user_id ? DT_Signal_Bot_Link_Events::REASON_SELF : DT_Signal_Bot_Link_Events::REASON_MANUAL;
        $unlinked = DT_Signal_Bot_Links::unlink( $user_id, $actor, $reason );
        return [
            'unlinked' => $unlinked,
            'status' => $this->status( $user_id ),
        ];
    }
}
