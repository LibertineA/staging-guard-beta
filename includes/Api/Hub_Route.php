<?php
/**
 * REST API Route for the Agency Hub Connector, Heartbeat Telemetry, and Remote Status API.
 *
 * @package StagingGuard\Api
 */

// phpcs:disable WordPress.Files.FileName

namespace StagingGuard\Api;

use StagingGuard\Core\Edition;
use StagingGuard\Core\Environment;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Hub_Route
 *
 * Handles outbound HMAC-SHA256 signed Heartbeat dispatches and inbound authenticated Hub status pulls.
 */
class Hub_Route {

	/**
	 * Absolute path to the JSON configuration file.
	 *
	 * @var string
	 */
	private $config_file;

	/**
	 * Absolute path to the evidence-log.json file.
	 *
	 * @var string
	 */
	private $log_file;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$upload_dir        = wp_upload_dir( null, false );
		$this->config_file = $upload_dir['basedir'] . '/staging-guard/config.json';
		$this->log_file    = $upload_dir['basedir'] . '/staging-guard/evidence-log.json';

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the REST API endpoints for the Agency Hub connector.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			'staging-guard/v1',
			'/hub/ping',
			array(
				'methods'             => \WP_REST_Server::CREATABLE, // POST.
				'callback'            => array( $this, 'send_test_heartbeat' ),
				'permission_callback' => array( $this, 'check_admin_permission' ),
			)
		);

		register_rest_route(
			'staging-guard/v1',
			'/hub/status',
			array(
				'methods'             => \WP_REST_Server::READABLE, // GET.
				'callback'            => array( $this, 'get_remote_hub_status' ),
				'permission_callback' => array( $this, 'check_hub_secret_permission' ),
			)
		);
	}

	/**
	 * Restricts interactive Hub testing to administrators.
	 *
	 * @return bool
	 */
	public function check_admin_permission() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Authenticates external Agency Hub status pulls using timing-safe secret comparison.
	 *
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return bool|\WP_Error
	 */
	public function check_hub_secret_permission( \WP_REST_Request $request ) {
		$config = $this->load_json_file( $this->config_file );

		if ( empty( $config['hub_enabled'] ) ) {
			return new \WP_Error(
				'hub_disabled',
				'Agency Hub connector is not enabled on this site.',
				array( 'status' => 403 )
			);
		}

		$configured_secret = isset( $config['hub_secret_key'] ) ? trim( (string) $config['hub_secret_key'] ) : '';
		if ( strlen( $configured_secret ) < 16 ) {
			return new \WP_Error(
				'hub_unconfigured',
				'Agency Hub secret key is not configured.',
				array( 'status' => 403 )
			);
		}

		$provided_secret = (string) $request->get_header( 'X-SG-Hub-Secret' );
		if ( '' === $provided_secret || ! hash_equals( $configured_secret, $provided_secret ) ) {
			return new \WP_Error(
				'invalid_hub_secret',
				'Invalid X-SG-Hub-Secret authentication header.',
				array( 'status' => 401 )
			);
		}

		return true;
	}

	/**
	 * Helper to read and decode a JSON file from disk.
	 *
	 * @param string $path Absolute file path.
	 * @return array
	 */
	private function load_json_file( $path ) {
		if ( ! file_exists( $path ) ) {
			return array();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$raw_json = file_get_contents( $path );
		$decoded  = json_decode( (string) $raw_json, true );

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Builds the standardized Heartbeat telemetry payload for the Agency Hub.
	 *
	 * @param array $config Current configuration array.
	 * @return array
	 */
	private function build_heartbeat_payload( array $config ) {
		global $wp_version;

		$log_data  = $this->load_json_file( $this->log_file );
		$log_stats = isset( $log_data['stats'] ) && is_array( $log_data['stats'] )
			? $log_data['stats']
			: array(
				'total_emails_blocked'      => 0,
				'total_api_requests_mocked' => 0,
				'last_event_at'             => '',
			);

		$env_state = Environment::evaluate( $config );

		return array(
			'site_url'       => home_url(),
			'site_name'      => get_bloginfo( 'name' ),
			'timestamp'      => gmdate( 'Y-m-d H:i:s' ) . ' UTC',
			'environment'    => array(
				'wp_env_type'          => $env_state['wp_env_type'],
				'effective_is_staging' => $env_state['effective_is_staging'],
				'protection_reason'    => $env_state['protection_reason'],
				'clone_detected'       => $env_state['clone_detected'],
				'production_url'       => $env_state['production_url'],
			),
			'evidence_stats' => array(
				'total_emails_blocked'      => isset( $log_stats['total_emails_blocked'] ) ? (int) $log_stats['total_emails_blocked'] : 0,
				'total_api_requests_mocked' => isset( $log_stats['total_api_requests_mocked'] ) ? (int) $log_stats['total_api_requests_mocked'] : 0,
				'last_event_at'             => isset( $log_stats['last_event_at'] ) ? (string) $log_stats['last_event_at'] : '',
			),
			'versions'       => array(
				'plugin_version' => '1.0.0',
				'edition_tier'   => Edition::get_tier(),
				'wp_version'     => isset( $wp_version ) ? (string) $wp_version : '',
				'php_version'    => PHP_VERSION,
			),
		);
	}

	/**
	 * Dispatches a signed Heartbeat payload to the configured Hub URL or returns a local preview.
	 *
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function send_test_heartbeat( \WP_REST_Request $request ) {
		if ( ! Edition::is_pro() ) {
			return new \WP_Error(
				'agency_edition_required',
				'The Agency Hub Connector requires WP Staging Guard Pro or Agency Edition.',
				array( 'status' => 403 )
			);
		}

		$params = $request->get_json_params();
		$config = $this->load_json_file( $this->config_file );

		$endpoint_url = isset( $params['hub_endpoint_url'] )
			? esc_url_raw( trim( (string) $params['hub_endpoint_url'] ) )
			: ( isset( $config['hub_endpoint_url'] ) ? (string) $config['hub_endpoint_url'] : '' );

		$secret_key = isset( $params['hub_secret_key'] )
			? trim( (string) $params['hub_secret_key'] )
			: ( isset( $config['hub_secret_key'] ) ? (string) $config['hub_secret_key'] : '' );

		$payload      = $this->build_heartbeat_payload( $config );
		$json_body    = wp_json_encode( $payload );
		$signing_key  = '' !== $secret_key ? $secret_key : 'unsigned-preview-key';
		$signature    = 'sha256=' . hash_hmac( 'sha256', (string) $json_body, $signing_key );
		$dispatched   = false;
		$remote_code  = null;
		$status_label = 'Local Telemetry Preview Generated (No remote Hub Endpoint URL set)';

		if ( '' !== $endpoint_url ) {
			$response = wp_remote_post(
				$endpoint_url,
				array(
					'timeout' => 10,
					'headers' => array(
						'Content-Type'       => 'application/json',
						'X-SG-Hub-Signature' => $signature,
					),
					'body'    => $json_body,
				)
			);

			if ( is_wp_error( $response ) ) {
				$status_label = 'Remote Dispatch Error: ' . $response->get_error_message();
			} else {
				$dispatched   = true;
				$remote_code  = (int) wp_remote_retrieve_response_code( $response );
				$status_label = sprintf( 'Heartbeat Dispatched to Hub (HTTP %d)', $remote_code );
			}
		}

		return rest_ensure_response(
			array(
				'success'      => true,
				'dispatched'   => $dispatched,
				'http_code'    => $remote_code,
				'status_label' => $status_label,
				'signature'    => $signature,
				'payload'      => $payload,
			)
		);
	}

	/**
	 * Returns the live site telemetry to an authenticated remote Agency Hub request.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_remote_hub_status() {
		$config  = $this->load_json_file( $this->config_file );
		$payload = $this->build_heartbeat_payload( $config );

		return rest_ensure_response( $payload );
	}
}
