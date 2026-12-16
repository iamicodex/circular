<?php
namespace CQE;

if (!defined('ABSPATH')) exit;

class Ghost_DB {
    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'cqe_ghosts';
    }

    public static function install() {
        global $wpdb;
        $table = self::table();
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table (
            ghost_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            owner_id BIGINT UNSIGNED DEFAULT NULL,
            source VARCHAR(50) NOT NULL,
            payout_enabled TINYINT(1) NOT NULL DEFAULT 1,
            cycle_status VARCHAR(20) NOT NULL DEFAULT 'pending',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (ghost_id),
            KEY owner_id (owner_id),
            KEY status_created (cycle_status, created_at)
        ) $charset;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    public static function create_ghost($owner_id, $source, $payout_enabled) {
        global $wpdb;
        $wpdb->insert(
            self::table(),
            [
                'owner_id' => $owner_id,
                'source' => $source,
                'payout_enabled' => $payout_enabled ? 1 : 0,
                'cycle_status' => 'pending',
                'created_at' => current_time('mysql')
            ],
            ['%d', '%s', '%d', '%s', '%s']
        );
        return $wpdb->insert_id;
    }

    public static function get_ghost($ghost_id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::table() . " WHERE ghost_id = %d", $ghost_id));
    }

    public static function mark_completed($ghost_id) {
        global $wpdb;
        $wpdb->update(
            self::table(),
            ['cycle_status' => 'completed'],
            ['ghost_id' => $ghost_id],
            ['%s'],
            ['%d']
        );
    }

    public static function delete_ghost($ghost_id) {
        global $wpdb;
        $wpdb->delete(self::table(), ['ghost_id' => $ghost_id], ['%d']);
    }

    public static function reset() {
        global $wpdb;
        $wpdb->query("DELETE FROM " . self::table());
    }

    public static function get_active_ghosts_count() {
        global $wpdb;
        return (int)$wpdb->get_var("SELECT COUNT(*) FROM " . self::table() . " WHERE cycle_status = 'pending'");
    }

    public static function get_active_ghosts($limit = 100) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM " . self::table() . " WHERE cycle_status = 'pending' ORDER BY created_at ASC LIMIT %d", $limit));
    }
}
