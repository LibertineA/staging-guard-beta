<?php
/**
 * WP-CLI Commands for WP Staging Guard.
 *
 * @package StagingGuard\Cli
 */

// phpcs:disable WordPress.Files.FileName

namespace StagingGuard\Cli;

use StagingGuard\Api\Checklist_Route;
use StagingGuard\Api\Config_Route;
use StagingGuard\Api\Log_Route;
use StagingGuard\Api\Sanitizer_Route;
use StagingGuard\Core\Edition;
use StagingGuard\Core\Environment;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manage Staging Guard environment protection, blueprints, logs, and go-live workflows.
 */
class Command {

	/**
	 * Displays the current Staging Guard environment, shields, and blocked telemetry status.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp staging-guard status
	 *     wp staging-guard status --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @return void
	 */
	public function status( $args, $assoc_args ) {
		$config_route = new Config_Route();
		$config       = $config_route->read_saved_config();
		$env          = Environment::evaluate( $config );
		$edition      = Edition::get_info();
		$log_route    = new Log_Route();
		$log_response = $log_route->get_logs();
		$log_data     = $log_response->get_data();
		$stats        = isset( $log_data['stats'] ) ? $log_data['stats'] : array();
		$format       = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';

		$summary = array(
			'edition'                   => isset( $edition['label'] ) ? $edition['label'] : 'AGENCY EDITION',
			'effective_is_staging'      => ! empty( $env['effective_is_staging'] ) ? 'active' : 'inactive',
			'environment_mode'          => isset( $config['environment_mode'] ) ? $config['environment_mode'] : 'auto',
			'wp_environment_type'       => isset( $env['wp_env_type'] ) ? $env['wp_env_type'] : 'production',
			'protection_reason'         => isset( $env['protection_reason'] ) ? $env['protection_reason'] : '',
			'email_mode'                => isset( $config['email_mode'] ) ? $config['email_mode'] : 'log_and_discard',
			'firewall'                  => ! empty( $config['firewall'] ) ? 'enabled' : 'disabled',
			'firewall_mode'             => isset( $config['firewall_mode'] ) ? $config['firewall_mode'] : 'catalog',
			'payment_sandbox'           => ! empty( $config['payment_sandbox'] ) ? 'enabled' : 'disabled',
			'cron_guard'                => ( ! isset( $config['cron_guard'] ) || ! empty( $config['cron_guard'] ) ) ? 'enabled' : 'disabled',
			'whitelabel_enabled'        => ! empty( $config['whitelabel_enabled'] ) ? 'enabled' : 'disabled',
			'total_emails_blocked'      => isset( $stats['total_emails_blocked'] ) ? (int) $stats['total_emails_blocked'] : 0,
			'total_api_requests_mocked' => isset( $stats['total_api_requests_mocked'] ) ? (int) $stats['total_api_requests_mocked'] : 0,
		);

		if ( 'json' === $format ) {
			\WP_CLI::line( wp_json_encode( $summary, JSON_PRETTY_PRINT ) );
			return;
		}

		$rows = array();
		foreach ( $summary as $key => $value ) {
			$rows[] = array(
				'setting' => $key,
				'value'   => (string) $value,
			);
		}

		\WP_CLI\Utils\format_items( 'table', $rows, array( 'setting', 'value' ) );
	}

	/**
	 * Forces staging protection on or switches back to production mode.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : Target shield state.
	 * ---
	 * options:
	 *   - enable
	 *   - disable
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp staging-guard shield enable
	 *     wp staging-guard shield disable
	 *
	 * @param array $args Positional arguments.
	 * @return void
	 */
	public function shield( $args ) {
		$action = isset( $args[0] ) ? strtolower( (string) $args[0] ) : '';
		if ( ! in_array( $action, array( 'enable', 'disable' ), true ) ) {
			\WP_CLI::error( 'Please specify either "enable" or "disable".' );
		}

		$config_route = new Config_Route();
		$current      = $config_route->read_saved_config();

		if ( 'enable' === $action ) {
			$current['is_staging']       = true;
			$current['environment_mode'] = 'staging';
		} else {
			$current['is_staging']       = false;
			$current['environment_mode'] = 'production';
		}

		$saved = $config_route->sanitize_and_save_config( $current );
		if ( is_wp_error( $saved ) ) {
			\WP_CLI::error( $saved->get_error_message() );
		}

		if ( 'enable' === $action ) {
			\WP_CLI::success( 'Staging Guard protection enabled (environment_mode = staging).' );
		} else {
			\WP_CLI::success( 'Staging Guard protection bypassed (environment_mode = production).' );
		}
	}

