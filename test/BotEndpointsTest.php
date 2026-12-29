<?php

/**
 * Who can reach the bot endpoints, plus /lookup, /session, /link-events and /status.
 */
class BotEndpointsTest extends TestCase {

    private $site_link;

    public function setUp(): void {
        parent::setUp();
        $this->site_link = $this->create_site_link();
    }

    public function bot_routes(): array {
        return [
            [ 'POST', '/dt-signal-bot/v1/activate', [ 'aci' => '00000000-0000-4000-8000-000000000000', 'code' => 'ABCD-EFGH' ] ],
            [ 'POST', '/dt-signal-bot/v1/lookup', [ 'aci' => '00000000-0000-4000-8000-000000000000' ] ],
            [ 'POST', '/dt-signal-bot/v1/session', [ 'user_id' => 1, 'aci' => '00000000-0000-4000-8000-000000000000' ] ],
            [ 'GET', '/dt-signal-bot/v1/link-events', [] ],
            [ 'GET', '/dt-signal-bot/v1/status', [] ],
        ];
    }

    /**
     * @dataProvider bot_routes
     */
    public function test_anonymous_request_is_refused( $method, $route, $params ) {
        wp_set_current_user( 0 );
        $this->assertSame( 403, $this->dispatch( $method, $route, $params )->get_status() );
    }

    /**
     * @dataProvider bot_routes
     */
    public function test_logged_in_administrator_is_refused( $method, $route, $params ) {
        wp_set_current_user( $this->create_dt_user( 'administrator' ) );
        $this->assertSame( 403, $this->dispatch( $method, $route, $params )->get_status() );
    }

    /**
     * @dataProvider bot_routes
     */
    public function test_site_link_of_another_type_is_refused( $method, $route, $params ) {
        $this->act_as_site_link( $this->create_site_link( 'create_contacts', 'Other link' ) );
        $this->assertSame( 403, $this->dispatch( $method, $route, $params )->get_status() );
    }

    public function test_signal_bot_connection_type_grants_no_capabilities() {
        $types = apply_filters( 'site_link_type', [] );
        $this->assertArrayHasKey( 'signal_bot', $types );
        $args = apply_filters( 'site_link_type_capabilities', [ 'connection_type' => 'signal_bot', 'capabilities' => [] ] );
        $this->assertSame( [], $args['capabilities'] );

        $this->act_as_site_link( $this->site_link );
        $this->assertFalse( current_user_can( 'access_contacts' ) );
        $this->assertFalse( current_user_can( 'list_users' ) );
    }

    public function test_status() {
        $this->act_as_site_link( $this->site_link );
        $response = $this->dispatch( 'GET', '/dt-signal-bot/v1/status' );
        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( get_bloginfo( 'name' ), $response->get_data()['site_name'] );
        $this->assertSame( 'X-DT-Signal-Session', $response->get_data()['session_header'] );
    }

    public function test_lookup_finds_linked_user() {
        $user_id = $this->create_dt_user( 'multiplier', [ 'display_name' => 'Linked Person' ] );
        $aci = $this->random_aci();
        $this->link_user( $user_id, $aci );

        $this->act_as_site_link( $this->site_link );
        $response = $this->dispatch( 'POST', '/dt-signal-bot/v1/lookup', [ 'aci' => strtoupper( $aci ) ] );

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( [ 'user_id' => $user_id, 'display_name' => 'Linked Person' ], $response->get_data() );
        $this->assertCount( 1, $this->activity( 'lookup' ) );
    }

    public function test_lookup_of_unknown_or_disabled_user_is_404() {
        $this->act_as_site_link( $this->site_link );
        $this->assertSame( 404, $this->dispatch( 'POST', '/dt-signal-bot/v1/lookup', [ 'aci' => $this->random_aci() ] )->get_status() );

        $user_id = $this->create_dt_user();
        $aci = $this->random_aci();
        $this->link_user( $user_id, $aci );
        // A filter stands in for any way a user can lose access without the unlink hooks firing.
        add_filter( 'dt_signal_bot_is_user_enabled', '__return_false' );
        $this->act_as_site_link( $this->site_link );
        $this->assertSame( 404, $this->dispatch( 'POST', '/dt-signal-bot/v1/lookup', [ 'aci' => $aci ] )->get_status() );
    }

