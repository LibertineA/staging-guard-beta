<?php
/**
 * REST API Route for Reading and Clearing the Evidence Log.
 *
 * @package StagingGuard\Api
 */

// phpcs:disable WordPress.Files.FileName

namespace StagingGuard\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Log_Route
 *
 * Exposes the intercepted email and firewall evidence log to the React Admin UI.
 */
class Log_Route {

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
		$upload_dir     = wp_upload_dir( null, false );
		$this->log_file = $upload_dir['basedir'] . '/staging-guard/evidence-log.json';

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers GET and POST REST API endpoints for the Evidence Log.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			'staging-guard/v1',
			'/logs',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_logs' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);

		register_rest_route(
			'staging-guard/v1',
			'/logs/clear',
			array(
				'methods'             => \WP_REST_Server::CREATABLE, // POST.
				'callback'            => array( $this, 'clear_logs' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);
	}

	/**
	 * Restricts access strictly to administrators.
	 *
	 * @return bool
	 */
	public function check_permission() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Returns default empty log structure.
	 *
	 * @return array
	 */
	private function get_default_structure() {
		return array(
			'stats'   => array(
				'total_emails_blocked'      => 0,
				'total_api_requests_mocked' => 0,
				'last_event_at'             => '',
			),
			'entries' => array(),
		);
	}

	/**
	 * Reads and returns the current evidence log statistics and entries.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_logs() {
		$default = $this->get_default_structure();

		if ( ! file_exists( $this->log_file ) ) {
			return rest_ensure_response( $default );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$raw_json = file_get_contents( $this->log_file );
		$decoded  = json_decode( (string) $raw_json, true );

		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
			return rest_ensure_response( $default );
		}

		$response = array(
			'stats'   => isset( $decoded['stats'] ) && is_array( $decoded['stats'] )
				? wp_parse_args( $decoded['stats'], $default['stats'] )
				: $default['stats'],
			'entries' => isset( $decoded['entries'] ) && is_array( $decoded['entries'] )
				? $decoded['entries']
				: array(),
		);

		return rest_ensure_response( $response );
	}

	/**
	 * Clears the evidence log entries and resets counters.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function clear_logs() {
		$empty_log  = $this->get_default_structure();
		$upload_dir = wp_upload_dir( null, false );
		$sg_dir     = $upload_dir['basedir'] . '/staging-guard';

		if ( ! file_exists( $sg_dir ) ) {
			wp_mkdir_p( $sg_dir );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$result = file_put_contents( $this->log_file, wp_json_encode( $empty_log ), LOCK_EX );

		if ( false === $result ) {
			return new \WP_Error(
				'log_clear_failed',
				'Failed to clear evidence log. Please check directory permissions.',
				array( 'status' => 500 )
			);
		}

		return rest_ensure_response(
			array(
				'success' => true,
				'message' => 'Evidence log cleared successfully.',
				'data'    => $empty_log,
			)
		);
	}
}
