<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
final class Admin_UI {
    public static function tabs() {
        $tabs = [];
        return apply_filters('cqe_admin_tabs', $tabs);
    }
    public static function render_tabs($current) {
        $tabs = self::tabs();
        echo '<h2 class="nav-tab-wrapper cqe-tabs">';
        foreach ($tabs as $slug => $label) {
            $active = ($current === $slug) ? ' nav-tab-active' : '';
            echo '<a class="nav-tab' . $active . '" href="' . esc_url(admin_url('admin.php?page=' . $slug)) . '">' . esc_html($label) . '</a>';
        }
        echo '</h2>';
    }
    public static function enqueue_assets($hook) {
        $page = isset($_GET['page']) ? sanitize_text_field($_GET['page']) : '';
        if ($page === '' || strpos($page, 'cqe') !== 0) return;
        wp_enqueue_style('cqe-admin', CQE_PLUGIN_URL . 'assets/admin.css', [], '0.1.0');
    }
}
add_action('admin_enqueue_scripts', [\CQE\Admin_UI::class, 'enqueue_assets']);

