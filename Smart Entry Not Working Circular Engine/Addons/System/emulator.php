<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
class Emulator_Admin {
    public static function init() {
        add_filter('cqe_admin_tabs', [self::class, 'register_tab'], 40, 1);
        add_action('admin_menu', [self::class, 'menu']);
    }

    public static function register_tab($tabs) {
        if (!is_array($tabs)) $tabs = [];
        $tabs['cqe-emulator'] = 'Emulator';
        return $tabs;
    }
    public static function menu() {
        add_submenu_page('cqe', 'Emulator', 'Emulator', 'manage_options', 'cqe-emulator', [self::class, 'page']);
    }
    private static function plan_settings($product_id) {
        $ps = \CQE\Queue_Cycle::plan_settings_for_plan_id((int)$product_id);
        return is_array($ps) ? $ps : [];
    }
    private static function parse_int_list($raw) {
        $raw = is_string($raw) ? trim($raw) : '';
        if ($raw === '') return [];
        $parts = preg_split('/[\s,]+/', $raw);
        $out = [];
        foreach ($parts as $p) {
            if ($p === '') continue;
            $out[] = max(0, (int)$p);
        }
        return $out;
    }
    private static function svg_line_chart($points, $width, $height, $label) {
        $width = max(240, (int)$width);
        $height = max(120, (int)$height);
        $points = is_array($points) ? $points : [];
        if (empty($points)) {
            return '<div class="cqe-chart"><div class="cqe-chart__title">' . esc_html($label) . '</div><div class="cqe-chart__empty">No data</div></div>';
        }
        $min = min($points);
        $max = max($points);
        if ($max === $min) { $max = $min + 1; }
        $pad = 24;
        $w = $width - $pad * 2;
        $h = $height - $pad * 2;
        $n = count($points);
        $stepX = $n > 1 ? ($w / ($n - 1)) : 0;
        $d = '';
        for ($i = 0; $i < $n; $i++) {
            $x = $pad + $stepX * $i;
            $y = $pad + ($h - (($points[$i] - $min) / ($max - $min)) * $h);
            $d .= ($i === 0 ? 'M' : 'L') . round($x, 2) . ' ' . round($y, 2) . ' ';
        }
        $lastVal = $points[$n - 1];
        $svg = '<svg width="' . esc_attr($width) . '" height="' . esc_attr($height) . '" viewBox="0 0 ' . esc_attr($width) . ' ' . esc_attr($height) . '">';
        $svg .= '<rect x="0" y="0" width="' . esc_attr($width) . '" height="' . esc_attr($height) . '" fill="#fff" stroke="#dcdcde" rx="10"></rect>';
        $svg .= '<path d="' . esc_attr(trim($d)) . '" fill="none" stroke="#2271b1" stroke-width="2"></path>';
        $svg .= '<text x="' . esc_attr($pad) . '" y="' . esc_attr($pad - 8) . '" font-size="12" fill="#1d2327">' . esc_html($label) . '</text>';
        $svg .= '<text x="' . esc_attr($width - $pad) . '" y="' . esc_attr($pad - 8) . '" font-size="12" text-anchor="end" fill="#50575e">' . esc_html($lastVal) . '</text>';
        $svg .= '</svg>';
        return '<div class="cqe-chart">' . $svg . '</div>';
    }
    private static function svg_bar_chart($labels, $values, $width, $height, $label) {
        $width = max(240, (int)$width);
        $height = max(120, (int)$height);
        $values = is_array($values) ? $values : [];
        $labels = is_array($labels) ? $labels : [];
        if (empty($values)) {
            return '<div class="cqe-chart"><div class="cqe-chart__title">' . esc_html($label) . '</div><div class="cqe-chart__empty">No data</div></div>';
        }
        $max = max($values);
        if ($max <= 0) $max = 1;
        $pad = 24;
        $w = $width - $pad * 2;
        $h = $height - $pad * 2;
        $n = min(count($values), 10);
        $barW = $n > 0 ? ($w / $n) : $w;
        $svg = '<svg width="' . esc_attr($width) . '" height="' . esc_attr($height) . '" viewBox="0 0 ' . esc_attr($width) . ' ' . esc_attr($height) . '">';
        $svg .= '<rect x="0" y="0" width="' . esc_attr($width) . '" height="' . esc_attr($height) . '" fill="#fff" stroke="#dcdcde" rx="10"></rect>';
        $svg .= '<text x="' . esc_attr($pad) . '" y="' . esc_attr($pad - 8) . '" font-size="12" fill="#1d2327">' . esc_html($label) . '</text>';
        for ($i = 0; $i < $n; $i++) {
            $v = (float)$values[$i];
            $bh = ($v / $max) * $h;
            $x = $pad + $barW * $i + 4;
            $y = $pad + ($h - $bh);
            $bw = max(6, $barW - 8);
            $svg .= '<rect x="' . esc_attr(round($x, 2)) . '" y="' . esc_attr(round($y, 2)) . '" width="' . esc_attr(round($bw, 2)) . '" height="' . esc_attr(round($bh, 2)) . '" fill="#2271b1" rx="4"></rect>';
        }
        $svg .= '</svg>';
        return '<div class="cqe-chart">' . $svg . '</div>';
    }
    private static function simulate($inputs) {
        $product_id = isset($inputs['product_id']) ? (int)$inputs['product_id'] : 0;
        $ps = self::plan_settings($product_id);
        $cycle_size = isset($inputs['cycle_size']) ? max(1, (int)$inputs['cycle_size']) : (isset($ps['cycle_size']) ? max(1, (int)$ps['cycle_size']) : (int)\CQE\Queue_Cycle::settings()['default_cycle_size']);
        $reentry_positions = isset($inputs['reentry_positions']) ? max(0, (int)$inputs['reentry_positions']) : (isset($ps['reentry_positions']) ? max(0, (int)$ps['reentry_positions']) : (int)\CQE\Queue_Cycle::settings()['max_reentries_per_user']);
        $payout_amount = isset($inputs['payout_amount']) ? floatval($inputs['payout_amount']) : (isset($ps['payout_amount']) ? floatval($ps['payout_amount']) : 0.0);
        $positions_per_purchase = isset($inputs['positions_per_purchase']) ? max(1, (int)$inputs['positions_per_purchase']) : (isset($ps['positions_per_purchase']) ? max(1, (int)$ps['positions_per_purchase']) : 1);
        $entry_amount = isset($inputs['entry_amount']) ? floatval($inputs['entry_amount']) : (isset($ps['entry_amount']) ? floatval($ps['entry_amount']) : 0.0);
        $initial_users = max(0, (int)($inputs['initial_user_count'] ?? 0));
        $min_monthly_new = max(0, (int)($inputs['min_monthly_new_users'] ?? 0));
        $renewal_rate = isset($inputs['renewal_rate']) ? max(0.0, min(1.0, floatval($inputs['renewal_rate']))) : 0.0;
        $months = max(1, (int)($inputs['months'] ?? 12));
        $cycles_limit = max(0, (int)($inputs['cycles_limit'] ?? 0));
        $variable_monthly = self::parse_int_list($inputs['variable_monthly_new_users'] ?? '');
        $cost_per_purchase = $entry_amount * $positions_per_purchase;
        $users = [];
        $queue = [];
        $next_user_id = 1;
        $total_external_entries = 0;
        $total_reentries = 0;
        $total_cycles = 0;
        $external_since_cycle = 0;
        $month_stats = [];
        for ($i = 0; $i < $initial_users; $i++) {
            $id = $next_user_id++;
            $users[$id] = [
                'id' => $id,
                'cycles_served' => 0,
                'earnings' => 0.0,
                'reentries' => 0,
                'has_earned' => false,
                'purchases' => 0,
                'payments' => 0.0,
                'balance' => $cost_per_purchase,
            ];
            $users[$id]['purchases'] += 1;
            $users[$id]['payments'] += $cost_per_purchase;
            $users[$id]['balance'] -= $cost_per_purchase;
            for ($p = 0; $p < $positions_per_purchase; $p++) {
                $queue[] = $id;
                $external_since_cycle += 1;
                $total_external_entries += 1;
            }
        }
        $run_cycle = function () use (&$queue, &$users, &$total_cycles, &$total_reentries, $reentry_positions, $payout_amount) {
            if (empty($queue)) return null;
            $server_id = array_shift($queue);
            if (!isset($users[$server_id])) return null;
            $users[$server_id]['cycles_served'] += 1;
            $users[$server_id]['earnings'] += $payout_amount;
            $users[$server_id]['balance'] += $payout_amount;
            if ($payout_amount > 0) {
                $users[$server_id]['has_earned'] = true;
            }
            $total_cycles += 1;
            if ($reentry_positions > 0) {
                $users[$server_id]['reentries'] += $reentry_positions;
                for ($r = 0; $r < $reentry_positions; $r++) {
                    $queue[] = $server_id;
                }
                $total_reentries += $reentry_positions;
            }
            return $server_id;
        };
        for ($m = 1; $m <= $months; $m++) {
            if ($cycles_limit > 0 && $total_cycles >= $cycles_limit) break;
            $target_new = $min_monthly_new;
            if (!empty($variable_monthly) && isset($variable_monthly[$m - 1])) {
                $target_new = (int)$variable_monthly[$m - 1];
            }
            $existing_ids = array_keys($users);
            $eligible_for_renewal = [];
            foreach ($existing_ids as $uid) {
                if ($users[$uid]['balance'] >= $cost_per_purchase) {
                    $eligible_for_renewal[] = $uid;
                }
            }
            $renewals_target = (int)floor(count($existing_ids) * $renewal_rate);
            $renewals = [];
            for ($i = 0; $i < $renewals_target; $i++) {
                if (!isset($eligible_for_renewal[$i])) break;
                $renewals[] = $eligible_for_renewal[$i];
            }
            $attempted_renewals = $renewals_target;
            $successful_renewals = count($renewals);
            $failed_renewals = max(0, $attempted_renewals - $successful_renewals);
            $entries_added_month = 0;
            $cycles_this_month = 0;
            $new_users_this_month = 0;
            for ($i = 0; $i < $target_new; $i++) {
                $id = $next_user_id++;
                $users[$id] = [
                    'id' => $id,
                    'cycles_served' => 0,
                    'earnings' => 0.0,
                    'reentries' => 0,
                    'has_earned' => false,
                    'purchases' => 0,
                    'payments' => 0.0,
                    'balance' => $cost_per_purchase,
                ];
                $users[$id]['purchases'] += 1;
                $users[$id]['payments'] += $cost_per_purchase;
                $users[$id]['balance'] -= $cost_per_purchase;
                for ($p = 0; $p < $positions_per_purchase; $p++) {
                    $queue[] = $id;
                    $external_since_cycle += 1;
                    $total_external_entries += 1;
                    $entries_added_month += 1;
                }
                $new_users_this_month += 1;
            }
            foreach ($renewals as $uid) {
                $users[$uid]['purchases'] += 1;
                $users[$uid]['payments'] += $cost_per_purchase;
                $users[$uid]['balance'] -= $cost_per_purchase;
                for ($p = 0; $p < $positions_per_purchase; $p++) {
                    $queue[] = $uid;
                    $external_since_cycle += 1;
                    $total_external_entries += 1;
                    $entries_added_month += 1;
                }
            }
            while ($external_since_cycle >= $cycle_size) {
                if ($cycles_limit > 0 && $total_cycles >= $cycles_limit) break;
                $external_since_cycle -= $cycle_size;
                $before = $total_cycles;
                $ran = $run_cycle();
                if ($ran === null) break;
                if ($total_cycles > $before) $cycles_this_month += 1;
            }
            $month_stats[] = [
                'month' => $m,
                'new_users' => $new_users_this_month,
                'attempted_renewals' => $attempted_renewals,
                'successful_renewals' => $successful_renewals,
                'failed_renewals' => $failed_renewals,
                'external_entries_added' => $entries_added_month,
                'cycles_completed' => $cycles_this_month,
                'queue_length' => count($queue),
                'eligible_renewers' => count($eligible_for_renewal),
                'total_users' => count($users),
            ];
        }
        $earnings = [];
        foreach ($users as $u) { $earnings[] = (float)$u['earnings']; }
        sort($earnings);
        $min_e = empty($earnings) ? 0.0 : $earnings[0];
        $max_e = empty($earnings) ? 0.0 : $earnings[count($earnings) - 1];
        $avg_e = empty($earnings) ? 0.0 : (array_sum($earnings) / count($earnings));
        $users_sorted = array_values($users);
        usort($users_sorted, function ($a, $b) {
            if ($a['earnings'] === $b['earnings']) return 0;
            return ($a['earnings'] < $b['earnings']) ? 1 : -1;
        });
        $top10 = array_slice($users_sorted, 0, 10);
        $bottom10 = array_slice(array_reverse($users_sorted), 0, 10);
        $never_earned = [];
        foreach ($users as $u) {
            if (empty($u['has_earned'])) $never_earned[] = $u['id'];
        }
        $last_month = end($month_stats);
        $eligible_last = $last_month ? (int)$last_month['eligible_renewers'] : 0;
        $total_users_end = $last_month ? (int)$last_month['total_users'] : count($users);
        $renewal_health = $total_users_end > 0 ? ($eligible_last / $total_users_end) : 0;
        $growth = $total_external_entries + $total_reentries;
        $growth_factor = ($total_external_entries > 0) ? min(1.0, $total_cycles / max(1, ($total_external_entries / $cycle_size))) : 0.0;
        $health_score = (int)round((($renewal_health * 0.6) + ($growth_factor * 0.4)) * 100);
        $series_cycles = [];
        $series_queue = [];
        $series_eligible_pct = [];
        foreach ($month_stats as $ms) {
            $series_cycles[] = (int)$ms['cycles_completed'];
            $series_queue[] = (int)$ms['queue_length'];
            $den = max(1, (int)$ms['total_users']);
            $series_eligible_pct[] = (int)round(((int)$ms['eligible_renewers'] / $den) * 100);
        }
        return [
            'inputs' => [
                'product_id' => $product_id,
                'cycle_size' => $cycle_size,
                'reentry_positions' => $reentry_positions,
                'payout_amount' => $payout_amount,
                'entry_amount' => $entry_amount,
                'positions_per_purchase' => $positions_per_purchase,
                'initial_user_count' => $initial_users,
                'min_monthly_new_users' => $min_monthly_new,
                'renewal_rate' => $renewal_rate,
                'months' => $months,
                'cycles_limit' => $cycles_limit,
                'variable_monthly_new_users' => $variable_monthly,
            ],
            'summary' => [
                'total_cycles_completed' => $total_cycles,
                'total_payout' => array_sum(array_map(function ($u) { return (float)$u['earnings']; }, $users)),
                'average_earnings' => $avg_e,
                'min_earnings' => $min_e,
                'max_earnings' => $max_e,
                'users_total' => count($users),
                'users_never_earned' => count($never_earned),
                'queue_growth' => $growth,
                'external_entries_total' => $total_external_entries,
                'reentries_total' => $total_reentries,
                'health_score' => $health_score,
            ],
            'top10' => $top10,
            'bottom10' => $bottom10,
            'never_earned' => $never_earned,
            'months' => $month_stats,
            'series' => [
                'cycles_per_month' => $series_cycles,
                'queue_length' => $series_queue,
                'eligible_renewers_pct' => $series_eligible_pct,
            ],
            'users' => $users,
        ];
    }
    public static function page() {
        $products = [];
        if (class_exists('WooCommerce')) {
            $products = get_posts(['post_type' => 'product', 'post_status' => 'publish', 'numberposts' => -1]);
        }
        $selected_product_id = isset($_GET['product_id']) ? (int)$_GET['product_id'] : 0;
        if ($selected_product_id <= 0 && !empty($products)) {
            $selected_product_id = (int)$products[0]->ID;
        }
        $defaults = self::plan_settings($selected_product_id);
        $inputs = [
            'product_id' => $selected_product_id,
            'initial_user_count' => isset($_GET['initial_user_count']) ? max(0, (int)$_GET['initial_user_count']) : 50,
            'min_monthly_new_users' => isset($_GET['min_monthly_new_users']) ? max(0, (int)$_GET['min_monthly_new_users']) : 10,
            'renewal_rate' => isset($_GET['renewal_rate']) ? max(0.0, min(1.0, floatval($_GET['renewal_rate']))) : 0.2,
            'cycle_size' => isset($_GET['cycle_size']) ? max(1, (int)$_GET['cycle_size']) : (isset($defaults['cycle_size']) ? max(1, (int)$defaults['cycle_size']) : (int)\CQE\Queue_Cycle::settings()['default_cycle_size']),
            'reentry_positions' => isset($_GET['reentry_positions']) ? max(0, (int)$_GET['reentry_positions']) : (isset($defaults['reentry_positions']) ? max(0, (int)$defaults['reentry_positions']) : (int)\CQE\Queue_Cycle::settings()['max_reentries_per_user']),
            'payout_amount' => isset($_GET['payout_amount']) ? floatval($_GET['payout_amount']) : (isset($defaults['payout_amount']) ? floatval($defaults['payout_amount']) : 0.0),
            'entry_amount' => isset($_GET['entry_amount']) ? floatval($_GET['entry_amount']) : (isset($defaults['entry_amount']) ? floatval($defaults['entry_amount']) : 0.0),
            'positions_per_purchase' => isset($_GET['positions_per_purchase']) ? max(1, (int)$_GET['positions_per_purchase']) : (isset($defaults['positions_per_purchase']) ? max(1, (int)$defaults['positions_per_purchase']) : 1),
            'months' => isset($_GET['months']) ? max(1, (int)$_GET['months']) : 12,
            'cycles_limit' => isset($_GET['cycles_limit']) ? max(0, (int)$_GET['cycles_limit']) : 0,
            'variable_monthly_new_users' => isset($_GET['variable_monthly_new_users']) ? sanitize_text_field($_GET['variable_monthly_new_users']) : '',
        ];
        $include_user_details = isset($_GET['include_user_details']) ? (bool)$_GET['include_user_details'] : false;
        $results = null;
        $download = isset($_GET['cqe_emulator_download']) ? sanitize_text_field($_GET['cqe_emulator_download']) : '';
        $download_id = isset($_GET['run_id']) ? sanitize_text_field($_GET['run_id']) : '';
        if ($download !== '') {
            $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field($_GET['_wpnonce']) : '';
            if (wp_verify_nonce($nonce, 'cqe_emulator_download')) {
                $payload = null;
                if ($download_id !== '') {
                    $saves = get_option('cqe_emulators', []);
                    $saves = is_array($saves) ? $saves : [];
                    if (isset($saves[$download_id]['data'])) {
                        $payload = $saves[$download_id]['data'];
                    }
                } else {
                    $payload = get_transient('cqe_emulator_last');
                }
                if (is_array($payload)) {
                    if ($download === 'json') {
                        header('Content-Type: application/json; charset=utf-8');
                        header('Content-Disposition: attachment; filename="cqe-emulator.json"');
                        echo wp_json_encode($payload);
                        exit;
                    }
                    if ($download === 'csv-users' && isset($payload['users']) && is_array($payload['users'])) {
                        header('Content-Type: text/csv; charset=utf-8');
                        header('Content-Disposition: attachment; filename="cqe-emulator-users.csv"');
                        $out = fopen('php://output', 'w');
                        fputcsv($out, ['user_id','cycles_served','earnings','reentries','purchases','payments','balance','has_earned']);
                        foreach ($payload['users'] as $u) {
                            fputcsv($out, [
                                $u['id'],
                                $u['cycles_served'],
                                $u['earnings'],
                                $u['reentries'],
                                $u['purchases'],
                                $u['payments'],
                                $u['balance'],
                                !empty($u['has_earned']) ? 1 : 0,
                            ]);
                        }
                        fclose($out);
                        exit;
                    }
                }
            }
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cqe_emulate'])) {
            $inputs['product_id'] = isset($_POST['product_id']) ? (int)$_POST['product_id'] : $inputs['product_id'];
            $inputs['initial_user_count'] = isset($_POST['initial_user_count']) ? max(0, (int)$_POST['initial_user_count']) : $inputs['initial_user_count'];
            $inputs['min_monthly_new_users'] = isset($_POST['min_monthly_new_users']) ? max(0, (int)$_POST['min_monthly_new_users']) : $inputs['min_monthly_new_users'];
            $inputs['renewal_rate'] = isset($_POST['renewal_rate']) ? max(0.0, min(1.0, floatval($_POST['renewal_rate']))) : $inputs['renewal_rate'];
            $inputs['cycle_size'] = isset($_POST['cycle_size']) ? max(1, (int)$_POST['cycle_size']) : $inputs['cycle_size'];
            $inputs['reentry_positions'] = isset($_POST['reentry_positions']) ? max(0, (int)$_POST['reentry_positions']) : $inputs['reentry_positions'];
            $inputs['payout_amount'] = isset($_POST['payout_amount']) ? floatval($_POST['payout_amount']) : $inputs['payout_amount'];
            $inputs['entry_amount'] = isset($_POST['entry_amount']) ? floatval($_POST['entry_amount']) : $inputs['entry_amount'];
            $inputs['positions_per_purchase'] = isset($_POST['positions_per_purchase']) ? max(1, (int)$_POST['positions_per_purchase']) : $inputs['positions_per_purchase'];
            $inputs['months'] = isset($_POST['months']) ? max(1, (int)$_POST['months']) : $inputs['months'];
            $inputs['cycles_limit'] = isset($_POST['cycles_limit']) ? max(0, (int)$_POST['cycles_limit']) : $inputs['cycles_limit'];
            $inputs['variable_monthly_new_users'] = isset($_POST['variable_monthly_new_users']) ? sanitize_text_field($_POST['variable_monthly_new_users']) : $inputs['variable_monthly_new_users'];
            $include_user_details = isset($_POST['include_user_details']) ? (bool)$_POST['include_user_details'] : false;
            $results = self::simulate($inputs);
            if (!$include_user_details) {
                unset($results['users']);
            }
            set_transient('cqe_emulator_last', $results, 10 * MINUTE_IN_SECONDS);
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cqe_emulator_save'])) {
            $inputs['product_id'] = isset($_POST['product_id']) ? (int)$_POST['product_id'] : $inputs['product_id'];
            $inputs['initial_user_count'] = isset($_POST['initial_user_count']) ? max(0, (int)$_POST['initial_user_count']) : $inputs['initial_user_count'];
            $inputs['min_monthly_new_users'] = isset($_POST['min_monthly_new_users']) ? max(0, (int)$_POST['min_monthly_new_users']) : $inputs['min_monthly_new_users'];
            $inputs['renewal_rate'] = isset($_POST['renewal_rate']) ? max(0.0, min(1.0, floatval($_POST['renewal_rate']))) : $inputs['renewal_rate'];
            $inputs['cycle_size'] = isset($_POST['cycle_size']) ? max(1, (int)$_POST['cycle_size']) : $inputs['cycle_size'];
            $inputs['reentry_positions'] = isset($_POST['reentry_positions']) ? max(0, (int)$_POST['reentry_positions']) : $inputs['reentry_positions'];
            $inputs['payout_amount'] = isset($_POST['payout_amount']) ? floatval($_POST['payout_amount']) : $inputs['payout_amount'];
            $inputs['entry_amount'] = isset($_POST['entry_amount']) ? floatval($_POST['entry_amount']) : $inputs['entry_amount'];
            $inputs['positions_per_purchase'] = isset($_POST['positions_per_purchase']) ? max(1, (int)$_POST['positions_per_purchase']) : $inputs['positions_per_purchase'];
            $inputs['months'] = isset($_POST['months']) ? max(1, (int)$_POST['months']) : $inputs['months'];
            $inputs['cycles_limit'] = isset($_POST['cycles_limit']) ? max(0, (int)$_POST['cycles_limit']) : $inputs['cycles_limit'];
            $inputs['variable_monthly_new_users'] = isset($_POST['variable_monthly_new_users']) ? sanitize_text_field($_POST['variable_monthly_new_users']) : $inputs['variable_monthly_new_users'];
            $include_user_details = isset($_POST['include_user_details']) ? (bool)$_POST['include_user_details'] : false;
            $payload = self::simulate($inputs);
            if (!$include_user_details) {
                unset($payload['users']);
            }
            $saves = get_option('cqe_emulators', []);
            $saves = is_array($saves) ? $saves : [];
            $id = wp_generate_uuid4();
            $saves[$id] = [
                'id' => $id,
                'created_at' => current_time('mysql'),
                'data' => $payload,
            ];
            update_option('cqe_emulators', $saves, false);
            echo '<div class="updated"><p>Emulator run saved.</p></div>';
            $results = $payload;
            set_transient('cqe_emulator_last', $payload, 10 * MINUTE_IN_SECONDS);
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cqe_emulator_delete'])) {
            $del_id = isset($_POST['emulator_id']) ? sanitize_text_field($_POST['emulator_id']) : '';
            $saves = get_option('cqe_emulators', []);
            if (is_array($saves) && isset($saves[$del_id])) {
                unset($saves[$del_id]);
                update_option('cqe_emulators', $saves, false);
                echo '<div class="updated"><p>Emulator run deleted.</p></div>';
            }
        }
        echo '<div class="wrap cqe-wrap"><h1>Emulator</h1>';
        \CQE\Admin_UI::render_tabs('cqe-emulator');
        echo '<div class="cqe-card">';
        echo '<form method="post">';
        echo '<p><label>Plan (WooCommerce Product)</label><select name="product_id" required>';
        foreach ($products as $p) {
            $sel = ($selected_product_id === (int)$p->ID) ? ' selected' : '';
            echo '<option value="' . esc_attr($p->ID) . '"' . $sel . '>' . esc_html($p->post_title) . ' (#' . esc_html($p->ID) . ')</option>';
        }
        echo '</select></p>';
        echo '<p><label>Initial user count</label><input name="initial_user_count" type="number" min="0" value="' . esc_attr($inputs['initial_user_count']) . '"></p>';
        echo '<p><label>Minimum monthly new users</label><input name="min_monthly_new_users" type="number" min="0" value="' . esc_attr($inputs['min_monthly_new_users']) . '"></p>';
        echo '<p><label>Variable monthly new users (comma-separated)</label><input name="variable_monthly_new_users" type="text" value="' . esc_attr($inputs['variable_monthly_new_users']) . '"></p>';
        echo '<p><label>Renewal rate (0–1)</label><input name="renewal_rate" type="number" step="0.01" min="0" max="1" value="' . esc_attr($inputs['renewal_rate']) . '"></p>';
        echo '<p><label>Months to simulate</label><input name="months" type="number" min="1" value="' . esc_attr($inputs['months']) . '"></p>';
        echo '<p><label>Or total cycles to simulate (0 = no limit)</label><input name="cycles_limit" type="number" min="0" value="' . esc_attr($inputs['cycles_limit']) . '"></p>';
        echo '<hr>';
        echo '<p><label>Cycle size</label><input name="cycle_size" type="number" min="1" value="' . esc_attr($inputs['cycle_size']) . '"></p>';
        echo '<p><label>Re-entry positions per cycle</label><input name="reentry_positions" type="number" min="0" value="' . esc_attr($inputs['reentry_positions']) . '"></p>';
        echo '<p><label>Payout per cycle</label><input name="payout_amount" type="number" step="0.01" min="0" value="' . esc_attr($inputs['payout_amount']) . '"></p>';
        echo '<p><label>Entry amount (per purchase)</label><input name="entry_amount" type="number" step="0.01" min="0" value="' . esc_attr($inputs['entry_amount']) . '"></p>';
        echo '<p><label>Positions per purchase</label><input name="positions_per_purchase" type="number" min="1" value="' . esc_attr($inputs['positions_per_purchase']) . '"></p>';
        echo '<p><label>Include per-user details in results/export</label><input name="include_user_details" type="checkbox" ' . checked($include_user_details, true, false) . '></p>';
        echo '<p><button class="button button-primary" name="cqe_emulate" value="1">Run Emulator</button> ';
        echo '<button class="button" name="cqe_emulator_save" value="1">Save This Run</button></p>';
        echo '</form>';
        echo '</div>';
        if ($results) {
            $sum = $results['summary'];
            $post = get_post((int)$results['inputs']['product_id']);
            $ptitle = $post ? $post->post_title . ' (#' . (int)$results['inputs']['product_id'] . ')' : '#' . (int)$results['inputs']['product_id'];
            $rows = [
                ['Plan', $ptitle],
                ['Total cycles completed', $sum['total_cycles_completed']],
                ['Total payout', $sum['total_payout']],
                ['Average earnings', round($sum['average_earnings'], 2)],
                ['Min earnings', round($sum['min_earnings'], 2)],
                ['Max earnings', round($sum['max_earnings'], 2)],
                ['Users never earned', $sum['users_never_earned']],
                ['Queue growth (entries + re-entries)', $sum['queue_growth']],
                ['External entries total', $sum['external_entries_total']],
                ['Re-entries total', $sum['reentries_total']],
                ['Health score', $sum['health_score']],
            ];
            $dlNonce = wp_create_nonce('cqe_emulator_download');
            $jsonUrl = admin_url('admin.php?page=cqe-emulator&cqe_emulator_download=json&_wpnonce=' . $dlNonce);
            $csvUrl = admin_url('admin.php?page=cqe-emulator&cqe_emulator_download=csv-users&_wpnonce=' . $dlNonce);
            echo '<div class="cqe-card"><h2 class="title">Summary</h2>';
            echo '<p><a class="button" href="' . esc_url($jsonUrl) . '">Download JSON</a> ';
            echo '<a class="button" href="' . esc_url($csvUrl) . '">Download Users CSV</a></p>';
            echo '<div class="cqe-table-wrap"><table class="widefat striped"><tbody>';
            foreach ($rows as $r) {
                echo '<tr><th style="width:260px;">' . esc_html($r[0]) . '</th><td>' . esc_html($r[1]) . '</td></tr>';
            }
            echo '</tbody></table></div></div>';
            $series = $results['series'];
            echo '<div class="cqe-card"><h2 class="title">Charts</h2>';
            echo '<div class="cqe-metrics">';
            echo '<div>' . self::svg_line_chart($series['cycles_per_month'], 360, 160, 'Cycles per month') . '</div>';
            echo '<div>' . self::svg_line_chart($series['queue_length'], 360, 160, 'Queue length') . '</div>';
            echo '<div>' . self::svg_line_chart($series['eligible_renewers_pct'], 360, 160, 'Eligible renewers (%)') . '</div>';
            echo '</div></div>';
            $topLabels = [];
            $topValues = [];
            foreach ($results['top10'] as $u) {
                $topLabels[] = (string)$u['id'];
                $topValues[] = (float)$u['earnings'];
            }
            echo '<div class="cqe-card"><h2 class="title">Top Earners</h2>';
            echo self::svg_bar_chart($topLabels, $topValues, 720, 220, 'Top 10 earnings') . '</div>';
            echo '<div class="cqe-card"><h2 class="title">Monthly Breakdown</h2>';
            echo '<div class="cqe-table-wrap"><table class="widefat striped"><thead><tr><th>Month</th><th>New users</th><th>Renewals ok</th><th>Renewals fail</th><th>External entries</th><th>Cycles</th><th>Queue length</th><th>Eligible renewers</th></tr></thead><tbody>';
            foreach ($results['months'] as $ms) {
                echo '<tr>';
                echo '<td>' . esc_html($ms['month']) . '</td>';
                echo '<td>' . esc_html($ms['new_users']) . '</td>';
                echo '<td>' . esc_html($ms['successful_renewals']) . '</td>';
                echo '<td>' . esc_html($ms['failed_renewals']) . '</td>';
                echo '<td>' . esc_html($ms['external_entries_added']) . '</td>';
                echo '<td>' . esc_html($ms['cycles_completed']) . '</td>';
                echo '<td>' . esc_html($ms['queue_length']) . '</td>';
                echo '<td>' . esc_html($ms['eligible_renewers']) . '</td>';
                echo '</tr>';
            }
            echo '</tbody></table></div></div>';
            echo '<div class="cqe-card"><h2 class="title">Users Who Never Earned</h2>';
            echo '<p>' . esc_html(implode(', ', array_slice($results['never_earned'], 0, 200))) . '</p>';
            echo '</div>';
        }
        $saves = get_option('cqe_emulators', []);
        $saves = is_array($saves) ? $saves : [];
        echo '<div class="cqe-card"><h2 class="title">Saved Emulator Runs</h2>';
        if (empty($saves)) {
            echo '<p>No saved runs.</p>';
        } else {
            $dlNonce = wp_create_nonce('cqe_emulator_download');
            echo '<div class="cqe-table-wrap"><table class="widefat striped"><thead><tr><th>Date</th><th>Plan</th><th>Users</th><th>Cycles</th><th>Total payout</th><th>Health</th><th>Export</th><th>Actions</th></tr></thead><tbody>';
            foreach ($saves as $id => $save) {
                $d = isset($save['data']) && is_array($save['data']) ? $save['data'] : [];
                $pid = isset($d['inputs']['product_id']) ? (int)$d['inputs']['product_id'] : 0;
                $p = get_post($pid);
                $ttl = $p ? $p->post_title . ' (#' . (int)$pid . ')' : '#' . (int)$pid;
                $sum = isset($d['summary']) ? $d['summary'] : [];
                $jsonUrl = admin_url('admin.php?page=cqe-emulator&cqe_emulator_download=json&run_id=' . esc_attr($id) . '&_wpnonce=' . $dlNonce);
                $csvUrl = admin_url('admin.php?page=cqe-emulator&cqe_emulator_download=csv-users&run_id=' . esc_attr($id) . '&_wpnonce=' . $dlNonce);
                echo '<tr>';
                echo '<td>' . esc_html($save['created_at']) . '</td>';
                echo '<td>' . esc_html($ttl) . '</td>';
                echo '<td>' . esc_html(isset($sum['users_total']) ? $sum['users_total'] : '') . '</td>';
                echo '<td>' . esc_html(isset($sum['total_cycles_completed']) ? $sum['total_cycles_completed'] : '') . '</td>';
                echo '<td>' . esc_html(isset($sum['total_payout']) ? $sum['total_payout'] : '') . '</td>';
                echo '<td>' . esc_html(isset($sum['health_score']) ? $sum['health_score'] : '') . '</td>';
                echo '<td><a class="button" href="' . esc_url($jsonUrl) . '">JSON</a> <a class="button" href="' . esc_url($csvUrl) . '">CSV</a></td>';
                echo '<td><form method="post" style="display:inline;"><input type="hidden" name="emulator_id" value="' . esc_attr($id) . '"><button class="button" name="cqe_emulator_delete" value="1" onclick="return confirm(\'Delete this run?\')">Delete</button></form></td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div>';
    }
}
