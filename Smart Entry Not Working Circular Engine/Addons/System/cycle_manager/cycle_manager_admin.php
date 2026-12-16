<?php
namespace CQE;

if (!defined('ABSPATH')) exit;

class Cycle_Manager_Admin {
    public static function init() {
        add_filter('cqe_admin_tabs', [self::class, 'register_tab'], 40);
        add_action('admin_menu', [self::class, 'menu'], 45);
    }

    public static function register_tab($tabs) {
        $tabs['cqe_cycle_manager'] = 'Cycle Manager';
        return $tabs;
    }

    public static function menu() {
        add_submenu_page(
            'cqe',
            'Cycle Manager',
            'Cycle Manager',
            'manage_options',
            'cqe_cycle_manager',
            [self::class, 'render_page']
        );
    }

    public static function render_page() {
        $tab = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : 'settings';

        if (isset($_POST['cqe_cycle_manager_save'])) {
            check_admin_referer('cqe_cycle_manager_action');
            $settings = [
                'enabled' => isset($_POST['enabled']) ? 1 : 0,
                'limit_day' => (int)$_POST['limit_day'],
                'limit_week' => (int)$_POST['limit_week'],
                'limit_month' => (int)$_POST['limit_month'],
            ];
            update_option('cqe_cycle_manager_settings', $settings, false);
            echo '<div class="updated"><p>Cycle Manager settings saved!</p></div>';
        }

        if (isset($_POST['cqe_reset_user_cycles'])) {
            check_admin_referer('cqe_cycle_manager_action');
            $user_id = (int)$_POST['user_id'];
            if ($user_id > 0) {
                self::reset_user_cycle_counts($user_id);
                echo '<div class="updated"><p>Cycle counts reset for User #' . $user_id . '</p></div>';
            }
        }

        if (isset($_POST['cqe_reset_all_cycles'])) {
            check_admin_referer('cqe_cycle_manager_action');
            self::reset_all_cycle_counts();
            echo '<div class="updated"><p>All per-user cycle limits have been reset for everyone.</p></div>';
        }

        if (isset($_POST['cqe_normalize_queue'])) {
            check_admin_referer('cqe_cycle_manager_action');
            \CQE\Queue_DB::normalize_positions();
            echo '<div class="updated"><p>Queue positions have been normalized.</p></div>';
        }

        echo '<div class="wrap cqe-wrap">';
        echo '<h1>Cycle Management System</h1>';
        \CQE\Admin_UI::render_tabs('cqe_cycle_manager');
        
        echo '<h2 class="nav-tab-wrapper" style="margin-bottom:20px;">';
        echo '<a class="nav-tab ' . ($tab === 'settings' ? 'nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=cqe_cycle_manager&tab=settings')) . '">Settings</a>';
        echo '<a class="nav-tab ' . ($tab === 'monitor' ? 'nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=cqe_cycle_manager&tab=monitor')) . '">Cycle Eligibility Monitor</a>';
        echo '</h2>';

        if ($tab === 'monitor') {
            self::render_monitor_tab();
        } else {
            self::render_settings_tab();
        }

        echo '</div>';
    }

    private static function render_settings_tab() {
        $settings = get_option('cqe_cycle_manager_settings', []);
        $defaults = [
            'enabled' => 1,
            'limit_day' => 2,
            'limit_week' => 14,
            'limit_month' => 60,
        ];
        $settings = wp_parse_args($settings, $defaults);
        ?>
        <div class="card">
            <form method="post">
                <?php wp_nonce_field('cqe_cycle_manager_action'); ?>
                <table class="form-table">
                    <tr>
                        <th colspan="2"><h3>Global Cycle Limits</h3></th>
                    </tr>
                    <tr>
                        <th>Enable Cycle Limits</th>
                        <td>
                            <input type="checkbox" name="enabled" value="1" <?php checked($settings['enabled']); ?>>
                            <span class="description">Globally enforce daily, weekly, and monthly cycle limits for all users.</span>
                        </td>
                    </tr>
                    <tr>
                        <th>Max Cycles Per User (per day)</th>
                        <td><input type="number" min="0" name="limit_day" value="<?php echo esc_attr($settings['limit_day']); ?>"></td>
                    </tr>
                    <tr>
                        <th>Max Cycles Per User (per week)</th>
                        <td><input type="number" min="0" name="limit_week" value="<?php echo esc_attr($settings['limit_week']); ?>"></td>
                    </tr>
                    <tr>
                        <th>Max Cycles Per User (per month)</th>
                        <td><input type="number" min="0" name="limit_month" value="<?php echo esc_attr($settings['limit_month']); ?>"></td>
                    </tr>
                </table>
                <p class="submit"><input type="submit" name="cqe_cycle_manager_save" class="button button-primary" value="Save Cycle Rules"></p>
            </form>
        </div>
        
        <div class="card" style="margin-top: 20px; background: #f0f0f1; border-left: 4px solid #72aee6;">
            <h3>Information</h3>
            <p>The <strong>Cycle Manager</strong> acts as the central gatekeeper for user eligibility. It works independently of other addons:</p>
            <ul>
                <li><strong>Smart Re-entry:</strong> Still handles re-entry spacing and monitors, but delegates limit checking to this module.</li>
                <li><strong>User Priority:</strong> Still moves users to the front, but they will be skipped if they hit the limits defined here.</li>
            </ul>
        </div>
        <?php
    }

    private static function render_monitor_tab() {
        global $wpdb;
        $queue = \CQE\Queue_DB::get_queue();
        
        // Calculate Summary Statistics
        $unique_users = [];
        $eligible_unique_count = 0;
        foreach ($queue as $row) {
            $uid = (int)$row->user_id;
            if (isset($unique_users[$uid])) continue;
            
            $is_eligible = \CQE\Cycle_Manager_Module::can_user_cycle(true, $uid, $row->plan_id);
            $unique_users[$uid] = $is_eligible;
            if ($is_eligible) $eligible_unique_count++;
        }
        $total_unique = count($unique_users);
        $blocked_unique = $total_unique - $eligible_unique_count;
        $total_slots = count($queue);

        echo '<div class="cqe-card">';
        echo '<div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 20px;">';
        echo '<h2 class="title" style="margin:0;">Cycle Eligibility Monitor Summary</h2>';
        echo '<div style="display: flex; gap: 10px;">';
        echo '<form method="post" onsubmit="return confirm(\'Reset all cycle counts for EVERYONE? This will make all users eligible to cycle again up to their daily limit.\');">';
        wp_nonce_field('cqe_cycle_manager_action');
        echo '<button type="submit" name="cqe_reset_all_cycles" class="button button-secondary">Reset All Cycle History</button>';
        echo '</form>';
        echo '<form method="post">';
        wp_nonce_field('cqe_cycle_manager_action');
        echo '<button type="submit" name="cqe_normalize_queue" class="button button-secondary">Normalize Queue Positions</button>';
        echo '</form>';
        echo '</div>';
        echo '</div>';
        
        echo '<div class="cqe-metrics" style="margin-bottom: 30px;">';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($total_unique) . '</div><div class="cqe-metric__label">Unique Users in Queue</div></div>';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($eligible_unique_count) . '</div><div class="cqe-metric__label">Eligible Users (Ready)</div></div>';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($blocked_unique) . '</div><div class="cqe-metric__label">Blocked Users (At Limit)</div></div>';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($total_slots) . '</div><div class="cqe-metric__label">Total Queue Slots</div></div>';
        echo '</div>';

        echo '<h3 class="title">Active Queue Order</h3>';
        echo '<p>This monitor shows users currently in the main queue, sorted by their exact <strong>Queue Position</strong> (First-Come-First-Serve).</p>';

        if (empty($queue)) {
            echo '<p>The queue is empty.</p>';
        } else {
            echo '<div class="cqe-table-wrap"><table class="widefat striped"><thead><tr>';
            echo '<th>Pos</th><th>User</th><th>Status</th><th>Cycles (D/W/M)</th><th>Limits (D/W/M)</th><th>Action</th>';
            echo '</tr></thead><tbody>';

            foreach ($queue as $row) {
                $user = get_userdata($row->user_id);
                $name = $user ? $user->display_name : '#' . $row->user_id;

                // Check eligibility
                $eligible = \CQE\Cycle_Manager_Module::can_user_cycle(true, $row->user_id, $row->plan_id);
                
                // Get counts
                $c_day = \CQE\Queue_DB::cycles_for_user_in_period($row->user_id, 'day');
                $c_week = \CQE\Queue_DB::cycles_for_user_in_period($row->user_id, 'week');
                $c_month = \CQE\Queue_DB::cycles_for_user_in_period($row->user_id, 'month');

                // Get limits
                $settings = get_option('cqe_cycle_manager_settings', []);
                $l_day = (int)($settings['limit_day'] ?? 0);
                $l_week = (int)($settings['limit_week'] ?? 0);
                $l_month = (int)($settings['limit_month'] ?? 0);

                $status_text = $eligible ? '<span style="color: #00a32a; font-weight: bold;">Eligible</span>' : '<span style="color: #d63638; font-weight: bold;">Blocked (Limit Hit)</span>';

                echo '<tr>';
                echo '<td>' . esc_html($row->queue_position) . '</td>';
                echo '<td><strong>' . esc_html($name) . '</strong></td>';
                echo '<td>' . $status_text . '</td>';
                echo '<td>' . $c_day . ' / ' . $c_week . ' / ' . $c_month . '</td>';
                echo '<td>' . ($l_day ?: '∞') . ' / ' . ($l_week ?: '∞') . ' / ' . ($l_month ?: '∞') . '</td>';
                echo '<td>';
                echo '<form method="post" style="display:inline;">';
                wp_nonce_field('cqe_cycle_manager_action');
                echo '<input type="hidden" name="user_id" value="' . (int)$row->user_id . '">';
                echo '<button type="submit" name="cqe_reset_user_cycles" class="button button-small" onclick="return confirm(\'Reset all cycle counts for this user today?\')">Reset Today</button>';
                echo '</form>';
                echo '</td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div>';
    }

    private static function reset_user_cycle_counts($user_id) {
        $uid = (string)(int)$user_id;
        
        // Reset Today's counts
        $map = get_option('cqe_cycles_today_by_user', []);
        if (isset($map[$uid])) {
            unset($map[$uid]);
            update_option('cqe_cycles_today_by_user', $map, false);
        }

        // Reset Period buckets
        foreach (['day', 'week', 'month'] as $period) {
            $key = 'cqe_cycles_by_user_' . $period;
            $map = get_option($key, []);
            if (isset($map[$uid])) {
                unset($map[$uid]);
                update_option($key, $map, false);
            }
        }
    }

    private static function reset_all_cycle_counts() {
        update_option('cqe_cycles_today_by_user', [], false);
        foreach (['day', 'week', 'month'] as $period) {
            update_option('cqe_cycles_by_user_' . $period, [], false);
            update_option('cqe_cycle_bucket_' . $period, '', false);
        }
    }
}
