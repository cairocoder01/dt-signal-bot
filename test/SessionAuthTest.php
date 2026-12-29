<?php

/**
 * Session tokens and the X-DT-Signal-Session header: the bot acting as a user, with that user's
 * own DT permissions.
 */
class SessionAuthTest extends TestCase {

    private $user_id;
    private $aci;

    public function setUp(): void {
        parent::setUp();
        add_filter( 'dt_signal_bot_is_rest_request', '__return_true' );
        $this->user_id = $this->create_dt_user( 'multiplier' );
        $this->aci = $this->random_aci();
        $this->link_user( $this->user_id, $this->aci );
    }

    private function token(): string {
        return DT_Signal_Bot_Session_Tokens::issue( $this->user_id, DT_Signal_Bot_Links::get_link_id( $this->user_id ) )['token'];
    }

    private function determine_with_header( ?string $token, $existing = false ) {
        if ( $token === null ) {
            unset( $_SERVER['HTTP_X_DT_SIGNAL_SESSION'] );
        } else {
            $_SERVER['HTTP_X_DT_SIGNAL_SESSION'] = $token;
        }
        return DT_Signal_Bot_Session_Auth::determine_current_user( $existing );
    }

    public function test_valid_token_authenticates_as_the_user() {
        $this->assertSame( $this->user_id, $this->determine_with_header( $this->token() ) );
    }

    public function test_filter_is_registered_on_determine_current_user() {
        $this->assertNotFalse( has_filter( 'determine_current_user', [ DT_Signal_Bot_Session_Auth::class, 'determine_current_user' ] ) );
        $_SERVER['HTTP_X_DT_SIGNAL_SESSION'] = $this->token();
        $this->assertSame( $this->user_id, apply_filters( 'determine_current_user', false ) );
    }

    public function test_existing_user_is_kept() {
        $this->assertSame( 99, $this->determine_with_header( $this->token(), 99 ) );
    }

    public function test_non_rest_requests_ignore_the_header() {
        remove_filter( 'dt_signal_bot_is_rest_request', '__return_true' );
        add_filter( 'dt_signal_bot_is_rest_request', '__return_false' );
        $this->assertFalse( $this->determine_with_header( $this->token() ) );
    }

    public function test_tampered_token_is_rejected() {
        $token = $this->token();
        list( $prefix, $payload, $signature ) = explode( '.', $token );
        $data = json_decode( base64_decode( strtr( $payload, '-_', '+/' ) ), true );
        $data['u'] = $this->create_dt_user( 'administrator' );
        $forged = $prefix . '.' . rtrim( strtr( base64_encode( wp_json_encode( $data ) ), '+/', '-_' ), '=' ) . '.' . $signature;

        $this->assertFalse( $this->determine_with_header( $forged ) );
        $this->assertFalse( $this->determine_with_header( $token . 'x' ) );
        $this->assertFalse( $this->determine_with_header( 'garbage' ) );
        $this->assertFalse( $this->determine_with_header( '' ) );
    }

    public function test_expired_token_is_rejected() {
        add_filter( 'dt_signal_bot_session_ttl', function () {
            return 60;
        } );
        $token = $this->token();
        $this->assertSame( $this->user_id, DT_Signal_Bot_Session_Tokens::verify( $token ) );
        // Re-sign a payload that expired a second ago, using the real signing path.
        $method = new ReflectionMethod( DT_Signal_Bot_Session_Tokens::class, 'sign' );
        $method->setAccessible( true );
        $payload = rtrim( strtr( base64_encode( wp_json_encode( [
            'u' => $this->user_id,
            'b' => get_current_blog_id(),
            'l' => DT_Signal_Bot_Links::get_link_id( $this->user_id ),
            'e' => time() - 1,
            'j' => 'x',
        ] ) ), '+/', '-_' ), '=' );
        $body = 'v1.' . $payload;
        $expired = $body . '.' . rtrim( strtr( base64_encode( $method->invoke( null, $body ) ), '+/', '-_' ), '=' );
        $this->assertNull( DT_Signal_Bot_Session_Tokens::verify( $expired ) );
    }

