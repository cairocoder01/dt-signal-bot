<?php

/**
 * Base class: each test runs in a transaction that is rolled back, plus helpers to create site
 * links, authenticate as one the way the theme does, and dispatch REST requests.
 */
abstract class TestCase extends WP_UnitTestCase {

    /** @var WP_REST_Server */
    protected $server;

    public function setUp(): void {
        global $wpdb;
        $wpdb->query( 'START TRANSACTION' );
        parent::setUp();

        global $wp_rest_server;
        $wp_rest_server = new WP_REST_Server();
        $this->server = $wp_rest_server;
        do_action( 'rest_api_init', $this->server );
        // WP_UnitTestCase's hook backup/restore can drop the singletons' rest_api_init hooks;
        // register the routes on the fresh server directly too.
        DT_Signal_Bot_Bot_Endpoints::instance()->add_api_routes();
        DT_Signal_Bot_Manage_Endpoints::instance()->add_api_routes();
    }

    public function tearDown(): void {
        global $wpdb, $wp_session, $wp_rest_server;
        $wp_session = [];
        $wp_rest_server = null;
        unset( $_SERVER['HTTP_X_DT_SIGNAL_SESSION'], $_SERVER['HTTP_AUTHORIZATION'] );
        $wpdb->query( 'ROLLBACK' );
        parent::tearDown();
    }

    /**
     * Creates a published site link the way the admin screen does, and rebuilds the theme's
     * cached list of site keys.
     *
     * @return array{post_id:int, site_key:string, token:string}
     */
    protected function create_site_link( string $type = DT_Signal_Bot_Settings::CONNECTION_TYPE, string $label = 'Signal bot' ): array {
        $token = wp_generate_password( 32, false );
        $site1 = 'bot.example.org';
        $site2 = wp_parse_url( home_url(), PHP_URL_HOST ) ?: 'example.org';
        $site_key = Site_Link_System::generate_key( $token, $site1, $site2 );
        $post_id = wp_insert_post( [
            'post_type' => 'site_link_system',
            'post_status' => 'publish',
            'post_title' => $label,
        ] );
        update_post_meta( $post_id, 'token', $token );
        update_post_meta( $post_id, 'site1', $site1 );
        update_post_meta( $post_id, 'site2', $site2 );
        update_post_meta( $post_id, 'site_key', $site_key );
        update_post_meta( $post_id, 'type', $type );
        Site_Link_System::build_cached_option();
        return [
            'post_id' => (int) $post_id,
            'site_key' => $site_key,
            'token' => $token,
        ];
    }

    /**
     * Authenticates the current request as a site link, through the theme's own token check
     * (what restrict-rest-api.php runs for a request with an Authorization: Bearer header).
     */
    protected function act_as_site_link( array $site_link ): void {
        global $wp_session;
        $wp_session = [];
        wp_set_current_user( 0 );
        $transfer_token = md5( $site_link['site_key'] . current_time( 'Y-m-dH', 1 ) );
        $this->assertTrue( Site_Link_System::verify_transfer_token( $transfer_token ) );
    }

    protected function dispatch( string $method, string $route, array $params = [] ): WP_REST_Response {
        $request = new WP_REST_Request( $method, $route );
        if ( $method === 'GET' ) {
            $request->set_query_params( $params );
        } else {
            $request->set_body_params( $params );
        }
        return $this->server->dispatch( $request );
    }

    protected function create_dt_user( string $role = 'multiplier', array $args = [] ): int {
        return (int) $this->factory()->user->create( array_merge( [ 'role' => $role ], $args ) );
    }

    protected function random_aci(): string {
        return wp_generate_uuid4();
    }

    /**
     * Issues a code for the user, as an administrator would.
     */
    protected function issue_code( int $user_id, int $created_by = 0 ): string {
        $result = DT_Signal_Bot_Codes::create( $user_id, $created_by );
        $this->assertIsArray( $result );
        return $result['code'];
    }

    /**
     * Links a user to an ACI through the real activation flow.
     */
    protected function link_user( int $user_id, string $aci, int $site_link_id = 1 ): array {
        $result = DT_Signal_Bot_Links::activate( $aci, $this->issue_code( $user_id ), $site_link_id );
        $this->assertIsArray( $result );
        return $result;
    }

    /**
     * Rows the plugin wrote to the DT activity log.
     *
     * @return array<int, array<string, string>>
     */
    protected function activity( string $action = '' ): array {
        global $wpdb;
        $action_like = $action ? 'signal_bot_' . $action : 'signal_bot_%';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $wpdb->dt_activity_log WHERE action LIKE %s ORDER BY histid ASC", $action_like ), ARRAY_A );
    }
}
