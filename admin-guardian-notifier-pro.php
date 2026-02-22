<?php
/**
 * Plugin Name: Admin Guardian Notifier Pro
 * Plugin URI: https://youtube.com/@adnanhabib
 * Description: Monitors admin/editor creation and updates, logs actor details (IP/City), and sends email alerts.
 * Version: 1.1.1
 * Requires at least: 5.2
 * Requires PHP: 7.2
 * Author: Freelancer Habib
 * Author URI: http://freelancer.com/u/csehabiburr183
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: admin-guardian-notifier-pro
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AdminGuardianNotifierPro {

    private $table_name;

    public function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'admin_guardian_logs';

        register_activation_hook( __FILE__, array( $this, 'activate' ) );
        add_action( 'admin_menu', array( $this, 'create_menu' ) );
        add_action( 'set_user_role', array( $this, 'catch_role_changes' ), 10, 3 );
        add_action( 'profile_update', array( $this, 'catch_profile_updates' ), 10, 2 );
        add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'add_settings_link' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
        add_action( 'wp_ajax_ag_delete_log', array( $this, 'handle_ajax_delete' ) );

        add_action( 'admin_guardian_daily_cleanup', array( $this, 'handle_log_retention' ) );
        if ( ! wp_next_scheduled( 'admin_guardian_daily_cleanup' ) ) {
            wp_schedule_event( time(), 'daily', 'admin_guardian_daily_cleanup' );
        }
    }

    public function activate() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $this->table_name (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            time datetime DEFAULT '0000-00-00 00:00:00' NOT NULL,
            event varchar(100) NOT NULL,
            target_user varchar(100) NOT NULL,
            target_email varchar(100) NOT NULL,
            target_role varchar(50) NOT NULL,
            actor varchar(100) NOT NULL,
            actor_ip varchar(100) NOT NULL,
            actor_city varchar(100) NOT NULL,
            actor_country varchar(100) NOT NULL,
            PRIMARY KEY  (id)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );

        add_option( 'ag_log_retention', 90 );
    }

    public function enqueue_assets( $hook ) {
        if ( strpos( $hook, 'admin-guardian' ) === false ) {
            return;
        }

        wp_enqueue_script( 'sweetalert2', 'https://cdn.jsdelivr.net/npm/sweetalert2@11', array(), null, true );

        wp_add_inline_script(
            'sweetalert2',
            "document.querySelectorAll('.ag-delete-btn').forEach(button => {
                button.addEventListener('click', function(e) {
                    e.preventDefault();
                    const logId = this.dataset.id;
                    const nonce = this.dataset.nonce;

                    Swal.fire({
                        title: 'Are you sure?',
                        text: 'You won’t be able to revert this!',
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonColor: '#d33', 
                        cancelButtonColor: '#3085d6', 
                        confirmButtonText: 'Yes, delete it!',
                        cancelButtonText: 'Cancel'
                    }).then((result) => {
                        if (result.isConfirmed) {
                            fetch(ajaxurl, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                                body: new URLSearchParams({
                                    action: 'ag_delete_log',
                                    log_id: logId,
                                    _ajax_nonce: nonce
                                })
                            })
                            .then(response => response.json())
                            .then(data => {
                                if (data.success) {
                                    Swal.fire({
                                        title: 'Deleted!',
                                        text: 'The log has been deleted.',
                                        icon: 'success',
                                        confirmButtonColor: '#3085d6'
                                    }).then(() => location.reload());
                                }
                            });
                        }
                    });
                });
            });"
        );

        // Mobile Responsiveness & Button Styling
        wp_add_inline_style(
            'wp-admin',
            ".ag-table-container { overflow-x: auto; -webkit-overflow-scrolling: touch; margin-top: 20px; }
            .ag-delete-btn { outline: none !important; border: none !important; box-shadow: none !important; }
            .ag-delete-btn:focus { outline: none !important; box-shadow: none !important; }
            @media screen and (max-width: 782px) {
                .wp-list-table.fixed { table-layout: auto !important; }
                .wp-list-table th, .wp-list-table td { min-width: 120px; }
            }"
        );
    }

    public function handle_ajax_delete() {
        check_ajax_referer( 'ag_delete_nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error();
        }
        global $wpdb;
        $wpdb->delete( $this->table_name, array( 'id' => intval( $_POST['log_id'] ) ) );
        wp_send_json_success();
    }

    public function handle_log_retention() {
        global $wpdb;
        $days = (int) get_option( 'ag_log_retention', 90 );
        $wpdb->query( $wpdb->prepare( "DELETE FROM $this->table_name WHERE time < DATE_SUB(NOW(), INTERVAL %d DAY)", $days ) );
    }

    private function get_real_ip() {
        return $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'];
    }

    private function get_geo_info( $ip ) {
        $response = wp_remote_get( "https://ipinfo.io/{$ip}/json" );
        $data     = is_wp_error( $response ) ? array() : json_decode( wp_remote_retrieve_body( $response ), true );
        return array(
            'city'    => $data['city'] ?? 'Unknown',
            'country' => $data['country'] ?? 'Unknown',
        );
    }

    public function catch_role_changes( $user_id, $role, $old_roles ) {
        $user = get_userdata( $user_id );
        if ( ! $user ) {
            return;
        }
        if ( in_array( $role, array( 'administrator', 'editor' ) ) ) {
            $event = ( empty( $old_roles ) ) ? 'User Created' : 'Privilege Edited';
            $this->log_and_notify( $user, $event, $role );
        }
    }

    public function catch_profile_updates( $user_id, $old_user_data ) {
        $user = get_userdata( $user_id );
        if ( ! $user ) {
            return;
        }
        if ( array_intersect( array( 'administrator', 'editor' ), (array) $user->roles ) ) {
            if ( did_action( 'user_register' ) === 0 ) {
                $this->log_and_notify( $user, 'Privilege Edited', $user->roles[0] );
            }
        }
    }

    private function log_and_notify( $target, $event, $assigned_role ) {
        global $wpdb;
        $actor      = wp_get_current_user();
        $ip         = $this->get_real_ip();
        $geo        = $this->get_geo_info( $ip );
        $role_label = ucfirst( $assigned_role );

        $wpdb->insert(
            $this->table_name,
            array(
                'time'          => current_time( 'mysql' ),
                'event'         => $event,
                'target_user'   => $target->user_login,
                'target_email'  => $target->user_email,
                'target_role'   => $role_label,
                'actor'         => $actor->user_login ?: 'System',
                'actor_ip'      => $ip,
                'actor_city'    => $geo['city'],
                'actor_country' => $geo['country'],
            )
        );

        $to      = get_option( 'admin_guardian_email', get_option( 'admin_email' ) );
        $subject = "⚠️ Security Alert: $event on " . get_bloginfo( 'name' );
        $msg     = "A security event has occurred.\n\n"
                . "Event: $event\n"
                . "User Name: {$target->user_login}\n"
                . "User Email: {$target->user_email}\n"
                . "Role: $role_label\n"
                . "Actor: " . ( $actor->user_login ?: 'System' ) . "\n"
                . "IP: $ip\n"
                . "Location: {$geo['city']}, {$geo['country']}";

        wp_mail( $to, $subject, $msg );
    }

    public function create_menu() {
        add_menu_page( 'Admin Guardian', 'Admin Guardian', 'manage_options', 'admin-guardian', array( $this, 'ui_page' ), 'dashicons-shield' );
    }

    public function add_settings_link( $links ) {
        array_unshift( $links, '<a href="admin.php?page=admin-guardian&tab=settings">Settings</a>' );
        return $links;
    }

    public function ui_page() {
        global $wpdb;
        $tab = $_GET['tab'] ?? 'logs';

        if ( isset( $_POST['save_ag_settings'] ) ) {
            update_option( 'admin_guardian_email', sanitize_text_field( $_POST['notify_email'] ) );
            update_option( 'ag_log_retention', intval( $_POST['retention'] ) );
            echo '<div class="updated"><p>Settings saved.</p></div>';
        }

        echo '<div class="wrap">';
        echo '<h1>Admin Guardian Pro</h1>';
        echo '<h2 class="nav-tab-wrapper">';
        echo '<a href="?page=admin-guardian&tab=logs" class="nav-tab ' . ( 'logs' === $tab ? 'nav-tab-active' : '' ) . '">Audit Logs</a>';
        echo '<a href="?page=admin-guardian&tab=settings" class="nav-tab ' . ( 'settings' === $tab ? 'nav-tab-active' : '' ) . '">Settings</a>';
        echo '</h2>';

        if ( 'settings' === $tab ) {
            $this->render_settings_tab();
        } else {
            echo '<div class="ag-table-container">';
            $this->render_logs_tab();
            echo '</div>';
        }
        echo '</div>';
    }

    private function render_settings_tab() {
        ?>
        <form method="POST">
            <table class="form-table">
                <tr>
                    <th>Notification Recipients</th>
                    <td>
                        <input type="text" name="notify_email" value="<?php echo esc_attr( get_option( 'admin_guardian_email' ) ); ?>" class="regular-text">
                        <p class="description">Comma-separated emails. Leave empty to fall back to site admin email.</p>
                    </td>
                </tr>
                <tr>
                    <th>Log Retention (days)</th>
                    <td>
                        <input type="number" name="retention" value="<?php echo (int) get_option( 'ag_log_retention' ); ?>" class="small-text">
                        <p class="description">Automatically deletes logs older than this (daily cron).</p>
                    </td>
                </tr>
            </table>
            <input type="submit" name="save_ag_settings" class="button button-primary" value="Save Settings">
        </form>
        <?php
    }

    private function render_logs_tab() {
        global $wpdb;
        $logs = $wpdb->get_results( "SELECT * FROM $this->table_name ORDER BY id DESC" );
        ?>
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th>Date/Time</th>
                    <th>Event</th>
                    <th>Username</th>
                    <th>User Email</th>
                    <th>User Role</th>
                    <th>Actor</th>
                    <th>IP / City</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if ( empty( $logs ) ) : ?>
                    <tr><td colspan="8">No logs found.</td></tr>
                <?php else : ?>
                    <?php foreach ( $logs as $l ) : ?>
                        <?php $nonce = wp_create_nonce( 'ag_delete_nonce' ); ?>
                        <tr>
                            <td><?php echo esc_html( $l->time ); ?></td>
                            <td><strong><?php echo esc_html( $l->event ); ?></strong></td>
                            <td><?php echo esc_html( $l->target_user ); ?></td>
                            <td><?php echo esc_html( $l->target_email ); ?></td>
                            <td><?php echo esc_html( $l->target_role ); ?></td>
                            <td><?php echo esc_html( $l->actor ); ?></td>
                            <td><?php echo esc_html( $l->actor_ip ); ?><br><small><?php echo esc_html( $l->actor_city . ', ' . $l->actor_country ); ?></small></td>
                            <td>
                                <a href="#" class="ag-delete-btn" data-id="<?php echo esc_attr( $l->id ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" style="background:#ff0000; color:#fff; padding:6px 12px; text-decoration:none; border-radius:4px; font-weight:bold; display:inline-block;">Delete</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
        <?php
    }
}
new AdminGuardianNotifierPro();