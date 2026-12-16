<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
class WC_Integration {
    public static function init() {
        add_action('woocommerce_order_status_completed', [self::class, 'handle_order'], 10, 1);
    }

    public static function positions_for_product($product_id) {
        $plans = get_option('cqe_plans', []);
        if (is_array($plans)) {
            foreach ($plans as $key => $pl) {
                if (isset($pl['product_id']) && (int)$pl['product_id'] === (int)$product_id) {
                    $positions = isset($pl['positions_per_purchase']) ? (int)$pl['positions_per_purchase'] : 1;
                    $cycle_size = isset($pl['cycle_size']) ? (int)$pl['cycle_size'] : Queue_Cycle::settings()['default_cycle_size'];
                    $entry_amount = isset($pl['entry_amount']) ? floatval($pl['entry_amount']) : 0.0;
                    $mycred_point_type = isset($pl['mycred_point_type']) ? $pl['mycred_point_type'] : '';
                    return [
                        'positions' => max(1, $positions),
                        'plan_id' => (int)$product_id,
                        'cycle_size' => $cycle_size,
                        'entry_amount' => $entry_amount,
                        'mycred_point_type' => $mycred_point_type
                    ];
                }
            }
        }
        $settings = get_option('cqe_plan_' . (int)$product_id, []);
        $positions = isset($settings['positions_per_purchase']) ? (int)$settings['positions_per_purchase'] : 1;
        $plan_id = isset($settings['plan_id']) ? (int)$settings['plan_id'] : (int)$product_id;
        $cycle_size = isset($settings['cycle_size']) ? (int)$settings['cycle_size'] : Queue_Cycle::settings()['default_cycle_size'];
        $entry_amount = isset($settings['entry_amount']) ? floatval($settings['entry_amount']) : 0.0;
        $mycred_point_type = isset($settings['mycred_point_type']) ? $settings['mycred_point_type'] : '';
        return [
            'positions' => max(1, $positions),
            'plan_id' => $plan_id,
            'cycle_size' => $cycle_size,
            'entry_amount' => $entry_amount,
            'mycred_point_type' => $mycred_point_type
        ];
    }
    public static function handle_order($order_id) {
        if (!$order_id) return;
        $order = wc_get_order($order_id);
        if (!$order) return;
        $user_id = (int)$order->get_user_id();
        foreach ($order->get_items() as $item) {
            $product_id = (int)$item->get_product_id();
            $ps = \CQE\Queue_Cycle::plan_settings_for_plan_id($product_id);
            $ps = is_array($ps) ? $ps : [];
            $selected_activation = isset($ps['activation_addon']) ? (string)$ps['activation_addon'] : '';
            if ($selected_activation !== '' && $selected_activation !== 'woocommerce_integration') {
                continue;
            }
            $map = self::positions_for_product($product_id);
            $plan_id = $map['plan_id'];
            $positions = $map['positions'];
            
            if (class_exists('\CQE\Engine')) {
                \CQE\Engine::log("New user entry from order #$order_id", [
                    'event_type' => 'activation',
                    'user_id' => $user_id,
                    'plan_id' => $plan_id,
                    'positions' => $positions,
                    'order_id' => $order_id
                ]);
            }

            for ($i = 0; $i < $positions; $i++) {
                if (class_exists('\CQE\Ghost_Engine') && \CQE\Ghost_Engine::should_ghost_activation($user_id, $plan_id, 'woocommerce_integration')) {
                    \CQE\Ghost_Engine::create_ghost_account($user_id, 'renewal', true, $plan_id);
                } else {
                    Queue_DB::add_user($user_id, $plan_id);
                }
            }
            do_action('cqe_external_entries_added', $user_id, $plan_id, $positions, current_time('mysql'));
        }
        do_action('cqe_maybe_cycle', null);
    }
}
