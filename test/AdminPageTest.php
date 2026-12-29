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

    public function test_bot_link_accepts_only_signal_chat_links() {
        wp_set_current_user( $this->create_dt_user( 'administrator' ) );
        $page = DT_Signal_Bot_Admin_Page::instance();
        $encoded = str_repeat( 'Ab1_xY-9', 8 );
        $username_link = 'https://signal.me/#eu/' . $encoded;
        $save = [ 'dt_signal_bot_save' => 1, 'enabled' => 1, 'code_ttl_hours' => 72 ];
        $this->assertSame( '', DT_Signal_Bot_Settings::bot_link() );

        foreach ( [ 'https://signal.me/#p/+15550100123', $username_link ] as $link ) {
            $page->process_form( $save + [ 'bot_link' => " $link " ] );
            $this->assertFalse( $page->notice_is_error );
            $this->assertSame( $link, DT_Signal_Bot_Settings::bot_link() );
        }

        foreach ( [
            'https://signal.me/#eu/username.99',
            'https://signal.me/#eu/username99',
            $username_link . 'x',
            'http://signal.me/#eu/' . $encoded,
            'https://signal.me.example.org/#eu/' . $encoded,
            'https://example.org/' . $username_link,
            'https://signal.me/#p/5550100123',
            'https://signal.group/#AbC',
            'javascript:alert(1)',
            $username_link . '"><script>',
        ] as $link ) {
            // A rejected link saves nothing, so the other settings can't change unnoticed.
            $page->process_form( [ 'dt_signal_bot_save' => 1, 'code_ttl_hours' => 5, 'bot_link' => $link ] );
            $this->assertTrue( $page->notice_is_error, $link );
            $this->assertSame( $username_link, DT_Signal_Bot_Settings::bot_link(), $link );
            $this->assertTrue( DT_Signal_Bot_Settings::is_enabled(), $link );
            $this->assertSame( 72, DT_Signal_Bot_Settings::code_ttl_hours(), $link );
        }

        $page->process_form( $save + [ 'bot_link' => '' ] );
        $this->assertSame( '', DT_Signal_Bot_Settings::bot_link() );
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
