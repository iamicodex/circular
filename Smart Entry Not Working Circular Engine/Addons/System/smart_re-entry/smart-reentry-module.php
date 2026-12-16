<?php
namespace CQE;

if (!defined('ABSPATH')) exit;

class Smart_Reentry_Module {
    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'cqe_smart_reentry';
    }

    public static function install() {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        $table = self::table();
        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            plan_id BIGINT UNSIGNED NOT NULL,
            re_entry_index INT UNSIGNED NOT NULL,
            trigger_count INT UNSIGNED NOT NULL,
            created_ticks BIGINT UNSIGNED NOT NULL DEFAULT 0,
            parent_entry_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            cycle_number BIGINT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY plan_status (plan_id, status),
            KEY user_status (user_id, status),
            KEY created_idx (created_at)
        ) $charset;";
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    public static function reset() {
        global $wpdb;
        $wpdb->query("DELETE FROM " . self::table());
    }

    public static function pending_users_count() {
        global $wpdb;
        return (int)$wpdb->get_var("SELECT COUNT(DISTINCT user_id) FROM " . self::table() . " WHERE status = 'pending'");
    }

    public static function pending_slots_estimate() {
        global $wpdb;
        return (int)$wpdb->get_var("SELECT COUNT(*) FROM " . self::table() . " WHERE status = 'pending'");
    }

    private static function current_ticks() {
        return (int)get_option('cqe_external_ticks', 0);
    }

    public static function get_plan_settings($plan_id) {
        $plan_id = (int)$plan_id;
        $settings = get_option('cqe_smart_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $s = isset($settings[$plan_id]) ? $settings[$plan_id] : [];
        
        $enabled = !empty($s['enabled']) || !empty($s['smart_enabled']);
        
        $apply_when = isset($s['apply_when_reentry_count']) ? (int)$s['apply_when_reentry_count'] : 1;
        $max_per_batch = isset($s['max_reentry_per_batch']) ? (int)$s['max_reentry_per_batch'] : 100;
        $limit_day = isset($s['limit_day']) ? (int)$s['limit_day'] : 0;
        $limit_week = isset($s['limit_week']) ? (int)$s['limit_week'] : 0;
        $limit_month = isset($s['limit_month']) ? (int)$s['limit_month'] : 0;
        $delay_ticks = isset($s['delay_ticks']) ? (int)$s['delay_ticks'] : 3;
        
        return [
            'enabled' => $enabled,
            'apply_when_reentry_count' => $apply_when,
            'max_reentry_per_batch' => $max_per_batch,
            'limit_day' => $limit_day,
            'limit_week' => $limit_week,
            'limit_month' => $limit_month,
            'delay_ticks' => $delay_ticks,
        ];
    }

    private static function remaining_limit($user_id, $settings) {
        $limits = [
            'day' => isset($settings['limit_day']) ? (int)$settings['limit_day'] : 0,
            'week' => isset($settings['limit_week']) ? (int)$settings['limit_week'] : 0,
            'month' => isset($settings['limit_month']) ? (int)$settings['limit_month'] : 0,
        ];
        
        $min = null;
        foreach ($limits as $period => $max) {
            if ($max <= 0) continue;
            // Use cycles count instead of re-entries count
            $current = Queue_DB::cycles_for_user_in_period($user_id, $period);
            
            // FIX: No +1 buffer. If max is 2 and current is 2, rem is 0.
            $rem = max(0, $max - $current); 
            
            if ($min === null || $rem < $min) $min = $rem;
        }
        return $min;
    }

    public static function init() {
        add_filter('cqe_reentry_override', [self::class, 'handle_reentry_override'], 10, 5);
        // Process all pending re-entries whenever a new external entry is added to the system
        add_action('cqe_external_entries_added', [self::class, 'process_all_pending'], 20);

        // Schedule periodic processing of pending re-entries
        if (!wp_next_scheduled('cqe_smart_reentry_process')) {
            wp_schedule_event(time(), 'hourly', 'cqe_smart_reentry_process');
        }
        add_action('cqe_smart_reentry_process', [self::class, 'process_all_pending']);
    }

    /**
     * Helper for cron to process all pending users.
     */
    public static function process_all_pending() {
        global $wpdb;
        $table = self::table();
        $user_ids = $wpdb->get_col("SELECT DISTINCT user_id FROM $table WHERE status = 'pending'");
        if (empty($user_ids)) return;
        
        foreach ($user_ids as $uid) {
            self::process_pending($uid);
        }
    }

    /**
     * DEPRECATED: Central eligibility is now handled by Cycle Manager.
     * Smart Re-entry now only handles TIMING/SCHEDULING.
     */
    public static function can_user_cycle($eligible, $user_id, $plan_id) {
        return $eligible;
    }

    public static function handle_reentry_override($handled, $user_id, $plan_id, $reentry_positions, $created_at) {
        if ($handled) return $handled;
        
        $s = self::get_plan_settings($plan_id);
        if (!$s['enabled']) return $handled;

        $handled = true;
        $reentry_positions = max(0, (int)$reentry_positions);
        if ($reentry_positions <= 0) return $handled;
        
        // Diagnostic Log
        \CQE\Engine::log("Smart Re-entry Override Check", [
            'event_type' => 'smart_reentry_check',
            'user_id' => $user_id,
            'plan_id' => $plan_id,
            'positions' => $reentry_positions,
            'cycles_today' => Queue_DB::cycles_for_user_in_period($user_id, 'day')
        ]);

        global $wpdb;
        self::install();
        $created_at = $created_at ?: current_time('mysql');
        $created_ticks = self::current_ticks();
        $cycle_no = (int)get_option('cqe_cycles_total', 0);
        
        // Use the most recent entry for this user as the parent
        $parent_id = \CQE\Queue_DB::latest_reentry_row_id((int)$user_id, (int)$plan_id);
        if ($parent_id <= 0) $parent_id = 0;
        
        for ($i = 0; $i < $reentry_positions; $i++) {
            $index = $i + 1;
            $wpdb->insert(self::table(), [
                'user_id' => (int)$user_id,
                'plan_id' => $plan_id,
                're_entry_index' => (int)$index,
                'trigger_count' => (int)$reentry_positions,
                'created_ticks' => (int)$created_ticks,
                'parent_entry_id' => (int)$parent_id,
                'cycle_number' => (int)$cycle_no,
                'status' => 'pending',
                'created_at' => $created_at,
            ], ['%d','%d','%d','%d','%d','%d','%d','%s','%s']);
        }
        
        Queue_DB::increment_reentry((int)$user_id, $plan_id);
        
        // Immediate check for release (handles delay_ticks = 0)
        self::process_pending((int)$user_id);
        
        return true;
    }

    public static function process_pending($user_id) {
        global $wpdb;
        $table = self::table();
        
        $pending = $wpdb->get_results($wpdb->prepare("
            SELECT * FROM $table 
            WHERE user_id = %d AND status = 'pending' 
            ORDER BY re_entry_index ASC", 
        (int)$user_id));

        if (empty($pending)) return;

        $current_ticks = self::current_ticks();
        $released_this_batch = 0;

        foreach ($pending as $row) {
            $s = self::get_plan_settings($row->plan_id);
            if (!$s['enabled']) continue;

            if ($released_this_batch >= (int)$s['max_reentry_per_batch']) break;

            // 1. Tick Delay Check
            if ($current_ticks < ($row->created_ticks + (int)$s['delay_ticks'])) continue;

            // 2. Eligibility Filter Check (Delegate to Cycle Manager)
            if (!\CQE\Engine::can_user_cycle($user_id, $row->plan_id)) {
                continue; // Skip this user for now if they hit cycle limits
            }

            // Release to queue
            Queue_DB::add_user($user_id, $row->plan_id, 1, [
                'parent_entry_id' => $row->parent_entry_id,
                'reentry_number' => $row->re_entry_index,
                'cycle_number' => $row->cycle_number,
            ]);

            $wpdb->update($table, ['status' => 'released'], ['id' => $row->id]);
            $released_this_batch++;

            \CQE\Engine::log("Smart Re-entry slot released to queue", [
                'event_type' => 'smart_reentry_released',
                'user_id' => $user_id,
                'plan_id' => $row->plan_id,
                'reentry_index' => $row->re_entry_index
            ]);

            do_action('cqe_maybe_cycle', (int)$row->plan_id);
        }
    }
}