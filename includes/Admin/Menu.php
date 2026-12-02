<?php
/**
 * Admin Menu and React SPA Script Enqueuing (with Agency White-Label Support).
 *
 * @package StagingGuard\Admin
 */

// phpcs:disable WordPress.Files.FileName

namespace StagingGuard\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Menu
 *
 * Handles registering the top-level WP Admin menu, white-labeling, and loading the React application.
 */
class Menu {

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_plugin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ) );
		add_action( 'admin_notices', array( $this, 'maybe_render_mu_deploy_notice' ) );
		add_filter( 'all_plugins', array( $this, 'filter_plugins_list' ) );
	}

	/**
	 * Displays an admin warning if WPMU_PLUGIN_DIR was not writable during activation.
	 *
	 * @return void
	 */
	public function maybe_render_mu_deploy_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! get_transient( 'sg_mu_plugin_copy_failed' ) ) {
			return;
		}

		delete_transient( 'sg_mu_plugin_copy_failed' );
		echo '<div class="notice notice-warning is-dismissible"><p><strong>Staging Guard:</strong> Could not automatically write to <code>wp-content/mu-plugins/</code>. Please check directory permissions or manually copy <code>mu-plugins-dropin/sg-dropin.php</code> to <code>wp-content/mu-plugins/staging-guard-dropin.php</code> and update its header to <code>Plugin Name: Staging Guard Drop-in</code>.</p></div>';
	}

	/**
	 * Reads the saved configuration array from config.json if available.
	 *
	 * @return array
	 */
	private function get_saved_config() {
		$upload_dir  = wp_upload_dir( null, false );
		$config_file = $upload_dir['basedir'] . '/staging-guard/config.json';

		if ( file_exists( $config_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$raw_json = file_get_contents( $config_file );
			$config   = json_decode( (string) $raw_json, true );
			if ( is_array( $config ) ) {
				return $config;
			}
		}

		return array();
	}

	/**
	 * Resolves the menu title, honoring Agency White-Label settings if enabled.
	 *
	 * @return string
	 */
	private function get_brand_menu_title() {
		$config = $this->get_saved_config();

		if (
			! empty( $config['whitelabel_enabled'] ) &&
			! empty( $config['whitelabel_name'] )
		) {
			return sanitize_text_field( (string) $config['whitelabel_name'] );
		}

		return 'Staging Guard';
	}

	/**
	 * White-labels the plugin entry on the WordPress Plugins screen when enabled.
	 *
	 * @param array $plugins Registered plugins array.
	 * @return array
	 */
	public function filter_plugins_list( $plugins ) {
		$config = $this->get_saved_config();

		if ( empty( $config['whitelabel_enabled'] ) || empty( $config['whitelabel_name'] ) ) {
			return $plugins;
		}

		$plugin_basename = plugin_basename( dirname( __DIR__, 2 ) . '/staging-guard.php' );
		if ( isset( $plugins[ $plugin_basename ] ) && is_array( $plugins[ $plugin_basename ] ) ) {
			$brand_name = sanitize_text_field( (string) $config['whitelabel_name'] );

			$plugins[ $plugin_basename ]['Name']        = $brand_name;
			$plugins[ $plugin_basename ]['Title']       = $brand_name;
			$plugins[ $plugin_basename ]['Author']      = $brand_name;
			$plugins[ $plugin_basename ]['AuthorName']  = $brand_name;
			$plugins[ $plugin_basename ]['Description'] = 'Managed staging environment protection, firewall, and launch readiness suite.';

			if ( ! empty( $config['whitelabel_support_url'] ) ) {
				$support_url                              = esc_url( (string) $config['whitelabel_support_url'] );
				$plugins[ $plugin_basename ]['PluginURI'] = $support_url;
				$plugins[ $plugin_basename ]['AuthorURI'] = $support_url;
			}
		}

		return $plugins;
	}

	/**
	 * Registers the top-level Staging Guard admin page.
	 *
	 * @return void
	 */
	public function add_plugin_menu() {
		$brand_title = $this->get_brand_menu_title();

		add_menu_page(
			$brand_title,
			$brand_title,
			'manage_options',
			'staging-guard',
			array( $this, 'render_admin_page' ),
			'dashicons-shield',
			80
		);
	}

	/**
	 * Renders the mount container for the React SPA.
	 *
	 * @return void
	 */
	public function render_admin_page() {
		// The React app will mount into this div.
		echo '<div class="wrap"><div id="sg-react-app-root"></div></div>';
	}

	/**
	 * Enqueues the compiled React application, Media Library uploader, and localizes REST API credentials.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_admin_scripts( $hook ) {
		if ( 'toplevel_page_staging-guard' !== $hook ) {
			return;
		}

		$plugin_url = plugin_dir_url( dirname( __DIR__ ) );
		$plugin_dir = plugin_dir_path( dirname( __DIR__ ) );
		$js_file    = 'build/index.js';

		// Edge Case 2: Check if React build exists.
		if ( ! file_exists( $plugin_dir . $js_file ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p><strong>Staging Guard:</strong> React build not found. Please run <code>npm run build</code> in the plugin directory.</p></div>';
				}
			);
			return;
		}

		// Enqueue WordPress Media Library for White-Label logo selection.
		wp_enqueue_media();

		// Enqueue the React app.
		$asset_file   = $plugin_dir . 'build/index.asset.php';
		$dependencies = array();
		$version      = '1.0.0';

		if ( file_exists( $asset_file ) ) {
			$assets       = require $asset_file;
			$dependencies = $assets['dependencies'];
			$version      = $assets['version'];
		}

		wp_enqueue_script(
			'sg-admin-app',
			$plugin_url . $js_file,
			$dependencies,
			$version,
			true
		);

		// Pass API settings to React securely.
		wp_localize_script(
			'sg-admin-app',
			'sgApiSettings',
			array(
				'root'  => esc_url_raw( rest_url( 'staging-guard/v1/' ) ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
			)
		);
	}
}
