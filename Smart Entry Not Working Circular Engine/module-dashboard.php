<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
final class Dashboard_Module {
    public static function register_tab($tabs) {
        if (!is_array($tabs)) $tabs = [];
        $tabs['cqe'] = 'Dashboard';
        return $tabs;
    }
    public static function menu() {
        add_menu_page('Circular Queue Engine', 'Circular Queue Engine', 'manage_options', 'cqe', [self::class, 'page'], 'dashicons-update', 56);
        add_submenu_page('cqe', 'Dashboard', 'Dashboard', 'manage_options', 'cqe', [self::class, 'page']);
    }
    public static function page() {
        if (isset($_POST['cqe_do_system_reset'])) {
            check_admin_referer('cqe_system_reset_action');
            \CQE\Engine::system_reset();
            echo '<div class="updated"><p>System has been fully reset.</p></div>';
        }

        echo '<div class="wrap cqe-wrap"><h1>Circular Queue Engine</h1>';
        \CQE\Admin_UI::render_tabs('cqe');
        $view = isset($_GET['view']) ? sanitize_text_field($_GET['view']) : 'server';
        if ($view !== 'system') $view = 'server';
        $system_url = admin_url('admin.php?page=cqe&view=system');
        $server_url = admin_url('admin.php?page=cqe&view=server');
        echo '<h2 class="nav-tab-wrapper">';
        echo '<a class="nav-tab' . ($view === 'server' ? ' nav-tab-active' : '') . '" href="' . esc_url($server_url) . '">Server Statistics</a>';
        echo '<a class="nav-tab' . ($view === 'system' ? ' nav-tab-active' : '') . '" href="' . esc_url($system_url) . '">System Statistics</a>';
        echo '</h2>';
        if (!class_exists(\CQE\Dashboard_System_Stats::class)) {
            include_once __DIR__ . '/dashboard-system-stats.php';
        }
        if (!class_exists(\CQE\Dashboard_Server_Stats::class)) {
            include_once __DIR__ . '/dashboard-server-stats.php';
        }
        if ($view === 'server') {
            \CQE\Dashboard_Server_Stats::render();
        } else {
            \CQE\Dashboard_System_Stats::render();
        }
        echo '</div>';
    }
}
add_filter('cqe_admin_tabs', [\CQE\Dashboard_Module::class, 'register_tab'], 5, 1);
add_action('admin_menu', [\CQE\Dashboard_Module::class, 'menu']);
