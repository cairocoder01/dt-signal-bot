<?php
/**
 * Plugin Name: Disciple.Tools - Signal Bot
 * Plugin URI: https://github.com/cairocoder01/dt-signal-bot
 * Description: Companion plugin for dt-signal-bot-server. Links Disciple.Tools users to their Signal accounts with one-time activation codes and lets the bot act as each linked user.
 * Text Domain: dt-signal-bot
 * Domain Path: /languages
 * Version:  0.1.0
 * Author URI: https://github.com/DiscipleTools
 * GitHub Plugin URI: https://github.com/cairocoder01/dt-signal-bot
 * Requires at least: 4.7.0
 * Requires PHP: 8.2
 * Tested up to: 6.9
 *
 * @package Disciple_Tools
 * @link    https://github.com/DiscipleTools
 * @license GPL-2.0 or later
 *          https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

define( 'DT_SIGNAL_BOT_DIR', plugin_dir_path( __FILE__ ) );
define( 'DT_SIGNAL_BOT_URL', plugin_dir_url( __FILE__ ) );

/*
 * Classes with no theme dependency are loaded right away. The session token check has to be
 * registered on `determine_current_user` before anything asks for the current user, which can
 * happen before the theme loads.
 */
require_once DT_SIGNAL_BOT_DIR . 'includes/class-settings.php';
require_once DT_SIGNAL_BOT_DIR . 'includes/class-aci.php';
require_once DT_SIGNAL_BOT_DIR . 'includes/class-schema.php';
require_once DT_SIGNAL_BOT_DIR . 'includes/class-audit.php';
require_once DT_SIGNAL_BOT_DIR . 'includes/class-throttle.php';
require_once DT_SIGNAL_BOT_DIR . 'includes/class-codes.php';
require_once DT_SIGNAL_BOT_DIR . 'includes/class-link-events.php';
require_once DT_SIGNAL_BOT_DIR . 'includes/class-links.php';
require_once DT_SIGNAL_BOT_DIR . 'includes/class-session-tokens.php';
require_once DT_SIGNAL_BOT_DIR . 'includes/class-session-auth.php';

DT_Signal_Bot_Session_Auth::register();

/**
 * Gets the instance of the `DT_Signal_Bot` class.
 *
 * @return object|bool
 */
function dt_signal_bot() {
    $dt_signal_bot_required_dt_theme_version = '1.19';
    $wp_theme = wp_get_theme();
    $version = $wp_theme->version;

    /*
     * Check if the Disciple.Tools theme is loaded and is the latest required version
     */
    $is_theme_dt = class_exists( 'Disciple_Tools' );
    if ( $is_theme_dt && version_compare( $version, $dt_signal_bot_required_dt_theme_version, '<' ) ) {
        add_action( 'admin_notices', 'dt_signal_bot_hook_admin_notice' );
        add_action( 'wp_ajax_dismissed_notice_handler', 'dt_hook_ajax_notice_handler' );
        return false;
    }
    if ( !$is_theme_dt ){
        return false;
    }
    /**
     * Load useful function from the theme
     */
    if ( !defined( 'DT_FUNCTIONS_READY' ) ){
        require_once get_template_directory() . '/dt-core/global-functions.php';
    }

    return DT_Signal_Bot::instance();
}
add_action( 'after_setup_theme', 'dt_signal_bot', 20 );

//register the D.T Plugin
add_filter( 'dt_plugins', function ( $plugins ){
    $plugin_data = get_file_data( __FILE__, [ 'Version' => 'Version', 'Plugin Name' => 'Plugin Name' ], false );
    $plugins['dt-signal-bot'] = [
        'plugin_url' => trailingslashit( plugin_dir_url( __FILE__ ) ),
        'version' => $plugin_data['Version'] ?? null,
        'name' => $plugin_data['Plugin Name'] ?? null,
    ];
    return $plugins;
});

/**
 * Singleton class for setting up the plugin.
 */
class DT_Signal_Bot {

    private static $_instance = null;
    public static function instance() {
        if ( is_null( self::$_instance ) ) {
            self::$_instance = new self();
        }
        return self::$_instance;
    }

    private function __construct() {
        DT_Signal_Bot_Schema::maybe_install();

        require_once DT_SIGNAL_BOT_DIR . 'includes/class-site-link.php';
        require_once DT_SIGNAL_BOT_DIR . 'includes/class-permissions.php';
        require_once DT_SIGNAL_BOT_DIR . 'includes/class-user-hooks.php';
        require_once DT_SIGNAL_BOT_DIR . 'includes/class-cron.php';
        require_once DT_SIGNAL_BOT_DIR . 'rest-api/class-bot-endpoints.php';
        require_once DT_SIGNAL_BOT_DIR . 'rest-api/class-manage-endpoints.php';
        require_once DT_SIGNAL_BOT_DIR . 'ui/class-ui.php';

        DT_Signal_Bot_Site_Link::instance();
        DT_Signal_Bot_Permissions::instance();
        DT_Signal_Bot_User_Hooks::instance();
        DT_Signal_Bot_Cron::instance();
        DT_Signal_Bot_Bot_Endpoints::instance();
        DT_Signal_Bot_Manage_Endpoints::instance();
        DT_Signal_Bot_UI::instance();

        if ( is_admin() ) {
            require_once DT_SIGNAL_BOT_DIR . 'admin/class-admin-page.php';
            DT_Signal_Bot_Admin_Page::instance();
        }

        $this->i18n();
    }

