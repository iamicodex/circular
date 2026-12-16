<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
class Plans_Admin {
    public static function register_tab($tabs) {
        if (!is_array($tabs)) $tabs = [];
        $tabs['cqe-plans'] = 'Plans';
        return $tabs;
    }
    public static function menu() {
        add_submenu_page('cqe', 'Plans', 'Plans', 'manage_options', 'cqe-plans', [self::class, 'page']);
    }
    public static function page() {
        $plans = get_option('cqe_plans', []);
        $plans = is_array($plans) ? $plans : [];
        $products = [];
        if (class_exists('WooCommerce')) {
            $products = get_posts(['post_type' => 'product', 'post_status' => 'publish', 'numberposts' => -1]);
        }
        $point_types = [];
        if (function_exists('mycred_get_types')) {
            $point_types = mycred_get_types();
        }
        $activation_addons = \CQE\Addon::manageable_addons_by_type('Activation', true);
        $payout_addons = \CQE\Addon::manageable_addons_by_type('Payout', true);
        $editing_key = '';
        $editing_plan = null;
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cqe_edit_plan'])) {
            $k = isset($_POST['plan_key']) ? sanitize_text_field($_POST['plan_key']) : '';
            if ($k && isset($plans[$k])) { $editing_key = $k; $editing_plan = $plans[$k]; }
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cqe_plan_delete'])) {
            $k = isset($_POST['plan_key']) ? sanitize_text_field($_POST['plan_key']) : '';
            if ($k && isset($plans[$k])) { 
                $plan_name = isset($plans[$k]['name']) ? $plans[$k]['name'] : $k;
                unset($plans[$k]); 
                update_option('cqe_plans', $plans, false); 
                
                \CQE\Engine::log("Plan deleted: $plan_name", [
                    'event_type' => 'plan_delete',
                    'plan_key' => $k
                ]);

                wp_redirect(admin_url('admin.php?page=cqe-plans&deleted=1'));
                exit;
            }
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cqe_plan_save'])) {
            $plan_key = isset($_POST['plan_key']) ? sanitize_text_field($_POST['plan_key']) : '';
            $is_new = empty($plan_key);
            $name = isset($_POST['name']) ? sanitize_text_field($_POST['name']) : '';
            $product_id = isset($_POST['product_id']) ? (int)$_POST['product_id'] : 0;
            $positions = isset($_POST['positions']) ? max(1, (int)$_POST['positions']) : 1;
            $cycle_size = isset($_POST['cycle_size']) ? max(1, (int)$_POST['cycle_size']) : 50;
            $entry_amount = isset($_POST['entry_amount']) ? floatval($_POST['entry_amount']) : 0.0;
            $payout_amount = isset($_POST['payout_amount']) ? floatval($_POST['payout_amount']) : 0.0;
            $reentry_amount = isset($_POST['reentry_amount']) ? floatval($_POST['reentry_amount']) : 0.0;
            $activation_addon = isset($_POST['activation_addon']) ? sanitize_text_field($_POST['activation_addon']) : '';
            $payout_addon = isset($_POST['payout_addon']) ? sanitize_text_field($_POST['payout_addon']) : '';
            $existing_mycred = $editing_plan && isset($editing_plan['mycred_point_type']) ? (string)$editing_plan['mycred_point_type'] : '';
            $mycred_point_type = array_key_exists('mycred_point_type', $_POST) ? sanitize_text_field($_POST['mycred_point_type']) : $existing_mycred;
            $payout_mycred_point_type = isset($_POST['payout_mycred_point_type']) ? sanitize_text_field($_POST['payout_mycred_point_type']) : '';
            $reentry_positions = isset($_POST['reentry_positions']) ? max(0, (int)$_POST['reentry_positions']) : 1;
            $ghost_renewal_enabled = isset($_POST['ghost_renewal_enabled']) ? 1 : 0;
            if (empty($plan_key)) { $plan_key = 'plan_' . wp_generate_uuid4(); }
            $plans[$plan_key] = [
                'name' => $name,
                'product_id' => $product_id,
                'activation_addon' => $activation_addon,
                'payout_addon' => $payout_addon,
                'positions_per_purchase' => $positions,
                'cycle_size' => $cycle_size,
                'entry_amount' => $entry_amount,
                'payout_amount' => $payout_amount,
                'reentry_amount' => $reentry_amount,
                'mycred_point_type' => $mycred_point_type,
                'payout_mycred_point_type' => $payout_mycred_point_type,
                'reentry_positions' => $reentry_positions,
                'ghost_renewal_enabled' => $ghost_renewal_enabled,
            ];
            update_option('cqe_plans', $plans, false);
            
            \CQE\Engine::log($is_new ? "New plan created: $name" : "Plan updated: $name", [
                'event_type' => $is_new ? 'plan_create' : 'plan_update',
                'plan_key' => $plan_key,
                'product_id' => $product_id
            ]);

            wp_redirect(admin_url('admin.php?page=cqe-plans&updated=1'));
            exit;
        }
        echo '<div class="wrap cqe-wrap"><h1>Plans</h1>';
        \CQE\Admin_UI::render_tabs('cqe-plans');

