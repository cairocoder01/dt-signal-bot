<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * Short-lived, HMAC-signed session tokens that let the bot call the DT API as one linked user.
 *
 * Format: `v1.<base64url(payload)>.<base64url(hmac-sha256)>` where the payload is JSON:
 *   u: user id, b: blog id, l: link id, e: expiry (unix), j: token id.
 *
 * The link id changes on every activation and is deleted on unlink, so a token stops working the
 * moment its link is removed or replaced, before it expires. The signing key combines a random
 * secret kept in the options table with a salt from wp-config.php; deleting the option
 * (rotate_secret) invalidates every outstanding token.
 */
class DT_Signal_Bot_Session_Tokens {

    const PREFIX = 'v1';

    /**
     * @return array{token:string, expires_at:int, token_id:string}
     */
    public static function issue( int $user_id, string $link_id ): array {
        $expires_at = time() + DT_Signal_Bot_Settings::session_ttl_seconds();
        $token_id = wp_generate_password( 16, false );
        $payload = wp_json_encode( [
            'u' => $user_id,
            'b' => get_current_blog_id(),
            'l' => $link_id,
            'e' => $expires_at,
            'j' => $token_id,
        ] );
        $body = self::PREFIX . '.' . self::b64url_encode( $payload );
        $token = $body . '.' . self::b64url_encode( self::sign( $body ) );
        return [
            'token' => $token,
            'expires_at' => $expires_at,
            'token_id' => $token_id,
        ];
    }

    /**
     * Checks signature, expiry and site, then that the link is still the one the token was
     * issued for and the user is still enabled.
     *
     * @return int|null The user id, or null if the token isn't valid.
     */
    public static function verify( $token ): ?int {
        if ( !is_string( $token ) || strlen( $token ) > 1024 ) {
            return null;
        }
        $parts = explode( '.', $token );
        if ( count( $parts ) !== 3 || $parts[0] !== self::PREFIX ) {
            return null;
        }
        $signature = self::b64url_decode( $parts[2] );
        if ( $signature === null || !hash_equals( self::sign( $parts[0] . '.' . $parts[1] ), $signature ) ) {
            return null;
        }
        $json = self::b64url_decode( $parts[1] );
        $payload = $json === null ? null : json_decode( $json, true );
        if ( !is_array( $payload ) || !isset( $payload['u'], $payload['b'], $payload['l'], $payload['e'] ) ) {
            return null;
        }
        if ( (int) $payload['e'] <= time() ) {
            return null;
        }
        if ( (int) $payload['b'] !== get_current_blog_id() ) {
            return null;
        }
        $user_id = (int) $payload['u'];
        $link_id = DT_Signal_Bot_Links::get_link_id( $user_id );
        if ( !$link_id || !hash_equals( $link_id, (string) $payload['l'] ) ) {
            return null;
        }
        if ( !DT_Signal_Bot_Links::is_user_enabled( $user_id ) ) {
            return null;
        }
        return $user_id;
    }

    public static function rotate_secret(): void {
        delete_option( DT_Signal_Bot_Settings::OPTION_SESSION_SECRET );
    }

    private static function sign( string $body ): string {
        return hash_hmac( 'sha256', $body, self::secret() . '|' . wp_salt( 'auth' ), true );
    }

    private static function secret(): string {
        $secret = get_option( DT_Signal_Bot_Settings::OPTION_SESSION_SECRET );
        if ( !is_string( $secret ) || strlen( $secret ) < 32 ) {
            $secret = bin2hex( random_bytes( 32 ) );
            update_option( DT_Signal_Bot_Settings::OPTION_SESSION_SECRET, $secret, false );
        }
        return $secret;
    }

    private static function b64url_encode( string $data ): string {
        return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
    }

    private static function b64url_decode( string $data ): ?string {
        if ( !preg_match( '/^[A-Za-z0-9\-_]*$/', $data ) ) {
            return null;
        }
        $decoded = base64_decode( strtr( $data, '-_', '+/' ), true );
        return $decoded === false ? null : $decoded;
    }
}
