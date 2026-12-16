<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
class Reentry_Manager {
    public static function schedule() {
        if (!wp_next_scheduled('cqe_reentry_cron')) {
            wp_schedule_event(time(), 'hourly', 'cqe_reentry_cron');
        }
    }
    public static function unschedule() {
        $timestamp = wp_next_scheduled('cqe_reentry_cron');
        if ($timestamp) wp_unschedule_event($timestamp, 'cqe_reentry_cron');
    }
    public static function auto_reenter($user_id, $plan_id, $count = null) {
        if ($count === null) {
            $ps = \CQE\Queue_Cycle::plan_settings_for_plan_id((int)$plan_id);
            $count = isset($ps['reentry_positions']) ? max(0, (int)$ps['reentry_positions']) : (int)\CQE\Queue_Cycle::settings()['max_reentries_per_user'];
        }
        $count = max(0, (int)$count);
        if ($count <= 0) {
            do_action('cqe_reentry_added', $user_id, $plan_id, 0);
            Queue_DB::increment_reentry((int)$user_id, (int)$plan_id);
            return;
        }

        $handled = apply_filters('cqe_reentry_override', false, $user_id, $plan_id, $count, current_time('mysql'));
        if ($handled) return;

        $cycle_no = (int)get_option('cqe_cycles_total', 0);
        $parent_id = \CQE\Queue_DB::latest_reentry_row_id((int)$user_id, (int)$plan_id);
        if ($parent_id <= 0) $parent_id = 0;
        
        $added_count = 0;
        for ($i = 0; $i < $count; $i++) {
            // Validate if the user is allowed to re-enter (treated as a potential cycle)
            if (!\CQE\Engine::can_user_cycle($user_id, $plan_id)) {
                \CQE\Engine::log("Re-entry slot blocked: User failed eligibility filter", [
                    'event_type' => 'reentry_blocked',
                    'user_id' => $user_id,
                    'plan_id' => $plan_id,
                    'slot_index' => $i + 1
                ]);
                continue;
            }

            Queue_DB::add_user((int)$user_id, (int)$plan_id, 1, [
                'parent_entry_id' => $parent_id,
                'reentry_number' => $i + 1,
                'cycle_number' => $cycle_no,
            ]);
            $added_count++;
        }
        
        if ($added_count > 0) {
            do_action('cqe_reentry_added', $user_id, $plan_id, $added_count);
            Queue_DB::increment_reentry((int)$user_id, (int)$plan_id);
        }
    }
    public static function auto_reenter_additional($user_id, $plan_id, $additional_count) {
        // Legacy support - now redirects to main auto_reenter with the full count logic
        self::auto_reenter($user_id, $plan_id, $additional_count);
    }
    public static function cron_run() {
        return true;
    }
}
add_action('cqe_cycle_complete', [\CQE\Reentry_Manager::class, 'auto_reenter'], 10, 2);
add_action('cqe_reentry_cron', [\CQE\Reentry_Manager::class, 'cron_run']);
