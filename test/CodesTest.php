<?php

class CodesTest extends TestCase {

    public function test_generated_codes_use_the_readable_alphabet_and_format() {
        for ( $i = 0; $i < 50; $i++ ) {
            $code = DT_Signal_Bot_Codes::generate();
            $this->assertMatchesRegularExpression( '/^[ABCDEFGHJKMNPQRSTUVWXYZ2-9]{4}-[ABCDEFGHJKMNPQRSTUVWXYZ2-9]{4}$/', $code );
            $this->assertDoesNotMatchRegularExpression( '/[01ILO]/', $code );
        }
    }

    public function test_normalize_ignores_spaces_dashes_and_case() {
        $this->assertSame( 'K7QM3XPD', DT_Signal_Bot_Codes::normalize( 'k7qm-3xpd' ) );
        $this->assertSame( 'K7QM3XPD', DT_Signal_Bot_Codes::normalize( ' K7QM 3XPD ' ) );
        $this->assertSame( 'K7QM3XPD', DT_Signal_Bot_Codes::normalize( 'K7-QM-3X-PD' ) );
    }

    public function test_normalize_rejects_non_codes() {
        foreach ( [ 'hello', 'K7QM-3XP', 'K7QM-3XPDD', 'K0QM-3XPD', 'K7QM-3XPL', '', null, 12345678 ] as $input ) {
            $this->assertNull( DT_Signal_Bot_Codes::normalize( $input ), var_export( $input, true ) );
        }
    }

    public function test_codes_are_stored_only_as_a_hash() {
        global $wpdb;
        $user_id = $this->create_dt_user();
        $code = $this->issue_code( $user_id );
        $table = DT_Signal_Bot_Schema::codes_table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $row = $wpdb->get_row( "SELECT * FROM $table ORDER BY id DESC LIMIT 1", ARRAY_A );
        $this->assertSame( DT_Signal_Bot_Codes::hash( DT_Signal_Bot_Codes::normalize( $code ) ), $row['code_hash'] );
        foreach ( $row as $value ) {
            $this->assertStringNotContainsString( DT_Signal_Bot_Codes::normalize( $code ), (string) $value );
        }
    }

    public function test_new_code_cancels_the_previous_pending_code() {
        $user_id = $this->create_dt_user();
        $first = $this->issue_code( $user_id );
        $second = $this->issue_code( $user_id );
        $this->assertNull( DT_Signal_Bot_Codes::find_usable( DT_Signal_Bot_Codes::normalize( $first ) ) );
        $this->assertNotNull( DT_Signal_Bot_Codes::find_usable( DT_Signal_Bot_Codes::normalize( $second ) ) );
    }

    public function test_code_expires_after_the_configured_ttl() {
        DT_Signal_Bot_Settings::set_code_ttl_hours( 5 );
        $user_id = $this->create_dt_user();
        $result = DT_Signal_Bot_Codes::create( $user_id, 0 );
        $this->assertEqualsWithDelta( time() + 5 * HOUR_IN_SECONDS, $result['expires_at'], 5 );
    }

    public function test_ttl_defaults_to_72_hours_and_is_capped_at_7_days() {
        $this->assertSame( 72, DT_Signal_Bot_Settings::code_ttl_hours() );
        DT_Signal_Bot_Settings::set_code_ttl_hours( 1000 );
        $this->assertSame( 168, DT_Signal_Bot_Settings::code_ttl_hours() );
        DT_Signal_Bot_Settings::set_code_ttl_hours( 0 );
        $this->assertSame( 72, DT_Signal_Bot_Settings::code_ttl_hours() );
    }

    public function test_expired_code_is_not_usable() {
        global $wpdb;
        $user_id = $this->create_dt_user();
        $code = $this->issue_code( $user_id );
        $wpdb->query( $wpdb->prepare( 'UPDATE ' . DT_Signal_Bot_Schema::codes_table() . ' SET expires_at = %d', time() - 1 ) ); // phpcs:ignore
        $this->assertNull( DT_Signal_Bot_Codes::find_usable( DT_Signal_Bot_Codes::normalize( $code ) ) );
        $this->assertNull( DT_Signal_Bot_Codes::get_pending( $user_id ) );
    }

    public function test_code_can_be_consumed_only_once() {
        $user_id = $this->create_dt_user();
        $code = $this->issue_code( $user_id );
        $row = DT_Signal_Bot_Codes::find_usable( DT_Signal_Bot_Codes::normalize( $code ) );
        $this->assertTrue( DT_Signal_Bot_Codes::consume( $row['id'] ) );
        $this->assertFalse( DT_Signal_Bot_Codes::consume( $row['id'] ) );
        $this->assertNull( DT_Signal_Bot_Codes::find_usable( DT_Signal_Bot_Codes::normalize( $code ) ) );
    }

    public function test_housekeeping_marks_expired_and_deletes_old_codes() {
        global $wpdb;
        $table = DT_Signal_Bot_Schema::codes_table();
        $user_id = $this->create_dt_user();
        $this->issue_code( $user_id );
        $wpdb->query( $wpdb->prepare( "UPDATE $table SET expires_at = %d", time() - 1 ) ); // phpcs:ignore
        DT_Signal_Bot_Codes::housekeeping();
        $this->assertSame( 'expired', $wpdb->get_var( "SELECT status FROM $table ORDER BY id DESC LIMIT 1" ) ); // phpcs:ignore

        $wpdb->query( $wpdb->prepare( "UPDATE $table SET resolved_at = %d", time() - 31 * DAY_IN_SECONDS ) ); // phpcs:ignore
        DT_Signal_Bot_Codes::housekeeping();
        $this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE user_id = %d", $user_id ) ) ); // phpcs:ignore
    }
}
