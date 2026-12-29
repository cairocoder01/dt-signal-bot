<?php

class PluginTest extends TestCase {

    public function test_plugin_loaded() {
        $this->assertTrue( class_exists( 'DT_Signal_Bot' ) );
        $this->assertInstanceOf( DT_Signal_Bot::class, DT_Signal_Bot::instance() );
    }

    public function test_tables_exist() {
        global $wpdb;
        foreach ( [ DT_Signal_Bot_Schema::codes_table(), DT_Signal_Bot_Schema::link_events_table() ] as $table ) {
            $this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) );
        }
    }
}
