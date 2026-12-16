<?php
namespace CQE;

if (!defined('ABSPATH')) exit;

class Ghost_Mode_Module {
    public static function init() {
        if (!Engine::is_addon_active_id('ghost_mode')) return;
        
        require_once plugin_dir_path(__FILE__) . 'ghost_db.php';
        require_once plugin_dir_path(__FILE__) . 'ghost_engine.php';
        require_once plugin_dir_path(__FILE__) . 'ghost_admin_ui.php';

        Ghost_Engine::init();
        Ghost_Admin_UI::init();
    }

    public static function activate() {
        update_option('cqe_addon_ghost_mode', 1, false);
        
        // Install database table
        require_once plugin_dir_path(__FILE__) . 'ghost_db.php';
        Ghost_DB::install();

        // Initial settings
        $settings = get_option('cqe_ghost_mode_settings', []);
        $settings = is_array($settings) ? $settings : [];
        
        $defaults = [
            'enable_reentry_source' => 1,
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
        
        foreach ($defaults as $key => $val) {
            if (!isset($settings[$key])) {
                $settings[$key] = $val;
            }
        }
        
        update_option('cqe_ghost_mode_settings', $settings, false);
    }

    public static function deactivate() {
        update_option('cqe_addon_ghost_mode', 0, false);
    }
}