        if (isset($_GET['updated'])) {
            echo '<div class="updated"><p>Plan saved.</p></div>';
        }
        if (isset($_GET['deleted'])) {
            echo '<div class="updated"><p>Plan deleted.</p></div>';
        }
        echo '<div class="cqe-card">';
        echo '<h2>Existing Plans</h2>';
        echo '<div class="cqe-table-wrap"><table class="widefat striped"><thead><tr><th>Name</th><th>Product</th><th>Activation</th><th>Payout</th><th>Payout type</th><th>Positions</th><th>Cycle</th><th>Entry</th><th>Payout amount</th><th>Re-entry</th><th>Re-entry positions</th><th>Actions</th></tr></thead><tbody>';
        foreach ($plans as $key => $pl) {
            $prod_title = '';
            if (!empty($pl['product_id'])) {
                $post = get_post((int)$pl['product_id']);
                $prod_title = $post ? $post->post_title . ' (#' . (int)$pl['product_id'] . ')' : '#' . (int)$pl['product_id'];
            }
            echo '<tr>';
            echo '<td>' . esc_html(isset($pl['name']) ? $pl['name'] : '') . '</td>';
            echo '<td>' . esc_html($prod_title) . '</td>';
            $act = isset($pl['activation_addon']) ? (string)$pl['activation_addon'] : '';
            $pay = isset($pl['payout_addon']) ? (string)$pl['payout_addon'] : '';
            echo '<td>' . esc_html($act !== '' ? $act : '—') . '</td>';
            echo '<td>' . esc_html($pay !== '' ? $pay : '—') . '</td>';
            $payout_type = '';
            if ($pay === 'mycred_payout') {
                $payout_type = isset($pl['payout_mycred_point_type']) && $pl['payout_mycred_point_type'] !== '' ? (string)$pl['payout_mycred_point_type'] : (isset($pl['mycred_point_type']) ? (string)$pl['mycred_point_type'] : '');
                if (is_array($point_types) && isset($point_types[$payout_type])) {
                    $payout_type = (string)$point_types[$payout_type];
                }
            }
            echo '<td>' . esc_html($payout_type !== '' ? $payout_type : '—') . '</td>';
            echo '<td>' . esc_html(isset($pl['positions_per_purchase']) ? $pl['positions_per_purchase'] : '') . '</td>';
            echo '<td>' . esc_html(isset($pl['cycle_size']) ? $pl['cycle_size'] : '') . '</td>';
            echo '<td>' . esc_html(isset($pl['entry_amount']) ? $pl['entry_amount'] : '') . '</td>';
            echo '<td>' . esc_html(isset($pl['payout_amount']) ? $pl['payout_amount'] : '') . '</td>';
            echo '<td>' . esc_html(isset($pl['reentry_amount']) ? $pl['reentry_amount'] : '') . '</td>';
            echo '<td>' . esc_html(isset($pl['reentry_positions']) ? $pl['reentry_positions'] : '') . '</td>';
            echo '<td>';
            echo '<form method="post" style="display:inline;"><input type="hidden" name="plan_key" value="' . esc_attr($key) . '"><button class="button" name="cqe_edit_plan" value="1">Edit</button></form> ';
            echo '<form method="post" style="display:inline;margin-left:6px;"><input type="hidden" name="plan_key" value="' . esc_attr($key) . '"><button class="button" name="cqe_plan_delete" value="1" onclick="return confirm(\'Delete this plan?\')">Delete</button></form>';
            echo '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        $name_val = $editing_plan ? $editing_plan['name'] : '';
        $product_val = $editing_plan ? (int)$editing_plan['product_id'] : 0;
        $positions_val = $editing_plan ? (int)$editing_plan['positions_per_purchase'] : 1;
        $cycle_val = $editing_plan ? (int)$editing_plan['cycle_size'] : 50;
        $entry_val = $editing_plan ? (float)$editing_plan['entry_amount'] : 0.0;
        $payout_val = $editing_plan ? (float)$editing_plan['payout_amount'] : 0.0;
        $reentry_val = $editing_plan ? (float)$editing_plan['reentry_amount'] : 0.0;
        $mycred_val = $editing_plan ? $editing_plan['mycred_point_type'] : '';
        $activation_addon_val = $editing_plan && isset($editing_plan['activation_addon']) ? $editing_plan['activation_addon'] : 'woocommerce_integration';
        $payout_addon_val = $editing_plan && isset($editing_plan['payout_addon']) ? $editing_plan['payout_addon'] : 'mycred_payout';
        $payout_mycred_val = $editing_plan && isset($editing_plan['payout_mycred_point_type']) ? $editing_plan['payout_mycred_point_type'] : '';
        $reentry_positions_val = $editing_plan ? (int)$editing_plan['reentry_positions'] : 1;
        $ghost_renewal_val = $editing_plan && isset($editing_plan['ghost_renewal_enabled']) ? (int)$editing_plan['ghost_renewal_enabled'] : 0;
        echo '<h2 style="margin-top:20px;">' . ($editing_plan ? 'Edit Plan' : 'Add New Plan') . '</h2>';
        echo '<form method="post">';
        if ($editing_plan) { echo '<input type="hidden" name="plan_key" value="' . esc_attr($editing_key) . '">'; }
        echo '<p><label>Plan name</label><input name="name" type="text" value="' . esc_attr($name_val) . '" required></p>';
        echo '<p><label>WooCommerce Product</label><select name="product_id" required>';
        foreach ($products as $p) {
            $sel = ($product_val === (int)$p->ID) ? ' selected' : '';
            echo '<option value="' . esc_attr($p->ID) . '"' . $sel . '>' . esc_html($p->post_title) . ' (#' . esc_html($p->ID) . ')</option>';
        }
        echo '</select></p>';
        echo '<p><label>Activation addon</label><select name="activation_addon"><option value="">None</option>';
        foreach ($activation_addons as $id => $a) {
            $sel = ($activation_addon_val === $id) ? ' selected' : '';
            echo '<option value="' . esc_attr($id) . '"' . $sel . '>' . esc_html($id) . '</option>';
        }
        echo '</select></p>';
        echo '<p><label>Payout addon</label><select name="payout_addon"><option value="">None</option>';
        foreach ($payout_addons as $id => $a) {
            $sel = ($payout_addon_val === $id) ? ' selected' : '';
            echo '<option value="' . esc_attr($id) . '"' . $sel . '>' . esc_html($id) . '</option>';
        }
        echo '</select></p>';
        echo '<p><label>Ghost Mode: Enable Renewal Ghost</label><input name="ghost_renewal_enabled" type="checkbox" value="1" ' . checked($ghost_renewal_val, 1, false) . '> <span class="description">If checked, purchases of this product will create a Ghost Account instead of a regular user entry.</span></p>';
        echo '<p><label>Positions per purchase</label><input name="positions" type="number" min="1" value="' . esc_attr($positions_val) . '"></p>';
        echo '<p><label>Cycle requirement</label><input name="cycle_size" type="number" min="1" value="' . esc_attr($cycle_val) . '"></p>';
        echo '<p><label>Entry amount</label><input name="entry_amount" type="number" step="0.01" min="0" value="' . esc_attr($entry_val) . '"></p>';
        echo '<p><label>Payout amount</label><input name="payout_amount" type="number" step="0.01" min="0" value="' . esc_attr($payout_val) . '"></p>';
        echo '<p><label>Re-entry amount</label><input name="reentry_amount" type="number" step="0.01" min="0" value="' . esc_attr($reentry_val) . '"></p>';
        if ($payout_addon_val === 'mycred_payout') {
            $payout_ttl = \CQE\Addon::title_for_id('mycred_payout');
            echo '<p><label>' . esc_html($payout_ttl) . ' Payout Type</label><select name="payout_mycred_point_type"><option value="">Default</option>';
            foreach ($point_types as $key => $label) {
                $sel = ($payout_mycred_val === $key) ? ' selected' : '';
                echo '<option value="' . esc_attr($key) . '"' . $sel . '>' . esc_html($label) . '</option>';
            }
            echo '</select></p>';
        }
        echo '<p><label>Re-entry positions</label><input name="reentry_positions" type="number" min="0" value="' . esc_attr($reentry_positions_val) . '"></p>';
        echo '<p><button class="button button-primary" name="cqe_plan_save" value="1">' . ($editing_plan ? 'Update Plan' : 'Add Plan') . '</button></p>';
        echo '</form>';
        echo '</div></div>';
    }
}
add_filter('cqe_admin_tabs', [\CQE\Plans_Admin::class, 'register_tab'], 20, 1);
add_action('admin_menu', [\CQE\Plans_Admin::class, 'menu']);
