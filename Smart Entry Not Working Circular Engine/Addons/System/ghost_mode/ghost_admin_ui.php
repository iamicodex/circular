<?php
namespace CQE;

if (!defined('ABSPATH')) exit;

class Ghost_Admin_UI {
    public static function init() {
        add_filter('cqe_admin_tabs', [self::class, 'register_tab'], 30);
        add_action('admin_menu', [self::class, 'menu'], 35);
    }

    public static function register_tab($tabs) {
        $tabs['cqe_ghost_mode'] = 'Ghost Mode';
        return $tabs;
    }

    public static function menu() {
        add_submenu_page(
            'cqe',
            'Ghost Mode',
            'Ghost Mode',
            'manage_options',
            'cqe_ghost_mode',
            [self::class, 'render_page']
        );
    }

    public static function render_page() {
        $tab = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : 'dashboard';
        
        echo '<div class="wrap cqe-wrap">';
        echo '<h1>Ghost Mode Addon</h1>';
        \CQE\Admin_UI::render_tabs('cqe_ghost_mode');
        
        echo '<h2 class="nav-tab-wrapper sub-tabs">';
        echo '<a class="nav-tab ' . ($tab === 'dashboard' ? 'nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=cqe_ghost_mode&tab=dashboard')) . '">Dashboard</a>';
        echo '<a class="nav-tab ' . ($tab === 'settings' ? 'nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=cqe_ghost_mode&tab=settings')) . '">Settings</a>';
        echo '</h2>';

        switch ($tab) {
            case 'settings':
                self::render_settings_tab();
                break;
            default:
                self::render_dashboard_tab();
                break;
        }
        echo '</div>';
    }

    private static function render_dashboard_tab() {
        if (isset($_POST['cqe_delete_ghost'])) {
            check_admin_referer('cqe_delete_ghost_action');
            $ghost_id = (int)$_POST['ghost_id'];
            Ghost_DB::delete_ghost($ghost_id);
            echo '<div class="updated"><p>Ghost account deleted successfully.</p></div>';
        }

        $active_ghosts_count = Ghost_DB::get_active_ghosts_count();
        $reserve_balance = get_option('cqe_system_reserve_balance', 0);
        $active_ghosts = Ghost_DB::get_active_ghosts();

        echo '<div class="cqe-card">';
        echo '<h2 class="title">Ghost Account Dashboard</h2>';
        
        echo '<div class="cqe-metrics" style="margin-bottom: 30px;">';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($active_ghosts_count) . '</div><div class="cqe-metric__label">Active Ghost Accounts</div></div>';
        echo '<div class="cqe-metric"><div class="cqe-metric__value">' . esc_html($reserve_balance) . '</div><div class="cqe-metric__label">System Reserve Balance</div></div>';
        echo '</div>';

        echo '<h3 class="title">Active Ghost Monitor Queue</h3>';
        if (empty($active_ghosts)) {
            echo '<div style="padding: 20px; background: #fff8e5; border-left: 4px solid #ffb900;">';
            echo '<p><strong>No ghost accounts currently active in the rotation.</strong></p>';
            echo '<p>Ghost accounts are created based on your settings in the Settings tab.</p>';
            echo '</div>';
        } else {
            echo '<div class="cqe-table-wrap"><table class="widefat striped"><thead><tr>';
            echo '<th>Ghost ID</th><th>Owner</th><th>Source</th><th>Payout Enabled</th><th>Created At</th><th>Actions</th>';
            echo '</tr></thead><tbody>';
            foreach ($active_ghosts as $ghost) {
                $owner_name = 'System';
                if (!empty($ghost->owner_id)) {
                    $owner_user = get_userdata($ghost->owner_id);
                    $owner_name = $owner_user ? $owner_user->display_name . ' (#' . $ghost->owner_id . ')' : 'User #' . $ghost->owner_id;
                }

                echo '<tr>';
                echo '<td><strong>#' . (int)$ghost->ghost_id . '</strong></td>';
                echo '<td>' . esc_html($owner_name) . '</td>';
                echo '<td><code style="text-transform: uppercase; font-size: 10px;">' . esc_html($ghost->source) . '</code></td>';
                echo '<td>' . ($ghost->payout_enabled ? '<span class="cqe-status-badge status-active">YES</span>' : '<span class="cqe-status-badge status-inactive">NO</span>') . '</td>';
                echo '<td>' . esc_html($ghost->created_at) . '</td>';
                echo '<td>';
                echo '<form method="post" style="display:inline;" onsubmit="return confirm(\'Are you sure you want to delete this ghost account?\');">';
                wp_nonce_field('cqe_delete_ghost_action');
                echo '<input type="hidden" name="ghost_id" value="' . (int)$ghost->ghost_id . '">';
                echo '<button type="submit" name="cqe_delete_ghost" class="button button-link-delete">Delete</button>';
                echo '</form>';
                echo '</td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div>';
    }

    private static function render_settings_tab() {
        if (isset($_POST['cqe_ghost_settings_save'])) {
            check_admin_referer('cqe_ghost_settings_action');
            $settings = [
                'enable_reentry_source' => isset($_POST['enable_reentry_source']) ? 1 : 0,
                'renewal_activation_addon' => sanitize_text_field($_POST['renewal_activation_addon']),
                'renewal_activation_target' => sanitize_text_field($_POST['renewal_activation_target']),
                'renewal_user_payout_amount' => (float)$_POST['renewal_user_payout_amount'],
                'user_payout_addon' => sanitize_text_field($_POST['user_payout_addon']),
                'user_payout_mycred_point_type' => sanitize_text_field($_POST['user_payout_mycred_point_type']),
                'system_reserve_addon' => sanitize_text_field($_POST['system_reserve_addon']),
                'system_reserve_mycred_point_type' => sanitize_text_field($_POST['system_reserve_mycred_point_type']),
                'enable_auto_cleanup' => isset($_POST['enable_auto_cleanup']) ? 1 : 0,
                'system_user_id' => (int)$_POST['system_user_id']
            ];
            update_option('cqe_ghost_mode_settings', $settings, false);
            echo '<div class="updated"><p>Ghost Mode settings saved!</p></div>';
        }

        $settings = get_option('cqe_ghost_mode_settings', []);
        $defaults = [
            'enable_reentry_source' => 0,
            'renewal_activation_addon' => 'woocommerce_integration',
            'renewal_activation_target' => 'all',
            'renewal_user_payout_amount' => 100.0,
            'user_payout_addon' => 'mycred_payout',
            'user_payout_mycred_point_type' => 'mycred_default',
            'system_reserve_addon' => '',
            'system_reserve_mycred_point_type' => 'mycred_default',
            'enable_auto_cleanup' => 1,
            'system_user_id' => 1
        ];
        $settings = wp_parse_args($settings, $defaults);

        $activation_addons = \CQE\Addon::manageable_addons_by_type('Activation', true);
        $payout_addons = \CQE\Addon::manageable_addons_by_type('Payout', true);
        $point_types = [];
        if (function_exists('mycred_get_types')) {
            $point_types = mycred_get_types();
        }

        $products = [];
        if (class_exists('WooCommerce')) {
            $products = get_posts(['post_type' => 'product', 'post_status' => 'publish', 'numberposts' => -1]);
        }
        ?>
        <div class="card">
            <form method="post">
                <?php wp_nonce_field('cqe_ghost_settings_action'); ?>
                <table class="form-table">
                    <tr>
                        <th colspan="2"><h3>Ghost Sources</h3></th>
                    </tr>
                    <tr>
                        <th>Enable Re-entry Source</th>
                        <td>
                            <input type="checkbox" name="enable_reentry_source" value="1" <?php checked($settings['enable_reentry_source']); ?>>
                            <span class="description">Automatically create a ghost account when the system generates a re-entry cycle.</span>
                        </td>
                    </tr>
                    <tr>
                        <th>Renewal Activation Addon</th>
                        <td>
                            <select name="renewal_activation_addon">
                                <option value="">None (Disabled)</option>
                                <?php foreach ($activation_addons as $id => $a): ?>
                                    <option value="<?php echo esc_attr($id); ?>" <?php selected($settings['renewal_activation_addon'], $id); ?>>
                                        <?php echo esc_html(\CQE\Addon::title_for_id($id)); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <span class="description">Select the activation addon that will trigger Renewal Ghost creation.</span>
                        </td>
                    </tr>
                    <?php if ($settings['renewal_activation_addon'] === 'woocommerce_integration' && !empty($products)): ?>
                    <tr>
                        <th>Ghost Product Scope</th>
                        <td>
                            <select name="renewal_activation_target">
                                <option value="all" <?php selected($settings['renewal_activation_target'], 'all'); ?>>All Products (Respect Plan Ghost Toggle)</option>
                                <?php foreach ($products as $p): ?>
                                    <option value="<?php echo esc_attr($p->ID); ?>" <?php selected($settings['renewal_activation_target'], (string)$p->ID); ?>>
                                        <?php echo esc_html($p->post_title); ?> (#<?php echo (int)$p->ID; ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <span class="description">Limit ghost creation to a specific product, or allow any product marked as a ghost in the Plans tab.</span>
                        </td>
                    </tr>
                    <?php endif; ?>
                    
                    <tr>
                        <th colspan="2"><h3>User Payout Settings</h3></th>
                    </tr>
                    <tr>
                        <th>Renewal User Payout Amount</th>
                        <td>
                            <input type="number" step="0.01" name="renewal_user_payout_amount" value="<?php echo esc_attr($settings['renewal_user_payout_amount']); ?>">
                            <span class="description">The portion of the cycle payout that goes back to the user for Renewal Ghosts.</span>
                        </td>
                    </tr>
                    <tr>
                        <th>User Payout Addon</th>
                        <td>
                            <select name="user_payout_addon" id="user_payout_addon" onchange="togglePayoutOptions('user')">
                                <option value="">None (Skip Payout)</option>
                                <?php foreach ($payout_addons as $id => $a): ?>
                                    <option value="<?php echo esc_attr($id); ?>" <?php selected($settings['user_payout_addon'], $id); ?>>
                                        <?php echo esc_html(\CQE\Addon::title_for_id($id)); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    <tr id="user_payout_mycred_options" style="<?php echo ($settings['user_payout_addon'] === 'mycred_payout') ? '' : 'display:none;'; ?>">
                        <th>User Payout Type (myCRED)</th>
                        <td>
                            <select name="user_payout_mycred_point_type">
                                <option value="">Default</option>
                                <?php foreach ($point_types as $key => $label): ?>
                                    <option value="<?php echo esc_attr($key); ?>" <?php selected($settings['user_payout_mycred_point_type'], $key); ?>>
                                        <?php echo esc_html($label); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>

                    <tr>
                        <th colspan="2"><h3>System Reserve Settings</h3></th>
                    </tr>
                    <tr>
                        <th>System Reserve Payout Addon</th>
                        <td>
                            <select name="system_reserve_addon" id="system_reserve_addon" onchange="togglePayoutOptions('reserve')">
                                <option value="">None (Internal Reserve Ledger Only)</option>
                                <?php foreach ($payout_addons as $id => $a): ?>
                                    <option value="<?php echo esc_attr($id); ?>" <?php selected($settings['system_reserve_addon'], $id); ?>>
                                        <?php echo esc_html(\CQE\Addon::title_for_id($id)); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    <tr id="reserve_payout_mycred_options" style="<?php echo ($settings['system_reserve_addon'] === 'mycred_payout') ? '' : 'display:none;'; ?>">
                        <th>Reserve Payout Type (myCRED)</th>
                        <td>
                            <select name="system_reserve_mycred_point_type">
                                <option value="">Default</option>
                                <?php foreach ($point_types as $key => $label): ?>
                                    <option value="<?php echo esc_attr($key); ?>" <?php selected($settings['system_reserve_mycred_point_type'], $key); ?>>
                                        <?php echo esc_html($label); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th>System Recipient User ID</th>
                        <td>
                            <input type="number" name="system_user_id" value="<?php echo esc_attr($settings['system_user_id']); ?>">
                            <span class="description">The user ID that will receive the system reserve payouts.</span>
                        </td>
                    </tr>

                    <tr>
                        <th colspan="2"><h3>Lifecycle Rules</h3></th>
                    </tr>
                    <tr>
                        <th>Enable Auto-Cleanup</th>
                        <td>
                            <input type="checkbox" name="enable_auto_cleanup" value="1" <?php checked($settings['enable_auto_cleanup']); ?>>
                            <span class="description">Delete ghost records and virtual user meta after 1 cycle completion</span>
                        </td>
                    </tr>
                </table>
                <p class="submit"><input type="submit" name="cqe_ghost_settings_save" class="button button-primary" value="Save Settings"></p>
            </form>
            <script>
            function togglePayoutOptions(type) {
                var addonId = (type === 'user') ? 'user_payout_addon' : 'system_reserve_addon';
                var rowId = (type === 'user') ? 'user_payout_mycred_options' : 'reserve_payout_mycred_options';
                
                var addon = document.getElementById(addonId).value;
                var mycredRow = document.getElementById(rowId);
                
                if (mycredRow) {
                    if (addon === 'mycred_payout') {
                        mycredRow.style.display = '';
                    } else {
                        mycredRow.style.display = 'none';
                    }
                }
            }
            </script>
        </div>
        <?php
    }
}
