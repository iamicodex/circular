<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
final class Logs_Module {
    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'cqe_logs';
    }

    public static function init() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        $table_name = self::table();

        $sql = "CREATE TABLE $table_name (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            user_id bigint(20) DEFAULT 0,
            event_type varchar(50) NOT NULL,
            message text NOT NULL,
            context longtext DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY user_id (user_id),
            KEY event_type (event_type),
            KEY created_at (created_at)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);

        // Schedule auto-cleanup for logs older than 30 days
        if (!wp_next_scheduled('cqe_logs_cleanup')) {
            wp_schedule_event(time(), 'daily', 'cqe_logs_cleanup');
        }
        add_action('cqe_logs_cleanup', [self::class, 'auto_cleanup']);
    }

    public static function auto_cleanup() {
        global $wpdb;
        $table = self::table();
        $days = (int)apply_filters('cqe_logs_retention_days', 30);
        $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE created_at < DATE_SUB(NOW(), INTERVAL %d DAY)", $days));
    }

    public static function reset() {
        global $wpdb;
        $wpdb->query("DELETE FROM " . self::table());
        self::log('system_reset', 'Logs cleared via system reset');
    }

    public static function log($event_type, $message, $user_id = 0, $context = []) {
        global $wpdb;
        $wpdb->insert(self::table(), [
            'user_id' => $user_id,
            'event_type' => $event_type,
            'message' => $message,
            'context' => !empty($context) ? json_encode($context) : null,
            'created_at' => current_time('mysql')
        ]);
    }

    public static function register_tab($tabs) {
        if (!is_array($tabs)) $tabs = [];
        $tabs['cqe-logs'] = 'Logs';
        return $tabs;
    }
    public static function menu() {
        add_submenu_page('cqe', 'System Logs', 'Logs', 'manage_options', 'cqe-logs', [self::class, 'page']);
    }
    public static function page() {
        global $wpdb;
        $table = self::table();

        // Handle Log Clearing
        if (isset($_POST['cqe_clear_logs'])) {
            check_admin_referer('cqe_clear_logs_action');
            self::reset();
            echo '<div class="updated"><p>Logs cleared successfully!</p></div>';
        }

        // Filtering Logic
        $event_filter = isset($_GET['event_type']) ? sanitize_text_field($_GET['event_type']) : '';
        $user_filter = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
        $search_filter = isset($_GET['s']) ? sanitize_text_field($_GET['s']) : '';

        $where = "WHERE 1=1";
        if ($event_filter) {
            $where .= $wpdb->prepare(" AND event_type = %s", $event_filter);
        }
        if ($user_filter > 0) {
            $where .= $wpdb->prepare(" AND user_id = %d", $user_filter);
        }
        if ($search_filter) {
            $where .= $wpdb->prepare(" AND (message LIKE %s OR context LIKE %s)", '%' . $search_filter . '%', '%' . $search_filter . '%');
        }

        $logs = $wpdb->get_results("SELECT * FROM $table $where ORDER BY created_at DESC LIMIT 200");
        $event_types = $wpdb->get_col("SELECT DISTINCT event_type FROM $table ORDER BY event_type ASC");

        echo '<div class="wrap cqe-wrap"><h1>System Logs</h1>';
        \CQE\Admin_UI::render_tabs('cqe-logs');
        
        echo '<div class="cqe-card">';
        
        // Filter Bar
        echo '<div class="cqe-filter-bar" style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 20px;">';
        echo '<form method="get" style="display:flex; gap: 10px; align-items:center;">';
        echo '<input type="hidden" name="page" value="cqe-logs">';
        
        echo '<select name="event_type">';
        echo '<option value="">All Event Types</option>';
        foreach ($event_types as $type) {
            echo '<option value="' . esc_attr($type) . '" ' . selected($event_filter, $type, false) . '>' . esc_html(strtoupper($type)) . '</option>';
        }
        echo '</select>';

        echo '<input type="number" name="user_id" value="' . ($user_filter > 0 ? $user_filter : '') . '" placeholder="User ID" style="width:80px;">';
        echo '<input type="text" name="s" value="' . esc_attr($search_filter) . '" placeholder="Search logs...">';
        echo '<button class="button">Filter</button>';
        if ($event_filter || $user_filter || $search_filter) {
            echo '<a href="' . admin_url('admin.php?page=cqe-logs') . '" class="button">Reset</a>';
        }
        echo '</form>';

        echo '<form method="post" onsubmit="return confirm(\'Are you sure you want to clear all logs?\');">';
        wp_nonce_field('cqe_clear_logs_action');
        echo '<button name="cqe_clear_logs" class="button button-link-delete" style="color:#d63638;">Clear Logs</button>';
        echo '</form>';
        echo '</div>';

        if ($logs) {
            echo '<table class="wp-list-table widefat fixed striped">';
            echo '<thead><tr>';
            echo '<th width="160">Time</th>';
            echo '<th width="140">Event</th>';
            echo '<th width="120">User</th>';
            echo '<th>Message</th>';
            echo '<th width="100">Details</th>';
            echo '</tr></thead><tbody>';
            
            foreach ($logs as $log) {
                $user = get_userdata($log->user_id);
                $user_name = $user ? $user->display_name : ($log->user_id ? 'ID: ' . $log->user_id : 'System');
                
                // Color coding for different event types
                $row_style = '';
                if (strpos($log->event_type, 'priority') !== false) $row_style = 'style="background-color: #fff9e6;"'; // Priority events
                if ($log->event_type === 'payout') $row_style = 'style="background-color: #f0fff0;"'; // Payouts
                if ($log->event_type === 'cycle') $row_style = 'style="background-color: #f0f6ff;"'; // Cycles

                echo '<tr ' . $row_style . '>';
                echo '<td>' . esc_html($log->created_at) . '</td>';
                echo '<td><strong>' . esc_html(strtoupper($log->event_type)) . '</strong></td>';
                echo '<td>' . esc_html($user_name) . '</td>';
                echo '<td>' . esc_html($log->message) . '</td>';
                
                // Context Details Toggle
                if ($log->context) {
                    $context_id = 'ctx_' . $log->id;
                    echo '<td><button class="button button-small" onclick="document.getElementById(\'' . $context_id . '\').style.display = (document.getElementById(\'' . $context_id . '\').style.display === \'none\' ? \'block\' : \'none\')">View</button></td>';
                } else {
                    echo '<td>-</td>';
                }
                echo '</tr>';

                if ($log->context) {
                    $context_id = 'ctx_' . $log->id;
                    $pretty_context = json_decode($log->context);
                    $pretty_context = $pretty_context ? json_encode($pretty_context, JSON_PRETTY_PRINT) : $log->context;
                    echo '<tr id="' . $context_id . '" style="display:none; background:#f9f9f9;"><td colspan="5"><pre style="white-space:pre-wrap; font-size:11px; margin:10px; padding:10px; border:1px solid #ddd; background:#fff;">' . esc_html($pretty_context) . '</pre></td></tr>';
                }
            }
            
            echo '</tbody></table>';
            
            // Raw copy-paste area
            echo '<div style="margin-top: 20px;">';
            echo '<h4>Raw Diagnostic Output (Latest 200)</h4>';
            echo '<textarea style="width:100%; height:150px; font-family:monospace; font-size:11px;" readonly>';
            foreach ($logs as $log) {
                $user = get_userdata($log->user_id);
                $user_name = $user ? $user->display_name : ($log->user_id ? 'ID: ' . $log->user_id : 'System');
                echo sprintf("[%s] [%s] [%s] %s %s\n", 
                    $log->created_at, 
                    strtoupper($log->event_type), 
                    $user_name, 
                    $log->message,
                    $log->context ? '| Context: ' . $log->context : ''
                );
            }
            echo '</textarea></div>';
        } else {
            echo '<p>No matching logs found.</p>';
        }
        
        echo '</div>'; // End cqe-card
        echo '</div>'; // End wrap
    }
}
add_filter('cqe_admin_tabs', [\CQE\Logs_Module::class, 'register_tab'], 95, 1);
add_action('admin_menu', [\CQE\Logs_Module::class, 'menu']);

