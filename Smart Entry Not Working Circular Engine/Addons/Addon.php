<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
final class Addon {
    public static function register_tab($tabs) {
        if (!is_array($tabs)) $tabs = [];
        $tabs['cqe-addons'] = 'Addons';
        return $tabs;
    }
    public static function menu() {
        add_submenu_page('cqe', 'Addons', 'Addons', 'manage_options', 'cqe-addons', [self::class, 'page']);
    }
    private static function types() {
        return ['Activation', 'Payout', 'System'];
    }
    private static function is_manageable($addon) {
        if (!is_array($addon)) return false;
        $id = isset($addon['id']) ? (string)$addon['id'] : '';
        if ($id === '') return false;
        if ($id === 'core_activation') return false;
        if (str_ends_with($id, '_admin')) return false;
        return true;
    }
    public static function manageable_addons_by_type($type, $only_active = false) {
        $out = [];
        $all = \CQE\Engine::addons(null);
        foreach ($all as $a) {
            if (!self::is_manageable($a)) continue;
            if (!isset($a['type']) || (string)$a['type'] !== (string)$type) continue;
            $id = isset($a['id']) ? (string)$a['id'] : '';
            if ($id === '') continue;
            if ($only_active && !\CQE\Engine::is_addon_active_id($id)) continue;
            $out[$id] = $a;
        }
        ksort($out);
        return $out;
    }
    public static function find($addon_id) {
        $addon_id = is_string($addon_id) ? $addon_id : '';
        if ($addon_id === '') return null;
        $all = \CQE\Engine::addons(null);
        foreach ($all as $a) {
            if (!is_array($a)) continue;
            $id = isset($a['id']) ? (string)$a['id'] : '';
            if ($id === $addon_id) return $a;
        }
        return null;
    }
    public static function title_for_id($addon_id) {
        $a = self::find($addon_id);
        if (is_array($a) && isset($a['title']) && is_string($a['title']) && $a['title'] !== '') {
            return $a['title'];
        }
        $addon_id = is_string($addon_id) ? $addon_id : '';
        if ($addon_id === '') return 'Addon';
        $ttl = str_replace(['-', '_'], ' ', $addon_id);
        return ucwords($ttl);
    }
    public static function page() {
        if (!current_user_can('manage_options')) return;
        $types = self::types();
        $currentType = isset($_GET['type']) ? sanitize_text_field($_GET['type']) : 'Activation';
        if (!in_array($currentType, $types, true)) $currentType = 'Activation';
        $addons = self::manageable_addons_by_type($currentType);
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cqe_addons_save'])) {
            check_admin_referer('cqe_addons_save');
            $raw = isset($_POST['addon_state']) && is_array($_POST['addon_state']) ? $_POST['addon_state'] : [];
            $states = \CQE\Engine::addon_state_overrides();
            foreach ($addons as $id => $a) {
                $states[$id] = !empty($raw[$id]) ? 1 : 0;
            }
            update_option('cqe_addon_states', $states, false);
            wp_redirect(admin_url('admin.php?page=cqe-addons&type=' . $currentType . '&updated=1'));
            exit;
        }
        echo '<div class="wrap cqe-wrap"><h1>Addons</h1>';
        \CQE\Admin_UI::render_tabs('cqe-addons');
        if (isset($_GET['updated'])) {
            echo '<div class="updated"><p>Addons updated.</p></div>';
        }
        echo '<div class="cqe-card">';
        echo '<h2 class="nav-tab-wrapper">';
        foreach ($types as $t) {
            $active = ($t === $currentType) ? ' nav-tab-active' : '';
            $url = admin_url('admin.php?page=cqe-addons&type=' . rawurlencode($t));
            echo '<a class="nav-tab' . $active . '" href="' . esc_url($url) . '">' . esc_html($t) . '</a>';
        }
        echo '</h2>';
        echo '<form method="post">';
        wp_nonce_field('cqe_addons_save');
        echo '<input type="hidden" name="cqe_addons_save" value="1">';
        echo '<div class="cqe-table-wrap"><table class="widefat striped"><thead><tr><th>Active</th><th>Addon</th><th>Deps</th><th>Status</th></tr></thead><tbody>';
        foreach ($addons as $id => $a) {
            $deps = isset($a['deps']) && is_array($a['deps']) ? $a['deps'] : [];
            $depsLabel = empty($deps) ? '—' : implode(', ', array_map('strval', $deps));
            $defaultActive = !empty($a['active']);
            $isActive = \CQE\Engine::is_addon_active_id($id, $defaultActive);
            $depsOk = \CQE\Engine::deps_met_public($deps);
            $status = $depsOk ? 'OK' : 'Missing dependency';
            $checked = $isActive ? ' checked' : '';
            echo '<tr>';
            echo '<td><input type="checkbox" name="addon_state[' . esc_attr($id) . ']" value="1"' . $checked . '></td>';
            echo '<td>' . esc_html(self::title_for_id($id)) . '</td>';
            echo '<td>' . esc_html($depsLabel) . '</td>';
            echo '<td>' . esc_html($status) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        echo '<p><button class="button button-primary" value="1">Save</button></p>';
        echo '</form>';
        echo '</div>';
        echo '</div>';
    }
}
add_filter('cqe_admin_tabs', [\CQE\Addon::class, 'register_tab'], 80, 1);
add_action('admin_menu', [\CQE\Addon::class, 'menu']);
