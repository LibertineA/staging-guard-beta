<?php
/**
 * Plugin Name: WP Staging Guard (Agency Edition)
 * Description: Agency level "Zero-Break" staging protection, self-learning firewall and pre-launch technical audit.
 * Version: 1.0.0-beta
 * Author: 21st Century Websites
 * Text Domain: staging-guard
 *
 * @package StagingGuard
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Direct access prohibited.
}

if ( ! defined( 'SG_EDITION' ) ) {
	define( 'SG_EDITION', 'agency' );
}

// Load Composer autoloader.
if ( file_exists( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
} else {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="error"><p><strong>Staging Guard:</strong> Please run <code>composer install</code> in the plugin directory!</p></div>';
		}
	);
	return;
}

// Register plugin activation and deactivation hooks.
register_activation_hook( __FILE__, array( 'StagingGuard\Core\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'StagingGuard\Core\Activator', 'deactivate' ) );

// Initialize plugin modules.
add_action(
	'plugins_loaded',
	function () {
		new StagingGuard\Admin\Menu();
		new StagingGuard\Api\Checklist_Route();
		new StagingGuard\Api\Config_Route();
		new StagingGuard\Api\Hub_Route();
		new StagingGuard\Api\Log_Route();
		new StagingGuard\Api\Sanitizer_Route();
		new StagingGuard\Api\Scanner_Route();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'staging-guard', 'StagingGuard\Cli\Command' );
		}
	}
);
