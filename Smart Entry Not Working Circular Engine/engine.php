<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
final class Engine {
    private static $booted = false;
    public static function boot() {
        if (self::$booted) return;
        self::$booted = true;
        self::load_modules();
        self::load_addons('on_load');
    }
    public static function activate() {
        self::load_modules();
        self::load_addons('on_activate');
    }
    public static function deactivate() {
        self::load_modules();
        self::load_addons('on_deactivate');
    }
    public static function registry() {
        return self::read_integration();
    }
    public static function system_reset() {
        global $wpdb;
        if (!current_user_can('manage_options')) return;

        self::log("Full system reset initiated by admin", [
            'event_type' => 'system_reset',
            'user_id' => get_current_user_id()
        ]);

        // 1. Clear Queue Tables
        if (class_exists(\CQE\Queue_DB::class)) {
            \CQE\Queue_DB::reset();
        }
        if (class_exists(\CQE\Smart_Reentry_Module::class)) {
            \CQE\Smart_Reentry_Module::reset();
        }
        if (class_exists(\CQE\Spacing_Reentry_Module::class)) {
            \CQE\Spacing_Reentry_Module::reset();
        }
        if (class_exists(\CQE\Logs_Module::class)) {
            \CQE\Logs_Module::reset();
        }
        if (class_exists(\CQE\Priority_Engine::class)) {
            \CQE\Priority_Engine::reset();
        }
        if (class_exists(\CQE\Ghost_DB::class)) {
            \CQE\Ghost_DB::reset();
        }

        // 2. Reset Global Options/Stats
        $options = [
            'cqe_cycle_epoch' => '',
            'cqe_cycle_epoch_id' => 0,
            'cqe_cycle_epoch_offset' => 0,
            'cqe_external_ticks' => 0,
            'cqe_cycle_epoch_ticks' => -1,
            'cqe_cycles_today' => 0,
            'cqe_cycles_total' => 0,
            'cqe_entries_today_total' => 0,
            'cqe_reentries_today_total' => 0,
            'cqe_reentries_today_by_user' => [],
            'cqe_cycles_today_by_user' => [],
            'cqe_reentry_bucket_day' => '',
            'cqe_reentry_bucket_week' => '',
            'cqe_reentry_bucket_month' => '',
            'cqe_reentries_by_user_day' => [],
            'cqe_reentries_by_user_week' => [],
            'cqe_reentries_by_user_month' => [],
            'cqe_reentries_total' => 0,
            'cqe_cycles_by_user_day' => [],
            'cqe_cycles_by_user_week' => [],
            'cqe_cycles_by_user_month' => [],
            'cqe_cycle_bucket_day' => '',
            'cqe_cycle_bucket_week' => '',
            'cqe_cycle_bucket_month' => '',
            'cqe_users_who_cycled_ever' => [],
        ];

        foreach ($options as $key => $val) {
            update_option($key, $val, false);
        }

        // 3. Clear User Meta (Persistent counts and priorities)
        $meta_keys = [
            'cqe_total_cycles_completed',
            'priority_cycles_remaining',
            'priority_created_time',
            'priority_reason',
            'ghost_original_user_id',
            'ghost_mode_active'
        ];
        $placeholders = implode(',', array_fill(0, count($meta_keys), '%s'));
        $wpdb->query($wpdb->prepare("DELETE FROM $wpdb->usermeta WHERE meta_key IN ($placeholders)", $meta_keys));
    }
    public static function addons($type = null) {
        $registry = self::read_integration();
        $addons = isset($registry['addons']) && is_array($registry['addons']) ? $registry['addons'] : [];
        if ($type === null || $type === '') return $addons;
        $out = [];
        foreach ($addons as $a) {
            if (!is_array($a)) continue;
            if (isset($a['type']) && (string)$a['type'] === (string)$type) $out[] = $a;
        }
        return $out;
    }
    public static function addon_state_overrides() {
        if (!function_exists('get_option')) return [];
        $raw = get_option('cqe_addon_states', []);
        return is_array($raw) ? $raw : [];
    }
    public static function is_addon_active_id($addon_id, $default_active = false) {
        $addon_id = is_string($addon_id) ? $addon_id : '';
        if ($addon_id === '') return (bool)$default_active;
        $overrides = self::addon_state_overrides();
        if (array_key_exists($addon_id, $overrides)) {
            return !empty($overrides[$addon_id]);
        }
        return (bool)$default_active;
    }
    private static function load_modules() {
        $modules = [
            'queue-database.php',
            'reentry-manager.php',
            'queue-cycle.php',
            'admin-ui.php',
            'module-dashboard.php',
            'module-queue.php',
            'Addons/Addon.php',
            'module-cron.php',
            'module-logs.php',
            'module-settings.php',
            'plans.php',
        ];
        foreach ($modules as $rel) {
            self::safe_include($rel, 'module');
        }
        if (class_exists(\CQE\Queue_DB::class)) {
            \CQE\Queue_DB::init();
        }
        if (class_exists(\CQE\Logs_Module::class)) {
            \CQE\Logs_Module::init();
        }
    }
    private static function load_addons($phase) {
        $registry = self::read_integration();
        $addons = isset($registry['addons']) && is_array($registry['addons']) ? $registry['addons'] : [];
        foreach ($addons as $addon) {
            if (!is_array($addon)) continue;
            $id = isset($addon['id']) ? (string)$addon['id'] : '';
            
            // Link Admin addons to their main module state
            $check_id = $id;
            if ($id === 'smart_reentry_admin') {
                $check_id = 'smart_reentry';
            } elseif ($id === 'spacing_reentry_admin') {
                $check_id = 'spacing_reentry';
            }

            $default_active = !empty($addon['active']);
            if (!self::is_addon_active_id($check_id, $default_active)) continue;
            $rel = isset($addon['path']) ? (string)$addon['path'] : '';
            if ($rel === '') continue;
            $deps = isset($addon['deps']) && is_array($addon['deps']) ? $addon['deps'] : [];
            if (!self::deps_met($deps)) {
                self::log('Skipping addon due to unmet deps', ['addon' => $addon, 'phase' => $phase]);
                continue;
            }
            $ok = self::safe_include($rel, 'addon');
            if (!$ok) continue;
            $calls = isset($addon[$phase]) && is_array($addon[$phase]) ? $addon[$phase] : [];
            foreach ($calls as $call) {
                self::safe_call($call, $phase, $rel);
            }
        }
    }
    private static function deps_met($deps) {
        foreach ($deps as $dep) {
            $dep = is_string($dep) ? strtolower(trim($dep)) : '';
            if ($dep === '') continue;
            if ($dep === 'woocommerce') {
                if (!class_exists('WooCommerce') && !defined('WC_VERSION') && !function_exists('wc_get_order')) return false;
                continue;
            }
            if ($dep === 'mycred') {
                if (!function_exists('mycred_add')) return false;
                continue;
            }
        }
        return true;
    }
    private static function read_integration() {
        $path = defined('CQE_PLUGIN_DIR') ? CQE_PLUGIN_DIR . 'integration.php' : '';
        if ($path === '' || !file_exists($path)) return [];
        $data = include $path;
        return is_array($data) ? $data : [];
    }
    public static function deps_met_public($deps) {
        return self::deps_met($deps);
    }
    private static function safe_include($rel, $kind) {
        $base = defined('CQE_PLUGIN_DIR') ? CQE_PLUGIN_DIR : '';
        if ($base === '') return false;
        $path = $base . ltrim($rel, '\\/');
        if (!file_exists($path)) {
            self::log('Missing file', ['kind' => $kind, 'path' => $path]);
            return false;
        }
        try {
            include_once $path;
            return true;
        } catch (\Throwable $e) {
            self::log('Failed to load file', ['kind' => $kind, 'path' => $path, 'error' => $e->getMessage()]);
            return false;
        }
    }
    private static function safe_call($call, $phase, $context) {
        if (!is_callable($call)) {
            self::log('Non-callable callback', ['phase' => $phase, 'context' => $context, 'call' => $call]);
            return false;
        }
        try {
            call_user_func($call);
            return true;
        } catch (\Throwable $e) {
            self::log('Callback failed', ['phase' => $phase, 'context' => $context, 'error' => $e->getMessage()]);
            return false;
        }
    }
    public static function log($message, $context = []) {
        $user_id = isset($context['user_id']) ? $context['user_id'] : 0;
        $event_type = isset($context['event_type']) ? $context['event_type'] : 'system';

        // 1. Database Logging (Primary)
        if (class_exists(\CQE\Logs_Module::class)) {
            \CQE\Logs_Module::log($event_type, $message, $user_id, $context);
        }

        // 2. Error Log (Optional, for debugging)
        if (defined('WP_DEBUG') && WP_DEBUG) {
            $line = '[CQE] ' . (string)$message;
            if (!empty($context)) {
                $line .= ' ' . (function_exists('wp_json_encode') ? wp_json_encode($context) : json_encode($context));
            }
            error_log($line);
        }

        // 3. Mini-buffer for quick UI display (Highly limited for performance)
        if (function_exists('get_option') && function_exists('update_option')) {
            $logs = get_option('cqe_engine_logs', []);
            $logs = is_array($logs) ? $logs : [];
            $logs[] = [
                'time' => function_exists('current_time') ? current_time('mysql') : date('c'), 
                'message' => (string)$message, 
                'context' => $context
            ];
            if (count($logs) > 10) $logs = array_slice($logs, -10); // Reduced from 50 to 10
            update_option('cqe_engine_logs', $logs, false);
        }
    }

    /**
     * Central Eligibility Filter
     * The final authority on whether a user is allowed to cycle.
     */
    public static function can_user_cycle($user_id, $plan_id) {
        $user_id = (int)$user_id;
        $plan_id = (int)$plan_id;

        // Core technical checks
        if ($user_id <= 0 || $plan_id <= 0) return false;

        // Apply global eligibility filters
        $eligible = apply_filters('cqe_can_user_cycle', true, $user_id, $plan_id);

        if (!$eligible) {
            // Detailed logging for rejection is handled by the addons hooking into the filter
            // but we can add a generic log here if needed for debugging.
            return false;
        }

        return true;
    }
}
