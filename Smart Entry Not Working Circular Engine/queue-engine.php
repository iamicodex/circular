<?php
/*
Plugin Name: Circular Queue Engine
Description: Circular queue system integrated with WooCommerce and MyCred via hooks.
Version: 0.1.0
Author: Circular Engine
*/
if (!defined('ABSPATH')) exit;
define('CQE_PLUGIN_FILE', __FILE__);
define('CQE_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('CQE_PLUGIN_URL', plugin_dir_url(__FILE__));
require_once CQE_PLUGIN_DIR . 'engine.php';
register_activation_hook(CQE_PLUGIN_FILE, function () {
    \CQE\Engine::activate();
});
register_deactivation_hook(CQE_PLUGIN_FILE, function () {
    \CQE\Engine::deactivate();
});
add_action('plugins_loaded', function () {
    load_plugin_textdomain('cqe', false, dirname(plugin_basename(CQE_PLUGIN_FILE)) . '/languages');
    \CQE\Engine::boot();
});
