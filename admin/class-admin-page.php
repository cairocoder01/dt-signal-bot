<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * Extensions (D.T) → Signal Bot: the feature switch, code lifetime, session revocation, setup
 * notes and the list of linked users.
 */
class DT_Signal_Bot_Admin_Page {

    public $token = 'dt_signal_bot';

    /** Whether the notice process_form() returned is about a problem. */
    public $notice_is_error = false;

    private static $_instance = null;
    public static function instance() {
        if ( is_null( self::$_instance ) ) {
            self::$_instance = new self();
        }
        return self::$_instance;
    }

    public function __construct() {
        add_action( 'admin_menu', [ $this, 'register_menu' ] );
    }

    public function register_menu() {
        $title = __( 'Signal Bot', 'dt-signal-bot' );
        add_submenu_page( 'dt_extensions', $title, $title, 'manage_dt', $this->token, [ $this, 'content' ] );
    }

    /**
     * Menu stub. Replaced when Disciple.Tools Theme fully loads.
     */
    public function extensions_menu() {}

    /**
     * Applies a submitted settings form. Public for tests.
     *
     * @param array $post Unslashed form values.
     * @return string|null A notice to show, or null when nothing was submitted.
     */
    public function process_form( array $post ): ?string {
        $this->notice_is_error = false;
        if ( !current_user_can( 'manage_dt' ) ) {
            return null;
        }
        if ( isset( $post['dt_signal_bot_save'] ) ) {
            if ( isset( $post['bot_link'] ) ) {
                $old_link = DT_Signal_Bot_Settings::bot_link();
                if ( !DT_Signal_Bot_Settings::set_bot_link( $post['bot_link'] ) ) {
                    $this->notice_is_error = true;
                    return __( 'Nothing was saved: that is not a link Signal can open. A username link has 64 letters and numbers that Signal generates after https://signal.me/#eu/, not the username itself: copy the whole link from Signal. A phone number link looks like https://signal.me/#p/+15550100123.', 'dt-signal-bot' );
                }
                if ( DT_Signal_Bot_Settings::bot_link() !== $old_link ) {
                    DT_Signal_Bot_Audit::log( 'settings', 0, 'Bot Signal link changed' );
                }
            }
            $was_enabled = DT_Signal_Bot_Settings::is_enabled();
            $enabled = !empty( $post['enabled'] );
            DT_Signal_Bot_Settings::set_enabled( $enabled );
            DT_Signal_Bot_Settings::set_code_ttl_hours( (int) ( $post['code_ttl_hours'] ?? DT_Signal_Bot_Settings::DEFAULT_CODE_TTL_HOURS ) );
            if ( $was_enabled !== $enabled ) {
                DT_Signal_Bot_Audit::log( 'settings', 0, $enabled ? 'Signal bot turned on' : 'Signal bot turned off' );
            }
            return __( 'Settings saved.', 'dt-signal-bot' );
        }
        if ( isset( $post['dt_signal_bot_rotate'] ) ) {
            DT_Signal_Bot_Session_Tokens::rotate_secret();
            DT_Signal_Bot_Audit::log( 'settings', 0, 'All session tokens revoked' );
            return __( 'All bot sessions were revoked. The bot gets new ones automatically.', 'dt-signal-bot' );
        }
        return null;
    }