    public function test_session_is_issued_for_matching_user_and_aci() {
        $user_id = $this->create_dt_user();
        $aci = $this->random_aci();
        $this->link_user( $user_id, $aci );

        $this->act_as_site_link( $this->site_link );
        $response = $this->dispatch( 'POST', '/dt-signal-bot/v1/session', [ 'user_id' => $user_id, 'aci' => $aci ] );

        $this->assertSame( 200, $response->get_status() );
        $data = $response->get_data();
        $this->assertSame( $user_id, $data['user_id'] );
        $this->assertEqualsWithDelta( time() + 900, $data['expires_at'], 5 );
        $this->assertSame( $user_id, DT_Signal_Bot_Session_Tokens::verify( $data['token'] ) );

        $issued = $this->activity( 'session_issued' );
        $this->assertCount( 1, $issued );
        $this->assertStringNotContainsString( $data['token'], $issued[0]['object_note'] );
    }

    public function test_session_is_refused_for_wrong_aci_or_unlinked_user() {
        $user_id = $this->create_dt_user();
        $this->link_user( $user_id, $this->random_aci() );
        $unlinked = $this->create_dt_user();

        $this->act_as_site_link( $this->site_link );
        $this->assertSame( 404, $this->dispatch( 'POST', '/dt-signal-bot/v1/session', [ 'user_id' => $user_id, 'aci' => $this->random_aci() ] )->get_status() );
        $this->assertSame( 404, $this->dispatch( 'POST', '/dt-signal-bot/v1/session', [ 'user_id' => $unlinked, 'aci' => $this->random_aci() ] )->get_status() );
        $this->assertCount( 2, $this->activity( 'session_refused' ) );
    }

    public function test_session_issuing_is_rate_limited_per_site_link() {
        add_filter( 'dt_signal_bot_rate_limits', function ( $limits ) {
            $limits['session_link']['limit'] = 2;
            return $limits;
        } );
        $user_id = $this->create_dt_user();
        $aci = $this->random_aci();
        $this->link_user( $user_id, $aci );
        $this->act_as_site_link( $this->site_link );
        $params = [ 'user_id' => $user_id, 'aci' => $aci ];
        $this->assertSame( 200, $this->dispatch( 'POST', '/dt-signal-bot/v1/session', $params )->get_status() );
        $this->assertSame( 200, $this->dispatch( 'POST', '/dt-signal-bot/v1/session', $params )->get_status() );
        $this->assertSame( 429, $this->dispatch( 'POST', '/dt-signal-bot/v1/session', $params )->get_status() );
    }

    public function test_turned_off_feature_returns_503() {
        DT_Signal_Bot_Settings::set_enabled( false );
        $this->act_as_site_link( $this->site_link );
        $this->assertSame( 503, $this->dispatch( 'POST', '/dt-signal-bot/v1/lookup', [ 'aci' => $this->random_aci() ] )->get_status() );
        $this->assertSame( 503, $this->dispatch( 'POST', '/dt-signal-bot/v1/session', [ 'user_id' => 1, 'aci' => $this->random_aci() ] )->get_status() );
        $this->assertSame( 503, $this->dispatch( 'GET', '/dt-signal-bot/v1/link-events', [ 'since' => 0 ] )->get_status() );
        $this->assertFalse( $this->dispatch( 'GET', '/dt-signal-bot/v1/status' )->get_data()['enabled'] );
    }

    public function test_link_events_without_since_return_only_the_cursor() {
        $this->link_user( $this->create_dt_user(), $this->random_aci() );
        $this->act_as_site_link( $this->site_link );
        $data = $this->dispatch( 'GET', '/dt-signal-bot/v1/link-events' )->get_data();
        $this->assertSame( [], $data['events'] );
        $this->assertSame( DT_Signal_Bot_Link_Events::latest_id(), $data['cursor'] );
    }

    public function test_link_events_since_cursor() {
        $this->act_as_site_link( $this->site_link );
        $cursor = $this->dispatch( 'GET', '/dt-signal-bot/v1/link-events' )->get_data()['cursor'];

        $user_id = $this->create_dt_user();
        $aci = $this->random_aci();
        $this->link_user( $user_id, $aci );
        DT_Signal_Bot_Links::unlink( $user_id, 0, DT_Signal_Bot_Link_Events::REASON_MANUAL );

        $this->act_as_site_link( $this->site_link );
        $data = $this->dispatch( 'GET', '/dt-signal-bot/v1/link-events', [ 'since' => $cursor ] )->get_data();
        $this->assertSame( [ 'linked', 'unlinked' ], array_column( $data['events'], 'event' ) );
        $this->assertSame( [ $aci, $aci ], array_column( $data['events'], 'aci' ) );
        $this->assertSame( 'manual', $data['events'][1]['reason'] );
        $this->assertSame( end( $data['events'] )['id'], $data['cursor'] );

        $again = $this->dispatch( 'GET', '/dt-signal-bot/v1/link-events', [ 'since' => $data['cursor'] ] )->get_data();
        $this->assertSame( [], $again['events'] );
        $this->assertSame( $data['cursor'], $again['cursor'] );
    }
}
