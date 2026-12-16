<?php
namespace CQE;

if (!defined('ABSPATH')) exit;

class Spacing_Reentry_Module {
    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'cqe_spacing_reentry';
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
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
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

    public static function current_ticks() {
        $t = get_option('cqe_external_ticks', 0);
        return is_numeric($t) ? (int)$t : 0;
    }

    public static function get_plan_settings($plan_id) {
        $raw = get_option('cqe_spacing_settings', []);
        $raw = is_array($raw) ? $raw : [];
        $plan_id = (int)$plan_id;
        $s = isset($raw[$plan_id]) ? $raw[$plan_id] : [];
        
        return [
            'enabled' => !empty($s['enabled']),
            'apply_when_reentry_count' => isset($s['apply_when_reentry_count']) ? (int)$s['apply_when_reentry_count'] : 2,
            'spacing' => isset($s['spacing']) ? max(1, (int)$s['spacing']) : 10,
            'dynamic_enabled' => array_key_exists('dynamic_enabled', $s) ? (bool)$s['dynamic_enabled'] : true,
            'spacing_basis' => isset($s['spacing_basis']) ? (string)$s['spacing_basis'] : 'unique_users',
            'max_reentry_per_cycle' => isset($s['max_reentry_per_cycle']) ? max(0, (int)$s['max_reentry_per_cycle']) : 5,
            'max_cycles_per_day' => isset($s['max_cycles_per_day']) ? max(0, (int)$s['max_cycles_per_day']) : 3,
            'max_cycles_per_week' => isset($s['max_cycles_per_week']) ? max(0, (int)$s['max_cycles_per_week']) : 0,
            'max_cycles_per_month' => isset($s['max_cycles_per_month']) ? max(0, (int)$s['max_cycles_per_month']) : 0,
        ];
    }

    private static function remaining_limit($user_id, $settings) {
        $limits = [
            'day' => isset($settings['max_cycles_per_day']) ? (int)$settings['max_cycles_per_day'] : 0,
            'week' => isset($settings['max_cycles_per_week']) ? (int)$settings['max_cycles_per_week'] : 0,
            'month' => isset($settings['max_cycles_per_month']) ? (int)$settings['max_cycles_per_month'] : 0,
        ];
        
        $min = null;
        foreach ($limits as $period => $max) {
            if ($max <= 0) continue;
            // Use cycles count instead of re-entries count
            $current = Queue_DB::cycles_for_user_in_period($user_id, $period);
            
            // FIX: No +1 buffer. If current cycle count is >= max, we block.
            $rem = max(0, $max - $current); 
            
            if ($min === null || $rem < $min) $min = $rem;
        }
        return $min;
    }

    /**
     * DEPRECATED: Central eligibility is now handled by Cycle Manager.
     * Spacing Re-entry now only handles TIMING/SCHEDULING.
     */
    public static function can_user_cycle_deprecated($eligible, $user_id, $plan_id) {
        return $eligible;
    }

