<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * Accepts a session token in the X-DT-Signal-Session header on REST requests and makes the request
 * run as that user, so DT's normal permission checks apply to the user, not to the site link.
 *
 * A separate header (not Authorization) keeps it apart from the site link Bearer check in the
 * theme's restrict-rest-api.php. A request that already has a user (a login cookie) keeps it.
 *
 * A request with the header can only reach the routes in is_route_allowed(). Otherwise a leaked
 * token could set the user's password (POST /wp/v2/users/me, /dt/v1/users/change_password) and
 * turn 15 minutes of access into a login that survives unlinking and revoking sessions.
 *
 * Nothing determine_current_user() uses may call wp_get_current_user() or current_user_can(), directly or through the
 * activity log: they would re-enter `determine_current_user`.
 */
class DT_Signal_Bot_Session_Auth {

    public static function register(): void {
        add_filter( 'determine_current_user', [ __CLASS__, 'determine_current_user' ], 30 );
        // Not rest_pre_dispatch: that one is skipped for the requests inside a /batch/v1 call.
        add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'restrict_routes' ], 5, 3 );
    }

    /**
     * Refuses session token requests to any route the bot has no need for.
     *
     * @param WP_REST_Response|WP_Error|mixed $response
     * @param array $handler
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error|mixed
     */
    public static function restrict_routes( $response, $handler, $request ) {
        if ( is_wp_error( $response ) || self::header_token() === null ) {
            return $response;
        }
        if ( self::is_route_allowed( $request->get_method(), $request->get_route() ) ) {
            return $response;
        }
        return new WP_Error( 'signal_session_route_not_allowed', 'This route is not available with a Signal session.', [ 'status' => 403 ] );
    }

    /**
     * An allowlist, so account and credential routes added by WordPress, the theme or another
     * plugin are refused by default. Add routes with the `dt_signal_bot_session_routes` filter.
     */
    public static function is_route_allowed( string $method, string $route ): bool {
        // Route pattern (matched against the whole route) => allowed methods.
        $allowed = apply_filters( 'dt_signal_bot_session_routes', [
            '/dt/v1/user/my' => [ 'GET', 'HEAD' ],
            '/wp/v2/users/me' => [ 'GET', 'HEAD' ],
            '/dt-posts/v2/.+' => [ 'GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE' ],
        ] );
        foreach ( (array) $allowed as $pattern => $methods ) {
            if ( in_array( strtoupper( $method ), (array) $methods, true ) && preg_match( '@^' . $pattern . '$@D', untrailingslashit( $route ) ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param int|false $user_id
     * @return int|false
     */
    public static function determine_current_user( $user_id ) {
        if ( !empty( $user_id ) ) {
            return $user_id;
        }
        $token = self::header_token();
        if ( $token === null || !self::is_rest_request() ) {
            return $user_id;
        }
        if ( !DT_Signal_Bot_Settings::is_enabled() ) {
            return $user_id;
        }
        $verified = DT_Signal_Bot_Session_Tokens::verify( $token );
        return $verified ? $verified : $user_id;
    }

    public static function header_token(): ?string {
        $key = 'HTTP_' . strtoupper( str_replace( '-', '_', DT_Signal_Bot_Settings::SESSION_HEADER ) );
        if ( empty( $_SERVER[ $key ] ) ) {
            return null;
        }
        // The token is base64url and dots only; anything else fails verification.
        $token = trim( sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) );
        return $token === '' ? null : $token;
    }

    /**
     * Works before the REST_REQUEST constant is defined, since the current user can be determined
     * early in the request.
     *
     * The URL only counts when WordPress's front controller is handling it: `?rest_route=` on
     * admin-ajax.php or wp-comments-post.php isn't a REST request, and restrict_routes() would
     * never see it.
     */
    public static function is_rest_request(): bool {
        $is_rest = false;
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
            $is_rest = true;
        } elseif ( !self::is_front_controller() ) {
            $is_rest = false;
        } elseif ( !empty( $_GET['rest_route'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $is_rest = true;
        } elseif ( isset( $_SERVER['REQUEST_URI'] ) && function_exists( 'rest_get_url_prefix' ) ) {
            $path = (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
            $rest_path = (string) wp_parse_url( site_url( rest_get_url_prefix() ), PHP_URL_PATH );
            $rest_path = untrailingslashit( $rest_path );
            $is_rest = $rest_path !== '' && ( $path === $rest_path || strpos( $path, $rest_path . '/' ) === 0 );
        }
        return (bool) apply_filters( 'dt_signal_bot_is_rest_request', $is_rest );
    }

    private static function is_front_controller(): bool {
        $script = isset( $_SERVER['SCRIPT_NAME'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) : '';
        return !is_admin() && basename( $script ) === 'index.php';
    }
}
