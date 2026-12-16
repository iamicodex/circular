<?php
namespace CQE;

if (!defined('ABSPATH')) exit;

final class Spacing_Reentry_Admin {
    public static function init() {
        add_filter('cqe_admin_tabs', [self::class, 'register_tab'], 26);
        add_action('admin_menu', [self::class, 'menu'], 31);
        add_action('admin_init', [self::class, 'handle_post']);
    }

    public static function handle_post() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;

        if (!current_user_can('manage_options')) return;

        if (isset($_POST['cqe_spacing_save'])) {
            check_admin_referer('cqe_spacing_save_action');
            $settings = get_option('cqe_spacing_settings', []);
            $settings = is_array($settings) ? $settings : [];
            $pid = isset($_POST['product_id']) ? (int)$_POST['product_id'] : 0;
            $enabled = isset($_POST['smart_enabled']) ? (bool)$_POST['smart_enabled'] : false;
            $spacing_mode = isset($_POST['smart_spacing_mode']) ? sanitize_text_field($_POST['smart_spacing_mode']) : 'dynamic'; 
            $dynamic_enabled = ($spacing_mode === 'dynamic'); 
            $spacing_basis = isset($_POST['smart_spacing_basis']) ? sanitize_text_field($_POST['smart_spacing_basis']) : 'unique_users'; 
            $apply_when = isset($_POST['smart_apply_threshold']) ? max(0, (int)$_POST['smart_apply_threshold']) : 2; 
            
            $spacing = ($spacing_mode === 'fixed') ? max(1, (int)($_POST['smart_spacing'] ?? 10)) : 0;
            $max_per_cycle = ($spacing_mode === 'fixed') ? max(0, (int)($_POST['smart_max_per_cycle'] ?? 5)) : 0;
            
            $max_cycles_day = isset($_POST['smart_max_cycles_per_day']) ? max(0, (int)$_POST['smart_max_cycles_per_day']) : 3; 
            $max_cycles_week = isset($_POST['smart_max_cycles_per_week']) ? max(0, (int)$_POST['smart_max_cycles_per_week']) : 0; 
            $max_cycles_month = isset($_POST['smart_max_cycles_per_month']) ? max(0, (int)$_POST['smart_max_cycles_per_month']) : 0; 
            
            if ($pid > 0) {
                $settings[$pid] = [
                    'enabled' => $enabled,
                    'dynamic_enabled' => $dynamic_enabled,
                    'spacing_basis' => $spacing_basis,
                    'apply_when_reentry_count' => $apply_when,
                    'spacing' => $spacing,
                    'max_reentry_per_cycle' => $max_per_cycle,
                    'max_cycles_per_day' => $max_cycles_day,
                    'max_cycles_per_week' => $max_cycles_week,
                    'max_cycles_per_month' => $max_cycles_month,
                ];
                update_option('cqe_spacing_settings', $settings, false);
                wp_redirect(admin_url('admin.php?page=cqe-spacing-reentry&tab=settings&product_id=' . $pid . '&updated=1'));
                exit;
            }
        }

