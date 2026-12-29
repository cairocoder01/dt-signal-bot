<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * The Link Signal panel: on a user's page in User Management (for `manage_signal_bot` holders)
 * and on each user's own Settings page.
 */
class DT_Signal_Bot_UI {

    private static $_instance = null;
    public static function instance() {
        if ( is_null( self::$_instance ) ) {
            self::$_instance = new self();
        }
        return self::$_instance;
    }

    public function __construct() {
        if ( !function_exists( 'dt_get_url_path' ) || ( function_exists( 'dt_is_rest' ) && dt_is_rest() ) ) {
            return;
        }
        $url_path = dt_get_url_path();
        if ( strpos( $url_path, 'user-management/user' ) === 0 ) {
            add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_user_management' ], 100 );
        }
        if ( 'settings' === $url_path ) {
            add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_settings' ], 100 );
            add_action( 'dt_profile_settings_page_menu', [ $this, 'settings_menu' ], 100, 4 );
            add_action( 'dt_profile_settings_page_sections', [ $this, 'settings_section' ], 100, 4 );
        }
    }

    public function enqueue_user_management() {
        if ( !current_user_can( DT_Signal_Bot_Settings::CAPABILITY ) ) {
            return;
        }
        $this->enqueue_panel_script();
        $deps = [ 'dt-signal-bot-panel', 'jquery' ];
        if ( wp_script_is( 'dt_dispatcher_tools', 'registered' ) ) {
            $deps[] = 'dt_dispatcher_tools'; // the theme's user-management.js, which defines open_user_modal
        }
        wp_enqueue_script( 'dt-signal-bot-user-management', DT_SIGNAL_BOT_URL . 'ui/user-management.js', $deps, filemtime( DT_SIGNAL_BOT_DIR . 'ui/user-management.js' ), true );
    }

    public function enqueue_settings() {
        if ( !current_user_can( 'access_disciple_tools' ) ) {
            return;
        }
        $this->enqueue_panel_script();
    }

    private function enqueue_panel_script() {
        wp_enqueue_script( 'dt-signal-bot-panel', DT_SIGNAL_BOT_URL . 'ui/signal-link-panel.js', [], filemtime( DT_SIGNAL_BOT_DIR . 'ui/signal-link-panel.js' ), true );
        wp_localize_script( 'dt-signal-bot-panel', 'dtSignalBot', [
            'root' => esc_url_raw( rest_url( 'dt-signal-bot/v1/' ) ),
            'nonce' => wp_create_nonce( 'wp_rest' ),
            'current_user_id' => get_current_user_id(),
            'bot_link' => DT_Signal_Bot_Settings::bot_link(),
            // Stored HTML-escaped; the panel only ever uses it as text.
            'site_name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
            'translations' => self::translations(),
        ] );
    }

    public static function translations(): array {
        return [
            'title' => __( 'Signal', 'dt-signal-bot' ),
            'loading' => __( 'Loading…', 'dt-signal-bot' ),
            'status_none' => __( 'Not linked to Signal.', 'dt-signal-bot' ),
            'status_pending' => __( 'Activation code issued by %1$s. It expires %2$s.', 'dt-signal-bot' ),
            'status_active' => __( 'Linked to Signal on %1$s (code issued by %2$s).', 'dt-signal-bot' ),
            'status_revoked' => __( 'Unlinked on %1$s by %2$s.', 'dt-signal-bot' ),
            'status_new_code_pending' => __( 'A new activation code is pending; it expires %s. When it is used, it replaces the current Signal account.', 'dt-signal-bot' ),
            'user_not_enabled' => __( 'This user does not have access to Disciple.Tools on this site, so they cannot be linked.', 'dt-signal-bot' ),
            'feature_disabled' => __( 'The Signal bot is turned off on this site.', 'dt-signal-bot' ),
            'system' => __( 'the system', 'dt-signal-bot' ),
            'create_code' => __( 'Link Signal', 'dt-signal-bot' ),
            'create_new_code' => __( 'Create a new code', 'dt-signal-bot' ),
            'cancel_code' => __( 'Cancel code', 'dt-signal-bot' ),
            'unlink' => __( 'Unlink Signal', 'dt-signal-bot' ),
            'confirm_replace_code' => __( 'This cancels the code that is already pending. Continue?', 'dt-signal-bot' ),
            'confirm_unlink' => __( 'Unlink this Signal account? The bot will stop acting for this user and will tell the Signal account it was unlinked.', 'dt-signal-bot' ),
            'code_heading' => __( 'Activation code', 'dt-signal-bot' ),
            'code_expires' => __( 'Expires %s.', 'dt-signal-bot' ),
            'code_warning' => __( 'This code is shown only once. Give it to the person in person or over a channel you trust, never through the Signal bot itself. They link their account by sending this code to the bot on Signal.', 'dt-signal-bot' ),
            'code_warning_self' => __( 'This code is shown only once. Send it to the Signal bot from the Signal account you want to link.', 'dt-signal-bot' ),
            'message_label' => __( 'Message to send', 'dt-signal-bot' ),
            /* translators: 1: site name, 2: link to the bot on Signal, 3: activation code, 4: expiry date and time */
            'message' => __( 'You can now use %1$s through Signal.

1. Open this link to message the bot: %2$s
2. Send it this code: %3$s

The code works once and expires %4$s. Don\'t share it with anyone.', 'dt-signal-bot' ),
            'copy_message' => __( 'Copy message', 'dt-signal-bot' ),
            'copied' => __( 'Copied', 'dt-signal-bot' ),
            'copy_failed' => __( 'Could not copy. Select the message and copy it yourself.', 'dt-signal-bot' ),
            'open_signal' => __( 'Open the bot in Signal', 'dt-signal-bot' ),
            'error' => __( 'Something went wrong. Please try again.', 'dt-signal-bot' ),
        ];
    }

    public function settings_menu( $dt_user, $dt_user_meta, $dt_user_contact_id, $contact_fields ) {
        ?>
        <li><a href="#dt_signal_bot_settings"><?php esc_html_e( 'Signal', 'dt-signal-bot' ) ?></a></li>
        <?php
    }

    public function settings_section( $dt_user, $dt_user_meta, $dt_user_contact_id, $contact_fields ) {
        ?>
        <div class="cell bordered-box" id="dt_signal_bot_settings" data-magellan-target="dt_signal_bot_settings">
            <span class="section-header"><?php esc_html_e( 'Signal', 'dt-signal-bot' ) ?></span>
            <hr/>
            <p><?php esc_html_e( 'Link your Signal account to use Disciple.Tools by sending messages to the Signal bot.', 'dt-signal-bot' ) ?></p>
            <div class="dt-signal-bot-panel" data-user-id="<?php echo esc_attr( get_current_user_id() ) ?>"></div>
        </div>
        <?php
    }
}
