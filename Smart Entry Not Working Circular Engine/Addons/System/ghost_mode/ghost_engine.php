<?php
namespace CQE;

if (!defined('ABSPATH')) exit;

class Ghost_Engine {
    public static function init() {
        // Hook into Cycle Engine for payout processing
        add_action('ode_cycle_complete', [self::class, 'handle_cycle_completion'], 20, 2);

        // Hook for re-entry ghost creation
        add_action('cqe_reentry_added', [self::class, 'maybe_create_reentry_ghost'], 20, 3);
    }

    public static function maybe_create_reentry_ghost($user_id, $plan_id, $count) {
        $settings = get_option('cqe_ghost_mode_settings', []);
        if (empty($settings['enable_reentry_source'])) return;

        // Create ghosts based on re-entry count to match the volume
        for ($i = 0; $i < $count; $i++) {
            self::create_ghost_account(null, 're_entry', false, $plan_id);
        }
    }

    public static function should_ghost_activation($user_id, $plan_id, $addon_id) {
        $settings = get_option('cqe_ghost_mode_settings', []);
        
        // 1. Check global override settings
        $global_addon = isset($settings['renewal_activation_addon']) ? $settings['renewal_activation_addon'] : '';
        if ($global_addon === $addon_id) {
            $target = isset($settings['renewal_activation_target']) ? $settings['renewal_activation_target'] : 'all';
            
            // Check product ID if it's WooCommerce
            if ($addon_id === 'woocommerce_integration') {
                $ps = Queue_Cycle::plan_settings_for_plan_id($plan_id);
                $product_id = isset($ps['product_id']) ? (int)$ps['product_id'] : 0;
                
                if ($target === 'all' || (int)$target === $product_id) {
                    return true;
                }
            } else if ($target === 'all' || (int)$target === (int)$plan_id) {
                // For other addons, target could be the plan ID or membership ID
                return true;
            }
        }

        // 2. Check per-plan settings (fallback)
        $ps = Queue_Cycle::plan_settings_for_plan_id($plan_id);
        if (!empty($ps['ghost_renewal_enabled'])) {
            return true;
        }

        return false;
    }

    public static function create_ghost_account($owner_id, $source, $payout_enabled, $plan_id) {
        // Create the ghost database record
        $ghost_id = Ghost_DB::create_ghost($owner_id, $source, $payout_enabled);
        
        // In this system, ghosts are treated as "system users" in the queue
        // We use a special ID range or meta to identify them. 
        // For simplicity, let's use a negative ID or a dedicated meta field.
        // Let's use a unique "Ghost User ID" that doesn't conflict with real WP users.
        // Or we can use the owner_id if it exists, but with a ghost flag in the queue table.
        
        // Actually, the request says "Ghost Account". In a circular queue, 
        // a ghost is just an entry that doesn't belong to a real person's payout 100%.
        
        // To integrate with existing Queue_DB::add_user, we need a user_id.
        // We will create a virtual user ID for the ghost.
        $ghost_user_id = 9000000 + $ghost_id; // Offset to avoid conflict
        
        Queue_DB::add_user($ghost_user_id, $plan_id);
        
        // Store the relationship
        update_user_meta($ghost_user_id, 'cqe_is_ghost', 1);
        update_user_meta($ghost_user_id, 'cqe_ghost_id', $ghost_id);

        do_action("ghost_account_created", $ghost_id, $source);
        
        Engine::log("Ghost account created (ID: $ghost_id, Source: $source)", [
            'event_type' => 'ghost_created',
            'ghost_id' => $ghost_id,
            'source' => $source,
            'owner_id' => $owner_id
        ]);

        return $ghost_id;
    }

    public static function handle_cycle_completion($user_id, $plan_id) {
        $is_ghost = get_user_meta($user_id, 'cqe_is_ghost', true);
        if (!$is_ghost) return;

        $ghost_id = get_user_meta($user_id, 'cqe_ghost_id', true);
        self::process_ghost_payout($ghost_id, $plan_id);
    }

    public static function process_ghost_payout($ghost_id, $plan_id) {
        $ghost = Ghost_DB::get_ghost($ghost_id);
        if (!$ghost || $ghost->cycle_status === 'completed') return;

        $settings = get_option('cqe_ghost_mode_settings', []);
        $plan_settings = Queue_Cycle::plan_settings_for_plan_id($plan_id);
        
        $total_value = isset($plan_settings['payout_amount']) ? floatval($plan_settings['payout_amount']) : 200.0;
        $user_payout = 0;
        $system_payout = $total_value;

        if ($ghost->source === 'renewal' && $ghost->payout_enabled) {
            $user_payout = isset($settings['renewal_user_payout_amount']) ? floatval($settings['renewal_user_payout_amount']) : 100.0;
            $system_payout = $total_value - $user_payout;
        }

        // 1. Process User Payout (for Renewal Ghosts)
        if ($user_payout > 0 && !empty($ghost->owner_id)) {
            $payout_addon = isset($settings['user_payout_addon']) ? $settings['user_payout_addon'] : '';
            $point_type = isset($settings['user_payout_mycred_point_type']) ? $settings['user_payout_mycred_point_type'] : '';
            
            if ($payout_addon !== '') {
                $ghost_plan_settings = $plan_settings;
                $ghost_plan_settings['payout_addon'] = $payout_addon;
                $ghost_plan_settings['payout_mycred_point_type'] = $point_type;
                
                do_action('cqe_cycle_payout', $ghost->owner_id, $plan_id, $user_payout, $point_type, $ghost_plan_settings);
            }
        }

        // 2. Process System Reserve Payout
        $reserve_addon = isset($settings['system_reserve_addon']) ? $settings['system_reserve_addon'] : '';
        $reserve_point_type = isset($settings['system_reserve_mycred_point_type']) ? $settings['system_reserve_mycred_point_type'] : '';
        $reserve_user_id = isset($settings['system_user_id']) ? (int)$settings['system_user_id'] : 1;

        if ($system_payout > 0) {
            if ($reserve_addon !== '') {
                $reserve_plan_settings = $plan_settings;
                $reserve_plan_settings['payout_addon'] = $reserve_addon;
                $reserve_plan_settings['payout_mycred_point_type'] = $reserve_point_type;
                
                do_action('cqe_cycle_payout', $reserve_user_id, $plan_id, $system_payout, $reserve_point_type, $reserve_plan_settings);
            }
            
            // Always track in internal ledger as well for the dashboard monitor
            $current_reserve = get_option('cqe_system_reserve_balance', 0);
            update_option('cqe_system_reserve_balance', $current_reserve + $system_payout, false);
        }

        // 3. Lifecycle Management
        Ghost_DB::mark_completed($ghost_id);
        
        if (!empty($settings['enable_auto_cleanup'])) {
            Ghost_DB::delete_ghost($ghost_id);
            // Also cleanup virtual user meta
            $ghost_user_id = 9000000 + $ghost_id;
            delete_user_meta($ghost_user_id, 'cqe_is_ghost');
            delete_user_meta($ghost_user_id, 'cqe_ghost_id');
        }

        Engine::log("Ghost cycle completed (ID: $ghost_id)", [
            'event_type' => 'ghost_completed',
            'ghost_id' => $ghost_id,
            'user_payout' => $user_payout,
            'system_payout' => $system_payout
        ]);
    }
}
