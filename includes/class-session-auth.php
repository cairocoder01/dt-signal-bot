<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * Accepts a session token in the X-DT-Signal-Session header on REST requests and makes the request
 * run as that user, so DT's normal permission checks apply to the user, not to the site link.
 *
 * A separate header (not Authorization) keeps it apart from the site link Bearer check in the
 * theme's restrict-rest-api.php. A request that already has a user (a login cookie) keeps it.
 *
 * Nothing here may call wp_get_current_user() or current_user_can(), directly or through the
 * activity log: they would re-enter `determine_current_user`.
 */
class DT_Signal_Bot_Session_Auth {

    public static function register(): void {
        add_filter( 'determine_current_user', [ __CLASS__, 'determine_current_user' ], 30 );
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
     */
    public static function is_rest_request(): bool {
        $is_rest = false;
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
            $is_rest = true;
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
}
