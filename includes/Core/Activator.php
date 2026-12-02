<?php
/**
 * Plugin Activator and Environment Bootstrapper.
 *
 * @package StagingGuard\Core
 */

// phpcs:disable WordPress.Files.FileName

namespace StagingGuard\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Activator
 *
 * Creates the protected configuration directory and deploys the MU-Plugin drop-in on activation.
 */
class Activator {

	/**
	 * Runs activation routines.
	 *
	 * @return void
	 */
	public static function activate() {
		self::setup_secure_config_directory();
		Rule_Registry::sync_rules_file();
		self::deploy_mu_plugin();
	}

	/**
	 * Runs deactivation routines by removing the early-execution MU-Plugin drop-in.
	 *
	 * @return void
	 */
	public static function deactivate() {
		self::remove_mu_plugin();
	}

	/**
	 * Removes the deployed Must-Use plugin drop-in from WPMU_PLUGIN_DIR.
	 *
	 * @return void
	 */
	public static function remove_mu_plugin() {
		$target_file = WPMU_PLUGIN_DIR . '/staging-guard-dropin.php';
		if ( file_exists( $target_file ) ) {
			wp_delete_file( $target_file );
		}
	}

	/**
	 * Initializes the protected configuration directory and default JSON file.
	 *
	 * @return void
	 */
	public static function setup_secure_config_directory() {
		$upload_dir = wp_upload_dir();
		$sg_dir     = $upload_dir['basedir'] . '/staging-guard';

		// 1. Create directory if it does not exist.
		if ( ! file_exists( $sg_dir ) ) {
			wp_mkdir_p( $sg_dir );
		}

		// 2. Create security .htaccess to prevent direct HTTP access on Apache servers.
		$htaccess_file = $sg_dir . '/.htaccess';
		if ( ! file_exists( $htaccess_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $htaccess_file, "Deny from all\n" );
		}

		// 3. Create silent index.php to prevent directory listing on Nginx/IIS servers.
		$index_file = $sg_dir . '/index.php';
		if ( ! file_exists( $index_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $index_file, "<?php\n// Silence is golden.\n" );
		}

		// 4. Create default JSON configuration (Edge Case protection).
		$config_file = $sg_dir . '/config.json';
		if ( ! file_exists( $config_file ) ) {
			$default_config = array(
				'is_staging'               => true,
				'environment_mode'         => 'auto',
				'production_url'           => '',
				'last_known_url'           => home_url(),
				'kill_switch_enabled'      => true,
				'seo_shield'               => true,
				'email_mode'               => 'log_and_discard', // Options: none, discard, redirect, log_and_discard.
				'test_email'               => '',
				'payment_sandbox'          => true,
				'firewall'                 => true,
				'firewall_mode'            => 'catalog',
				'block_wc_webhooks'        => true,
				'blocked_domains'          => array(),
				'allowed_domains'          => array(),
				'disabled_rule_ids'        => array(),
				'hub_enabled'              => false,
				'hub_endpoint_url'         => '',
				'hub_secret_key'           => '',
				'whitelabel_enabled'       => false,
				'whitelabel_name'          => '',
				'whitelabel_support_url'   => '',
				'whitelabel_logo_url'      => '',
				'whitelabel_primary_color' => '#2271b1',
				'whitelabel_header_bg'     => '#ffffff',
				'admin_bar_badge'          => true,
				'frontend_badge'           => false,
				'cron_guard'               => true,
			);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $config_file, wp_json_encode( $default_config ) );
		}
	}

	/**
	 * Deploys the early-execution Must-Use plugin drop-in into WPMU_PLUGIN_DIR.
	 *
	 * @return void
	 */
	public static function deploy_mu_plugin() {
		$mu_dir = WPMU_PLUGIN_DIR;
		if ( ! is_dir( $mu_dir ) ) {
			wp_mkdir_p( $mu_dir );
		}

		$source_file = plugin_dir_path( dirname( __DIR__ ) ) . 'mu-plugins-dropin/sg-dropin.php';
		$target_file = $mu_dir . '/staging-guard-dropin.php';

		// Copy only if filesystem permissions allow writing.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
		if ( file_exists( $source_file ) && is_writable( $mu_dir ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$content = file_get_contents( $source_file );
			if ( false !== $content ) {
				// Restore the standard MU-Plugin header upon deployment to WPMU_PLUGIN_DIR.
				$content = str_replace( ' * Drop-in Name: Staging Guard Drop-in', ' * Plugin Name: Staging Guard Drop-in', $content );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				file_put_contents( $target_file, $content );
			}
		} else {
			// Store transient flag to notify the administrator in the UI.
			set_transient( 'sg_mu_plugin_copy_failed', true, 60 );
		}
	}
}
