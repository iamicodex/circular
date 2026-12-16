<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
final class Dashboard_Server_Stats {
    public static function render() {
        $count = Queue_DB::count_all();
        $server = Queue_DB::get_server();
        if (!$server && $count > 0) {
            \CQE\Queue_DB::normalize_positions();
            $server = Queue_DB::get_server();
        }
        $server_name = '';
        $remaining = 0;
        $next_server_name = '';
        $required = 0;
        $next_server_requirement = 0;
        if ($server) {
            $u = get_userdata((int)$server->user_id);
            $server_name = $u ? $u->display_name : (string)$server->user_id;
            $plan = (int)$server->plan_id;
            $ps = \CQE\Queue_Cycle::plan_settings_for_plan_id($plan);
            $req = isset($ps['cycle_size']) ? (int)$ps['cycle_size'] : (int)\CQE\Queue_Cycle::settings()['default_cycle_size'];
            $required = $req;
            $epoch_ticks = (int)get_option('cqe_cycle_epoch_ticks', -1);
            if ($epoch_ticks < 0) {
                $epoch_ticks = (int)get_option('cqe_external_ticks', 0);
                update_option('cqe_cycle_epoch_ticks', $epoch_ticks, false);
                $epoch_time = get_option('cqe_cycle_epoch', '');
                if (empty($epoch_time)) {
                    update_option('cqe_cycle_epoch', $server->entry_time, false);
                }
                $epoch_id = \CQE\Queue_DB::max_id();
                update_option('cqe_cycle_epoch_id', $epoch_id, false);
                update_option('cqe_cycle_epoch_offset', 0, false);
            }
            $epoch_offset = (int)get_option('cqe_cycle_epoch_offset', 0);
            $epoch_id = (int)get_option('cqe_cycle_epoch_id', 0);
            if ($epoch_id <= 0) {
                $epoch_id = \CQE\Queue_DB::max_id();
                update_option('cqe_cycle_epoch_id', $epoch_id, false);
            }
            $current_ticks = (int)get_option('cqe_external_ticks', 0);
            $new_since = max(0, $current_ticks - $epoch_ticks);
            $reentry_since = \CQE\Queue_DB::count_reentries_after_id($epoch_id);
            $remaining = max(0, $req - ($epoch_offset + $new_since + $reentry_since));
            $q = \CQE\Queue_DB::get_queue();
            foreach ($q as $row) {
                if ((int)$row->queue_position === 1) {
                    $u2 = get_userdata((int)$row->user_id);
                    $next_server_name = $u2 ? $u2->display_name : (string)$row->user_id;
                    $pps = \CQE\Queue_Cycle::plan_settings_for_plan_id((int)$row->plan_id);
                    $next_server_requirement = isset($pps['cycle_size']) ? (int)$pps['cycle_size'] : (int)\CQE\Queue_Cycle::settings()['default_cycle_size'];
                    break;
                }
            }
        }
        echo '<div class="cqe-card">';
        echo '<p><strong>Current server:</strong> ' . esc_html($server ? $server_name : 'None') . '</p>';
        if ($server) {
            echo '<p><strong>Entries needed for next cycle:</strong> ' . esc_html((int)$remaining) . ' <span class="description">(requirement ' . esc_html((int)$required) . ')</span></p>';
            echo '<p><strong>Next server to cycle out:</strong> ' . esc_html($next_server_name ?: 'Unknown') . '</p>';
            if ($next_server_requirement > 0) {
                echo '<p><strong>Next Cycle Requirement:</strong> ' . esc_html((int)$next_server_requirement) . '</p>';
            }
            $q = \CQE\Queue_DB::get_queue();
            $byPos = [];
            foreach ($q as $row) { $byPos[(int)$row->queue_position] = $row; }
            echo '<h2 class="title">Upcoming Servers</h2>';
            echo '<div class="cqe-table-wrap"><table class="widefat striped"><thead><tr><th>Position</th><th>User</th><th>Cycle requirement</th><th>Needed to be server</th><th>Status</th></tr></thead><tbody>';
            $needed_cumulative = max(0, (int)$remaining);
            for ($p = 0; $p <= 6; $p++) {
                if (isset($byPos[$p])) {
                    $row = $byPos[$p];
                    $uu = get_userdata((int)$row->user_id);
                    $nm = $uu ? $uu->display_name : (string)$row->user_id;
                    $pps = \CQE\Queue_Cycle::plan_settings_for_plan_id((int)$row->plan_id);
                    $rq = isset($pps['cycle_size']) ? (int)$pps['cycle_size'] : (int)\CQE\Queue_Cycle::settings()['default_cycle_size'];
                    $need = ($p === 0) ? $needed_cumulative : ($needed_cumulative += $rq);
                    echo '<tr><td>' . esc_html($p) . '</td><td>' . esc_html($nm) . '</td><td>' . esc_html($rq) . '</td><td>' . esc_html($need) . '</td><td>' . ($p === 0 ? 'Active' : '') . '</td></tr>';
                } else {
                    echo '<tr><td>' . esc_html($p) . '</td><td>—</td><td>—</td><td>—</td><td>' . ($p === 0 ? 'Active' : '') . '</td></tr>';
                }
            }
            echo '</tbody></table></div>';
        }
        echo '</div>';
    }
}

