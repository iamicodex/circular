<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
final class Smart_Reentry_Admin {
    public static function init() {
        add_filter('cqe_admin_tabs', [self::class, 'register_tab'], 30, 1);
        add_action('admin_menu', [self::class, 'menu']);
    }

    public static function register_tab($tabs) {
        if (!is_array($tabs)) $tabs = [];
        $tabs['cqe-smart-reentry'] = 'Smart Re-entry';
        return $tabs;
    }
    public static function menu() {
        add_submenu_page('cqe', 'Smart Re-entry', 'Smart Re-entry', 'manage_options', 'cqe-smart-reentry', [self::class, 'page']);
    }
    public static function page() {
        $tab = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : 'settings';
        
        echo '<div class="wrap cqe-wrap"><h1>Smart Re-entry</h1>';
        \CQE\Admin_UI::render_tabs('cqe-smart-reentry');
        
        echo '<h2 class="nav-tab-wrapper" style="margin-bottom:20px;">';
        echo '<a class="nav-tab ' . ($tab === 'settings' ? 'nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=cqe-smart-reentry&tab=settings')) . '">Settings</a>';
        echo '<a class="nav-tab ' . ($tab === 'queue' ? 'nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=cqe-smart-reentry&tab=queue')) . '">Re-entry Queue Monitor</a>';
        echo '</h2>';

        if ($tab === 'queue') {
            self::render_queue_tab();
        } else {
            self::render_settings_tab();
        }
        echo '</div>';
    }

    private static function render_settings_tab() {
        $settings = get_option('cqe_smart_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $products = [];
        if (class_exists('WooCommerce')) {
            $products = get_posts(['post_type' => 'product', 'post_status' => 'publish', 'numberposts' => -1]);
        }
        $selected_product_id = isset($_GET['product_id']) ? (int)$_GET['product_id'] : 0;
        if ($selected_product_id <= 0 && !empty($products)) {
            $selected_product_id = (int)$products[0]->ID;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cqe_smart_save'])) {
            $selected_product_id = isset($_POST['product_id']) ? (int)$_POST['product_id'] : 0;
            $enabled = isset($_POST['smart_enabled']) ? (bool)$_POST['smart_enabled'] : false;
            $apply_when = isset($_POST['smart_apply_threshold']) ? max(0, (int)$_POST['smart_apply_threshold']) : 1;
            $max_per_batch = isset($_POST['smart_max_per_batch']) ? max(1, (int)$_POST['smart_max_per_batch']) : 100;
            $delay_ticks = isset($_POST['smart_delay_ticks']) ? max(0, (int)$_POST['smart_delay_ticks']) : 3;
            
            if ($selected_product_id > 0) {
                $settings[$selected_product_id] = [
                    'enabled' => $enabled,
                    'apply_when_reentry_count' => $apply_when,
                    'max_reentry_per_batch' => $max_per_batch,
                    'delay_ticks' => $delay_ticks,
                ];
                update_option('cqe_smart_settings', $settings, false);
                wp_redirect(admin_url('admin.php?page=cqe-smart-reentry&tab=settings&product_id=' . (int)$selected_product_id . '&updated=1'));
                exit;
            }
        }

        if (isset($_GET['updated'])) {
            echo '<div class="updated"><p>Smart Re-entry settings saved!</p></div>';
        }

        $conf = ($selected_product_id > 0 && isset($settings[$selected_product_id]) && is_array($settings[$selected_product_id])) ? $settings[$selected_product_id] : [];
        $enabled_val = !empty($conf['enabled']);
        $apply_val = isset($conf['apply_when_reentry_count']) ? (int)$conf['apply_when_reentry_count'] : 1;
        $max_per_batch_val = isset($conf['max_reentry_per_batch']) ? (int)$conf['max_reentry_per_batch'] : 100;
        $delay_ticks_val = isset($conf['delay_ticks']) ? (int)$conf['delay_ticks'] : 3;

        echo '<div class="cqe-card">';
        echo '<form method="get">';
        echo '<input type="hidden" name="page" value="cqe-smart-reentry">';
        echo '<input type="hidden" name="tab" value="settings">';
        echo '<p><label>WooCommerce Product</label><select name="product_id" required>';
        foreach ($products as $p) {
            $sel = ($selected_product_id === (int)$p->ID) ? ' selected' : '';
            echo '<option value="' . esc_attr($p->ID) . '"' . $sel . '>' . esc_html($p->post_title) . ' (#' . esc_html($p->ID) . ')</option>';
        }
        echo '</select> <button class="button">Load</button></p>';
        echo '</form>';
        echo '<form method="post">';
        echo '<input type="hidden" name="product_id" value="' . esc_attr($selected_product_id) . '">';
        echo '<p><label>Enable Smart Re-entry Mode</label><input name="smart_enabled" type="checkbox" ' . checked($enabled_val, true, false) . '></p>';
        echo '<p><label>Apply when re-entries ≥</label><input name="smart_apply_threshold" type="number" min="0" value="' . esc_attr($apply_val) . '"></p>';
        echo '<p><label>Max re-entries allowed per batch</label><input name="smart_max_per_batch" type="number" min="0" value="' . esc_attr($max_per_batch_val) . '"></p>';
        echo '<p><label>Release Delay (in Ticks)</label><input name="smart_delay_ticks" type="number" min="0" value="' . esc_attr($delay_ticks_val) . '"> <span class="description">(Minimum new purchases before release)</span></p>';
        echo '<p><button class="button button-primary" name="cqe_smart_save" value="1">Save Smart Settings</button></p>';
        echo '</form>';
        echo '</div>';

        echo '<div class="cqe-card">';
        echo '<h2 class="title">Current Smart Settings</h2>';
        echo '<div class="cqe-table-wrap"><table class="widefat striped"><thead><tr><th>Product</th><th>Enabled</th><th>Threshold</th><th>Max per batch</th><th>Delay (Ticks)</th></tr></thead><tbody>';
        foreach ($settings as $pid => $c) {
            $post = get_post((int)$pid);
            $title = $post ? $post->post_title . ' (#' . (int)$pid . ')' : '#' . (int)$pid;
            echo '<tr>';
            echo '<td>' . esc_html($title) . '</td>';
            echo '<td>' . (!empty($c['enabled']) ? 'Yes' : 'No') . '</td>';
            echo '<td>' . esc_html(isset($c['apply_when_reentry_count']) ? $c['apply_when_reentry_count'] : '') . '</td>';
            echo '<td>' . esc_html(isset($c['max_reentry_per_batch']) ? $c['max_reentry_per_batch'] : '') . '</td>';
            echo '<td>' . esc_html(isset($c['delay_ticks']) ? $c['delay_ticks'] : '') . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        echo '</div>';
    }

    private static function render_queue_tab() {
        global $wpdb;
        $table = Smart_Reentry_Module::table();

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cqe_process_pending'])) {
            Smart_Reentry_Module::process_all_pending();
            echo '<div class="updated"><p>Batch release processed successfully.</p></div>';
        }

        // Summary Statistics
        $total_pending_users = Smart_Reentry_Module::pending_users_count();
        $total_pending_slots = Smart_Reentry_Module::pending_slots_estimate();

        echo '<div class="cqe-card">';
        echo '<div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 20px;">';
        echo '<h2 class="title" style="margin:0;">Pending Re-entry Monitor Summary</h2>';
        echo '<form method="post"><button class="button button-primary" name="cqe_process_pending" value="1">Process Next Batch Now</button></form>';
        echo '</div>';
        
        echo '<div class="cqe-metrics" style="margin-bottom: 30px;">';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($total_pending_users) . '</div><div class="cqe-metric__label">Users in Monitor</div></div>';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($total_pending_slots) . '</div><div class="cqe-metric__label">Total Pending Slots</div></div>';
        echo '</div>';

        // Summary Table (Grouped by User)
        $summary = $wpdb->get_results("
            SELECT user_id, plan_id, COUNT(*) as pending_count, MIN(re_entry_index) as next_index, MAX(created_at) as last_arrival
            FROM $table 
            WHERE status = 'pending'
            GROUP BY user_id, plan_id
            ORDER BY last_arrival DESC
        ");

        echo '<h3 class="title">Active Monitor Queue</h3>';
        if (empty($summary)) {
            echo '<p>The monitor queue is currently empty. All slots have been released or no re-entries are pending.</p>';
        } else {
            echo '<div class="cqe-table-wrap" style="margin-bottom: 30px;"><table class="widefat striped"><thead><tr>';
            echo '<th>User</th><th>Plan</th><th>Slots Remaining</th><th>Next Slot Index</th><th>Last Activity</th>';
            echo '</tr></thead><tbody>';
            foreach ($summary as $row) {
                $u = get_userdata((int)$row->user_id);
                $nm = $u ? $u->display_name : '#' . (int)$row->user_id;
                
                $post = get_post((int)$row->plan_id);
                $p_title = $post ? $post->post_title : '#' . (int)$row->plan_id;

                echo '<tr>';
                echo '<td><strong>' . esc_html($nm) . '</strong></td>';
                echo '<td>' . esc_html($p_title) . '</td>';
                echo '<td>' . esc_html($row->pending_count) . '</td>';
                echo '<td>R-' . esc_html($row->next_index) . '</td>';
                echo '<td>' . esc_html($row->last_arrival) . '</td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div>';

        // Detailed Audit Log
        $items = $wpdb->get_results("SELECT * FROM $table ORDER BY created_at DESC LIMIT 50");

        echo '<div class="cqe-card">';
        echo '<h2 class="title">Detailed Audit Log (Last 50)</h2>';
        if (empty($items)) {
            echo '<p>No re-entry logs found.</p>';
        } else {
            echo '<div class="cqe-table-wrap"><table class="widefat striped"><thead><tr><th>User</th><th>Plan</th><th>Slot Index</th><th>Cycle</th><th>Status</th><th>Time</th></tr></thead><tbody>';
            foreach ($items as $item) {
                $u = get_userdata((int)$item->user_id);
                $nm = $u ? $u->display_name : '#' . (int)$item->user_id;
                
                $post = get_post((int)$item->plan_id);
                $p_title = $post ? $post->post_title : '#' . (int)$item->plan_id;

                $status_style = '';
                if ($item->status === 'pending') $status_style = 'style="color:#d63638; font-weight:bold;"';
                elseif ($item->status === 'active' || $item->status === 'released') $status_style = 'style="color:#00a32a;"';

                echo '<tr>';
                echo '<td>' . esc_html($nm) . '</td>';
                echo '<td>' . esc_html($p_title) . '</td>';
                echo '<td>R-' . esc_html($item->re_entry_index) . '</td>';
                echo '<td>C' . esc_html($item->cycle_number) . '</td>';
                echo '<td ' . $status_style . '>' . esc_html(ucfirst($item->status)) . '</td>';
                echo '<td>' . esc_html($item->created_at) . '</td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div>';
    }
}
