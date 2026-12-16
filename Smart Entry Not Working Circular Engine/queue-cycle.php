<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
class Queue_Cycle {
    public static function settings() {
        $opt = get_option('cqe_settings', []);
        $opt = is_array($opt) ? $opt : [];
        return wp_parse_args($opt, [
            'default_cycle_size' => 6,
            'positions_per_purchase' => 1,
            'max_reentries_per_user' => 5,
            'allow_multiple_plans' => true,
        ]);
    }
    public static function plan_settings_for_plan_id($plan_id) {
        $plan_id = (int)$plan_id;
        $plans = get_option('cqe_plans', []);
        if (is_array($plans)) {
            foreach ($plans as $key => $pl) {
                if (isset($pl['product_id']) && (int)$pl['product_id'] === $plan_id) {
                    return $pl;
                }
            }
        }
        $legacy = get_option('cqe_plan_' . $plan_id, []);
        return is_array($legacy) ? $legacy : [];
    }
    public static function check_and_cycle($plan_id = null) {
        // Prevent infinite recursion and "Death Spiral"
        static $recursion_guard = 0;
        $max_cycles_per_request = (int)apply_filters('cqe_max_cycles_per_request', 10);
        
        if ($recursion_guard >= $max_cycles_per_request) {
            \CQE\Engine::log("Recursion guard triggered in check_and_cycle. Max cycles reached ($max_cycles_per_request).", [
                'event_type' => 'safety_break',
                'plan_id' => $plan_id,
                'count' => $recursion_guard
            ]);
            return false;
        }

        $count = Queue_DB::count_all();
        if ($count <= 0) return false;

        $recursion_guard++;
        
        try {
            $server = Queue_DB::get_server($plan_id);
            if (!$server) {
                Queue_DB::normalize_positions();
                $server = Queue_DB::get_server($plan_id);
                if (!$server) {
                    $recursion_guard--;
                    return false;
                }
            }

            $server_user = (int)$server->user_id;
            $server_plan = (int)$server->plan_id;
            $plan_settings = self::plan_settings_for_plan_id($server_plan);
            $required = isset($plan_settings['cycle_size']) ? (int)$plan_settings['cycle_size'] : (int)self::settings()['default_cycle_size'];
            
            $epoch_ticks = (int)get_option('cqe_cycle_epoch_ticks', -1);
            if ($epoch_ticks < 0) {
                $epoch_ticks = (int)get_option('cqe_external_ticks', 0);
                update_option('cqe_cycle_epoch_ticks', $epoch_ticks, false);
                $epoch_time = get_option('cqe_cycle_epoch', '');
                if (empty($epoch_time)) {
                    update_option('cqe_cycle_epoch', $server->entry_time, false);
                }
                $epoch_id = Queue_DB::max_id();
                update_option('cqe_cycle_epoch_id', $epoch_id, false);
                update_option('cqe_cycle_epoch_offset', 0, false);
            }

            $epoch_offset = (int)get_option('cqe_cycle_epoch_offset', 0);
            $epoch_id = (int)get_option('cqe_cycle_epoch_id', 0);
            if ($epoch_id <= 0) {
                $epoch_id = Queue_DB::max_id();
                update_option('cqe_cycle_epoch_id', $epoch_id, false);
            }

            $current_ticks = (int)get_option('cqe_external_ticks', 0);
            $new_since = max(0, $current_ticks - $epoch_ticks);
            
            // CRITICAL FIX: Re-entries only count as a fraction of a "tick" to prevent infinite loops
            // If requirement is 6, and 5 re-entries happen, progress becomes 5. 
            // One more re-entry (the 6th) triggers a cycle.
            $reentry_since = Queue_DB::count_reentries_after_id($epoch_id);
            
            // Re-entry Weighting: How much progress each re-entry contributes compared to a new purchase.
            // 1.0 = equal to a purchase. 0.5 = 2 re-entries needed to equal 1 purchase.
            $reentry_weight = (float)apply_filters('cqe_reentry_progress_weight', 1.0);
            $weighted_reentry_progress = $reentry_since * $reentry_weight;

            $progress = $epoch_offset + $new_since + $weighted_reentry_progress;
            
            if ($progress < $required) {
                $recursion_guard--;
                return false;
            }

            $num_cycles = (int)floor($progress / $required);
            
            // Limit cycles in a single batch to avoid timeouts
            $max_batch = (int)apply_filters('cqe_max_cycles_per_batch', 5);
            $num_cycles = min($num_cycles, $max_batch);

            $settings = self::settings();
            $processed_count = 0;

            for ($i = 0; $i < $num_cycles; $i++) {
                // CENTRAL SELECTION GATE: Delegate selection to addons via filters
                $current_server = apply_filters('cqe_select_next_user', null, $server_plan);

                // If no eligible user was selected via filters, fallback to standard queue selection
                if (!$current_server) {
                    $search_depth = (int)apply_filters('cqe_selection_search_depth', 100);
                    $candidates = Queue_DB::get_potential_servers($server_plan, $search_depth);
                    foreach ($candidates as $candidate) {
                        if (\CQE\Engine::can_user_cycle($candidate->user_id, $candidate->plan_id)) {
                            $current_server = $candidate;
                            break;
                        } else {
                            // Automatically move blocked users to the end of the queue 
                            // to keep the system moving and prevent Head-of-Line blocking.
                            Queue_DB::move_server_to_tail($candidate->id);
                            
                            \CQE\Engine::log("User moved to tail: Blocked by central filter", [
                                'event_type' => 'selection_skipped_requeued',
                                'user_id' => $candidate->user_id,
                                'plan_id' => $candidate->plan_id,
                                'original_pos' => $candidate->queue_position
                            ]);
                        }
                    }
                }

                if (!$current_server) {
                    \CQE\Engine::log("Cycle aborted: No eligible users found in queue for Plan $server_plan.", [
                        'event_type' => 'cycle_aborted',
                        'plan_id' => $server_plan
                    ]);
                    break;
                }

                self::cycle_user($current_server, $plan_settings);
                $processed_count++;
            }

            // Update epoch to the current state after all cycles are processed
            update_option('cqe_cycle_epoch', current_time('mysql'), false);
            update_option('cqe_cycle_epoch_ticks', (int)get_option('cqe_external_ticks', 0), false);
            update_option('cqe_cycle_epoch_id', Queue_DB::max_id(), false);
            
            // Important: We store the remainder in the epoch offset.
            // Since $progress can be float due to $reentry_weight, we use fmod or manual subtraction.
            $remaining_progress = $progress - ($num_cycles * $required);
            update_option('cqe_cycle_epoch_offset', $remaining_progress, false);

            $recursion_guard--;
            return $processed_count > 0;

        } catch (\Exception $e) {
            $recursion_guard--;
            \CQE\Engine::log("Error in check_and_cycle: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Internal helper to process a single user cycle.
     */
    public static function cycle_user($server, $plan_settings) {
        $server_user = (int)$server->user_id;
        $server_plan = (int)$server->plan_id;

        \CQE\Engine::log("Cycle triggered for User $server_user (Plan $server_plan) at position {$server->queue_position}", [
            'event_type' => 'cycle',
            'user_id' => $server_user,
            'plan_id' => $server_plan,
            'position' => $server->queue_position
        ]);

        if ((int)$server->queue_position === 0) {
            Queue_DB::shift_forward_all();
        } else {
            Queue_DB::fill_queue_gap((int)$server->queue_position);
        }
        
        // Remove the entry that just cycled - Re-entry is handled by Reentry_Manager
        Queue_DB::delete_entry((int)$server->id);
        
        $repositions = isset($plan_settings['reentry_positions']) ? max(0, (int)$plan_settings['reentry_positions']) : (int)self::settings()['max_reentries_per_user'];
        $repositions = (int)apply_filters('cqe_reentry_positions', $repositions, $server_user, $server_plan, $plan_settings);
        
        do_action('cqe_cycle_complete', $server_user, $server_plan);
        
        $payout_amount = isset($plan_settings['payout_amount']) ? floatval($plan_settings['payout_amount']) : 0.0;
        
        \CQE\Engine::log("Processing payout for User $server_user (Plan $server_plan): $payout_amount", [
            'event_type' => 'payout',
            'user_id' => $server_user,
            'plan_id' => $server_plan,
            'amount' => $payout_amount
        ]);

        $mycred_point_type = '';
        if (isset($plan_settings['payout_mycred_point_type']) && $plan_settings['payout_mycred_point_type'] !== '') {
            $mycred_point_type = (string)$plan_settings['payout_mycred_point_type'];
        } elseif (isset($plan_settings['mycred_point_type'])) {
            $mycred_point_type = (string)$plan_settings['mycred_point_type'];
        }
        do_action('cqe_cycle_payout', $server_user, $server_plan, $payout_amount, $mycred_point_type, $plan_settings);

        // Update total cycles completed meta for priority rules
        $total_completed = (int)get_user_meta($server_user, 'cqe_total_cycles_completed', true);
        update_user_meta($server_user, 'cqe_total_cycles_completed', $total_completed + 1);

        $today = (int)get_option('cqe_cycles_today', 0);
        update_option('cqe_cycles_today', $today + 1, false);
        \CQE\Queue_DB::bump_cycle_today($server_user);
        
        $total = (int)get_option('cqe_cycles_total', 0);
        $cycle_no = $total + 1;
        update_option('cqe_cycles_total', $cycle_no, false);
        
        // Let Reentry_Manager handle the full count of re-entries.
        // It will fire the 'cqe_reentry_override' filter which allows addons to intercept.
        Reentry_Manager::auto_reenter($server_user, $server_plan, $repositions);
    }
}
add_action('cqe_maybe_cycle', function ($plan_id = null) {
    \CQE\Queue_Cycle::check_and_cycle($plan_id);
}, 10, 1);
