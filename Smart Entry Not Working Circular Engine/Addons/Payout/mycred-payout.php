<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
final class MyCred_Payout_Addon {
    public static function init() {
        add_action('cqe_cycle_payout', [self::class, 'handle'], 10, 5);
    }
    public static function handle($user_id, $plan_id, $amount, $point_type, $plan_settings) {
        $amount = floatval($amount);
        $plan_settings = is_array($plan_settings) ? $plan_settings : [];
        $selected = isset($plan_settings['payout_addon']) ? (string)$plan_settings['payout_addon'] : '';
        if ($selected !== '' && $selected !== 'mycred_payout') return;
        $override_type = isset($plan_settings['payout_mycred_point_type']) ? (string)$plan_settings['payout_mycred_point_type'] : '';
        if ($override_type !== '') {
            $point_type = $override_type;
        } else {
            $point_type = is_string($point_type) ? $point_type : '';
            if ($point_type === '' && isset($plan_settings['mycred_point_type'])) {
                $point_type = (string)$plan_settings['mycred_point_type'];
            }
        }
        if ($amount <= 0) return;
        if ($point_type === '') return;
        if (!function_exists('mycred_add')) return;
        mycred_add('cqe_cycle_payout', (int)$user_id, $amount, 'Circular Queue Engine cycle payout', 0, ['plan_id' => (int)$plan_id], $point_type);
    }
}
