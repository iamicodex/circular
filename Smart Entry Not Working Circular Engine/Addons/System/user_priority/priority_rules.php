<?php
namespace CQE;

if (!defined('ABSPATH')) exit;

class Priority_Rules {
    public static function init() {
        // Run rules check on a cron or manual trigger
        add_action('cqe_user_priority_check_rules', [self::class, 'run_rules']);
        
        if (!wp_next_scheduled('cqe_user_priority_check_rules')) {
            wp_schedule_event(time(), 'hourly', 'cqe_user_priority_check_rules');
        }

        // New User Priority logic
        add_action('cqe_external_entries_added', [self::class, 'handle_new_user_entry'], 20, 4);
    }

    /**
     * Automatically give priority to new users (0 cycles) if enabled.
     */
    public static function handle_new_user_entry($user_id, $plan_id, $positions, $created_at) {
        $settings = get_option('cqe_user_priority_settings', []);
        $enabled = !empty($settings['new_user_priority_enabled']);
        $priority_cycles = isset($settings['new_user_priority_cycles']) ? (int)$settings['new_user_priority_cycles'] : 2;

        if (!$enabled || $priority_cycles <= 0) return;

        // Check if user has 0 cycles
        $cycles_completed = (int)get_user_meta($user_id, 'cqe_total_cycles_completed', true);
        
        if ($cycles_completed === 0) {
            // Check if user already has priority cycles to avoid double assignment if multiple entries added at once
            $current_priority = (int)get_user_meta($user_id, 'priority_cycles_remaining', true);
            if ($current_priority <= 0) {
                Priority_Engine::set_priority($user_id, $priority_cycles, 'rule_new_user_auto');
                
                Engine::log("Automated New User Priority granted to User $user_id", [
                    'event_type' => 'priority_auto',
                    'user_id' => $user_id,
                    'cycles' => $priority_cycles
                ]);
            }
        }
    }

    public static function run_rules() {
        $rules = get_option('cqe_user_priority_rules', []);
        if (empty($rules)) return;

        foreach ($rules as $rule) {
            if (empty($rule['active'])) continue;
            self::apply_rule($rule);
        }
    }

    public static function apply_rule($rule) {
        // Logic for rule types:
        // Rule Type B: Automatic priority based on cycles_completed < X AND account age > Y days
        $cycles_less_than = isset($rule['cycles_less_than']) ? (int)$rule['cycles_less_than'] : 0;
        $account_age_days = isset($rule['account_age_days']) ? (int)$rule['account_age_days'] : 0;
        $priority_cycles = isset($rule['priority_cycles']) ? (int)$rule['priority_cycles'] : 0;

        if ($priority_cycles <= 0) return;

        // Fetch users matching these criteria who DON'T already have priority
        global $wpdb;
        $date_limit = date('Y-m-d H:i:s', strtotime("-$account_age_days days"));
        
        // Find users with less than X cycles completed globally
        // We use the meta field 'cqe_total_cycles_completed' which should be bumped in cycle engine
        $users = $wpdb->get_results($wpdb->prepare("
            SELECT u.ID FROM {$wpdb->users} u
            LEFT JOIN {$wpdb->usermeta} um_p ON (u.ID = um_p.user_id AND um_p.meta_key = 'priority_cycles_remaining')
            LEFT JOIN {$wpdb->usermeta} um_c ON (u.ID = um_c.user_id AND um_c.meta_key = 'cqe_total_cycles_completed')
            WHERE u.user_registered < %s
            AND (um_p.meta_value IS NULL OR CAST(um_p.meta_value AS UNSIGNED) = 0)
            AND (CAST(IFNULL(um_c.meta_value, 0) AS UNSIGNED) < %d)
        ", $date_limit, $cycles_less_than));

        foreach ($users as $user) {
            Priority_Engine::set_priority((int)$user->ID, $priority_cycles, 'rule_' . $rule['id']);
        }
    }

    private static function get_user_cycle_count($user_id) {
        // From queue-database.php, we know cqe_cycles_today_by_user tracks today's cycles.
        // But we need total cycles.
        // Let's check how many times they have a reentry_flag = 1 in the queue table?
        // No, that's current queue. We need history.
        // Let's assume there's a global counter or we use what's available.
        // The core uses 'cqe_users_who_cycled_ever' which is just a list of user IDs.
        // For now, let's use a meta field or count historical records if they exist.
        // If no history table, we might need to add a cycle counter to usermeta.
        
        $count = (int)get_user_meta($user_id, 'cqe_total_cycles_completed', true);
        return $count;
    }

    public static function add_manual_rule($data) {
        $rules = get_option('cqe_user_priority_rules', []);
        $new_rule = wp_parse_args($data, [
            'id' => uniqid(),
            'active' => true,
            'cycles_less_than' => 3,
            'account_age_days' => 7,
            'priority_cycles' => 2,
            'name' => 'Automatic Priority Rule'
        ]);
        $rules[] = $new_rule;
        update_option('cqe_user_priority_rules', $rules, false);
    }
}
