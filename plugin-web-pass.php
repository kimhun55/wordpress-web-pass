<?php
/**
 * Plugin Name: Web Pass
 * Description: Shared-password access control and article access logs.
 * Version: 1.0.0
 * Author: kimhun55.com
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 */
defined('ABSPATH') || exit;
define('KWP_VERSION', '1.0.0');
define('KWP_FILE', __FILE__);
define('KWP_DIR', plugin_dir_path(__FILE__));
require_once KWP_DIR . 'includes/store.php';
require_once KWP_DIR . 'includes/access.php';
require_once KWP_DIR . 'includes/admin.php';
register_activation_hook(__FILE__, ['KWP_Store','activate']);
register_deactivation_hook(__FILE__, ['KWP_Store','deactivate']);
add_action('kwp_cleanup', ['KWP_Store','cleanup']);
add_action('plugins_loaded', ['KWP_Store','upgrade']);
KWP_Access::register();
KWP_Admin::register();