    public function test_unlinking_invalidates_outstanding_tokens_immediately() {
        $token = $this->token();
        DT_Signal_Bot_Links::unlink( $this->user_id, 0, DT_Signal_Bot_Link_Events::REASON_MANUAL );
        $this->assertNull( DT_Signal_Bot_Session_Tokens::verify( $token ) );
    }

    public function test_relinking_invalidates_tokens_for_the_old_link() {
        $token = $this->token();
        $this->link_user( $this->user_id, $this->random_aci() );
        $this->assertNull( DT_Signal_Bot_Session_Tokens::verify( $token ) );
    }

    public function test_rotating_the_secret_invalidates_tokens() {
        $token = $this->token();
        DT_Signal_Bot_Session_Tokens::rotate_secret();
        $this->assertNull( DT_Signal_Bot_Session_Tokens::verify( $token ) );
    }

    public function test_losing_dt_access_invalidates_tokens() {
        $token = $this->token();
        add_filter( 'dt_signal_bot_is_user_enabled', '__return_false' );
        $this->assertNull( DT_Signal_Bot_Session_Tokens::verify( $token ) );
    }

    public function test_turning_the_feature_off_stops_tokens() {
        $token = $this->token();
        DT_Signal_Bot_Settings::set_enabled( false );
        $this->assertFalse( $this->determine_with_header( $token ) );
    }

