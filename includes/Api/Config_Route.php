<?php
/**
 * REST API Route for Reading and Updating Staging Guard Configuration.
 *
 * @package StagingGuard\Api
 */

// phpcs:disable WordPress.Files.FileName

namespace StagingGuard\Api;

use StagingGuard\Core\Activator;
use StagingGuard\Core\Edition;
use StagingGuard\Core\Environment;
use StagingGuard\Core\Rule_Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Config_Route
 *
 * Manages the JSON configuration with self-healing directory, file protection, and environment status.
 */
class Config_Route {

	/**
	 * Absolute path to the JSON configuration file.
	 *
	 * @var string
	 */
	private $config_file;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$upload_dir        = wp_upload_dir( null, false );
		$this->config_file = $upload_dir['basedir'] . '/staging-guard/config.json';

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers GET and POST REST API endpoints for configuration management.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			'staging-guard/v1',
			'/config',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_config' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE, // POST.
					'callback'            => array( $this, 'update_config' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
			)
		);

		register_rest_route(
			'staging-guard/v1',
			'/config/export',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'export_config' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);

		register_rest_route(
			'staging-guard/v1',
			'/config/import',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'import_config' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);
	}

	/**
	 * Edge Case 1: Restricts configuration endpoints to administrators only.
	 *
	 * @return bool
	 */
	public function check_permission() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Reads raw saved configuration from config.json.
	 *
	 * @return array
	 */
	public function read_saved_config() {
		if ( file_exists( $this->config_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$json    = file_get_contents( $this->config_file );
			$decoded = json_decode( (string) $json, true );
			if ( is_array( $decoded ) ) {
				return $decoded;
			}
		}

		return array();
	}

	/**
	 * Reads and returns the current JSON configuration along with evaluated environment status and declarative rules.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_config() {
		$data = $this->read_saved_config();

		$disabled_rule_ids = isset( $data['disabled_rule_ids'] ) && is_array( $data['disabled_rule_ids'] )
			? $data['disabled_rule_ids']
			: array();

		// Ensure rules.json exists on disk and matches the current schema version.
		$upload_dir = wp_upload_dir( null, false );
		$rules_file = $upload_dir['basedir'] . '/staging-guard/rules.json';
		$needs_sync = ! file_exists( $rules_file );

		if ( ! $needs_sync ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$raw_rules     = file_get_contents( $rules_file );
			$decoded_rules = json_decode( (string) $raw_rules, true );
			if ( ! isset( $decoded_rules['schema_version'] ) || Rule_Registry::SCHEMA_VERSION !== $decoded_rules['schema_version'] ) {
				$needs_sync = true;
			}
		}

		if ( $needs_sync ) {
			Rule_Registry::sync_rules_file( $disabled_rule_ids );
		}

		$data['environment_status'] = Environment::evaluate( $data );
		$data['declarative_rules']  = Rule_Registry::get_evaluated_rules( $disabled_rule_ids );
		$data['edition_info']       = Edition::get_info();

		return rest_ensure_response( $data );
	}

	/**
	 * Validates, sanitizes, and saves configuration to disk, syncing rules.json and MU-plugin drop-in.
	 *
	 * @param array $new_data Raw configuration input array.
	 * @return array|\WP_Error Sanitized config array on success, or WP_Error on failure.
	 */
	public function sanitize_and_save_config( array $new_data ) {
		$is_pro = Edition::is_pro();

		// Sanitize and whitelist configuration fields.
		$allowed_email_modes = array( 'none', 'discard', 'log_and_discard', 'redirect' );
		$raw_email_mode      = isset( $new_data['email_mode'] ) ? sanitize_text_field( (string) $new_data['email_mode'] ) : 'log_and_discard';
		$email_mode          = in_array( $raw_email_mode, $allowed_email_modes, true ) ? $raw_email_mode : 'log_and_discard';

		$allowed_env_modes = array( 'auto', 'staging', 'production' );
		$raw_env_mode      = isset( $new_data['environment_mode'] ) ? sanitize_text_field( (string) $new_data['environment_mode'] ) : 'auto';
		$environment_mode  = in_array( $raw_env_mode, $allowed_env_modes, true ) ? $raw_env_mode : 'auto';

		$production_url = isset( $new_data['production_url'] )
			? esc_url_raw( trim( (string) $new_data['production_url'] ) )
			: '';

		$allowed_fw_modes = array( 'catalog', 'strict' );
		$raw_fw_mode      = isset( $new_data['firewall_mode'] ) ? sanitize_text_field( (string) $new_data['firewall_mode'] ) : 'catalog';
		$firewall_mode    = in_array( $raw_fw_mode, $allowed_fw_modes, true ) ? $raw_fw_mode : 'catalog';

		$blocked_domains = array();
		if ( isset( $new_data['blocked_domains'] ) && is_array( $new_data['blocked_domains'] ) ) {
			foreach ( $new_data['blocked_domains'] as $domain ) {
				$clean_domain = strtolower( sanitize_text_field( (string) $domain ) );
				if ( '' !== $clean_domain ) {
					$blocked_domains[] = $clean_domain;
				}
			}
		}

		$allowed_domains = array();
		if ( isset( $new_data['allowed_domains'] ) && is_array( $new_data['allowed_domains'] ) ) {
			foreach ( $new_data['allowed_domains'] as $domain ) {
				$clean_domain = strtolower( sanitize_text_field( (string) $domain ) );
				if ( '' !== $clean_domain ) {
					$allowed_domains[] = $clean_domain;
				}
			}
		}

		$disabled_rule_ids = array();
		if ( isset( $new_data['disabled_rule_ids'] ) && is_array( $new_data['disabled_rule_ids'] ) ) {
			foreach ( $new_data['disabled_rule_ids'] as $rule_id ) {
				$clean_id = sanitize_key( (string) $rule_id );
				if ( '' !== $clean_id ) {
					$disabled_rule_ids[] = $clean_id;
				}
			}
		}
		$disabled_rule_ids = array_values( array_unique( $disabled_rule_ids ) );

		$payment_sandbox   = $is_pro && ( ! isset( $new_data['payment_sandbox'] ) || ! empty( $new_data['payment_sandbox'] ) );
		$block_wc_webhooks = $is_pro && ( ! isset( $new_data['block_wc_webhooks'] ) || ! empty( $new_data['block_wc_webhooks'] ) );

		$raw_primary_color = isset( $new_data['whitelabel_primary_color'] ) ? sanitize_hex_color( trim( (string) $new_data['whitelabel_primary_color'] ) ) : '';
		$raw_header_bg     = isset( $new_data['whitelabel_header_bg'] ) ? sanitize_hex_color( trim( (string) $new_data['whitelabel_header_bg'] ) ) : '';

		$sanitized_config = array(
			'is_staging'               => ! empty( $new_data['is_staging'] ),
			'environment_mode'         => $environment_mode,
			'production_url'           => $production_url,
			'last_known_url'           => home_url(),
			'kill_switch_enabled'      => isset( $new_data['kill_switch_enabled'] ) ? (bool) $new_data['kill_switch_enabled'] : true,
			'seo_shield'               => ! empty( $new_data['seo_shield'] ),
			'email_mode'               => $email_mode,
			'test_email'               => isset( $new_data['test_email'] ) ? sanitize_email( (string) $new_data['test_email'] ) : '',
			'payment_sandbox'          => $payment_sandbox,
			'firewall'                 => ! empty( $new_data['firewall'] ),
			'firewall_mode'            => $firewall_mode,
			'block_wc_webhooks'        => $block_wc_webhooks,
			'blocked_domains'          => array_values( array_unique( $blocked_domains ) ),
			'allowed_domains'          => array_values( array_unique( $allowed_domains ) ),
			'disabled_rule_ids'        => $disabled_rule_ids,
			'admin_bar_badge'          => isset( $new_data['admin_bar_badge'] ) ? (bool) $new_data['admin_bar_badge'] : true,
			'frontend_badge'           => ! empty( $new_data['frontend_badge'] ),
			'cron_guard'               => isset( $new_data['cron_guard'] ) ? (bool) $new_data['cron_guard'] : true,
			'hub_enabled'              => $is_pro && ! empty( $new_data['hub_enabled'] ),
			'hub_endpoint_url'         => isset( $new_data['hub_endpoint_url'] ) ? esc_url_raw( trim( (string) $new_data['hub_endpoint_url'] ) ) : '',
			'hub_secret_key'           => isset( $new_data['hub_secret_key'] ) ? sanitize_text_field( trim( (string) $new_data['hub_secret_key'] ) ) : '',
			'whitelabel_enabled'       => $is_pro && ! empty( $new_data['whitelabel_enabled'] ),
			'whitelabel_name'          => isset( $new_data['whitelabel_name'] ) ? sanitize_text_field( trim( (string) $new_data['whitelabel_name'] ) ) : '',
			'whitelabel_support_url'   => isset( $new_data['whitelabel_support_url'] ) ? esc_url_raw( trim( (string) $new_data['whitelabel_support_url'] ) ) : '',
			'whitelabel_logo_url'      => isset( $new_data['whitelabel_logo_url'] ) ? esc_url_raw( trim( (string) $new_data['whitelabel_logo_url'] ) ) : '',
			'whitelabel_primary_color' => $raw_primary_color ? $raw_primary_color : '#2271b1',
			'whitelabel_header_bg'     => $raw_header_bg ? $raw_header_bg : '#ffffff',
			'edition_tier'             => Edition::get_tier(),
		);

		// Self-healing mechanism: recreate directory, security files, and MU-plugin drop-in.
		$upload_dir = wp_upload_dir( null, false );
		$sg_dir     = $upload_dir['basedir'] . '/staging-guard';

		if ( ! file_exists( $sg_dir ) ) {
			wp_mkdir_p( $sg_dir );
		}

		if ( ! file_exists( $sg_dir . '/.htaccess' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $sg_dir . '/.htaccess', "Deny from all\n" );
		}

		if ( ! file_exists( $sg_dir . '/index.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $sg_dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}

		// Save configuration to JSON file.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$result = file_put_contents( $this->config_file, wp_json_encode( $sanitized_config ) );

		// Edge Case 3: Handle read-only filesystem errors gracefully.
		if ( false === $result ) {
			return new \WP_Error(
				'write_error',
				'Failed to save configuration. Please check directory permissions.',
				array( 'status' => 500 )
			);
		}

		// Synchronize declarative rules.json and MU-plugin drop-in.
		Rule_Registry::sync_rules_file( $disabled_rule_ids );
		Activator::deploy_mu_plugin();

		return $sanitized_config;
	}

	/**
	 * Validates, sanitizes, and saves the updated configuration to disk.
	 *
	 * @param \WP_REST_Request $request Incoming REST request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_config( \WP_REST_Request $request ) {
		$new_data = $request->get_json_params();

		if ( ! is_array( $new_data ) ) {
			return new \WP_Error(
				'invalid_data',
				'Invalid payload provided.',
				array( 'status' => 400 )
			);
		}

		$saved = $this->sanitize_and_save_config( $new_data );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return rest_ensure_response(
			array(
				'success'            => true,
				'message'            => 'Configuration saved successfully.',
				'environment_status' => Environment::evaluate( $saved ),
				'declarative_rules'  => Rule_Registry::get_evaluated_rules( $saved['disabled_rule_ids'] ),
				'edition_info'       => Edition::get_info(),
			)
		);
	}

	/**
	 * Builds a portable agency configuration blueprint (stripping site-specific URLs and Hub secret).
	 *
	 * @return array
	 */
	public function build_export_blueprint() {
		$config = $this->read_saved_config();
		unset( $config['last_known_url'], $config['production_url'], $config['hub_secret_key'], $config['edition_tier'] );

		return array(
			'schema_version' => '1.0.0',
			'plugin'         => 'staging-guard',
			'exported_at'    => gmdate( 'c' ),
			'config'         => $config,
		);
	}

	/**
	 * Returns a portable JSON configuration blueprint for Agency export.
	 *
	 * @return \WP_REST_Response
	 */
	public function export_config() {
		return rest_ensure_response( $this->build_export_blueprint() );
	}

	/**
	 * Imports a portable JSON configuration blueprint, preserving site-specific identity and Hub secret if omitted.
	 *
	 * @param \WP_REST_Request $request Incoming REST request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function import_config( \WP_REST_Request $request ) {
		$payload = $request->get_json_params();
		if ( ! is_array( $payload ) ) {
			return new \WP_Error(
				'invalid_blueprint',
				'Invalid JSON blueprint payload provided.',
				array( 'status' => 400 )
			);
		}

		$incoming_config = isset( $payload['config'] ) && is_array( $payload['config'] )
			? $payload['config']
			: $payload;

		$current = $this->read_saved_config();
		$merged  = array_merge( $current, $incoming_config );

		// Preserve local site identity & secrets unless explicitly provided in import.
		foreach ( array( 'production_url', 'hub_secret_key' ) as $preserved_key ) {
			if ( ! array_key_exists( $preserved_key, $incoming_config ) && isset( $current[ $preserved_key ] ) ) {
				$merged[ $preserved_key ] = $current[ $preserved_key ];
			}
		}

		$saved = $this->sanitize_and_save_config( $merged );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return rest_ensure_response(
			array(
				'success'            => true,
				'message'            => 'Configuration blueprint imported and activated.',
				'config'             => $saved,
				'environment_status' => Environment::evaluate( $saved ),
				'declarative_rules'  => Rule_Registry::get_evaluated_rules( $saved['disabled_rule_ids'] ),
				'edition_info'       => Edition::get_info(),
			)
		);
	}
}