        if (isset($_POST['cqe_spacing_process_pending'])) {
            check_admin_referer('cqe_spacing_process_pending_action');
            Spacing_Reentry_Module::process_pending();
            wp_redirect(admin_url('admin.php?page=cqe-spacing-reentry&tab=queue&processed=1'));
            exit;
        }
    }

    public static function register_tab($tabs) {
        if (!is_array($tabs)) $tabs = [];
        $tabs['cqe-spacing-reentry'] = 'Spacing Re-entry';
        return $tabs;
    }

    public static function menu() {
        add_submenu_page('cqe', 'Spacing Re-entry', 'Spacing Re-entry', 'manage_options', 'cqe-spacing-reentry', [self::class, 'page']);
    }

    public static function page() {
        $tab = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : 'settings';
        
        echo '<div class="wrap cqe-wrap"><h1>Spacing Re-entry</h1>';
        \CQE\Admin_UI::render_tabs('cqe-spacing-reentry');
        
        if (isset($_GET['updated'])) {
            echo '<div class="updated"><p>Spacing settings saved successfully.</p></div>';
        }
        if (isset($_GET['processed'])) {
            echo '<div class="updated"><p>Spacing release processed successfully.</p></div>';
        }

        echo '<h2 class="nav-tab-wrapper" style="margin-bottom:20px;">';
        echo '<a class="nav-tab ' . ($tab === 'settings' ? 'nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=cqe-spacing-reentry&tab=settings')) . '">Settings</a>';
        echo '<a class="nav-tab ' . ($tab === 'queue' ? 'nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=cqe-spacing-reentry&tab=queue')) . '">Re-entry Queue Monitor</a>';
        echo '</h2>';

        if ($tab === 'queue') {
            self::render_queue_tab();
        } else {
            self::render_settings_tab();
        }
        echo '</div>';
    }

    private static function render_settings_tab() {
        $settings = get_option('cqe_spacing_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $products = [];
        if (class_exists('WooCommerce')) {
            $products = get_posts(['post_type' => 'product', 'post_status' => 'publish', 'numberposts' => -1]);
        }
        $selected_product_id = isset($_GET['product_id']) ? (int)$_GET['product_id'] : 0;
        if ($selected_product_id <= 0 && !empty($products)) {
            $selected_product_id = (int)$products[0]->ID;
        }

        $conf = ($selected_product_id > 0 && isset($settings[$selected_product_id]) && is_array($settings[$selected_product_id])) ? $settings[$selected_product_id] : [];
        $enabled_val = !empty($conf['enabled']);
        $dynamic_enabled_val = array_key_exists('dynamic_enabled', $conf) ? (bool)$conf['dynamic_enabled'] : true;
        $spacing_mode_val = $dynamic_enabled_val ? 'dynamic' : 'fixed';
        $spacing_basis_val = isset($conf['spacing_basis']) ? (string)$conf['spacing_basis'] : 'unique_users';
        $apply_val = isset($conf['apply_when_reentry_count']) ? (int)$conf['apply_when_reentry_count'] : 2;
        $spacing_val = !empty($conf['spacing']) ? (int)$conf['spacing'] : 10;
        $max_per_cycle_val = isset($conf['max_reentry_per_cycle']) ? (int)$conf['max_reentry_per_cycle'] : 5;
        $max_cycles_day_val = isset($conf['max_cycles_per_day']) ? (int)$conf['max_cycles_per_day'] : 3;
        $max_cycles_week_val = isset($conf['max_cycles_per_week']) ? (int)$conf['max_cycles_per_week'] : 0;
        $max_cycles_month_val = isset($conf['max_cycles_per_month']) ? (int)$conf['max_cycles_per_month'] : 0;

        echo '<div class="cqe-card">';
        echo '<form method="get">';
        echo '<input type="hidden" name="page" value="cqe-spacing-reentry">';
        echo '<p><label>WooCommerce Product</label><select name="product_id" required>';
        foreach ($products as $p) {
            $sel = ($selected_product_id === (int)$p->ID) ? ' selected' : '';
            echo '<option value="' . esc_attr($p->ID) . '"' . $sel . '>' . esc_html($p->post_title) . ' (#' . esc_html($p->ID) . ')</option>';
        }
        echo '</select> <button class="button">Load</button></p>';
        echo '</form>';
        
        echo '<form method="post" action="' . esc_url(admin_url('admin.php?page=cqe-spacing-reentry&tab=settings')) . '">';
        wp_nonce_field('cqe_spacing_save_action');
        echo '<input type="hidden" name="cqe_spacing_save" value="1">';
        echo '<input type="hidden" name="product_id" value="' . esc_attr($selected_product_id) . '">';
        echo '<p><label>Enable Spacing Re-entry Mode</label><input name="smart_enabled" type="checkbox" ' . checked($enabled_val, true, false) . '></p>';
        echo '<p><label>Spacing Mode</label><select name="smart_spacing_mode"><option value="dynamic"' . selected($spacing_mode_val, 'dynamic', false) . '>Dynamic (queue-size based)</option><option value="fixed"' . selected($spacing_mode_val, 'fixed', false) . '>Fixed spacing</option></select></p>';
        echo '<p><label>Spacing basis</label><select name="smart_spacing_basis"><option value="unique_users"' . selected($spacing_basis_val, 'unique_users', false) . '>Unique users in queue</option><option value="entries"' . selected($spacing_basis_val, 'entries', false) . '>Total entries in queue</option></select></p>';
        echo '<p><label>Apply when re-entries ≥</label><input name="smart_apply_threshold" type="number" min="0" value="' . esc_attr($apply_val) . '"></p>';
        
        $fixed_display = ($spacing_mode_val === 'fixed') ? '' : ' style="display:none"';
        echo '<div id="cqe-smart-fixed-fields"' . $fixed_display . '>';
        echo '<p><label>Fixed spacing</label><input name="smart_spacing" type="number" min="1" value="' . esc_attr($spacing_val) . '"></p>';
        echo '<p><label>Max re-entries per cycle</label><input name="smart_max_per_cycle" type="number" min="0" value="' . esc_attr($max_per_cycle_val) . '"></p>';
        echo '</div>';
        
        echo '<p><label>Max cycles per day</label><input name="smart_max_cycles_per_day" type="number" min="0" value="' . esc_attr($max_cycles_day_val) . '"></p>';
        echo '<p><label>Max cycles per week</label><input name="smart_max_cycles_per_week" type="number" min="0" value="' . esc_attr($max_cycles_week_val) . '"></p>';
        echo '<p><label>Max cycles per month</label><input name="smart_max_cycles_per_month" type="number" min="0" value="' . esc_attr($max_cycles_month_val) . '"></p>';
        echo '<p><button type="submit" class="button button-primary">Save Spacing Settings</button></p>';
        echo '</form>';
        echo '</div>';
        echo '<script>(function(){
            var s=document.querySelector(\'select[name="smart_spacing_mode"]\');
            var f=document.getElementById("cqe-smart-fixed-fields");
            if(!s||!f)return;
            var t=function(){
                var isFixed = (s.value==="fixed");
                f.style.display = isFixed ? "block" : "none";
                var inputs = f.querySelectorAll("input");
                for(var i=0; i<inputs.length; i++) {
                    inputs[i].disabled = !isFixed;
                }
            };
            s.addEventListener("change",t);
            t();
        })();</script>';

        echo '<div class="cqe-card">';
        echo '<h2 class="title">Current Spacing Settings</h2>';
        echo '<div class="cqe-table-wrap"><table class="widefat striped"><thead><tr><th>Product</th><th>Enabled</th><th>Mode</th><th>Basis</th><th>Threshold</th><th>Fixed spacing</th><th>Max per cycle</th><th>Day</th><th>Week</th><th>Month</th></tr></thead><tbody>';
        foreach ($settings as $pid => $c) {
            $post = get_post((int)$pid);
            $title = $post ? $post->post_title . ' (#' . (int)$pid . ')' : '#' . (int)$pid;
            echo '<tr>';
            echo '<td>' . esc_html($title) . '</td>';
            echo '<td>' . (!empty($c['enabled']) ? 'Yes' : 'No') . '</td>';
            $dyn = array_key_exists('dynamic_enabled', $c) ? (bool)$c['dynamic_enabled'] : true;
            $basis = isset($c['spacing_basis']) ? (string)$c['spacing_basis'] : 'unique_users';
            echo '<td>' . ($dyn ? 'Dynamic' : 'Fixed') . '</td>';
            echo '<td>' . esc_html($basis) . '</td>';
            echo '<td>' . esc_html(isset($c['apply_when_reentry_count']) ? $c['apply_when_reentry_count'] : '') . '</td>';
            
            // Show spacing and max_per_cycle only if not dynamic
            if ($dyn) {
                echo '<td style="color:#ccc;">—</td>';
                echo '<td style="color:#ccc;">—</td>';
            } else {
                echo '<td>' . esc_html(isset($c['spacing']) ? $c['spacing'] : '') . '</td>';
                echo '<td>' . esc_html(isset($c['max_reentry_per_cycle']) ? $c['max_reentry_per_cycle'] : '') . '</td>';
            }
            
            echo '<td>' . esc_html(isset($c['max_cycles_per_day']) ? $c['max_cycles_per_day'] : '') . '</td>';
            echo '<td>' . esc_html(isset($c['max_cycles_per_week']) ? $c['max_cycles_per_week'] : '') . '</td>';
            echo '<td>' . esc_html(isset($c['max_cycles_per_month']) ? $c['max_cycles_per_month'] : '') . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        echo '</div>';
    }

    private static function render_queue_tab() {
        global $wpdb;
        $table = Spacing_Reentry_Module::table();

        // Summary Statistics
        $total_pending_users = Spacing_Reentry_Module::pending_users_count();
        $total_pending_slots = Spacing_Reentry_Module::pending_slots_estimate();

        echo '<div class="cqe-card">';
        echo '<div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 20px;">';
        echo '<h2 class="title" style="margin:0;">Spacing Queue Monitor</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin.php?page=cqe-spacing-reentry&tab=queue')) . '">';
        wp_nonce_field('cqe_spacing_process_pending_action');
        echo '<input type="hidden" name="cqe_spacing_process_pending" value="1">';
        echo '<button type="submit" class="button button-primary">Process Spacing Batch Now</button></form>';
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

        echo '<h3 class="title">Active Spacing Monitor Queue</h3>';
        if (empty($summary)) {
            echo '<p>The monitor queue is currently empty.</p>';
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
        echo '<h2 class="title">Spacing Audit Log (Last 50)</h2>';
        if (empty($items)) {
            echo '<p>No logs found.</p>';
        } else {
            echo '<div class="cqe-table-wrap"><table class="widefat striped"><thead><tr><th>User</th><th>Plan</th><th>Slot Index</th><th>Status</th><th>Time</th></tr></thead><tbody>';
            foreach ($items as $item) {
                $u = get_userdata((int)$item->user_id);
                $nm = $u ? $u->display_name : '#' . (int)$item->user_id;
                
                $post = get_post((int)$item->plan_id);
                $p_title = $post ? $post->post_title : '#' . (int)$item->plan_id;

                $status_style = '';
                if ($item->status === 'pending') $status_style = 'style="color:#d63638; font-weight:bold;"';
                elseif ($item->status === 'active') $status_style = 'style="color:#00a32a;"';

                echo '<tr>';
                echo '<td>' . esc_html($nm) . '</td>';
                echo '<td>' . esc_html($p_title) . '</td>';
                echo '<td>R-' . esc_html($item->re_entry_index) . '</td>';
                echo '<td ' . $status_style . '>' . esc_html(ucfirst($item->status)) . '</td>';
                echo '<td>' . esc_html($item->created_at) . '</td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div>';
    }
}
