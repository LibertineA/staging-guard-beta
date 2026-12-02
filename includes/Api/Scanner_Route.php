<?php
/**
 * REST API Route for the Pre-Flight Database Scanner & Replacer.
 *
 * @package StagingGuard\Api
 */

// phpcs:disable WordPress.Files.FileName

namespace StagingGuard\Api;

use StagingGuard\Core\Edition;
use StagingGuard\Core\Replacer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Scanner_Route
 *
 * Provides cursor-paginated database scanning and serialization-safe replacement across core tables.
 */
class Scanner_Route {

	/**
	 * Maximum number of sample match previews returned per batch.
	 *
	 * @var int
	 */
	private const MAX_SAMPLES_PER_BATCH = 25;

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the REST API endpoints for the scanner.
	 *
	 * @return void
	 */
	public function register_routes() {
		$route_args = array(
			'methods'             => \WP_REST_Server::CREATABLE, // POST.
			'callback'            => array( $this, 'process_batch' ),
			'permission_callback' => array( $this, 'check_permission' ),
		);

		register_rest_route( 'staging-guard/v1', '/scanner', array( $route_args ) );
		register_rest_route( 'staging-guard/v1', '/scanner/process', array( $route_args ) );
	}

	/**
	 * Restricts scanner access strictly to administrators.
	 *
	 * @return bool
	 */
	public function check_permission() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Returns the definition of target tables and safe columns to scan.
	 *
	 * Edge Case 3: The `guid` column in `wp_posts` is strictly excluded
	 * from both SELECT and UPDATE column definitions.
	 *
	 * @return array
	 */
	private function get_target_tables() {
		global $wpdb;

		return array(
			array(
				'key'         => 'options',
				'table'       => $wpdb->options,
				'pk'          => 'option_id',
				'label_col'   => 'option_name',
				'columns'     => array( 'option_value' ),
				'where_extra' => "AND option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%'",
			),
			array(
				'key'         => 'posts',
				'table'       => $wpdb->posts,
				'pk'          => 'ID',
				'label_col'   => 'post_title',
				// STRICT RULE: Never include `guid` here!
				'columns'     => array( 'post_content', 'post_excerpt', 'post_content_filtered' ),
				'where_extra' => "AND post_type != 'revision'",
			),
			array(
				'key'         => 'postmeta',
				'table'       => $wpdb->postmeta,
				'pk'          => 'meta_id',
				'label_col'   => 'meta_key',
				'columns'     => array( 'meta_value' ),
				'where_extra' => '',
			),
		);
	}

