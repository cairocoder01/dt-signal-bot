<?php

/**
 * POST /dt-signal-bot/v1/activate, through a real signal_bot site link.
 */
class ActivationTest extends TestCase {

    private $site_link;
    private $admin_id;

    public function setUp(): void {
        parent::setUp();
        $this->admin_id = $this->create_dt_user( 'administrator' );
        $this->site_link = $this->create_site_link();
    }

    private function activate( string $aci, string $code ): WP_REST_Response {
        $this->act_as_site_link( $this->site_link );
        return $this->dispatch( 'POST', '/dt-signal-bot/v1/activate', [ 'aci' => $aci, 'code' => $code ] );
    }

    public function test_user_who_never_logged_in_is_linked_by_code() {
        $user_id = $this->create_dt_user( 'multiplier', [ 'display_name' => 'Test Multiplier' ] );
        $code = $this->issue_code( $user_id, $this->admin_id );
        $aci = $this->random_aci();

        $response = $this->activate( $aci, strtolower( str_replace( '-', ' ', $code ) ) );

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( [
            'user_id' => $user_id,
            'display_name' => 'Test Multiplier',
            'previous_aci' => null,
        ], $response->get_data() );
        $this->assertSame( $aci, DT_Signal_Bot_Links::get_aci( $user_id ) );
        $status = DT_Signal_Bot_Links::status( $user_id );
        $this->assertSame( 'active', $status['status'] );
        $this->assertSame( $this->admin_id, $status['linked_by']['id'] );
    }

    public function test_aci_is_stored_in_blog_specific_meta_not_contact_fields() {
        $user_id = $this->create_dt_user();
        $aci = $this->random_aci();
        $this->link_user( $user_id, $aci );
        global $wpdb;
        $this->assertSame( $aci, get_user_meta( $user_id, $wpdb->get_blog_prefix() . 'dt_signal_bot_aci', true ) );
        $this->assertSame( '', get_user_meta( $user_id, 'dt_signal_bot_aci', true ) );
        $contact_id = Disciple_Tools_Users::get_contact_for_user( $user_id );
        if ( $contact_id ) {
            $this->assertStringNotContainsString( $aci, wp_json_encode( get_post_meta( $contact_id ) ) );
        }
    }

    public function test_relinking_returns_previous_aci_and_records_events() {
        $user_id = $this->create_dt_user();
        $old_aci = $this->random_aci();
        $this->link_user( $user_id, $old_aci );
        $new_aci = $this->random_aci();

        $response = $this->activate( $new_aci, $this->issue_code( $user_id ) );

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( $old_aci, $response->get_data()['previous_aci'] );
        $this->assertSame( $new_aci, DT_Signal_Bot_Links::get_aci( $user_id ) );
        $this->assertNull( DT_Signal_Bot_Links::find_user_by_aci( $old_aci ) );

        $events = DT_Signal_Bot_Link_Events::since( 0 );
        $last_two = array_slice( $events, -2 );
        $this->assertSame( [ 'unlinked', 'replaced', $old_aci ], [ $last_two[0]['event'], $last_two[0]['reason'], $last_two[0]['aci'] ] );
        $this->assertSame( [ 'linked', 'activation', $new_aci ], [ $last_two[1]['event'], $last_two[1]['reason'], $last_two[1]['aci'] ] );
    }

    public function test_wrong_expired_and_used_codes_get_the_same_response() {
        global $wpdb;
        $user_id = $this->create_dt_user();

        $wrong = $this->activate( $this->random_aci(), 'ABCD-EFGH' );

        $expired_code = $this->issue_code( $user_id );
        $wpdb->query( $wpdb->prepare( 'UPDATE ' . DT_Signal_Bot_Schema::codes_table() . ' SET expires_at = %d', time() - 1 ) ); // phpcs:ignore
        $expired = $this->activate( $this->random_aci(), $expired_code );

        $used_code = $this->issue_code( $user_id );
        $this->assertSame( 200, $this->activate( $this->random_aci(), $used_code )->get_status() );
        $used = $this->activate( $this->random_aci(), $used_code );

        $malformed = $this->activate( $this->random_aci(), 'not a code at all' );

        foreach ( [ $wrong, $expired, $used, $malformed ] as $response ) {
            $this->assertSame( 403, $response->get_status() );
            $this->assertSame( 'activation_failed', $response->get_data()['code'] );
            $this->assertSame( $wrong->get_data()['message'], $response->get_data()['message'] );
        }
    }