	/**
	 * Exports the portable agency configuration blueprint as JSON.
	 *
	 * ## OPTIONS
	 *
	 * [<file>]
	 * : Optional output file path. Prints to STDOUT when omitted.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staging-guard export
	 *     wp staging-guard export /tmp/agency-blueprint.json
	 *
	 * @param array $args Positional arguments.
	 * @return void
	 */
	public function export( $args ) {
		$config_route = new Config_Route();
		$blueprint    = $config_route->build_export_blueprint();
		$json         = wp_json_encode( $blueprint, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		if ( isset( $args[0] ) && '' !== trim( (string) $args[0] ) ) {
			$target_file = (string) $args[0];
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$written = file_put_contents( $target_file, $json . "\n" );
			if ( false === $written ) {
				\WP_CLI::error( 'Could not write blueprint file: ' . $target_file );
			}
			\WP_CLI::success( 'Blueprint exported to ' . $target_file );
			return;
		}

		\WP_CLI::line( (string) $json );
	}

	/**
	 * Imports an agency configuration blueprint JSON file.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to the exported blueprint JSON file.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staging-guard import /tmp/agency-blueprint.json
	 *
	 * @param array $args Positional arguments.
	 * @return void
	 */
	public function import( $args ) {
		$source_file = isset( $args[0] ) ? (string) $args[0] : '';
		if ( '' === $source_file || ! file_exists( $source_file ) ) {
			\WP_CLI::error( 'Blueprint file not found: ' . $source_file );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$raw_json = file_get_contents( $source_file );
		$decoded  = json_decode( (string) $raw_json, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
			\WP_CLI::error( 'Invalid JSON inside blueprint file.' );
		}

		$incoming = isset( $decoded['config'] ) && is_array( $decoded['config'] )
			? $decoded['config']
			: $decoded;

		$config_route = new Config_Route();
		$current      = $config_route->read_saved_config();
		$merged       = array_merge( $current, $incoming );

		foreach ( array( 'production_url', 'hub_secret_key' ) as $preserved_key ) {
			if ( ! array_key_exists( $preserved_key, $incoming ) && isset( $current[ $preserved_key ] ) ) {
				$merged[ $preserved_key ] = $current[ $preserved_key ];
			}
		}

		$saved = $config_route->sanitize_and_save_config( $merged );
		if ( is_wp_error( $saved ) ) {
			\WP_CLI::error( $saved->get_error_message() );
		}

		\WP_CLI::success( 'Configuration blueprint imported and MU-plugin synchronized.' );
	}

	/**
	 * Displays or clears the Staging Guard Evidence Log.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<number>]
	 * : Maximum number of recent entries to show.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--clear]
	 * : Clear all evidence log entries and reset counters.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp staging-guard logs --limit=10
	 *     wp staging-guard logs --clear
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @return void
	 */
	public function logs( $args, $assoc_args ) {
		$log_route = new Log_Route();

		if ( ! empty( $assoc_args['clear'] ) ) {
			$cleared = $log_route->clear_logs();
			if ( is_wp_error( $cleared ) ) {
				\WP_CLI::error( $cleared->get_error_message() );
			}
			\WP_CLI::success( 'Evidence log cleared.' );
			return;
		}

		$limit    = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 20;
		$format   = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		$response = $log_route->get_logs();
		$data     = $response->get_data();
		$entries  = isset( $data['entries'] ) && is_array( $data['entries'] )
			? array_slice( $data['entries'], 0, $limit )
			: array();

		if ( 'json' === $format ) {
			\WP_CLI::line( wp_json_encode( $entries, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( empty( $entries ) ) {
			\WP_CLI::line( 'No evidence log entries recorded.' );
			return;
		}

		$rows = array();
		foreach ( $entries as $entry ) {
			$rows[] = array(
				'timestamp' => isset( $entry['timestamp'] ) ? $entry['timestamp'] : '',
				'type'      => isset( $entry['type'] ) ? $entry['type'] : '',
				'action'    => isset( $entry['action'] ) ? $entry['action'] : '',
				'source'    => isset( $entry['source'] ) ? $entry['source'] : '',
				'target'    => isset( $entry['target'] ) ? $entry['target'] : '',
				'details'   => isset( $entry['details'] ) ? $entry['details'] : '',
			);
		}

		\WP_CLI\Utils\format_items( 'table', $rows, array( 'timestamp', 'type', 'action', 'source', 'target', 'details' ) );
	}

	/**
	 * Evaluates the Pre-Launch Checklist from the command line.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp staging-guard checklist
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @return void
	 */
	public function checklist( $args, $assoc_args ) {
		$checklist_route = new Checklist_Route();
		$response        = $checklist_route->get_checklist();
		$data            = $response->get_data();
		$format          = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';

		if ( 'json' === $format ) {
			\WP_CLI::line( wp_json_encode( $data, JSON_PRETTY_PRINT ) );
			return;
		}

		$items = isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array();
		$rows  = array();
		foreach ( $items as $item ) {
			$rows[] = array(
				'id'            => isset( $item['id'] ) ? $item['id'] : '',
				'status'        => isset( $item['status'] ) ? strtoupper( (string) $item['status'] ) : '',
				'title'         => isset( $item['title'] ) ? $item['title'] : '',
				'current_value' => isset( $item['current_value'] ) ? $item['current_value'] : '',
			);
		}

		\WP_CLI\Utils\format_items( 'table', $rows, array( 'status', 'title', 'current_value' ) );
	}

	/**
	 * Runs the GDPR Database Privacy Sanitizer across all batches.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Simulate anonymization without writing database changes.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt for live anonymization.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staging-guard sanitize --dry-run
	 *     wp staging-guard sanitize --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @return void
	 */
	public function sanitize( $args, $assoc_args ) {
		$dry_run = ! empty( $assoc_args['dry-run'] );

		if ( ! $dry_run && empty( $assoc_args['yes'] ) ) {
			\WP_CLI::confirm( 'Are you sure you want to irreversibly anonymize customer PII in this staging database?' );
		}

		$sanitizer_route = new Sanitizer_Route();
		$step_index      = 0;
		$last_id         = 0;
		$total_processed = 0;

		do {
			$request = new \WP_REST_Request( 'POST', '/staging-guard/v1/sanitizer' );
			$request->set_body_params(
				array(
					'dry_run'           => $dry_run,
					'step_index'        => $step_index,
					'last_id'           => $last_id,
					'batch_size'        => 200,
					'sanitize_users'    => true,
					'sanitize_orders'   => true,
					'sanitize_comments' => true,
				)
			);

			$response = $sanitizer_route->process_batch( $request );
			if ( is_wp_error( $response ) ) {
				\WP_CLI::error( $response->get_error_message() );
			}

			$data             = $response->get_data();
			$batch_count      = isset( $data['processed_in_batch'] ) ? (int) $data['processed_in_batch'] : 0;
			$total_processed += $batch_count;
			$completed        = ! empty( $data['completed'] );
			$step_index       = isset( $data['next_step_index'] ) ? (int) $data['next_step_index'] : $step_index + 1;
			$last_id          = isset( $data['next_last_id'] ) ? (int) $data['next_last_id'] : 0;
		} while ( ! $completed );

		\WP_CLI::success(
			sprintf(
				'%s complete. Total records %s: %d',
				$dry_run ? 'GDPR Dry-Run' : 'GDPR Sanitization',
				$dry_run ? 'scanned' : 'anonymized',
				$total_processed
			)
		);
	}

	/**
	 * Executes the one-click Go-Live transition (disables staging shields and restores indexing).
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Skip interactive confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp staging-guard go-live --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @return void
	 */
	public function go_live( $args, $assoc_args ) {
		if ( empty( $assoc_args['yes'] ) ) {
			\WP_CLI::confirm( 'Switch this site to Production Mode, disable staging shields, and enable search engine indexing?' );
		}

		$checklist_route = new Checklist_Route();
		$response        = $checklist_route->execute_go_live();
		if ( is_wp_error( $response ) ) {
			\WP_CLI::error( $response->get_error_message() );
		}

		\WP_CLI::success( 'Site transitioned to Production Mode.' );
	}
}
