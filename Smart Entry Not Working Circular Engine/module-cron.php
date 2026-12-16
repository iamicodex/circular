<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
final class Cron_Module {
    public static function register_tab($tabs) {
        if (!is_array($tabs)) $tabs = [];
        $tabs['cqe-cron'] = 'Cron';
        return $tabs;
    }
    public static function menu() {
        add_submenu_page('cqe', 'Auto Re-entry & Cron', 'Cron', 'manage_options', 'cqe-cron', [self::class, 'page']);
    }
    public static function page() {
        echo '<div class="wrap cqe-wrap"><h1>Auto Re-entry & Cron</h1>';
        \CQE\Admin_UI::render_tabs('cqe-cron');
        echo '<div class="cqe-card">';
        echo '<p>Cron status: ' . (wp_next_scheduled('cqe_reentry_cron') ? 'Scheduled' : 'Not scheduled') . '</p>';
        echo '</div></div>';
    }
}
add_filter('cqe_admin_tabs', [\CQE\Cron_Module::class, 'register_tab'], 90, 1);
add_action('admin_menu', [\CQE\Cron_Module::class, 'menu']);

