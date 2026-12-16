<?php
namespace CQE;

if (!defined('ABSPATH')) exit;

class User_Priority_Module {
    public static function init() {
        if (!Engine::is_addon_active_id('user_priority')) return;
        
        require_once plugin_dir_path(__FILE__) . 'priority_engine.php';
        require_once plugin_dir_path(__FILE__) . 'priority_rules.php';
        require_once plugin_dir_path(__FILE__) . 'priority_admin_ui.php';

        Priority_Engine::init();
        Priority_Rules::init();
        Priority_Admin_UI::init();
    }

    public static function activate() {
        update_option('cqe_addon_user_priority', 1, false);
        
        // Initial settings
        $settings = get_option('cqe_user_priority_settings', []);
        $settings = is_array($settings) ? $settings : [];
        
        $defaults = [
            'enabled' => 1,
            'max_priority_slots_per_cycle' => 1,
            'new_user_priority_enabled' => 1,
            'new_user_priority_cycles' => 1,
        ];
        
        foreach ($defaults as $key => $val) {
            if (!isset($settings[$key])) {
                $settings[$key] = $val;
            }
        }
        
        update_option('cqe_user_priority_settings', $settings, false);
    }

    public static function deactivate() {
        update_option('cqe_addon_user_priority', 0, false);
    }
}
