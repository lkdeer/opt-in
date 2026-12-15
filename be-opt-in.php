<?php
/**
 * Plugin Name: BE Opt-in Compliance
 * Plugin URI: https://github.com/lkdeer/wp-be-optin
 * Description: Cookie Opt-in 合规弹窗、严格第三方资源拦截、同意记录审计与邮件订阅 Opt-in 记录，全部原生 WordPress 实现。
 * Version: 1.0.0
 * Requires at least: 5.9
 * Requires PHP: 7.4
 * Author: BE
 * Text Domain: be-optin
 * Update URI: https://github.com/lkdeer/wp-be-optin
 */

defined( 'ABSPATH' ) || exit;

define( 'BE_OPTIN_PLUGIN_VERSION', '1.0.0' );
define( 'BE_OPTIN_PLUGIN_FILE', __FILE__ );
define( 'BE_OPTIN_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'BE_OPTIN_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'BE_OPTIN_PLUGIN_SLUG', 'be-opt-in' );

require_once BE_OPTIN_PLUGIN_DIR . 'inc/opt-in.php';
require_once BE_OPTIN_PLUGIN_DIR . 'includes/contact-integration.php';
require_once BE_OPTIN_PLUGIN_DIR . 'includes/update-checker.php';

register_activation_hook(
	__FILE__,
	function () {
		if ( function_exists( 'beoptin_audit_install_table' ) ) {
			beoptin_audit_install_table();
		}
		if ( function_exists( 'beoptin_audit_ensure_defaults' ) ) {
			beoptin_audit_ensure_defaults();
		}
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'beoptin_audit_cleanup_event' );
	}
);

add_action(
	'plugins_loaded',
	function () {
		load_plugin_textdomain( 'be-optin', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}
);