    public static function handle_reentry_override($handled, $user_id, $plan_id, $reentry_positions, $created_at) {
        if ($handled) return $handled;
        
        $s = self::get_plan_settings($plan_id);
        if (!$s['enabled']) return $handled;
        
        $reentry_positions = max(0, (int)$reentry_positions);
        
        // Diagnostic Log
        \CQE\Engine::log("Spacing Override Check", [
            'event_type' => 'spacing_check',
            'user_id' => $user_id,
            'plan_id' => $plan_id,
            'positions' => $reentry_positions,
            'threshold' => $s['apply_when_reentry_count'],
            'cycles_today' => Queue_DB::cycles_for_user_in_period($user_id, 'day')
        ]);

        if ($reentry_positions < (int)$s['apply_when_reentry_count']) return $handled;
        
        $handled = true;
        if (!$s['dynamic_enabled']) {
            $max_per_cycle = (int)$s['max_reentry_per_cycle'];
            if ($max_per_cycle > 0) {
                $reentry_positions = min($reentry_positions, $max_per_cycle);
            }
        }
        
        if ($reentry_positions <= 0) return true;
        
        global $wpdb;
        $created_at = $created_at ?: current_time('mysql');
        $created_ticks = self::current_ticks();
        $table = self::table();
        
        for ($i = 0; $i < $reentry_positions; $i++) {
            $index = $i + 1;
            $wpdb->insert($table, [
                'user_id' => (int)$user_id,
                'plan_id' => $plan_id,
                're_entry_index' => (int)$index,
                'trigger_count' => (int)$reentry_positions,
                'created_ticks' => (int)$created_ticks,
                'status' => 'pending',
                'created_at' => $created_at,
            ], ['%d','%d','%d','%d','%d','%s','%s']);
        }
        
        \CQE\Engine::log("Spacing Monitor Inserted", [
            'event_type' => 'spacing_inserted',
            'user_id' => $user_id,
            'total_slots' => $reentry_positions
        ]);

        Queue_DB::increment_reentry((int)$user_id, $plan_id);
        return true;
    }

    public static function on_external_entries_added($user_id, $plan_id, $positions, $created_at) {
        self::process_pending();
    }

    public static function process_pending() {
        global $wpdb;
        $table = self::table();
        $pendings = $wpdb->get_results("SELECT id, user_id, plan_id, re_entry_index, trigger_count, created_ticks FROM $table WHERE status = 'pending' ORDER BY created_at ASC, id ASC");
        if (empty($pendings)) return;
        
        foreach ($pendings as $p) {
            $plan_id = (int)$p->plan_id;
            $settings = self::get_plan_settings($plan_id);
            if (!$settings['enabled']) continue;

            // Check limits before releasing
            $remaining = self::remaining_limit($p->user_id, $settings);
            if ($remaining !== null && $remaining <= 0) {
                // If limit reached, stay pending (don't skip permanently)
                continue;
            }

            $Q = ($settings['spacing_basis'] === 'unique_users') ? max(1, Queue_DB::count_unique_users()) : max(1, Queue_DB::count_all());
            $total = max(1, (int)$p->trigger_count);
            $idx = max(2, (int)$p->re_entry_index);
            
            if ($settings['dynamic_enabled']) {
                $spacing = (int)ceil(max(1, ($Q - 1) / $total));
                $required = $spacing * ($idx - 1);
            } else {
                $spacing = max(1, (int)$settings['spacing']);
                $required = $spacing * ($idx - 1);
            }
            
            $delta_ticks = max(0, self::current_ticks() - (int)$p->created_ticks);
            if ($delta_ticks >= $required) {
                Queue_DB::add_user((int)$p->user_id, (int)$p->plan_id, 1);
                $wpdb->update($table, ['status' => 'active'], ['id' => (int)$p->id], ['%s'], ['%d']);
                do_action('cqe_maybe_cycle', (int)$p->plan_id);
            }
        }
    }

    public static function init() {
        // Auto-install table if missing
        global $wpdb;
        $table = self::table();
        if ($wpdb->get_var("SHOW TABLES LIKE '$table'") !== $table) {
            self::install();
        }

        add_filter('cqe_reentry_override', [self::class, 'handle_reentry_override'], 10, 5);
        // Deprecated: Central eligibility is now handled by Cycle Manager.
        // add_filter('cqe_can_user_cycle', [self::class, 'can_user_cycle'], 10, 3);
        add_action('cqe_external_entries_added', [self::class, 'on_external_entries_added'], 10, 4);
        
        // Schedule processing
        if (!wp_next_scheduled('cqe_spacing_process_pending')) {
            wp_schedule_event(time(), 'hourly', 'cqe_spacing_process_pending');
        }
        add_action('cqe_spacing_process_pending', [self::class, 'process_pending']);
    }

}
