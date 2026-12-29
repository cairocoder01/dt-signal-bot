<?php

/**
 * Deleting a user, removing them from the site or taking away their DT access unlinks them.
 */
class UserHooksTest extends TestCase {

    private function last_event(): array {
        $events = DT_Signal_Bot_Link_Events::since( 0 );
        return end( $events );
    }

    public function test_removing_all_roles_unlinks_and_cancels_codes() {
        $user_id = $this->create_dt_user( 'multiplier' );
        $aci = $this->random_aci();
        $this->link_user( $user_id, $aci );
        $this->issue_code( $user_id );

        ( new WP_User( $user_id ) )->set_role( '' );

        $this->assertNull( DT_Signal_Bot_Links::get_aci( $user_id ) );
        $this->assertNull( DT_Signal_Bot_Codes::get_pending( $user_id ) );
        $this->assertSame( [ 'unlinked', 'access_lost', $aci ], [ $this->last_event()['event'], $this->last_event()['reason'], $this->last_event()['aci'] ] );
    }

    public function test_changing_to_another_dt_role_keeps_the_link() {
        $user_id = $this->create_dt_user( 'multiplier' );
        $aci = $this->random_aci();
        $this->link_user( $user_id, $aci );

        $user = new WP_User( $user_id );
        $user->add_role( 'dispatcher' );
        $user->remove_role( 'multiplier' );

        $this->assertSame( $aci, DT_Signal_Bot_Links::get_aci( $user_id ) );
    }

    public function test_deleting_the_user_records_an_unlink_event() {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        $user_id = $this->create_dt_user( 'multiplier' );
        $aci = $this->random_aci();
        $this->link_user( $user_id, $aci );

        if ( is_multisite() ) {
            require_once ABSPATH . 'wp-admin/includes/ms.php';
            wpmu_delete_user( $user_id );
        } else {
            wp_delete_user( $user_id );
        }

        $this->assertSame( [ 'unlinked', 'user_deleted', $aci ], [ $this->last_event()['event'], $this->last_event()['reason'], $this->last_event()['aci'] ] );
        $this->assertNull( DT_Signal_Bot_Links::find_user_by_aci( $aci ) );
    }

    public function test_removing_the_user_from_the_site_unlinks() {
        if ( !is_multisite() ) {
            $this->markTestSkipped( 'Removing a user from a site only exists on multisite.' );
        }
        $user_id = $this->create_dt_user( 'multiplier' );
        $aci = $this->random_aci();
        $this->link_user( $user_id, $aci );

        remove_user_from_blog( $user_id, get_current_blog_id() );

        $this->assertNull( DT_Signal_Bot_Links::get_aci( $user_id ) );
        $this->assertSame( 'user_removed', $this->last_event()['reason'] );
    }

    public function test_link_is_per_site_on_multisite() {
        if ( !is_multisite() ) {
            $this->markTestSkipped( 'Multisite only.' );
        }
        $user_id = $this->create_dt_user( 'multiplier' );
        $this->link_user( $user_id, $this->random_aci() );
        $this->setExpectedDeprecated( 'wpmu_new_blog' ); // hooked by the theme
        $blog_id = $this->factory()->blog->create();
        switch_to_blog( $blog_id );
        $this->assertNull( DT_Signal_Bot_Links::get_aci( $user_id ) );
        restore_current_blog();
        $this->assertNotNull( DT_Signal_Bot_Links::get_aci( $user_id ) );
    }

    public function test_housekeeping_deletes_old_link_events_but_keeps_the_newest() {
        global $wpdb;
        $this->link_user( $this->create_dt_user(), $this->random_aci() );
        $this->link_user( $this->create_dt_user(), $this->random_aci() );
        $latest = DT_Signal_Bot_Link_Events::latest_id();
        $table = DT_Signal_Bot_Schema::link_events_table();
        $wpdb->query( $wpdb->prepare( "UPDATE $table SET created_at = %d", time() - 31 * DAY_IN_SECONDS ) ); // phpcs:ignore
        DT_Signal_Bot_Cron::run();
        // The newest row stays so the ids, which are the bot's cursor, can't start over.
        $this->assertSame( [ $latest ], array_column( DT_Signal_Bot_Link_Events::since( 0 ), 'id' ) );
    }
}
