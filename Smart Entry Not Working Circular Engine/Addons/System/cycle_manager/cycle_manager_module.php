<?php
namespace CQE;

if (!defined('ABSPATH')) exit;

class Cycle_Manager_Module {
    public static function init() {
        if (!Engine::is_addon_active_id('cycle_manager')) return;
        
        require_once plugin_dir_path(__FILE__) . 'cycle_manager_admin.php';
        Cycle_Manager_Admin::init();

        // Hook into central eligibility filter
        add_filter('cqe_can_user_cycle', [self::class, 'can_user_cycle'], 20, 3);
    }

    public static function activate() {
        update_option('cqe_addon_cycle_manager', 1, false);
        
        $settings = get_option('cqe_cycle_manager_settings', []);
        $defaults = [
            'enabled' => 1,
            'limit_day' => 2,
            'limit_week' => 14,
            'limit_month' => 60,
        ];
        
        foreach ($defaults as $key => $val) {
            if (!isset($settings[$key])) {
                $settings[$key] = $val;
            }
        }
        update_option('cqe_cycle_manager_settings', $settings, false);
    }

    public static function deactivate() {
        update_option('cqe_addon_cycle_manager', 0, false);
    }

    /**
     * CENTRAL ELIGIBILITY FILTER: Cycle Manager Implementation
     */
    public static function can_user_cycle($eligible, $user_id, $plan_id) {
        if (!$eligible) return false;

        $settings = get_option('cqe_cycle_manager_settings', []);
        if (empty($settings['enabled'])) return $eligible;

        $limits = [
            'day' => isset($settings['limit_day']) ? (int)$settings['limit_day'] : 0,
            'week' => isset($settings['limit_week']) ? (int)$settings['limit_week'] : 0,
            'month' => isset($settings['limit_month']) ? (int)$settings['limit_month'] : 0,
        ];

        foreach ($limits as $period => $max) {
            if ($max <= 0) continue;
            
            $current = Queue_DB::cycles_for_user_in_period($user_id, $period);
            
            if ($current >= $max) {
                \CQE\Engine::log("User blocked by Cycle Manager limit ($period)", [
                    'event_type' => 'cycle_blocked_manager',
                    'user_id' => $user_id,
                    'plan_id' => $plan_id,
                    'period' => $period,
                    'current' => $current,
                    'max' => $max
                ]);
                return false;
            }
        }

        return true;
    }
}