	/**
	 * Processes a single cursor-paginated batch of database rows.
	 *
	 * @param \WP_REST_Request $request Incoming REST API request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function process_batch( \WP_REST_Request $request ) {
		global $wpdb;

		if ( ! Edition::is_pro() ) {
			return new \WP_Error(
				'pro_edition_required',
				'The Pre-Flight Database Scanner requires WP Staging Guard Pro Edition.',
				array( 'status' => 403 )
			);
		}

		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_params();
		}

		$search      = isset( $params['search'] ) ? trim( (string) $params['search'] ) : '';
		$replace     = isset( $params['replace'] ) ? trim( (string) $params['replace'] ) : '';
		$dry_run     = isset( $params['dry_run'] ) ? (bool) $params['dry_run'] : true;
		$table_index = isset( $params['table_index'] ) ? max( 0, (int) $params['table_index'] ) : 0;
		$last_id     = isset( $params['last_id'] ) ? max( 0, (int) $params['last_id'] ) : 0;
		$batch_size  = isset( $params['batch_size'] ) ? (int) $params['batch_size'] : 500;

		// Clamp batch size between 50 and 2000 to prevent 504 Gateway Timeouts.
		$batch_size = max( 50, min( 2000, $batch_size ) );

		// Validation 1: Prevent empty or overly short search strings from corrupting data.
		if ( strlen( $search ) < 3 ) {
			return new \WP_Error(
				'invalid_search_term',
				'Search string must be at least 3 characters long.',
				array( 'status' => 400 )
			);
		}

		// Validation 2: When executing live replacement, require a valid target string different from search.
		if ( ! $dry_run ) {
			if ( '' === $replace ) {
				return new \WP_Error(
					'missing_replace_term',
					'Replacement string cannot be empty when executing live changes.',
					array( 'status' => 400 )
				);
			}

			if ( $search === $replace ) {
				return new \WP_Error(
					'identical_terms',
					'Search and replacement strings cannot be identical.',
					array( 'status' => 400 )
				);
			}
		}

		$tables       = $this->get_target_tables();
		$total_tables = count( $tables );

		// If table_index is already beyond our target list, we are finished.
		if ( $table_index >= $total_tables ) {
			return rest_ensure_response(
				array(
					'done'             => true,
					'dry_run'          => $dry_run,
					'next_table_index' => $total_tables,
					'next_last_id'     => 0,
					'current_table'    => '',
					'stats'            => array(
						'rows_scanned'   => 0,
						'matches_found'  => 0,
						'rows_updated'   => 0,
						'sample_matches' => array(),
					),
				)
			);
		}

		$current_target = $tables[ $table_index ];
		$table_name     = $current_target['table'];
		$pk             = $current_target['pk'];
		$label_col      = $current_target['label_col'];
		$columns        = $current_target['columns'];
		$where_extra    = $current_target['where_extra'];

		// Build safe column list for SELECT (PK + context label + target columns).
		$select_columns = array_unique( array_merge( array( $pk, $label_col ), $columns ) );
		$select_sql     = implode( ', ', array_map( 'esc_sql', $select_columns ) );

		// Cursor-based pagination query (immune to OFFSET pagination drift during live updates).
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$select_sql} FROM {$table_name} WHERE {$pk} > %d {$where_extra} ORDER BY {$pk} ASC LIMIT %d",
				$last_id,
				$batch_size
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $rows ) ) {
			$rows = array();
		}

		$replacer       = new Replacer( $search, $replace, $dry_run );
		$rows_scanned   = count( $rows );
		$matches_found  = 0;
		$rows_updated   = 0;
		$sample_matches = array();
		$max_pk_seen    = $last_id;

		foreach ( $rows as $row ) {
			$row_id      = (int) $row->$pk;
			$max_pk_seen = max( $max_pk_seen, $row_id );
			$update_data = array();
			$update_fmt  = array();

			foreach ( $columns as $col ) {
				if ( ! isset( $row->$col ) || '' === $row->$col ) {
					continue;
				}

				$result = $replacer->run( $row->$col );

				if ( $result['matches'] > 0 ) {
					$matches_found += $result['matches'];

					if ( count( $sample_matches ) < self::MAX_SAMPLES_PER_BATCH ) {
						$sample_matches[] = array(
							'table'      => $current_target['key'],
							'row_id'     => $row_id,
							'column'     => $col,
							'identifier' => isset( $row->$label_col ) ? mb_substr( (string) $row->$label_col, 0, 80 ) : '',
							'matches'    => $result['matches'],
						);
					}

					if ( ! $dry_run && $result['changed'] ) {
						$update_data[ $col ] = $result['value'];
						$update_fmt[]        = '%s';
					}
				}
			}

			// Execute database update for this row only if changes occurred in live mode.
			if ( ! $dry_run && ! empty( $update_data ) ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$updated = $wpdb->update(
					$table_name,
					$update_data,
					array( $pk => $row_id ),
					$update_fmt,
					array( '%d' )
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

				if ( false !== $updated && $updated > 0 ) {
					++$rows_updated;
				}
			}
		}

		// Determine cursor progression for the next AJAX batch.
		if ( $rows_scanned < $batch_size ) {
			// Reached the end of the current table; advance to the next table.
			$next_table_index = $table_index + 1;
			$next_last_id     = 0;
			$is_done          = ( $next_table_index >= $total_tables );
		} else {
			// Continue scanning the current table from the highest primary key seen.
			$next_table_index = $table_index;
			$next_last_id     = $max_pk_seen;
			$is_done          = false;
		}

		// Flush WordPress object cache after completing a live replacement run.
		if ( $is_done && ! $dry_run ) {
			wp_cache_flush();
		}

		return rest_ensure_response(
			array(
				'done'             => $is_done,
				'dry_run'          => $dry_run,
				'current_table'    => $current_target['key'],
				'table_index'      => $table_index,
				'total_tables'     => $total_tables,
				'next_table_index' => $next_table_index,
				'next_last_id'     => $next_last_id,
				'stats'            => array(
					'rows_scanned'   => $rows_scanned,
					'matches_found'  => $matches_found,
					'rows_updated'   => $rows_updated,
					'sample_matches' => $sample_matches,
				),
			)
		);
	}
}
