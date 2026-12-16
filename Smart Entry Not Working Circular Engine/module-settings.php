<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
final class Settings_Module {
    public static function register_tab($tabs) {
        if (!is_array($tabs)) $tabs = [];
        $tabs['cqe-settings'] = 'Settings';
        return $tabs;
    }
    public static function menu() {
        add_submenu_page('cqe', 'Settings', 'Settings', 'manage_options', 'cqe-settings', [self::class, 'page']);
    }
    public static function page() {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cqe_settings_save'])) {
            $default_cycle_size = isset($_POST['default_cycle_size']) ? max(1, (int)$_POST['default_cycle_size']) : 6;
            $allow_multiple_plans = isset($_POST['allow_multiple_plans']) ? (bool)$_POST['allow_multiple_plans'] : true;
            $opt = get_option('cqe_settings', []);
            $opt = is_array($opt) ? $opt : [];
            $opt['default_cycle_size'] = $default_cycle_size;
            $opt['allow_multiple_plans'] = $allow_multiple_plans;
            update_option('cqe_settings', $opt, false);
            wp_redirect(admin_url('admin.php?page=cqe-settings&updated=1'));
            exit;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cqe_system_reset'])) {
            if (current_user_can('manage_options')) {
                \CQE\Engine::system_reset();
                wp_redirect(admin_url('admin.php?page=cqe-settings&reset=1'));
                exit;
            }
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cqe_addons_save'])) {
            check_admin_referer('cqe_addons_save_action');
            $states = isset($_POST['addon_states']) ? (array)$_POST['addon_states'] : [];
            $registry = \CQE\Engine::addons();
            $new_states = [];
            foreach ($registry as $addon) {
                $id = $addon['id'];
                $new_states[$id] = isset($states[$id]) ? 1 : 0;
            }
            update_option('cqe_addon_states', $new_states, false);
            wp_redirect(admin_url('admin.php?page=cqe-settings&tab=addons&updated=1'));
            exit;
        }

        $tab = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : 'general';

        echo '<div class="wrap cqe-wrap"><h1>Settings</h1>';
        \CQE\Admin_UI::render_tabs('cqe-settings');
        
        if (isset($_GET['updated'])) {
            echo '<div class="updated"><p>Settings saved.</p></div>';
        }
        if (isset($_GET['reset'])) {
            echo '<div class="updated"><p><strong>System Data Reset Successfully.</strong> All entries, stats, and logs have been cleared.</p></div>';
        }

        echo '<h2 class="nav-tab-wrapper">';
        echo '<a class="nav-tab' . ($tab === 'general' ? ' nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=cqe-settings&tab=general')) . '">General</a>';
        echo '<a class="nav-tab' . ($tab === 'addons' ? ' nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=cqe-settings&tab=addons')) . '">Addons</a>';
        echo '</h2>';

        if ($tab === 'addons') {
            self::render_addons_tab();
        } else {
            self::render_general_tab();
        }

        echo '</div>';
    }

    private static function render_general_tab() {
        $s = Queue_Cycle::settings();
        
        echo '<div class="cqe-card">';
        echo '<h2 class="title">General Settings</h2>';
        echo '<form method="post">';
        echo '<p><label>Default cycle size</label><input name="default_cycle_size" type="number" min="1" value="' . esc_attr($s['default_cycle_size']) . '"></p>';
        echo '<p><label>Allow multiple plans</label><input name="allow_multiple_plans" type="checkbox" ' . checked($s['allow_multiple_plans'], true, false) . '></p>';
        echo '<p><button class="button button-primary" name="cqe_settings_save" value="1">Save Settings</button></p>';
        echo '</form></div>';

        echo '<div class="cqe-card" style="border-top: 4px solid #d63638;">';
        echo '<h2 class="title" style="color: #d63638;">Danger Zone</h2>';
        echo '<p>Resetting the system will delete all queue entries, re-entry logs, and reset all dashboard statistics. This action cannot be undone.</p>';
        echo '<form method="post" onsubmit="return confirm(\'ARE YOU SURE? This will delete ALL queue data, stats, and logs. This cannot be undone.\');">';
        echo '<p><button class="button" name="cqe_system_reset" value="1" style="color: #d63638; border-color: #d63638;">Reset Whole System Data</button></p>';
        echo '</form></div>';
    }

    private static function render_addons_tab() {
        $registry = \CQE\Engine::addons();
        $states = \CQE\Engine::addon_state_overrides();

        echo '<div class="cqe-card">';
        echo '<h2 class="title">Addon Management</h2>';
        echo '<form method="post">';
        wp_nonce_field('cqe_addons_save_action');
        echo '<table class="widefat striped"><thead><tr><th>Addon</th><th>Type</th><th>Status</th><th>Action</th></tr></thead><tbody>';

        foreach ($registry as $addon) {
            $id = $addon['id'];
            $is_active = \CQE\Engine::is_addon_active_id($id, !empty($addon['active']));

            echo '<tr>';
            echo '<td><strong>' . esc_html($addon['id']) . '</strong></td>';
            echo '<td>' . esc_html($addon['type']) . '</td>';
            echo '<td>' . ($is_active ? '<span style="color:green;font-weight:bold;">Active</span>' : 'Inactive') . '</td>';
            echo '<td><input type="checkbox" name="addon_states[' . esc_attr($id) . ']" ' . checked($is_active, true, false) . '></td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
        echo '<p><button class="button button-primary" name="cqe_addons_save" value="1">Save Addon States</button></p>';
        echo '</form></div>';
    }
}
add_filter('cqe_admin_tabs', [\CQE\Settings_Module::class, 'register_tab'], 100, 1);
add_action('admin_menu', [\CQE\Settings_Module::class, 'menu']);