    public function test_rest_request_detection_from_the_url() {
        remove_filter( 'dt_signal_bot_is_rest_request', '__return_true' );
        $original = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $original_script = $_SERVER['SCRIPT_NAME'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $rest_path = wp_parse_url( site_url( rest_get_url_prefix() ), PHP_URL_PATH );
        $_SERVER['REQUEST_URI'] = $rest_path . '/dt/v1/user/my';
        $this->assertTrue( DT_Signal_Bot_Session_Auth::is_rest_request() );
        $_SERVER['REQUEST_URI'] = '/contacts/';
        $this->assertFalse( DT_Signal_Bot_Session_Auth::is_rest_request() );
        $_SERVER['REQUEST_URI'] = $rest_path . 'evil/';
        $this->assertFalse( DT_Signal_Bot_Session_Auth::is_rest_request() );

        // rest_route in the query string counts only on the front controller.
        $_SERVER['REQUEST_URI'] = '/?rest_route=/dt/v1/user/my';
        $_GET['rest_route'] = '/dt/v1/user/my';
        $this->assertTrue( DT_Signal_Bot_Session_Auth::is_rest_request() );
        foreach ( [ '/wp-admin/admin-ajax.php', '/wp-comments-post.php' ] as $script ) {
            $_SERVER['SCRIPT_NAME'] = $script;
            $this->assertFalse( DT_Signal_Bot_Session_Auth::is_rest_request(), $script );
            // A raw path such as /wp-json/../wp-admin/admin-ajax.php.
            $_SERVER['REQUEST_URI'] = $rest_path . '/..' . $script;
            $this->assertFalse( DT_Signal_Bot_Session_Auth::is_rest_request(), $script );
        }

        unset( $_GET['rest_route'] );
        $_SERVER['REQUEST_URI'] = $original;
        $_SERVER['SCRIPT_NAME'] = $original_script;
    }

    /**
     * The whoami check: as the session user, the DT API shows that user's contacts only.
     */
    public function test_session_user_sees_only_contacts_they_have_access_to() {
        $other = $this->create_dt_user( 'multiplier' );
        wp_set_current_user( $this->create_dt_user( 'administrator' ) );
        $mine = DT_Posts::create_post( 'contacts', [ 'name' => 'Mine', 'assigned_to' => 'user-' . $this->user_id ], true, false );
        $theirs = DT_Posts::create_post( 'contacts', [ 'name' => 'Theirs', 'assigned_to' => 'user-' . $other ], true, false );
        $this->assertNotWPError( $mine );
        $this->assertNotWPError( $theirs );

        $user_id = $this->determine_with_header( $this->token() );
        wp_set_current_user( $user_id );

        // The bot's whoami uses /dt/v1/user/my; in the test bootstrap the theme's role-name cache
        // predates the DT roles, so check identity through /wp/v2/users/me (also allowed by DT).
        $me = $this->dispatch( 'GET', '/wp/v2/users/me' );
        $this->assertSame( 200, $me->get_status() );
        $this->assertSame( $this->user_id, (int) $me->get_data()['id'] );

        $list = $this->dispatch( 'GET', '/dt-posts/v2/contacts', [ 'fields_to_return' => [ 'name' ] ] );
        $this->assertSame( 200, $list->get_status() );
        $ids = array_map( 'intval', array_column( $list->get_data()['posts'], 'ID' ) );
        $this->assertContains( $mine['ID'], $ids );
        $this->assertNotContains( $theirs['ID'], $ids );

        $this->assertSame( 403, $this->dispatch( 'GET', '/dt-posts/v2/contacts/' . $theirs['ID'] )->get_status() );
    }

    public function test_session_user_cannot_reach_bot_or_management_endpoints() {
        $_SERVER['HTTP_X_DT_SIGNAL_SESSION'] = $this->token();
        wp_set_current_user( $this->user_id );
        $this->assertSame( 403, $this->dispatch( 'POST', '/dt-signal-bot/v1/lookup', [ 'aci' => $this->aci ] )->get_status() );
        $this->assertSame( 403, $this->dispatch( 'POST', '/dt-signal-bot/v1/users/' . $this->user_id . '/code' )->get_status() );
        $this->assertSame( 403, $this->dispatch( 'DELETE', '/dt-signal-bot/v1/users/' . $this->user_id . '/link' )->get_status() );
    }

    public function test_session_token_cannot_change_credentials() {
        $before = get_userdata( $this->user_id );
        $_SERVER['HTTP_X_DT_SIGNAL_SESSION'] = $this->token();
        wp_set_current_user( $this->user_id );
        foreach ( [ '/wp/v2/users/me', '/dt/v1/users/change_password', '/dt/v1/user/update', '/dt/v1/users/create' ] as $route ) {
            $response = $this->dispatch( 'POST', $route, [ 'password' => 'stolen', 'email' => 'stolen@example.org' ] );
            $this->assertSame( 403, $response->get_status(), $route );
            $this->assertSame( 'signal_session_route_not_allowed', $response->get_data()['code'], $route );
        }
        clean_user_cache( $this->user_id );
        $after = get_userdata( $this->user_id );
        $this->assertSame( $before->user_pass, $after->user_pass );
        $this->assertSame( $before->user_email, $after->user_email );
    }

    public function test_session_routes_are_an_allowlist() {
        $allowed = [ DT_Signal_Bot_Session_Auth::class, 'is_route_allowed' ];
        $this->assertTrue( $allowed( 'GET', '/dt/v1/user/my' ) );
        $this->assertTrue( $allowed( 'GET', '/dt-posts/v2/contacts/' ) );
        $this->assertTrue( $allowed( 'POST', '/dt-posts/v2/contacts/12/comments' ) );
        $this->assertFalse( $allowed( 'GET', '/dt/v1/users/get_users' ) );
        $this->assertFalse( $allowed( 'GET', '/x/dt-posts/v2/contacts' ) );
        $this->assertFalse( $allowed( 'PUT', '/wp/v2/users/me' ) );

        add_filter( 'dt_signal_bot_session_routes', function ( $routes ) {
            $routes['/my-plugin/v1/notes'] = [ 'POST' ];
            return $routes;
        } );
        $this->assertTrue( $allowed( 'POST', '/my-plugin/v1/notes' ) );
        $this->assertFalse( $allowed( 'GET', '/my-plugin/v1/notes' ) );
    }

    public function test_requests_without_a_session_token_are_not_restricted() {
        wp_set_current_user( $this->user_id );
        $response = $this->dispatch( 'POST', '/wp/v2/users/me', [ 'first_name' => 'Changed' ] );
        $this->assertSame( 200, $response->get_status() );
    }
}
