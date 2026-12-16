<?php
if (!defined('ABSPATH')) exit;
return [
    'addons' => [
        [
            'id' => 'core_activation',
            'type' => 'Activation',
            'path' => 'Addons/Activation/activation-addon.php',
            'active' => true,
            'version' => '0.1.0',
            'deps' => [],
            'on_activate' => [
                [\CQE\Activation_Addon::class, 'activate'],
            ],
            'on_deactivate' => [
                [\CQE\Activation_Addon::class, 'deactivate'],
            ],
            'on_load' => [],
        ],
        [
            'id' => 'smart_reentry_admin',
            'type' => 'System',
            'path' => 'Addons/System/smart_re-entry/smart-reentry-admin.php',
            'active' => true,
            'version' => '0.1.0',
            'deps' => [],
            'on_activate' => [],
            'on_deactivate' => [],
            'on_load' => [
                [\CQE\Smart_Reentry_Admin::class, 'init'],
            ],
        ],
        [
            'id' => 'spacing_reentry',
            'type' => 'System',
            'path' => 'Addons/System/spacing_reentry/spacing-reentry-module.php',
            'active' => true,
            'version' => '0.1.0',
            'deps' => [],
            'on_activate' => [
                [\CQE\Spacing_Reentry_Module::class, 'install'],
            ],
            'on_deactivate' => [],
            'on_load' => [
                [\CQE\Spacing_Reentry_Module::class, 'init'],
            ],
        ],
        [
            'id' => 'spacing_reentry_admin',
            'type' => 'System',
            'path' => 'Addons/System/spacing_reentry/spacing-reentry-admin.php',
            'active' => true,
            'version' => '0.1.0',
            'deps' => [],
            'on_activate' => [],
            'on_deactivate' => [],
            'on_load' => [
                [\CQE\Spacing_Reentry_Admin::class, 'init'],
            ],
        ],
        [
            'id' => 'smart_reentry',
            'type' => 'System',
            'path' => 'Addons/System/smart_re-entry/smart-reentry-module.php',
            'active' => true,
            'version' => '0.1.0',
            'deps' => [],
            'on_activate' => [
                [\CQE\Smart_Reentry_Module::class, 'install'],
            ],
            'on_deactivate' => [],
            'on_load' => [
                [\CQE\Smart_Reentry_Module::class, 'init'],
            ],
        ],
        [
            'id' => 'woocommerce_integration',
            'type' => 'Activation',
            'path' => 'Addons/Activation/woocommerce-integration.php',
            'active' => true,
            'version' => '0.1.0',
            'deps' => ['woocommerce'],
            'on_activate' => [],
            'on_deactivate' => [],
            'on_load' => [
                [\CQE\WC_Integration::class, 'init'],
            ],
        ],
        [
            'id' => 'emulator',
            'type' => 'System',
            'path' => 'Addons/System/emulator.php',
            'active' => false,
            'version' => '0.1.0',
            'deps' => [],
            'on_activate' => [],
            'on_deactivate' => [],
            'on_load' => [
                [\CQE\Emulator_Admin::class, 'init'],
            ],
        ],
        [
            'id' => 'mycred_payout',
            'type' => 'Payout',
            'path' => 'Addons/Payout/mycred-payout.php',
            'active' => true,
            'version' => '0.1.0',
            'deps' => ['mycred'],
            'on_activate' => [],
            'on_deactivate' => [],
            'on_load' => [
                [\CQE\MyCred_Payout_Addon::class, 'init'],
            ],
        ],
        [
            'id' => 'user_priority',
            'type' => 'System',
            'path' => 'Addons/System/user_priority/user_priority_module.php',
            'active' => false,
            'version' => '0.1.0',
            'deps' => [],
            'on_activate' => [
                [\CQE\User_Priority_Module::class, 'activate'],
            ],
            'on_deactivate' => [
                [\CQE\User_Priority_Module::class, 'deactivate'],
            ],
            'on_load' => [
                [\CQE\User_Priority_Module::class, 'init'],
            ],
        ],
        [
            'id' => 'ghost_mode',
            'type' => 'System',
            'path' => 'Addons/System/ghost_mode/ghost_mode_module.php',
            'active' => false,
            'version' => '0.1.0',
            'deps' => [],
            'on_activate' => [
                [\CQE\Ghost_Mode_Module::class, 'activate'],
            ],
            'on_deactivate' => [
                [\CQE\Ghost_Mode_Module::class, 'deactivate'],
            ],
            'on_load' => [
                [\CQE\Ghost_Mode_Module::class, 'init'],
            ],
        ],
        [
            'id' => 'cycle_manager',
            'type' => 'System',
            'path' => 'Addons/System/cycle_manager/cycle_manager_module.php',
            'active' => true,
            'version' => '0.1.0',
            'deps' => [],
            'on_activate' => [
                [\CQE\Cycle_Manager_Module::class, 'activate'],
            ],
            'on_deactivate' => [
                [\CQE\Cycle_Manager_Module::class, 'deactivate'],
            ],
            'on_load' => [
                [\CQE\Cycle_Manager_Module::class, 'init'],
            ],
        ],
    ],
];
