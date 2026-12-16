<?php
namespace CQE;
if (!defined('ABSPATH')) exit;
final class Activation_Addon {
    public static function activate() {
        if (class_exists(\CQE\Queue_DB::class)) {
            \CQE\Queue_DB::install();
        }
        if (class_exists(\CQE\Reentry_Manager::class)) {
            \CQE\Reentry_Manager::schedule();
        }
        if (class_exists(\CQE\Smart_Reentry_Module::class)) {
            \CQE\Smart_Reentry_Module::install();
        }
    }
    public static function deactivate() {
        if (class_exists(\CQE\Reentry_Manager::class)) {
            \CQE\Reentry_Manager::unschedule();
        }
    }
}

