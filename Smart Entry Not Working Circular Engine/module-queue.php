<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
final class Queue_Module {
    public static function register_tab($tabs) {
        if (!is_array($tabs)) $tabs = [];
        $tabs['cqe-queue'] = 'Queue';
        return $tabs;
    }
    public static function menu() {
        add_submenu_page('cqe', 'Queue', 'Queue', 'manage_options', 'cqe-queue', [self::class, 'page']);
    }
    public static function page() {
        $q = Queue_DB::get_queue();
        echo '<div class="wrap cqe-wrap"><h1>Queue Management</h1>';
        \CQE\Admin_UI::render_tabs('cqe-queue');
        echo '<div class="cqe-card">';
        echo '<form method="post"><input type="hidden" name="cqe_force_cycle" value="1"><button class="button button-primary">Force Cycle</button></form>';
        echo '<form method="post" style="margin-top:10px;"><input type="hidden" name="cqe_reset_queue" value="1"><button class="button">Reset Queue (Testing)</button></form>';
        echo '<h2 class="title" style="margin-top:20px;">Add Test Users</h2>';
        $plans = get_option('cqe_plans', []);
        echo '<form method="post"><p><label>Plan</label><select name="test_plan_id">';
        foreach ($plans as $key => $pl) {
            $label = (isset($pl['name']) ? $pl['name'] : 'Plan') . (isset($pl['product_id']) ? ' (Product #' . (int)$pl['product_id'] . ')' : '');
            echo '<option value="' . esc_attr($key) . '">' . esc_html($label) . '</option>';
        }
        echo '</select></p>';
        echo '<p><label>Number of users to add</label><input name="test_user_count" type="number" min="1" value="1"></p>';
        echo '<p><button class="button" name="cqe_add_test_users" value="1">Add Test Users</button></p></form>';
        echo '<div class="cqe-table-wrap" style="margin-top:20px;"><table class="widefat striped"><thead><tr><th>User</th><th>Plan</th><th>Position (SN)</th><th>Entry Time</th></tr></thead><tbody>';
        $reentry_serial = [];
        foreach ($q as $row) {
            $sn = (string)$row->queue_position;
            if (!empty($row->reentry_flag)) {
                $re_no = isset($row->reentry_number) ? (int)$row->reentry_number : 0;
                if ($re_no > 0) {
                    $sn .= 'R-' . $re_no;
                } else {
                    $key = (string)$row->user_id . ':' . (string)$row->plan_id;
                    $reentry_serial[$key] = isset($reentry_serial[$key]) ? ((int)$reentry_serial[$key] + 1) : 1;
                    $sn .= 'R-' . $reentry_serial[$key];
                }
                $cy = isset($row->cycle_number) ? (int)$row->cycle_number : 0;
                if ($cy > 0) {
                    $sn .= ' (C' . $cy . ')';
                }
            }
            $uu = get_userdata((int)$row->user_id);
            $nm = $uu ? $uu->display_name : (string)$row->user_id;
            $prod_title = '';
            if (!empty($row->plan_id)) {
                $post = get_post((int)$row->plan_id);
                $prod_title = $post ? $post->post_title . ' (#' . (int)$row->plan_id . ')' : '#' . (int)$row->plan_id;
            }
            echo '<tr><td>' . esc_html($nm) . '</td><td>' . esc_html($prod_title) . '</td><td>' . esc_html($sn) . '</td><td>' . esc_html($row->entry_time) . '</td></tr>';
        }
        echo '</tbody></table></div>';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cqe_force_cycle'])) {
            \CQE\Queue_Cycle::check_and_cycle(null);
            echo '<div class="updated"><p>Cycle triggered.</p></div>';
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cqe_reset_queue'])) {
            if (current_user_can('manage_options')) {
                \CQE\Engine::system_reset();
                echo '<div class="updated"><p>Queue reset.</p></div>';
            }
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cqe_add_test_users'])) {
            $plan_id = isset($_POST['test_plan_id']) ? sanitize_text_field($_POST['test_plan_id']) : '';
            $count = isset($_POST['test_user_count']) ? max(1, (int)$_POST['test_user_count']) : 1;
            $uid = get_current_user_id();
            if (!empty($plan_id)) {
                $plans = get_option('cqe_plans', []);
                $plans = is_array($plans) ? $plans : [];
                $product_id = isset($plans[$plan_id]['product_id']) ? (int)$plans[$plan_id]['product_id'] : (int)$plan_id;
                \CQE\Queue_DB::add_users($uid, $product_id, $count);
                do_action('cqe_external_entries_added', $uid, $product_id, $count, current_time('mysql'));
                do_action('cqe_maybe_cycle', null);
                echo '<div class="updated"><p>Added ' . esc_html($count) . ' test users for plan ' . esc_html($plan_id) . '.</p></div>';
            }
        }
        echo '</div>';
        echo '</div>';
    }
}
add_filter('cqe_admin_tabs', [\CQE\Queue_Module::class, 'register_tab'], 10, 1);
add_action('admin_menu', [\CQE\Queue_Module::class, 'menu']);
