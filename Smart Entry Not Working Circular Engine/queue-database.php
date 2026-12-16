<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
class Queue_DB {
    private static $column_cache = null;
    private static function today_key() {
        if (function_exists('current_time')) return current_time('Y-m-d');
        return gmdate('Y-m-d');
    }
    private static function sync_today_bucket() {
        $today = self::today_key();
        $stored = get_option('cqe_day', '');
        if ($stored !== $today) {
            update_option('cqe_day', $today, false);
            update_option('cqe_entries_today_total', 0, false);
            update_option('cqe_reentries_today_total', 0, false);
            update_option('cqe_cycles_today', 0, false);
            update_option('cqe_reentries_today_by_user', [], false);
            update_option('cqe_cycles_today_by_user', [], false);
        }
    }
    private static function period_bucket($period) {
        $period = is_string($period) ? strtolower(trim($period)) : 'day';
        $ts = function_exists('current_time') ? (int)current_time('timestamp') : time();
        if ($period === 'week') return gmdate('o-W', $ts);
        if ($period === 'month') return gmdate('Y-m', $ts);
        return gmdate('Y-m-d', $ts);
    }
    private static function sync_reentry_bucket($period) {
        $period = is_string($period) ? strtolower(trim($period)) : 'day';
        if (!in_array($period, ['day', 'week', 'month'], true)) $period = 'day';
        $bucket = self::period_bucket($period);
        $key = 'cqe_reentry_bucket_' . $period;
        $stored = get_option($key, '');
        if ($stored !== $bucket) {
            update_option($key, $bucket, false);
            update_option('cqe_reentries_by_user_' . $period, [], false);
        }
    }
    private static function bump_reentry_period($user_id, $period) {
        self::sync_reentry_bucket($period);
        $map_key = 'cqe_reentries_by_user_' . $period;
        $map = get_option($map_key, []);
        $map = is_array($map) ? $map : [];
        $uid = (string)(int)$user_id;
        $map[$uid] = isset($map[$uid]) ? ((int)$map[$uid] + 1) : 1;
        update_option($map_key, $map, false);
    }
    public static function reentries_for_user_in_period($user_id, $period) {
        $period = is_string($period) ? strtolower(trim($period)) : 'day';
        if (!in_array($period, ['day', 'week', 'month'], true)) $period = 'day';
        self::sync_reentry_bucket($period);
        $map = get_option('cqe_reentries_by_user_' . $period, []);
        $map = is_array($map) ? $map : [];
        $uid = (string)(int)$user_id;
        return isset($map[$uid]) ? (int)$map[$uid] : 0;
    }
    public static function bump_entry_today($user_id, $reentry_flag) {
        self::sync_today_bucket();
        $total = (int)get_option('cqe_entries_today_total', 0);
        update_option('cqe_entries_today_total', $total + 1, false);
        if ((int)$reentry_flag === 1) {
            // Today count
            $rt = (int)get_option('cqe_reentries_today_total', 0);
            update_option('cqe_reentries_today_total', $rt + 1, false);

            // Global count (Ever)
            $total_ever = (int)get_option('cqe_reentries_total', 0);
            update_option('cqe_reentries_total', $total_ever + 1, false);

            // Track unique users who ever cycled
            $ever_cycled = get_option('cqe_users_who_cycled_ever', []);
            $ever_cycled = is_array($ever_cycled) ? $ever_cycled : [];
            if (!in_array((int)$user_id, $ever_cycled)) {
                $ever_cycled[] = (int)$user_id;
                update_option('cqe_users_who_cycled_ever', $ever_cycled, false);
            }

            $map = get_option('cqe_reentries_today_by_user', []);
            $map = is_array($map) ? $map : [];
            $uid = (string)(int)$user_id;
            $map[$uid] = isset($map[$uid]) ? ((int)$map[$uid] + 1) : 1;
            update_option('cqe_reentries_today_by_user', $map, false);
            self::bump_reentry_period((int)$user_id, 'day');
            self::bump_reentry_period((int)$user_id, 'week');
            self::bump_reentry_period((int)$user_id, 'month');
        }
    }
    private static function sync_cycle_bucket($period) {
        $period = is_string($period) ? strtolower(trim($period)) : 'day';
        if (!in_array($period, ['day', 'week', 'month'], true)) $period = 'day';
        $bucket = self::period_bucket($period);
        $key = 'cqe_cycle_bucket_' . $period;
        $stored = get_option($key, '');
        if ($stored !== $bucket) {
            update_option($key, $bucket, false);
            update_option('cqe_cycles_by_user_' . $period, [], false);
        }
    }
    private static function bump_cycle_period($user_id, $period) {
        self::sync_cycle_bucket($period);
        $map_key = 'cqe_cycles_by_user_' . $period;
        $map = get_option($map_key, []);
        $map = is_array($map) ? $map : [];
        $uid = (string)(int)$user_id;
        $map[$uid] = isset($map[$uid]) ? ((int)$map[$uid] + 1) : 1;
        update_option($map_key, $map, false);
    }
    public static function cycles_for_user_in_period($user_id, $period) {
        $period = is_string($period) ? strtolower(trim($period)) : 'day';
        if (!in_array($period, ['day', 'week', 'month'], true)) $period = 'day';
        self::sync_cycle_bucket($period);
        $map = get_option('cqe_cycles_by_user_' . $period, []);
        $map = is_array($map) ? $map : [];
        $uid = (string)(int)$user_id;
        return isset($map[$uid]) ? (int)$map[$uid] : 0;
    }
    public static function bump_cycle_today($user_id) {
        self::sync_today_bucket();
        $map = get_option('cqe_cycles_today_by_user', []);
        $map = is_array($map) ? $map : [];
        $uid = (string)(int)$user_id;
        $map[$uid] = isset($map[$uid]) ? ((int)$map[$uid] + 1) : 1;
        update_option('cqe_cycles_today_by_user', $map, false);
        self::bump_cycle_period((int)$user_id, 'day');
        self::bump_cycle_period((int)$user_id, 'week');
        self::bump_cycle_period((int)$user_id, 'month');
    }
    private static function has_column($name) {
        global $wpdb;
        $name = (string)$name;
        if ($name === '') return false;
        if (self::$column_cache === null) {
            $cols = $wpdb->get_results("SHOW COLUMNS FROM " . self::table());
            $map = [];
            foreach ($cols as $c) {
                if (isset($c->Field)) $map[(string)$c->Field] = true;
            }
            self::$column_cache = $map;
        }
        return !empty(self::$column_cache[$name]);
    }
    public static function init() {
        // Ensure table and indexes are up to date
        self::install();
    }
    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'cqe_queue';
    }
    public static function install() {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE " . self::table() . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            plan_id BIGINT UNSIGNED NOT NULL,
            queue_position BIGINT UNSIGNED NOT NULL,
            entry_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            reentry_flag TINYINT(1) NOT NULL DEFAULT 0,
            reentry_count INT UNSIGNED NOT NULL DEFAULT 0,
            parent_entry_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            reentry_number INT UNSIGNED NOT NULL DEFAULT 0,
            cycle_number BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY plan_pos (plan_id, queue_position),
            KEY user_plan (user_id, plan_id),
            KEY queue_pos (queue_position),
            KEY reentry_flag (reentry_flag)
        ) $charset;";
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
        self::$column_cache = null;
        add_option('cqe_settings', [
            'default_cycle_size' => 6,
            'positions_per_purchase' => 1,
            'max_reentries_per_user' => 5,
            'allow_multiple_plans' => true,
        ], '', false);
    }
    public static function count_all() {
        global $wpdb;
        return (int)$wpdb->get_var("SELECT COUNT(*) FROM " . self::table());
    }
    public static function get_queue() {
        global $wpdb;
        return $wpdb->get_results("SELECT * FROM " . self::table() . " ORDER BY queue_position ASC");
    }
    public static function get_server($plan_id = null) {
        global $wpdb;
        $table = self::table();
        $where = $plan_id ? $wpdb->prepare("WHERE plan_id = %d", (int)$plan_id) : "WHERE queue_position = 0";
        return $wpdb->get_row("SELECT * FROM $table $where ORDER BY queue_position ASC LIMIT 1");
    }

    public static function get_normal_server($plan_id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::table() . " WHERE plan_id = %d AND queue_position = 0 LIMIT 1", (int)$plan_id));
    }
    public static function get_potential_servers($plan_id, $limit = 20) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM " . self::table() . " WHERE plan_id = %d AND queue_position >= 0 ORDER BY queue_position ASC LIMIT %d", (int)$plan_id, (int)$limit));
    }
    public static function get_user_row($user_id, $plan_id) {
        global $wpdb;
        $table = self::table();
        return $wpdb->get_row($wpdb->prepare("
            SELECT * FROM $table 
            WHERE user_id = %d AND plan_id = %d 
            ORDER BY queue_position ASC 
            LIMIT 1
        ", $user_id, $plan_id));
    }
    public static function last_position() {
        global $wpdb;
        $pos = $wpdb->get_var("SELECT MAX(queue_position) FROM " . self::table());
        return is_null($pos) ? -1 : (int)$pos;
    }
    public static function max_id() {
        global $wpdb;
        $id = $wpdb->get_var("SELECT MAX(id) FROM " . self::table());
        return is_null($id) ? 0 : (int)$id;
    }
    public static function max_id_at_or_before_time($time) {
        global $wpdb;
        if (empty($time)) return 0;
        $id = $wpdb->get_var($wpdb->prepare("SELECT MAX(id) FROM " . self::table() . " WHERE entry_time <= %s", $time));
        return is_null($id) ? 0 : (int)$id;
    }
    public static function add_user($user_id, $plan_id, $reentry_flag = 0, $meta = []) {
        global $wpdb;
        $pos = self::last_position() + 1;
        $reentry_flag = (int)$reentry_flag;
        $data = [
            'user_id' => (int)$user_id,
            'plan_id' => (int)$plan_id,
            'queue_position' => (int)$pos,
            'entry_time' => current_time('mysql'),
            'reentry_flag' => $reentry_flag,
        ];
        $format = ['%d','%d','%d','%s','%d'];
        $meta = is_array($meta) ? $meta : [];
        if (self::has_column('parent_entry_id') && isset($meta['parent_entry_id'])) {
            $data['parent_entry_id'] = (int)$meta['parent_entry_id'];
            $format[] = '%d';
        }
        if (self::has_column('reentry_number') && isset($meta['reentry_number'])) {
            $data['reentry_number'] = (int)$meta['reentry_number'];
            $format[] = '%d';
        }
        if (self::has_column('cycle_number') && isset($meta['cycle_number'])) {
            $data['cycle_number'] = (int)$meta['cycle_number'];
            $format[] = '%d';
        }
        $res = $wpdb->insert(self::table(), $data, $format);
        self::bump_entry_today((int)$user_id, $reentry_flag);
        if ($res && $reentry_flag === 0) {
            $curr = (int)get_option('cqe_external_ticks', 0);
            update_option('cqe_external_ticks', $curr + 1, false);
            if (class_exists('\CQE\Priority_Engine')) {
                $settings = get_option('cqe_user_priority_settings', []);
                if (!empty($settings['new_user_priority_enabled'])) {
                    $cycles = (int)($settings['new_user_priority_cycles'] ?? 0);
                    if ($cycles > 0) {
                        \CQE\Priority_Engine::set_priority($user_id, $cycles, 'auto_new_user');
                        \CQE\Engine::log("Auto priority assigned to User {$user_id}", [
                            'event_type' => 'priority_auto_assign',
                            'user_id' => $user_id,
                            'cycles' => $cycles
                        ]);
                    }
                }
            }
        }
        return $pos;
    }
    public static function shift_forward_all() {
        global $wpdb;
        $wpdb->query("UPDATE " . self::table() . " SET queue_position = queue_position - 1 WHERE queue_position > 0");
    }
    public static function fill_queue_gap($gap_pos) {
        global $wpdb;
        $wpdb->query($wpdb->prepare("UPDATE " . self::table() . " SET queue_position = queue_position - 1 WHERE queue_position > %d", (int)$gap_pos));
    }
    public static function move_server_to_tail($id) {
        global $wpdb;
        $table = self::table();
        $row = $wpdb->get_row($wpdb->prepare("SELECT queue_position FROM $table WHERE id = %d", (int)$id));
        if (!$row) return false;
        
        $old_pos = (int)$row->queue_position;
        $last_pos = self::last_position();
        
        if ($old_pos >= $last_pos) return true; // Already at tail

        $wpdb->update($table, ['queue_position' => $last_pos], ['id' => (int)$id], ['%d'], ['%d']);
        self::fill_queue_gap($old_pos);
        return true;
    }
    public static function delete_entry($id) {
        global $wpdb;
        $wpdb->delete(self::table(), ['id' => (int)$id], ['%d']);
    }
    public static function increment_reentry($user_id, $plan_id) {
        global $wpdb;
        $updated = $wpdb->query($wpdb->prepare("UPDATE " . self::table() . " SET reentry_count = reentry_count + 1 WHERE user_id = %d AND plan_id = %d", (int)$user_id, (int)$plan_id));
        if ($updated === 0) {
            error_log("[Queue_DB] FAILED to increment reentry_count for User $user_id, Plan $plan_id. No rows found.");
        }
    }
    public static function set_reentry_flag_by_id($id, $flag) {
        global $wpdb;
        $wpdb->update(self::table(), ['reentry_flag' => (int)$flag], ['id' => (int)$id], ['%d'], ['%d']);
    }
    public static function set_reentry_meta_by_id($id, $cycle_number, $reentry_number, $parent_entry_id) {
        global $wpdb;
        if (!self::has_column('cycle_number') || !self::has_column('reentry_number') || !self::has_column('parent_entry_id')) return;
        $wpdb->update(self::table(), [
            'cycle_number' => (int)$cycle_number,
            'reentry_number' => (int)$reentry_number,
            'parent_entry_id' => (int)$parent_entry_id,
        ], ['id' => (int)$id], ['%d','%d','%d'], ['%d']);
    }
    public static function latest_reentry_row_id($user_id, $plan_id) {
        global $wpdb;
        if (!self::has_column('id')) return 0;
        $id = $wpdb->get_var($wpdb->prepare("SELECT id FROM " . self::table() . " WHERE user_id = %d AND plan_id = %d AND reentry_flag = 1 ORDER BY queue_position DESC, id DESC LIMIT 1", (int)$user_id, (int)$plan_id));
        return is_null($id) ? 0 : (int)$id;
    }
    public static function reset() {
        global $wpdb;
        $wpdb->query("DELETE FROM " . self::table());
    }
    public static function add_users($user_id, $plan_id, $count) {
        $count = max(0, (int)$count);
        for ($i = 0; $i < $count; $i++) {
            self::add_user((int)$user_id, (int)$plan_id);
        }
    }
    public static function normalize_positions() {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT id FROM " . self::table() . " ORDER BY queue_position ASC, entry_time ASC");
        $pos = 0;
        foreach ($rows as $row) {
            $wpdb->update(self::table(), ['queue_position' => $pos], ['id' => (int)$row->id], ['%d'], ['%d']);
            $pos++;
        }
    }
    public static function count_new_since($entry_time) {
        global $wpdb;
        return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . self::table() . " WHERE entry_time > %s AND reentry_flag = 0", $entry_time));
    }
    public static function count_reentries_since($entry_time) {
        global $wpdb;
        return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . self::table() . " WHERE entry_time > %s AND reentry_flag = 1", $entry_time));
    }
    public static function count_entries_since($entry_time) {
        global $wpdb;
        return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . self::table() . " WHERE entry_time > %s", $entry_time));
    }
    public static function count_new_after_id($id) {
        global $wpdb;
        return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . self::table() . " WHERE id > %d AND reentry_flag = 0", (int)$id));
    }
    public static function count_reentries_after_id($id) {
        global $wpdb;
        return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . self::table() . " WHERE id > %d AND reentry_flag = 1", (int)$id));
    }
    public static function count_entries_after_id($id) {
        global $wpdb;
        return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . self::table() . " WHERE id > %d", (int)$id));
    }
    public static function count_external_behind() {
        global $wpdb;
        return (int)$wpdb->get_var("SELECT COUNT(*) FROM " . self::table() . " WHERE queue_position > 0 AND reentry_flag = 0");
    }
    public static function count_unique_external_behind() {
        global $wpdb;
        return (int)$wpdb->get_var("SELECT COUNT(DISTINCT user_id) FROM " . self::table() . " WHERE queue_position > 0 AND reentry_flag = 0");
    }
    public static function count_entries_behind() {
        global $wpdb;
        return (int)$wpdb->get_var("SELECT COUNT(*) FROM " . self::table() . " WHERE queue_position > 0");
    }
    public static function count_unique_users() {
        global $wpdb;
        return (int)$wpdb->get_var("SELECT COUNT(DISTINCT user_id) FROM " . self::table());
    }
    public static function count_users_who_cycled() {
        global $wpdb;
        return (int)$wpdb->get_var("SELECT COUNT(DISTINCT user_id) FROM " . self::table() . " WHERE reentry_flag = 1 OR reentry_count > 0");
    }
    public static function count_total_reentries() {
        global $wpdb;
        return (int)$wpdb->get_var("SELECT COUNT(*) FROM " . self::table() . " WHERE reentry_flag = 1");
    }
    public static function get_total_reentry_count_sum() {
        global $wpdb;
        return (int)$wpdb->get_var("SELECT SUM(reentry_count) FROM " . self::table());
    }
}
