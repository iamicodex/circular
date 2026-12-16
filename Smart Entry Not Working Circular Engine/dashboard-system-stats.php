<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
final class Dashboard_System_Stats {
    public static function render() {
        global $wpdb;
        $count = \CQE\Queue_DB::count_all();
        $cycles_today = (int)get_option('cqe_cycles_today', 0);
        $entries_today = (int)get_option('cqe_entries_today_total', 0);
        $reentries_today = (int)get_option('cqe_reentries_today_total', 0);
        
        $reentries_today_by_user = get_option('cqe_reentries_today_by_user', []);
        $reentries_today_by_user = is_array($reentries_today_by_user) ? $reentries_today_by_user : [];
        arsort($reentries_today_by_user);
        
        $cycles_today_by_user = get_option('cqe_cycles_today_by_user', []);
        $cycles_today_by_user = is_array($cycles_today_by_user) ? $cycles_today_by_user : [];
        $unique_users_cycled_today = count(array_keys($cycles_today_by_user));
        
        $total_reentries = \CQE\Queue_DB::count_total_reentries();
        $unique_subscribers = (int)\CQE\Queue_DB::count_unique_users();
        
        // Users Who Ever Cycled: Historical data logic
        $ever_cycled_list = get_option('cqe_users_who_cycled_ever', []);
        $total_subscribers_who_cycled_opt = is_array($ever_cycled_list) ? count($ever_cycled_list) : 0;
        $db_users_who_cycled = (int)\CQE\Queue_DB::count_users_who_cycled();
        $total_subscribers_who_cycled = max($total_subscribers_who_cycled_opt, $db_users_who_cycled, $unique_users_cycled_today);
        
        // Total Re-entries Ever: Historical data logic
        $total_reentries_ever_opt = (int)get_option('cqe_reentries_total', 0);
        $db_reentries_sum = (int)\CQE\Queue_DB::get_total_reentry_count_sum();
        $total_reentries_ever = max($total_reentries_ever_opt, $db_reentries_sum, $reentries_today);
        
        // Smart Re-entry stats
        $pending_smart_users = class_exists(\CQE\Smart_Reentry_Module::class) ? \CQE\Smart_Reentry_Module::pending_users_count() : 0;
        $pending_smart_slots = class_exists(\CQE\Smart_Reentry_Module::class) ? \CQE\Smart_Reentry_Module::pending_slots_estimate() : 0;

        // Spacing Re-entry stats
        $pending_spacing_users = class_exists(\CQE\Spacing_Reentry_Module::class) ? \CQE\Spacing_Reentry_Module::pending_users_count() : 0;
        $pending_spacing_slots = class_exists(\CQE\Spacing_Reentry_Module::class) ? \CQE\Spacing_Reentry_Module::pending_slots_estimate() : 0;

        $pending_reentry_users = $pending_smart_users + $pending_spacing_users;
        $pending_reentry_slots = $pending_smart_slots + $pending_spacing_slots;

        // More accurate unique users count if needed (sum is usually fine for dashboard)
        if (class_exists(\CQE\Smart_Reentry_Module::class) && class_exists(\CQE\Spacing_Reentry_Module::class)) {
            $u1 = $wpdb->get_col("SELECT DISTINCT user_id FROM " . \CQE\Smart_Reentry_Module::table() . " WHERE status = 'pending'");
            $u2 = $wpdb->get_col("SELECT DISTINCT user_id FROM " . \CQE\Spacing_Reentry_Module::table() . " WHERE status = 'pending'");
            $pending_reentry_users = count(array_unique(array_merge($u1, $u2)));
        }

        // Efficiency metrics
        $cycle_completion_rate = $unique_subscribers > 0 ? (($total_subscribers_who_cycled / $unique_subscribers) * 100) : 0;
        
        // Expansion Factor (Today): Total Slots Generated Today / New User Purchases Today
        $new_entries_today = max(1, $entries_today - $reentries_today);
        $expansion_factor_today = $entries_today / $new_entries_today;
        
        // Slots per User (Active): How many slots does each user have in the active queue right now?
        $avg_slots_per_user_active = $unique_subscribers > 0 ? ($count / $unique_subscribers) : 0;
        
        $avg_reentry_per_user = $unique_subscribers > 0 ? ($total_reentries_ever / $unique_subscribers) : 0;
        $reentry_queue_ratio = $count > 0 ? ($pending_reentry_slots / $count) : 0;
        
        // System Health Calculation
        $max_expected = (int)\CQE\Queue_Cycle::settings()['max_reentries_per_user'] + 1;
        $avg_entries_score = $max_expected > 0 ? min(100, ($avg_slots_per_user_active / $max_expected) * 100) : 0;
        $reentry_queue_score = 100 - min(100, $reentry_queue_ratio * 100);
        $pending_slots_score = 100 - min(100, ($pending_reentry_slots > 0 ? ($pending_reentry_slots / 100) * 100 : 0));
        
        $health = ($cycle_completion_rate * 0.4) + ($reentry_queue_score * 0.3) + ($avg_entries_score * 0.2) + ($pending_slots_score * 0.1);
        $health = max(0, min(100, $health));
        
        if ($count <= 0 && $entries_today <= 0 && $cycles_today <= 0 && $pending_reentry_slots <= 0) {
            $health = 0;
        }

        // Add Reset Button (Top Action Bar)
        echo '<div style="display: flex; justify-content: flex-end; margin-bottom: 20px;">';
        echo '<form method="post" onsubmit="return confirm(\'Are you sure you want to perform a FULL system reset? This will clear all queue entries and statistics.\');">';
        wp_nonce_field('cqe_system_reset_action');
        echo '<button type="submit" name="cqe_do_system_reset" class="button button-link-delete" style="color: #d63638; border-color: #d63638;">Reset Entire System Stats & Queue</button>';
        echo '</form>';
        echo '</div>';

        echo '<div class="cqe-metrics">';
        
        // Group 1: Activity Today (Top)
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($entries_today) . '</div><div class="cqe-metric__label">Total Entries Today</div></div>';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($entries_today - $reentries_today) . '</div><div class="cqe-metric__label">New Entries Today</div></div>';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($reentries_today) . '</div><div class="cqe-metric__label">Re-entries Today</div></div>';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($cycles_today) . '</div><div class="cqe-metric__label">Total Cycles Today</div></div>';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html(round($expansion_factor_today, 2)) . '</div><div class="cqe-metric__label">Expansion Factor<br><span class="description">Avg Slots per New User Today</span></div></div>';

        // Group 2: Queue Status
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($count) . '</div><div class="cqe-metric__label">Active Queue Slots<br><span class="description">Total rows in main queue</span></div></div>';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($unique_subscribers) . '</div><div class="cqe-metric__label">Unique Users in Queue</div></div>';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($pending_reentry_users) . '</div><div class="cqe-metric__label">Users in Monitor<br><span class="description">Waiting for re-entry release</span></div></div>';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($pending_reentry_slots) . '</div><div class="cqe-metric__label">Pending Re-entry Slots<br><span class="description">Held back by active rules</span></div></div>';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html(round($avg_slots_per_user_active, 2)) . '</div><div class="cqe-metric__label">Avg Slots per User (Active)</div></div>';

        // Group 3: Lifetime & Performance
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($unique_users_cycled_today) . '</div><div class="cqe-metric__label">Unique Users Cycled Today</div></div>';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($total_subscribers_who_cycled) . '</div><div class="cqe-metric__label">Users Who Ever Cycled</div></div>';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($total_reentries_ever) . '</div><div class="cqe-metric__label">Total Re-entries Ever</div></div>';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html(round($avg_reentry_per_user, 2)) . '</div><div class="cqe-metric__label">Avg Re-entry per User</div></div>';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html(round($health, 0)) . '%</div><div class="cqe-metric__label">System Health Score</div></div>';

        echo '</div>'; // End metrics

        echo '<div class="cqe-card">';
        echo '<h2 class="title">Top Cycling Users Today</h2>';
        if (empty($cycles_today_by_user)) {
            echo '<p>No cycles today.</p>';
        } else {
            echo '<div class="cqe-table-wrap"><table class="widefat striped"><thead><tr><th>User</th><th>Cycles Today</th></tr></thead><tbody>';
            $i = 0;
            foreach ($cycles_today_by_user as $uid => $cnt) {
                $i++;
                if ($i > 10) break;
                $u = get_userdata((int)$uid);
                $nm = $u ? $u->display_name : (string)$uid;
                echo '<tr><td>' . esc_html($nm) . '</td><td>' . esc_html((int)$cnt) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div>';
    }
}