    /**
     * Method that runs only when the plugin is activated.
     */
    public static function activation() {
        DT_Signal_Bot_Schema::install();
    }

    /**
     * Method that runs only when the plugin is deactivated.
     */
    public static function deactivation() {
        delete_option( 'dismissed-dt-signal-bot' );
        if ( class_exists( 'DT_Signal_Bot_Cron' ) ) {
            DT_Signal_Bot_Cron::unschedule();
        }
    }

    /**
     * Loads the translation files.
     */
    public function i18n() {
        $domain = 'dt-signal-bot';
        load_plugin_textdomain( $domain, false, trailingslashit( dirname( plugin_basename( __FILE__ ) ) ). 'languages' );
    }

    public function __toString() {
        return 'dt-signal-bot';
    }

    public function __clone() {
        _doing_it_wrong( __FUNCTION__, 'Whoah, partner!', '0.1' );
    }

    public function __wakeup() {
        _doing_it_wrong( __FUNCTION__, 'Whoah, partner!', '0.1' );
    }

    public function __call( $method = '', $args = array() ) {
        _doing_it_wrong( 'dt_signal_bot::' . esc_html( $method ), 'Method does not exist.', '0.1' );
        unset( $method, $args );
        return null;
    }
}


// Register activation hook.
register_activation_hook( __FILE__, [ 'DT_Signal_Bot', 'activation' ] );
register_deactivation_hook( __FILE__, [ 'DT_Signal_Bot', 'deactivation' ] );


if ( ! function_exists( 'dt_signal_bot_hook_admin_notice' ) ) {
    function dt_signal_bot_hook_admin_notice() {
        global $dt_signal_bot_required_dt_theme_version;
        $wp_theme = wp_get_theme();
        $current_version = $wp_theme->version;
        $message = "'Disciple.Tools - Signal Bot' plugin requires 'Disciple.Tools' theme to work. Please activate 'Disciple.Tools' theme or make sure it is latest version.";
        if ( $wp_theme->get_template() === 'disciple-tools-theme' ){
            $message .= ' ' . sprintf( esc_html( 'Current Disciple.Tools version: %1$s, required version: %2$s' ), esc_html( $current_version ), esc_html( $dt_signal_bot_required_dt_theme_version ) );
        }
        // Check if it's been dismissed...
        if ( ! get_option( 'dismissed-dt-signal-bot', false ) ) { ?>
            <div class="notice notice-error notice-dt-signal-bot is-dismissible" data-notice="dt-signal-bot">
                <p><?php echo esc_html( $message );?></p>
            </div>
            <script>
                jQuery(function($) {
                    $( document ).on( 'click', '.notice-dt-signal-bot .notice-dismiss', function () {
                        $.ajax( ajaxurl, {
                            type: 'POST',
                            data: {
                                action: 'dismissed_notice_handler',
                                type: 'dt-signal-bot',
                                security: '<?php echo esc_html( wp_create_nonce( 'wp_rest_dismiss' ) ) ?>'
                            }
                        })
                    });
                });
            </script>
        <?php }
    }
}

/**
 * AJAX handler to store the state of dismissible notices.
 */
if ( !function_exists( 'dt_hook_ajax_notice_handler' ) ){
    function dt_hook_ajax_notice_handler(){
        check_ajax_referer( 'wp_rest_dismiss', 'security' );
        if ( isset( $_POST['type'] ) ){
            $type = sanitize_text_field( wp_unslash( $_POST['type'] ) );
            update_option( 'dismissed-' . $type, true );
        }
    }
}

/**
 * Check for plugin updates even when the active theme is not Disciple.Tools
 */
add_action( 'plugins_loaded', function (){
    if ( ( is_admin() || wp_doing_cron() ) && !( is_multisite() && class_exists( 'DT_Multisite' ) ) ){
        // Check for plugin updates
        if ( ! class_exists( 'Puc_v4_Factory' ) ) {
            if ( file_exists( get_template_directory() . '/dt-core/libraries/plugin-update-checker/plugin-update-checker.php' ) ){
                require( get_template_directory() . '/dt-core/libraries/plugin-update-checker/plugin-update-checker.php' );
            }
        }
        if ( class_exists( 'Puc_v4_Factory' ) ){
            Puc_v4_Factory::buildUpdateChecker(
                'https://raw.githubusercontent.com/cairocoder01/dt-signal-bot/master/version-control.json',
                __FILE__,
                'dt-signal-bot'
            );
        }
    }
} );