    public function content() {
        if ( !current_user_can( 'manage_dt' ) ) {
            wp_die( 'You do not have sufficient permissions to access this page.' );
        }

        $notice = null;
        if ( isset( $_POST['dt_signal_bot_nonce'] ) && wp_verify_nonce( sanitize_key( wp_unslash( $_POST['dt_signal_bot_nonce'] ) ), 'dt_signal_bot_settings' ) ) {
            $post = [
                'dt_signal_bot_save' => isset( $_POST['dt_signal_bot_save'] ) ? 1 : null,
                'dt_signal_bot_rotate' => isset( $_POST['dt_signal_bot_rotate'] ) ? 1 : null,
                'enabled' => !empty( $_POST['enabled'] ),
                'code_ttl_hours' => isset( $_POST['code_ttl_hours'] ) ? absint( wp_unslash( $_POST['code_ttl_hours'] ) ) : null,
                'bot_link' => isset( $_POST['bot_link'] ) ? sanitize_text_field( wp_unslash( $_POST['bot_link'] ) ) : null,
            ];
            $notice = $this->process_form( array_filter( $post, function ( $v ) {
                return $v !== null;
            } ) );
        }
        ?>
        <div class="wrap">
            <h2><?php esc_html_e( 'Signal Bot', 'dt-signal-bot' ) ?></h2>
            <?php if ( $notice ) : ?>
                <div class="notice <?php echo esc_attr( $this->notice_is_error ? 'notice-error' : 'notice-success' ) ?>"><p><?php echo esc_html( $notice ) ?></p></div>
            <?php endif; ?>

            <form method="post">
                <?php wp_nonce_field( 'dt_signal_bot_settings', 'dt_signal_bot_nonce' ) ?>
                <table class="widefat striped" style="max-width: 900px">
                    <thead><tr><th colspan="2"><?php esc_html_e( 'Settings', 'dt-signal-bot' ) ?></th></tr></thead>
                    <tbody>
                    <tr>
                        <td style="width: 260px"><label for="dt-signal-bot-enabled"><?php esc_html_e( 'Signal bot enabled', 'dt-signal-bot' ) ?></label></td>
                        <td>
                            <input type="checkbox" id="dt-signal-bot-enabled" name="enabled" value="1" <?php checked( DT_Signal_Bot_Settings::is_enabled() ) ?>>
                            <p class="description"><?php esc_html_e( 'When off, the bot endpoints refuse every request, session tokens stop working and no activation codes can be created. Existing links are kept.', 'dt-signal-bot' ) ?></p>
                        </td>
                    </tr>
                    <tr>
                        <td><label for="dt-signal-bot-ttl"><?php esc_html_e( 'Activation codes expire after (hours)', 'dt-signal-bot' ) ?></label></td>
                        <td>
                            <input type="number" id="dt-signal-bot-ttl" name="code_ttl_hours" min="1" max="<?php echo esc_attr( DT_Signal_Bot_Settings::MAX_CODE_TTL_HOURS ) ?>" value="<?php echo esc_attr( DT_Signal_Bot_Settings::code_ttl_hours() ) ?>">
                            <p class="description"><?php esc_html_e( 'Default 72 hours, at most 7 days (168 hours).', 'dt-signal-bot' ) ?></p>
                        </td>
                    </tr>
                    <tr>
                        <td><label for="dt-signal-bot-link"><?php esc_html_e( 'Bot\'s Signal link', 'dt-signal-bot' ) ?></label></td>
                        <td>
                            <input type="text" id="dt-signal-bot-link" name="bot_link" class="large-text" placeholder="https://signal.me/#eu/…" value="<?php echo esc_attr( DT_Signal_Bot_Settings::bot_link() ) ?>">
                            <p class="description"><?php esc_html_e( 'Opens a Signal chat with the bot. When set, a new activation code comes with a message to copy and send to the person. Use the bot account\'s username link, copied from Signal (https://signal.me/#eu/ and a long code, not the username itself), or https://signal.me/#p/ followed by its phone number, such as +15550100123, which shows the number to everyone who gets the message.', 'dt-signal-bot' ) ?></p>
                        </td>
                    </tr>
                    <tr>
                        <td colspan="2">
                            <button type="submit" name="dt_signal_bot_save" class="button button-primary"><?php esc_html_e( 'Save', 'dt-signal-bot' ) ?></button>
                            <button type="submit" name="dt_signal_bot_rotate" class="button" style="margin-left: 1em"><?php esc_html_e( 'Revoke all bot sessions', 'dt-signal-bot' ) ?></button>
                        </td>
                    </tr>
                    </tbody>
                </table>
            </form>

            <h3><?php esc_html_e( 'Setup', 'dt-signal-bot' ) ?></h3>
            <ol style="max-width: 900px">
                <li><?php esc_html_e( 'Create a site link (Admin → Site Links) with the connection type "Signal Bot". Restrict it to the bot server\'s IP address if you can, and use HTTPS.', 'dt-signal-bot' ) ?></li>
                <li><?php esc_html_e( 'Give the bot server the site link token and the two site URLs exactly as entered on the site link.', 'dt-signal-bot' ) ?></li>
                <li><?php esc_html_e( 'On a user\'s page in User Management, use "Link Signal" to create a one-time activation code. Give it to the person in person or over a channel you trust; they send it to the bot on Signal.', 'dt-signal-bot' ) ?></li>
            </ol>
            <p style="max-width: 900px"><?php esc_html_e( 'Administrators can link users. Other roles need the "Manage Signal Bot links" capability, which also lets them link their own Signal account to another user and act as that user: grant it only to people already trusted with those users\' data.', 'dt-signal-bot' ) ?></p>

            <h3><?php esc_html_e( 'Linked users', 'dt-signal-bot' ) ?></h3>
            <?php $this->linked_users_table(); ?>
        </div>
        <?php
    }

    private function linked_users_table() {
        $user_ids = DT_Signal_Bot_Links::linked_user_ids();
        if ( empty( $user_ids ) ) {
            echo '<p>' . esc_html__( 'No users are linked yet.', 'dt-signal-bot' ) . '</p>';
            return;
        }
        ?>
        <table class="widefat striped" style="max-width: 900px">
            <thead>
            <tr>
                <th><?php esc_html_e( 'User', 'dt-signal-bot' ) ?></th>
                <th><?php esc_html_e( 'Linked', 'dt-signal-bot' ) ?></th>
                <th><?php esc_html_e( 'Code issued by', 'dt-signal-bot' ) ?></th>
                <th><?php esc_html_e( 'Access', 'dt-signal-bot' ) ?></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ( $user_ids as $user_id ) :
                $user = get_userdata( $user_id );
                $status = DT_Signal_Bot_Links::status( $user_id );
                ?>
                <tr>
                    <td><a href="<?php echo esc_url( home_url( 'user-management/user/' . $user_id ) ) ?>"><?php echo esc_html( $user ? $user->display_name : '#' . $user_id ) ?></a></td>
                    <td><?php echo esc_html( $status['linked_at'] ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $status['linked_at'] ) : '' ) ?></td>
                    <td><?php echo esc_html( $status['linked_by']['name'] ?? '' ) ?></td>
                    <td><?php echo $status['enabled'] ? esc_html__( 'Active', 'dt-signal-bot' ) : esc_html__( 'No DT access', 'dt-signal-bot' ) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }
}
