<?php

/**
 * The management endpoints behind the Link Signal panel, and who may use them.
 */
class ManageEndpointsTest extends TestCase {

    public function test_administrators_have_manage_signal_bot_and_other_roles_do_not() {
        $this->assertTrue( user_can( $this->create_dt_user( 'administrator' ), 'manage_signal_bot' ) );
        foreach ( [ 'user_manager', 'dispatcher', 'multiplier', 'dt_admin' ] as $role ) {
            if ( get_role( $role ) ) {
                $this->assertFalse( user_can( $this->create_dt_user( $role ), 'manage_signal_bot' ), $role );
            }
        }
        $this->assertArrayHasKey( 'manage_signal_bot', apply_filters( 'dt_capabilities', [] ) );
    }

    public function test_admin_creates_code_for_user_who_never_logged_in() {
        $admin = $this->create_dt_user( 'administrator' );
        $user_id = $this->create_dt_user( 'multiplier' );
        wp_set_current_user( $admin );

        $response = $this->dispatch( 'POST', "/dt-signal-bot/v1/users/$user_id/code" );

        $this->assertSame( 200, $response->get_status() );
        $data = $response->get_data();
        $this->assertNotNull( DT_Signal_Bot_Codes::normalize( $data['code'] ) );
        $this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
        $this->assertSame( 'pending', $data['status']['status'] );
        $this->assertTrue( $data['status']['feature_enabled'] );
        $this->assertSame( $admin, $data['status']['pending_code']['created_by']['id'] );

        // The code is shown once: status never includes it.
        $status = $this->dispatch( 'GET', "/dt-signal-bot/v1/users/$user_id" )->get_data();
        $this->assertStringNotContainsString( DT_Signal_Bot_Codes::normalize( $data['code'] ), wp_json_encode( $status ) );
        $this->assertStringNotContainsString( $data['code'], wp_json_encode( $status ) );

        $created = $this->activity( 'code_created' );
        $this->assertCount( 1, $created );
        $this->assertSame( (string) $admin, $created[0]['user_id'] );
        $this->assertSame( (string) $user_id, $created[0]['object_id'] );
        $this->assertStringNotContainsString( $data['code'], $created[0]['object_note'] );
    }

    public function test_user_manager_without_the_capability_cannot_create_a_code() {
        $user_id = $this->create_dt_user( 'multiplier' );
        wp_set_current_user( $this->create_dt_user( 'user_manager' ) );
        $this->assertSame( 403, $this->dispatch( 'POST', "/dt-signal-bot/v1/users/$user_id/code" )->get_status() );
        $this->assertSame( 403, $this->dispatch( 'GET', "/dt-signal-bot/v1/users/$user_id" )->get_status() );
        $this->assertSame( 403, $this->dispatch( 'DELETE', "/dt-signal-bot/v1/users/$user_id/link" )->get_status() );
    }

    public function test_granted_capability_allows_linking_but_not_administrators() {
        $manager = $this->create_dt_user( 'user_manager' );
        ( new WP_User( $manager ) )->add_cap( 'manage_signal_bot' );
        wp_set_current_user( $manager );

        $user_id = $this->create_dt_user( 'multiplier' );
        $this->assertSame( 200, $this->dispatch( 'POST', "/dt-signal-bot/v1/users/$user_id/code" )->get_status() );

        $admin = $this->create_dt_user( 'administrator' );
        $this->assertSame( 403, $this->dispatch( 'POST', "/dt-signal-bot/v1/users/$admin/code" )->get_status() );
    }

    public function test_users_can_link_and_unlink_themselves() {
        $user_id = $this->create_dt_user( 'multiplier' );
        wp_set_current_user( $user_id );
        $this->assertSame( 200, $this->dispatch( 'POST', "/dt-signal-bot/v1/users/$user_id/code" )->get_status() );

        $this->link_user( $user_id, $this->random_aci() );
        $response = $this->dispatch( 'DELETE', "/dt-signal-bot/v1/users/$user_id/link" );
        $this->assertTrue( $response->get_data()['unlinked'] );
        $this->assertSame( 'revoked', $response->get_data()['status']['status'] );
        $events = DT_Signal_Bot_Link_Events::since( 0 );
        $this->assertSame( 'self', end( $events )['reason'] );
    }