    public function test_cancelled_code_is_refused() {
        $user_id = $this->create_dt_user();
        $code = $this->issue_code( $user_id );
        DT_Signal_Bot_Codes::cancel_pending( $user_id, $this->admin_id );
        $this->assertSame( 403, $this->activate( $this->random_aci(), $code )->get_status() );
    }

    public function test_repeated_wrong_codes_block_the_aci_even_for_a_valid_code() {
        $aci = $this->random_aci();
        for ( $i = 0; $i < 5; $i++ ) {
            $this->assertSame( 403, $this->activate( $aci, 'ABCD-EFGH' )->get_status() );
        }
        $user_id = $this->create_dt_user();
        $response = $this->activate( $aci, $this->issue_code( $user_id ) );
        $this->assertSame( 429, $response->get_status() );
        $this->assertSame( 'rate_limited', $response->get_data()['code'] );
        $this->assertNull( DT_Signal_Bot_Links::get_aci( $user_id ) );

        // Another ACI is not affected.
        $this->assertSame( 200, $this->activate( $this->random_aci(), $this->issue_code( $user_id ) )->get_status() );
    }

    public function test_too_many_failures_through_one_site_link_block_activation() {
        add_filter( 'dt_signal_bot_rate_limits', function ( $limits ) {
            $limits['activation_link']['limit'] = 3;
            return $limits;
        } );
        for ( $i = 0; $i < 3; $i++ ) {
            $this->activate( $this->random_aci(), 'ABCD-EFGH' );
        }
        $user_id = $this->create_dt_user();
        $this->assertSame( 429, $this->activate( $this->random_aci(), $this->issue_code( $user_id ) )->get_status() );
    }

    public function test_aci_already_linked_to_another_user_is_refused_and_code_kept() {
        $aci = $this->random_aci();
        $this->link_user( $this->create_dt_user(), $aci );
        $other = $this->create_dt_user();
        $code = $this->issue_code( $other );

        $response = $this->activate( $aci, $code );

        $this->assertSame( 409, $response->get_status() );
        $this->assertSame( 'aci_already_linked', $response->get_data()['code'] );
        $this->assertNull( DT_Signal_Bot_Links::get_aci( $other ) );
        $this->assertNotNull( DT_Signal_Bot_Codes::find_usable( DT_Signal_Bot_Codes::normalize( $code ) ) );
    }

    public function test_code_for_a_user_without_dt_access_is_refused() {
        $user_id = $this->create_dt_user();
        $code = $this->issue_code( $user_id );
        ( new WP_User( $user_id ) )->set_role( '' );
        $this->assertSame( 403, $this->activate( $this->random_aci(), $code )->get_status() );
    }

    public function test_invalid_aci_is_rejected() {
        $user_id = $this->create_dt_user();
        $response = $this->activate( 'not-an-aci', $this->issue_code( $user_id ) );
        $this->assertSame( 400, $response->get_status() );
    }

    public function test_turned_off_feature_refuses_activation() {
        $user_id = $this->create_dt_user();
        $code = $this->issue_code( $user_id );
        DT_Signal_Bot_Settings::set_enabled( false );
        $this->assertSame( 503, $this->activate( $this->random_aci(), $code )->get_status() );
    }

    public function test_attempts_are_audited_without_the_code() {
        $user_id = $this->create_dt_user();
        $this->activate( $this->random_aci(), 'ABCD-EFGH' );
        $code = $this->issue_code( $user_id );
        $this->activate( $this->random_aci(), $code );

        $failed = $this->activity( 'activation_failed' );
        $succeeded = $this->activity( 'activation_succeeded' );
        $this->assertCount( 1, $failed );
        $this->assertCount( 1, $succeeded );
        $this->assertSame( (string) $user_id, $succeeded[0]['object_id'] );
        $this->assertSame( 'site_link', $succeeded[0]['meta_key'] );
        $this->assertSame( (string) $this->site_link['post_id'], $succeeded[0]['meta_value'] );

        $all = wp_json_encode( $this->activity() );
        $this->assertStringNotContainsString( 'ABCDEFGH', $all );
        $this->assertStringNotContainsString( 'ABCD-EFGH', $all );
        $this->assertStringNotContainsString( DT_Signal_Bot_Codes::normalize( $code ), $all );
    }
}
