<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * Endpoints the bot calls, authenticated with a `signal_bot` site link (Authorization: Bearer
 * <transfer token>). A logged-in user, or a site link of any other type, gets a 403.
 *
 * POST /dt-signal-bot/v1/activate     {aci, code}     → {user_id, display_name, previous_aci}
 * POST /dt-signal-bot/v1/lookup       {aci}           → {user_id, display_name} | 404
 * POST /dt-signal-bot/v1/session      {user_id, aci}  → {token, expires_at, user_id}
 * GET  /dt-signal-bot/v1/link-events  ?since=<id>     → {events: [...], cursor}
 * GET  /dt-signal-bot/v1/status                       → {enabled, site_name, session_header, session_ttl}
 */
class DT_Signal_Bot_Bot_Endpoints {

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
        $permission = [ $this, 'permission_check' ];

        register_rest_route( self::NAMESPACE, '/activate', [
            'methods' => 'POST',
            'callback' => [ $this, 'activate' ],
            'permission_callback' => $permission,
            'args' => [
                'aci' => [ 'type' => 'string', 'required' => true ],
                'code' => [ 'type' => 'string', 'required' => true ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/lookup', [
            'methods' => 'POST',
            'callback' => [ $this, 'lookup' ],
            'permission_callback' => $permission,
            'args' => [
                'aci' => [ 'type' => 'string', 'required' => true ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/session', [
            'methods' => 'POST',
            'callback' => [ $this, 'session' ],
            'permission_callback' => $permission,
            'args' => [
                'user_id' => [ 'type' => 'integer', 'required' => true ],
                'aci' => [ 'type' => 'string', 'required' => true ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/link-events', [
            'methods' => 'GET',
            'callback' => [ $this, 'link_events' ],
            'permission_callback' => $permission,
            'args' => [
                'since' => [ 'type' => 'integer', 'required' => false ],
                'limit' => [ 'type' => 'integer', 'required' => false, 'default' => 100 ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/status', [
            'methods' => 'GET',
            'callback' => [ $this, 'status' ],
            'permission_callback' => $permission,
        ] );
    }

    /**
     * Only a `signal_bot` site link. The feature switch is checked in each callback instead, so
     * the bot can tell "turned off" (503) from "wrong credentials" (403).
     */
    public function permission_check() {
        if ( DT_Signal_Bot_Site_Link::current() ) {
            return true;
        }
        return new WP_Error( 'rest_forbidden', 'This endpoint needs a Signal Bot site link.', [ 'status' => 403 ] );
    }

    private function site_link_id(): int {
        $link = DT_Signal_Bot_Site_Link::current();
        return $link ? $link['post_id'] : 0;
    }

    private function disabled_error(): WP_Error {
        return new WP_Error( DT_Signal_Bot_Links::ERROR_DISABLED, 'The Signal bot is turned off on this site.', [ 'status' => 503 ] );
    }

    public function activate( WP_REST_Request $request ) {
        return DT_Signal_Bot_Links::activate( $request->get_param( 'aci' ), $request->get_param( 'code' ), $this->site_link_id() );
    }

    public function lookup( WP_REST_Request $request ) {
        if ( !DT_Signal_Bot_Settings::is_enabled() ) {
            return $this->disabled_error();
        }
        $site_link_id = $this->site_link_id();
        $limits = DT_Signal_Bot_Settings::rate_limits();
        if ( !DT_Signal_Bot_Throttle::hit( 'lookup_link:' . $site_link_id, $limits['lookup_link'] ) ) {
            return new WP_Error( DT_Signal_Bot_Links::ERROR_RATE_LIMITED, 'Too many requests. Try again later.', [ 'status' => 429 ] );
        }
        $aci = DT_Signal_Bot_Aci::normalize( $request->get_param( 'aci' ) );
        if ( !$aci ) {
            return new WP_Error( DT_Signal_Bot_Links::ERROR_INVALID_REQUEST, 'A valid ACI is required.', [ 'status' => 400 ] );
        }
        $user_id = DT_Signal_Bot_Links::find_user_by_aci( $aci );
        $link = $user_id ? DT_Signal_Bot_Links::get_active_link( $user_id ) : null;
        if ( !$link ) {
            DT_Signal_Bot_Audit::log( 'lookup', 0, 'Not linked: ACI ' . DT_Signal_Bot_Aci::short( $aci ), $site_link_id );
            return new WP_Error( 'not_linked', 'This Signal account is not linked.', [ 'status' => 404 ] );
        }
        DT_Signal_Bot_Audit::log( 'lookup', $link['user_id'], 'ACI ' . DT_Signal_Bot_Aci::short( $aci ), $site_link_id );
        return [
            'user_id' => $link['user_id'],
            'display_name' => $link['display_name'],
        ];
    }

    public function session( WP_REST_Request $request ) {
        if ( !DT_Signal_Bot_Settings::is_enabled() ) {
            return $this->disabled_error();
        }
        $site_link_id = $this->site_link_id();
        $limits = DT_Signal_Bot_Settings::rate_limits();
        if ( !DT_Signal_Bot_Throttle::hit( 'session_link:' . $site_link_id, $limits['session_link'] ) ) {
            DT_Signal_Bot_Audit::log( 'session_refused', (int) $request->get_param( 'user_id' ), 'Rate limited', $site_link_id );
            return new WP_Error( DT_Signal_Bot_Links::ERROR_RATE_LIMITED, 'Too many requests. Try again later.', [ 'status' => 429 ] );
        }
        $user_id = (int) $request->get_param( 'user_id' );
        $aci = DT_Signal_Bot_Aci::normalize( $request->get_param( 'aci' ) );
        $link = $user_id ? DT_Signal_Bot_Links::get_active_link( $user_id ) : null;
        if ( !$link || !$aci || !hash_equals( $link['aci'], $aci ) ) {
            DT_Signal_Bot_Audit::log( 'session_refused', $user_id, 'No active link for this user and ACI', $site_link_id );
            return new WP_Error( 'not_linked', 'This user has no active Signal link.', [ 'status' => 404 ] );
        }
        $session = DT_Signal_Bot_Session_Tokens::issue( $user_id, $link['link_id'] );
        DT_Signal_Bot_Audit::log( 'session_issued', $user_id, 'Token ' . $session['token_id'] . ', expires ' . gmdate( 'c', $session['expires_at'] ), $site_link_id );
        return [
            'token' => $session['token'],
            'expires_at' => $session['expires_at'],
            'user_id' => $user_id,
        ];
    }

    /**
     * Without `since`, returns no events and the current cursor, so a bot starting fresh doesn't
     * replay old history.
     */
    public function link_events( WP_REST_Request $request ) {
        if ( !DT_Signal_Bot_Settings::is_enabled() ) {
            return $this->disabled_error();
        }
        $since = $request->get_param( 'since' );
        if ( $since === null ) {
            return [ 'events' => [], 'cursor' => DT_Signal_Bot_Link_Events::latest_id() ];
        }
        $events = DT_Signal_Bot_Link_Events::since( (int) $since, (int) $request->get_param( 'limit' ) );
        $cursor = empty( $events ) ? max( (int) $since, 0 ) : end( $events )['id'];
        return [ 'events' => $events, 'cursor' => $cursor ];
    }

    public function status( WP_REST_Request $request ) {
        return [
            'enabled' => DT_Signal_Bot_Settings::is_enabled(),
            'site_name' => get_bloginfo( 'name' ),
            'session_header' => DT_Signal_Bot_Settings::SESSION_HEADER,
            'session_ttl' => DT_Signal_Bot_Settings::session_ttl_seconds(),
        ];
    }
}
