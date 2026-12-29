<?php

class AdminPageTest extends TestCase {

    public function setUp(): void {
        parent::setUp();
        require_once DT_SIGNAL_BOT_DIR . 'admin/class-admin-page.php';
    }

    public function test_admin_can_turn_the_feature_off_and_set_code_ttl() {
        wp_set_current_user( $this->create_dt_user( 'administrator' ) );
        $page = DT_Signal_Bot_Admin_Page::instance();

        $this->assertNotNull( $page->process_form( [ 'dt_signal_bot_save' => 1, 'code_ttl_hours' => 24 ] ) );

        $this->assertFalse( DT_Signal_Bot_Settings::is_enabled() );
        $this->assertSame( 24, DT_Signal_Bot_Settings::code_ttl_hours() );
        $this->assertCount( 1, $this->activity( 'settings' ) );

        $page->process_form( [ 'dt_signal_bot_save' => 1, 'enabled' => 1, 'code_ttl_hours' => 500 ] );
        $this->assertTrue( DT_Signal_Bot_Settings::is_enabled() );
        $this->assertSame( 168, DT_Signal_Bot_Settings::code_ttl_hours() );
    }

    public function test_revoke_all_sessions() {
        wp_set_current_user( $this->create_dt_user( 'administrator' ) );
        $user_id = $this->create_dt_user();
        $this->link_user( $user_id, $this->random_aci() );
        $token = DT_Signal_Bot_Session_Tokens::issue( $user_id, DT_Signal_Bot_Links::get_link_id( $user_id ) )['token'];

        DT_Signal_Bot_Admin_Page::instance()->process_form( [ 'dt_signal_bot_rotate' => 1 ] );

        $this->assertNull( DT_Signal_Bot_Session_Tokens::verify( $token ) );
    }

    public function test_non_admin_cannot_change_settings() {
        wp_set_current_user( $this->create_dt_user( 'multiplier' ) );
        $this->assertNull( DT_Signal_Bot_Admin_Page::instance()->process_form( [ 'dt_signal_bot_save' => 1 ] ) );
        $this->assertTrue( DT_Signal_Bot_Settings::is_enabled() );
    }
}
