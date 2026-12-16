<?php
namespace CQE;

if (!defined('ABSPATH')) exit;

class Priority_Admin_UI {
    public static function init() {
        add_filter('cqe_admin_tabs', [self::class, 'register_tab'], 20);
        add_action('admin_menu', [self::class, 'menu'], 20);
    }

    public static function register_tab($tabs) {
        $tabs['cqe_user_priority'] = 'User Priority';
        return $tabs;
    }

    public static function menu() {
        add_submenu_page(
            'cqe',
            'User Priority',
            'User Priority',
            'manage_options',
            'cqe_user_priority',
            [self::class, 'render_page']
        );
    }

    public static function render_page() {
        $tab = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : 'dashboard';
        
        echo '<div class="wrap cqe-wrap">';
        echo '<h1>User Priority Addon</h1>';
        \CQE\Admin_UI::render_tabs('cqe_user_priority');
        
        echo '<h2 class="nav-tab-wrapper sub-tabs">';
        echo '<a class="nav-tab ' . ($tab === 'dashboard' ? 'nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=cqe_user_priority&tab=dashboard')) . '">Priority Monitor</a>';
        echo '<a class="nav-tab ' . ($tab === 'manual' ? 'nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=cqe_user_priority&tab=manual')) . '">Manual Priority</a>';
        echo '<a class="nav-tab ' . ($tab === 'settings' ? 'nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=cqe_user_priority&tab=settings')) . '">Settings</a>';
        echo '<a class="nav-tab ' . ($tab === 'analytics' ? 'nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=cqe_user_priority&tab=analytics')) . '">Analytics</a>';
        echo '</h2>';

        switch ($tab) {
            case 'settings':
                self::render_settings_tab();
                break;
            case 'manual':
                self::render_manual_tab();
                break;
            case 'analytics':
                self::render_analytics_tab();
                break;
            default:
                self::render_dashboard_tab();
                break;
        }
        echo '</div>';
    }

    private static function render_dashboard_tab() {
        if (isset($_POST['cqe_remove_priority_user'])) {
            check_admin_referer('cqe_remove_priority_action');
            $uid = (int)$_POST['user_id'];
            Priority_Engine::remove_priority($uid);
            echo '<div class="updated"><p>Priority removed successfully.</p></div>';
        }

        if (isset($_POST['cqe_run_priority_rules'])) {
            check_admin_referer('cqe_run_rules_action');
            Priority_Rules::run_rules();
            echo '<div class="updated"><p>Priority rules executed successfully.</p></div>';
        }

        global $wpdb;
        $settings = get_option('cqe_user_priority_settings', []);
        $enabled = !empty($settings['enabled']);
        $new_user_enabled = !empty($settings['new_user_priority_enabled']);
        
        $active_priority_users = Priority_Engine::get_active_priority_users_count();
        $total_cycles = (int) $wpdb->get_var("
            SELECT SUM(CAST(meta_value AS UNSIGNED)) 
            FROM {$wpdb->usermeta} 
            WHERE meta_key = 'priority_cycles_remaining'
        ");

        echo '<div class="cqe-card">';
        echo '<h2 class="title">User Priority Monitor</h2>';

        // STATUS BAR
        echo '<div class="cqe-status-bar" style="margin-bottom: 20px; padding: 15px; background: #f0f0f1; border-left: 4px solid ' . ($enabled ? '#00a32a' : '#d63638') . ';">';
        echo '<strong>System Status:</strong> ' . ($enabled ? '<span style="color:#00a32a;">ENABLED</span>' : '<span style="color:#d63638;">DISABLED</span>');
        echo ' | <strong>New User Rule:</strong> ' . ($new_user_enabled ? '<span style="color:#00a32a;">ON</span>' : '<span style="color:#d63638;">OFF</span>');
        
        echo '<form method="post" style="display:inline-block; margin-left: 20px;">';
        wp_nonce_field('cqe_run_rules_action');
        echo '<button type="submit" name="cqe_run_priority_rules" class="button button-secondary">Run Priority Rules Now</button>';
        echo '</form>';

        if (!$enabled) {
            echo ' <p style="margin: 10px 0 0 0;"><a href="' . esc_url(admin_url('admin.php?page=cqe_user_priority&tab=settings')) . '" class="button button-small">Go to Settings to Enable</a></p>';
        }
        echo '</div>';

        echo '<div class="cqe-metrics" style="margin-bottom: 30px;">';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($active_priority_users) . '</div><div class="cqe-metric__label">Total Priority Users</div></div>';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($total_cycles) . '</div><div class="cqe-metric__label">Active Priority Cycles</div></div>';
        echo '</div>';

        // Fetch users with priority cycles remaining
        $priority_users = $wpdb->get_results("
            SELECT 
                u.ID as user_id, 
                u.display_name, 
                um_rem.meta_value as cycles_remaining,
                um_time.meta_value as created_time,
                um_src.meta_value as source
            FROM {$wpdb->users} u
            JOIN {$wpdb->usermeta} um_rem ON (u.ID = um_rem.user_id AND um_rem.meta_key = 'priority_cycles_remaining')
            LEFT JOIN {$wpdb->usermeta} um_time ON (u.ID = um_time.user_id AND um_time.meta_key = 'priority_created_time')
            LEFT JOIN {$wpdb->usermeta} um_src ON (u.ID = um_src.user_id AND um_src.meta_key = 'priority_rule_source')
            WHERE CAST(um_rem.meta_value AS UNSIGNED) > 0
            ORDER BY um_time.meta_value ASC, u.ID ASC
            LIMIT 100
        ");

        echo '<h3 class="title">Active Priority Monitor Queue</h3>';
        if (empty($priority_users)) {
            echo '<div style="padding: 20px; background: #fff8e5; border-left: 4px solid #ffb900;">';
            echo '<p><strong>No users currently in the priority rotation.</strong></p>';
            echo '<p>To see users here, you must either:</p>';
            echo '<ul>';
            echo '<li>Enable "New User Rule" in Settings (automatically gives priority to users with 0 cycles)</li>';
            echo '<li>Manually assign priority to users via the "Manual Priority" tab</li>';
            echo '</ul>';
            echo '</div>';
        } else {
            echo '<div class="cqe-table-wrap"><table class="widefat striped"><thead><tr>';
            echo '<th>User</th><th>Cycles Left</th><th>Priority Granted</th><th>Source</th><th>Actions</th>';
            echo '</tr></thead><tbody>';
            foreach ($priority_users as $u) {
                echo '<tr>';
                echo '<td><strong>' . esc_html($u->display_name) . '</strong><br><small>ID: #' . (int)$u->user_id . '</small></td>';
                echo '<td><span class="cqe-status-badge status-active">' . (int)$u->cycles_remaining . ' Cycles</span></td>';
                echo '<td>' . esc_html($u->created_time ?: '--') . '</td>';
                echo '<td><code style="text-transform: uppercase; font-size: 10px;">' . esc_html($u->source ?: 'manual') . '</code></td>';
                echo '<td>';
                echo '<form method="post" style="display:inline;" onsubmit="return confirm(\'Are you sure?\');">';
                wp_nonce_field('cqe_remove_priority_action');
                echo '<input type="hidden" name="user_id" value="' . (int)$u->user_id . '">';
                echo '<button type="submit" name="cqe_remove_priority_user" class="button button-link-delete">Remove</button>';
                echo '</form>';
                echo '</td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div>';
    }

    private static function render_settings_tab() {
        if (isset($_POST['cqe_priority_settings_save'])) {
            check_admin_referer('cqe_priority_settings_action');
            $settings = get_option('cqe_user_priority_settings', []);
            $settings['enabled'] = isset($_POST['priority_enabled']) ? 1 : 0;
            $settings['max_priority_slots_per_cycle'] = (int)$_POST['max_priority_slots'];
            $settings['new_user_priority_enabled'] = isset($_POST['new_user_priority_enabled']) ? 1 : 0;
            $settings['new_user_priority_cycles'] = (int)$_POST['new_user_priority_cycles'];
            $settings['analytics_enabled'] = isset($_POST['analytics_enabled']) ? 1 : 0;
            update_option('cqe_user_priority_settings', $settings, false);
            echo '<div class="updated"><p>Priority settings saved!</p></div>';
        }

        $settings = get_option('cqe_user_priority_settings', []);
        $enabled = !empty($settings['enabled']);
        $max_slots = isset($settings['max_priority_slots_per_cycle']) ? (int)$settings['max_priority_slots_per_cycle'] : 2;
        $new_user_enabled = !empty($settings['new_user_priority_enabled']);
        $new_user_cycles = isset($settings['new_user_priority_cycles']) ? (int)$settings['new_user_priority_cycles'] : 2;
        $analytics = !empty($settings['analytics_enabled']);
        ?>
        <div class="card">
            <h3>General Priority Settings</h3>
            <form method="post">
                <?php wp_nonce_field('cqe_priority_settings_action'); ?>
                <table class="form-table">
                    <tr>
                        <th>Enable Priority System</th>
                        <td>
                            <input type="checkbox" name="priority_enabled" value="1" <?php checked($enabled); ?>>
                            <span class="description">Globally enable or disable the User Priority system</span>
                        </td>
                    </tr>
                    <tr>
                        <th>Max Priority Slots Per Cycle</th>
                        <td>
                            <input type="number" name="max_priority_slots" value="<?php echo esc_attr($max_slots); ?>" min="1" max="100">
                            <span class="description">Maximum number of priority users allowed at the front of each cycle</span>
                        </td>
                    </tr>
                    <tr>
                        <th colspan="2" style="padding: 20px 0 10px 0; border-bottom: 1px solid #eee;">
                            <h4 style="margin: 0;">Automated: New User Priority</h4>
                        </th>
                    </tr>
                    <tr>
                        <th>Enable New User Rule</th>
                        <td>
                            <input type="checkbox" name="new_user_priority_enabled" value="1" <?php checked($new_user_enabled); ?>>
                            <span class="description">Automatically give priority to new users (0 cycles)</span>
                        </td>
                    </tr>
                    <tr>
                        <th>New User Priority Cycles</th>
                        <td>
                            <input type="number" name="new_user_priority_cycles" value="<?php echo esc_attr($new_user_cycles); ?>" min="1">
                            <span class="description">How many priority cycles to give to new users</span>
                        </td>
                    </tr>
                    <tr>
                        <th colspan="2" style="padding: 20px 0 10px 0; border-bottom: 1px solid #eee;">
                            <h4 style="margin: 0;">Analytics Settings</h4>
                        </th>
                    </tr>
                    <tr>
                        <th>Enable Analytics Tracking</th>
                        <td>
                            <input type="checkbox" name="analytics_enabled" value="1" <?php checked($analytics); ?>>
                            <span class="description">Log priority movements for the Analytics tab</span>
                        </td>
                    </tr>
                </table>
                <p class="submit"><input type="submit" name="cqe_priority_settings_save" class="button button-primary" value="Save Settings"></p>
            </form>
        </div>
        <?php
    }

    private static function render_manual_tab() {
        if (isset($_POST['cqe_manual_priority_submit'])) {
            check_admin_referer('cqe_manual_priority_action');
            $target_type = sanitize_text_field($_POST['target_type']);
            $cycles = (int)$_POST['priority_cycles'];
            $target_value = '';
            $filters = [];

            if ($target_type === 'single') {
                $target_value = (int)$_POST['user_id'];
            } elseif ($target_type === 'range') {
                $start = (int)$_POST['user_id_start'];
                $end = (int)$_POST['user_id_end'];
                $target_value = $start . '-' . $end;
            } elseif ($target_type === 'all') {
                if (isset($_POST['filter_max_cycles_enabled']) && !empty($_POST['filter_max_cycles'])) {
                    $filters['max_cycles'] = (int)$_POST['filter_max_cycles'];
                }
            }

            if ($cycles > 0) {
                $count = Priority_Engine::set_priority_bulk($target_type, $target_value, $cycles, 'manual_admin', $filters);
                echo '<div class="updated"><p>Priority assigned to ' . $count . ' users successfully!</p></div>';
            }
        }
        ?>
        <div class="card">
            <h3>Assign Manual Priority</h3>
            <form method="post" id="priority-manual-form">
                <?php wp_nonce_field('cqe_manual_priority_action'); ?>
                <table class="form-table">
                    <tr>
                        <th>Apply To</th>
                        <td>
                            <select name="target_type" id="target_type" onchange="toggleTargetFields()">
                                <option value="single">Single User ID</option>
                                <option value="range">User ID Range</option>
                                <option value="all">All Users</option>
                            </select>
                        </td>
                    </tr>
                    <tr id="row-single">
                        <th>User ID</th>
                        <td><input type="number" name="user_id"></td>
                    </tr>
                    <tr id="row-range" style="display:none;">
                        <th>ID Range</th>
                        <td>
                            From: <input type="number" name="user_id_start" style="width:100px;"> 
                            To: <input type="number" name="user_id_end" style="width:100px;">
                        </td>
                    </tr>
                    <tr id="row-all-filters" style="display:none;">
                        <th>Filter: Cycle Count</th>
                        <td>
                            <input type="checkbox" name="filter_max_cycles_enabled" value="1"> 
                            Only users with less than <input type="number" name="filter_max_cycles" value="5" style="width:60px;"> cycles
                        </td>
                    </tr>
                    <tr>
                        <th>Priority Cycles</th>
                        <td><input type="number" name="priority_cycles" value="6" min="1" required></td>
                    </tr>
                </table>
                <p class="submit"><input type="submit" name="cqe_manual_priority_submit" class="button button-primary" value="Assign Priority"></p>
            </form>
            <script>
            function toggleTargetFields() {
                var type = document.getElementById('target_type').value;
                document.getElementById('row-single').style.display = (type === 'single') ? '' : 'none';
                document.getElementById('row-range').style.display = (type === 'range') ? '' : 'none';
                document.getElementById('row-all-filters').style.display = (type === 'all') ? '' : 'none';
            }
            </script>
        </div>
        <?php
    }

    private static function render_analytics_tab() {
        ?>
        <div class="card">
            <h3>Priority Analytics</h3>
            <p>Tracking performance and effectiveness of priority campaigns.</p>
        </div>
        <?php
    }
}