    public function test_users_cannot_manage_other_users() {
        $other = $this->create_dt_user( 'multiplier' );
        wp_set_current_user( $this->create_dt_user( 'multiplier' ) );
        $this->assertSame( 403, $this->dispatch( 'POST', "/dt-signal-bot/v1/users/$other/code" )->get_status() );
        $this->assertSame( 403, $this->dispatch( 'GET', "/dt-signal-bot/v1/users/$other" )->get_status() );
    }

    public function test_anonymous_cannot_use_management_endpoints() {
        $user_id = $this->create_dt_user( 'multiplier' );
        wp_set_current_user( 0 );
        $this->assertSame( 403, $this->dispatch( 'POST', "/dt-signal-bot/v1/users/$user_id/code" )->get_status() );
        // Nor can the bot's site link.
        $this->act_as_site_link( $this->create_site_link() );
        $this->assertSame( 403, $this->dispatch( 'POST', "/dt-signal-bot/v1/users/$user_id/code" )->get_status() );
    }

    public function test_cancel_code() {
        $admin = $this->create_dt_user( 'administrator' );
        $user_id = $this->create_dt_user( 'multiplier' );
        wp_set_current_user( $admin );
        $code = $this->dispatch( 'POST', "/dt-signal-bot/v1/users/$user_id/code" )->get_data()['code'];

        $response = $this->dispatch( 'DELETE', "/dt-signal-bot/v1/users/$user_id/code" );

        $this->assertTrue( $response->get_data()['cancelled'] );
        $this->assertSame( 'none', $response->get_data()['status']['status'] );
        $this->assertNull( DT_Signal_Bot_Codes::find_usable( DT_Signal_Bot_Codes::normalize( $code ) ) );
        $this->assertCount( 1, $this->activity( 'code_cancelled' ) );
    }

    public function test_admin_unlink_records_event_and_audit() {
        $admin = $this->create_dt_user( 'administrator' );
        $user_id = $this->create_dt_user( 'multiplier' );
        $aci = $this->random_aci();
        $this->link_user( $user_id, $aci );
        wp_set_current_user( $admin );

        $response = $this->dispatch( 'DELETE', "/dt-signal-bot/v1/users/$user_id/link" );

        $this->assertTrue( $response->get_data()['unlinked'] );
        $status = $response->get_data()['status'];
        $this->assertSame( 'revoked', $status['status'] );
        $this->assertSame( $admin, $status['revoked_by']['id'] );
        $this->assertNull( DT_Signal_Bot_Links::find_user_by_aci( $aci ) );
        $events = DT_Signal_Bot_Link_Events::since( 0 );
        $this->assertSame( [ 'unlinked', 'manual', $aci ], [ end( $events )['event'], end( $events )['reason'], end( $events )['aci'] ] );
        $unlinked = $this->activity( 'unlinked' );
        $this->assertCount( 1, $unlinked );
        $this->assertSame( (string) $admin, $unlinked[0]['user_id'] );
    }

    public function test_cannot_create_code_while_feature_is_off_or_for_user_without_access() {
        wp_set_current_user( $this->create_dt_user( 'administrator' ) );
        $user_id = $this->create_dt_user( 'multiplier' );
        DT_Signal_Bot_Settings::set_enabled( false );
        $this->assertSame( 503, $this->dispatch( 'POST', "/dt-signal-bot/v1/users/$user_id/code" )->get_status() );
        DT_Signal_Bot_Settings::set_enabled( true );

        $no_access = $this->create_dt_user( 'multiplier' );
        ( new WP_User( $no_access ) )->set_role( '' );
        $this->assertSame( 400, $this->dispatch( 'POST', "/dt-signal-bot/v1/users/$no_access/code" )->get_status() );
    }
}
