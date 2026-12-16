<?php
namespace CQE;

if (!defined('ABSPATH')) exit;

class Priority_Engine {
    public static function init() {
        // Hook into cycle completion to decrement priority cycles
        add_action('cqe_cycle_complete', [self::class, 'handle_cycle_completion'], 10, 2);
        
        // CENTRAL SELECTION GATE: Hook into selection to influence order
        add_filter('cqe_select_next_user', [self::class, 'select_priority_user'], 10, 2);
    }

    /**
     * CENTRAL SELECTION GATE: Selection Implementation
     * Only selects users who pass the central eligibility filter.
     */
    public static function select_priority_user($selected, $plan_id) {
        if ($selected !== null) return $selected; // Already selected by another addon

        $settings = get_option('cqe_user_priority_settings', []);
        if (empty($settings['enabled'])) return null;

        global $wpdb;
        $table = Queue_DB::table();
        
        // Fetch potential priority candidates
        $candidates = $wpdb->get_results($wpdb->prepare("
            SELECT q.*
            FROM $table q
            JOIN {$wpdb->usermeta} um 
                ON q.user_id = um.user_id 
                AND um.meta_key = 'priority_cycles_remaining'
            LEFT JOIN {$wpdb->usermeta} um_time
                ON q.user_id = um_time.user_id
                AND um_time.meta_key = 'priority_created_time'
            WHERE q.plan_id = %d 
            AND q.queue_position >= 0
            AND CAST(um.meta_value AS UNSIGNED) > 0
            ORDER BY um_time.meta_value ASC, q.queue_position ASC
            LIMIT 10
        ", $plan_id));

        foreach ($candidates as $candidate) {
            // CRITICAL: Respect the central eligibility filter
            if (\CQE\Engine::can_user_cycle($candidate->user_id, $candidate->plan_id)) {
                \CQE\Engine::log("Priority user selected for cycle", [
                    'event_type' => 'priority_selection',
                    'user_id' => $candidate->user_id,
                    'plan_id' => $candidate->plan_id
                ]);
                return $candidate;
            } else {
                \CQE\Engine::log("Priority user skipped: Failed central eligibility", [
                    'event_type' => 'priority_skipped',
                    'user_id' => $candidate->user_id,
                    'plan_id' => $candidate->plan_id
                ]);
            }
        }

        return null;
    }

    /**
     * Identify the next eligible priority user for a specific plan.
     * (Legacy method, now partially replaced by select_priority_user)
     */
    public static function get_next_priority_user($plan_id) {
        $settings = get_option('cqe_user_priority_settings', []);
        if (empty($settings['enabled'])) return null;

        global $wpdb;
        $table = Queue_DB::table();
        
        return $wpdb->get_var($wpdb->prepare("
            SELECT q.user_id
            FROM $table q
            JOIN {$wpdb->usermeta} um 
                ON q.user_id = um.user_id 
                AND um.meta_key = 'priority_cycles_remaining'
            LEFT JOIN {$wpdb->usermeta} um_time
                ON q.user_id = um_time.user_id
                AND um_time.meta_key = 'priority_created_time'
            WHERE q.plan_id = %d 
            AND q.queue_position >= 0
            AND CAST(um.meta_value AS UNSIGNED) > 0
            ORDER BY um_time.meta_value ASC, q.queue_position ASC
            LIMIT 1
        ", $plan_id));
    }

    /**
     * Decrement priority cycles when a user completes a cycle.
     */
    public static function handle_cycle_completion($user_id, $plan_id) {
        $cycles_remaining = (int)get_user_meta($user_id, 'priority_cycles_remaining', true);
        
        if ($cycles_remaining > 0) {
            $new_count = $cycles_remaining - 1;
            update_user_meta($user_id, 'priority_cycles_remaining', $new_count);
            
            // FAIRNESS UPDATE: Move the user to the back of the priority rotation 
            // by updating their priority timestamp. This ensures other priority 
            // users get a turn before this user cycles again.
            update_user_meta($user_id, 'priority_created_time', current_time('mysql'));
            
            Engine::log("Priority cycle decremented for User $user_id. Remaining: $new_count. Timestamp updated for rotation.", [
                'event_type' => 'priority_update',
                'user_id' => $user_id,
                'cycles_remaining' => $new_count
            ]);

            if ($new_count <= 0) {
                self::remove_priority($user_id);
            }
        }
    }

    public static function remove_priority($user_id) {
        delete_user_meta($user_id, 'priority_cycles_remaining');
        delete_user_meta($user_id, 'priority_created_time');
        delete_user_meta($user_id, 'priority_rule_source');
        
        Engine::log("Priority removed for User $user_id", [
            'event_type' => 'priority_removed',
            'user_id' => $user_id
        ]);
    }

    public static function reset() {
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE meta_key IN ('priority_cycles_remaining', 'priority_created_time', 'priority_rule_source', 'cqe_total_cycles_completed')");
        
        Engine::log("Priority system and user cycle counts reset globally", [
            'event_type' => 'priority_reset_all'
        ]);
    }

    public static function set_priority($user_id, $cycles, $source = 'manual') {
        $cycles = (int)$cycles;
        if ($cycles <= 0) {
            self::remove_priority($user_id);
            return;
        }

        update_user_meta($user_id, 'priority_cycles_remaining', $cycles);
        update_user_meta($user_id, 'priority_created_time', current_time('mysql'));
        update_user_meta($user_id, 'priority_rule_source', $source);
        
        Engine::log("Priority set for User $user_id: $cycles cycles (Source: $source)", [
            'event_type' => 'priority_set',
            'user_id' => $user_id,
            'cycles' => $cycles,
            'source' => $source
        ]);
    }

    public static function set_priority_bulk($target_type, $target_value, $cycles, $source = 'manual_admin', $filters = []) {
        global $wpdb;
        $user_ids = [];

        if ($target_type === 'all') {
            $sql = "SELECT ID FROM {$wpdb->users} u";
            $where = ["1=1"];
            
            if (!empty($filters['max_cycles'])) {
                $max_cycles = (int)$filters['max_cycles'];
                $sql .= " LEFT JOIN {$wpdb->usermeta} um_cycles ON (u.ID = um_cycles.user_id AND um_cycles.meta_key = 'cqe_total_cycles_completed')";
                $where[] = $wpdb->prepare("(CAST(IFNULL(um_cycles.meta_value, 0) AS UNSIGNED) < %d)", $max_cycles);
            }
            
            $sql .= " WHERE " . implode(" AND ", $where);
            $user_ids = $wpdb->get_col($sql);
        } elseif ($target_type === 'range') {
            $parts = explode('-', $target_value);
            $start = isset($parts[0]) ? (int)$parts[0] : 0;
            $end = isset($parts[1]) ? (int)$parts[1] : 0;
            if ($start > 0 && $end >= $start) {
                $user_ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->users} WHERE ID BETWEEN %d AND %d", $start, $end));
            }
        } elseif ($target_type === 'single') {
            $user_ids = [(int)$target_value];
        }

        foreach ($user_ids as $uid) {
            self::set_priority($uid, $cycles, $source);
        }

        return count($user_ids);
    }

    public static function get_active_priority_users_count() {
        global $wpdb;
        return (int)$wpdb->get_var("
            SELECT COUNT(DISTINCT user_id) 
            FROM {$wpdb->usermeta} 
            WHERE meta_key = 'priority_cycles_remaining' 
            AND CAST(meta_value AS UNSIGNED) > 0
        ");
    }
}
