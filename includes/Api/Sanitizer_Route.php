<?php
/**
 * REST API Route for the Database Privacy Sanitizer (GDPR Anonymizer).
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
 * Class Sanitizer_Route
 *
 * Provides cursor-paginated, irreversible GDPR anonymization of non-admin users,
 * WooCommerce order customer PII, and comment author PII in staging environments.
 */
class Sanitizer_Route {

	/**
	 * Maximum sample preview rows returned per batch.
	 *
	 * @var int
	 */
	private const MAX_SAMPLES_PER_BATCH = 20;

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
	 * Registers the REST API endpoint for the GDPR Sanitizer.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			'staging-guard/v1',
			'/sanitizer',
			array(
				'methods'             => \WP_REST_Server::CREATABLE, // POST.
				'callback'            => array( $this, 'process_batch' ),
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
	 * Loads the current JSON configuration from disk.
	 *
	 * @return array
	 */
	private function load_config() {
		if ( ! file_exists( $this->config_file ) ) {
			return array();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$raw_json = file_get_contents( $this->config_file );
		$decoded  = json_decode( (string) $raw_json, true );

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Processes a single cursor-paginated batch of GDPR sanitization.
	 *
	 * @param \WP_REST_Request $request Incoming REST API request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function process_batch( \WP_REST_Request $request ) {
		if ( ! Edition::is_pro() ) {
			return new \WP_Error(
				'pro_edition_required',
				'The GDPR Database Privacy Sanitizer requires WP Staging Guard Pro Edition.',
				array( 'status' => 403 )
			);
		}

		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_params();
		}

		$dry_run           = isset( $params['dry_run'] ) ? (bool) $params['dry_run'] : true;
		$step_index        = isset( $params['step_index'] ) ? max( 0, (int) $params['step_index'] ) : 0;
		$last_id           = isset( $params['last_id'] ) ? max( 0, (int) $params['last_id'] ) : 0;
		$batch_size        = isset( $params['batch_size'] ) ? max( 50, min( 500, (int) $params['batch_size'] ) ) : 200;
		$sanitize_users    = ! isset( $params['sanitize_users'] ) || ! empty( $params['sanitize_users'] );
		$sanitize_orders   = ! isset( $params['sanitize_orders'] ) || ! empty( $params['sanitize_orders'] );
		$sanitize_comments = ! isset( $params['sanitize_comments'] ) || ! empty( $params['sanitize_comments'] );

		// Edge Case 2: Production Lockout Fail-Safe — Never allow live PII scrambling when Staging Protection is inactive.
		if ( ! $dry_run ) {
			$config    = $this->load_config();
			$env_state = Environment::evaluate( $config );

			if ( empty( $env_state['effective_is_staging'] ) || ! empty( $env_state['production_failsafe_triggered'] ) ) {
				return new \WP_Error(
					'production_lockout',
					'Safety Lockout: Live GDPR Sanitization is blocked because Staging Protection is not active or the site is running on the Production URL.',
					array( 'status' => 403 )
				);
			}
		}

		$steps       = array( 'users', 'order_meta', 'hpos_orders', 'hpos_addresses', 'comments' );
		$total_steps = count( $steps );

		// Advance past disabled steps automatically.
		while ( $step_index < $total_steps ) {
			if ( 0 === $step_index && ! $sanitize_users ) {
				++$step_index;
				$last_id = 0;
				continue;
			}
			if ( in_array( $step_index, array( 1, 2, 3 ), true ) && ! $sanitize_orders ) {
				++$step_index;
				$last_id = 0;
				continue;
			}
			if ( 4 === $step_index && ! $sanitize_comments ) {
				++$step_index;
				$last_id = 0;
				continue;
			}
			break;
		}

		if ( $step_index >= $total_steps ) {
			if ( ! $dry_run ) {
				wp_cache_flush();
			}

			return rest_ensure_response(
				array(
					'done'            => true,
					'dry_run'         => $dry_run,
					'current_step'    => 'complete',
					'step_index'      => $total_steps,
					'total_steps'     => $total_steps,
					'next_step_index' => $total_steps,
					'next_last_id'    => 0,
					'stats'           => array(
						'rows_inspected' => 0,
						'pii_found'      => 0,
						'rows_sanitized' => 0,
						'samples'        => array(),
					),
				)
			);
		}

		$current_step_key = $steps[ $step_index ];
		if ( 'users' === $current_step_key ) {
			$batch_result = $this->process_users_batch( $last_id, $batch_size, $dry_run );
		} elseif ( 'order_meta' === $current_step_key ) {
			$batch_result = $this->process_order_meta_batch( $last_id, $batch_size, $dry_run );
		} elseif ( 'hpos_orders' === $current_step_key ) {
			$batch_result = $this->process_hpos_orders_batch( $last_id, $batch_size, $dry_run );
		} elseif ( 'hpos_addresses' === $current_step_key ) {
			$batch_result = $this->process_hpos_addresses_batch( $last_id, $batch_size, $dry_run );
		} else {
			$batch_result = $this->process_comments_batch( $last_id, $batch_size, $dry_run );
		}

		if ( $batch_result['rows_inspected'] < $batch_size ) {
			$next_step_index = $step_index + 1;
			$next_last_id    = 0;
			$is_done         = ( $next_step_index >= $total_steps );
		} else {
			$next_step_index = $step_index;
			$next_last_id    = $batch_result['max_id_seen'];
			$is_done         = false;
		}

		if ( $is_done && ! $dry_run ) {
			wp_cache_flush();
		}

		return rest_ensure_response(
			array(
				'done'            => $is_done,
				'dry_run'         => $dry_run,
				'current_step'    => $current_step_key,
				'step_index'      => $step_index,
				'total_steps'     => $total_steps,
				'next_step_index' => $next_step_index,
				'next_last_id'    => $next_last_id,
				'stats'           => array(
					'rows_inspected' => $batch_result['rows_inspected'],
					'pii_found'      => $batch_result['pii_found'],
					'rows_sanitized' => $batch_result['rows_sanitized'],
					'samples'        => $batch_result['samples'],
				),
			)
		);
	}

	/**
	 * Step 0: Anonymizes non-administrator users in wp_users and wp_usermeta.
	 *
	 * @param int  $last_id    Cursor user ID.
	 * @param int  $batch_size Number of rows to process.
	 * @param bool $dry_run    Whether to run in preview mode.
	 * @return array
	 */
	private function process_users_batch( $last_id, $batch_size, $dry_run ) {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$users = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, user_login, user_email, display_name FROM {$wpdb->users} WHERE ID > %d ORDER BY ID ASC LIMIT %d",
				$last_id,
				$batch_size
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $users ) ) {
			$users = array();
		}

		$current_user_id = (int) get_current_user_id();
		$rows_inspected  = count( $users );
		$pii_found       = 0;
		$rows_sanitized  = 0;
		$samples         = array();
		$max_id_seen     = $last_id;

		foreach ( $users as $user ) {
			$uid         = (int) $user->ID;
			$max_id_seen = max( $max_id_seen, $uid );

			// Edge Case 1: NEVER anonymize the current user or any administrator / super-admin account!
			if ( $uid === $current_user_id || user_can( $uid, 'manage_options' ) || is_super_admin( $uid ) ) {
				continue;
			}

			// Skip if already sanitized.
			if ( false !== strpos( (string) $user->user_email, '@sanitized.invalid' ) ) {
				continue;
			}

			++$pii_found;
			$masked_email = 'user_' . $uid . '@sanitized.invalid';
			$masked_name  = 'Sanitized User #' . $uid;

			if ( count( $samples ) < self::MAX_SAMPLES_PER_BATCH ) {
				$samples[] = array(
					'scope'       => 'wp_users',
					'record_id'   => $uid,
					'field'       => 'user_email / display_name',
					'replacement' => $masked_email . ' (' . $masked_name . ')',
				);
			}

			if ( ! $dry_run ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				$updated = $wpdb->update(
					$wpdb->users,
					array(
						'user_pass'           => wp_hash_password( wp_generate_password( 32, true, true ) ),
						'user_nicename'       => 'sanitized-user-' . $uid,
						'user_email'          => $masked_email,
						'user_url'            => '',
						'user_activation_key' => '',
						'display_name'        => $masked_name,
					),
					array( 'ID' => $uid ),
					array( '%s', '%s', '%s', '%s', '%s', '%s' ),
					array( '%d' )
				);

				// Anonymize common WP & WooCommerce customer usermeta keys.
				$meta_replacements = array(
					'first_name'          => 'Sanitized',
					'last_name'           => 'User #' . $uid,
					'nickname'            => 'user_' . $uid,
					'description'         => '',
					'billing_first_name'  => 'Sanitized',
					'billing_last_name'   => 'User #' . $uid,
					'billing_company'     => 'Redacted',
					'billing_address_1'   => '123 Privacy Masked St',
					'billing_address_2'   => '',
					'billing_phone'       => '000-000-0000',
					'billing_email'       => $masked_email,
					'shipping_first_name' => 'Sanitized',
					'shipping_last_name'  => 'User #' . $uid,
					'shipping_company'    => 'Redacted',
					'shipping_address_1'  => '123 Privacy Masked St',
					'shipping_address_2'  => '',
					'shipping_phone'      => '000-000-0000',
				);

				foreach ( $meta_replacements as $meta_key => $masked_val ) {
					$wpdb->update(
						$wpdb->usermeta,
						array( 'meta_value' => $masked_val ),
						array(
							'user_id'  => $uid,
							'meta_key' => $meta_key,
						),
						array( '%s' ),
						array( '%d', '%s' )
					);
				}
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_key

				if ( false !== $updated ) {
					++$rows_sanitized;
				}
			}
		}

		return array(
			'rows_inspected' => $rows_inspected,
			'pii_found'      => $pii_found,
			'rows_sanitized' => $rows_sanitized,
			'samples'        => $samples,
			'max_id_seen'    => $max_id_seen,
		);
	}

	/**
	 * Step 1: Anonymizes WooCommerce Order PII in wp_postmeta.
	 *
	 * @param int  $last_id    Cursor meta_id.
	 * @param int  $batch_size Number of rows to process.
	 * @param bool $dry_run    Whether to run in preview mode.
	 * @return array
	 */
	private function process_order_meta_batch( $last_id, $batch_size, $dry_run ) {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta}
				WHERE meta_id > %d
				AND meta_key IN (
					'_billing_first_name', '_billing_last_name', '_billing_company',
					'_billing_address_1', '_billing_address_2', '_billing_phone', '_billing_email',
					'_shipping_first_name', '_shipping_last_name', '_shipping_company',
					'_shipping_address_1', '_shipping_address_2', '_shipping_phone', '_customer_ip_address'
				)
				ORDER BY meta_id ASC LIMIT %d",
				$last_id,
				$batch_size
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $rows ) ) {
			$rows = array();
		}

		$rows_inspected = count( $rows );
		$pii_found      = 0;
		$rows_sanitized = 0;
		$samples        = array();
		$max_id_seen    = $last_id;

		foreach ( $rows as $row ) {
			$mid         = (int) $row->meta_id;
			$post_id     = (int) $row->post_id;
			$key         = (string) $row->meta_key;
			$val         = trim( (string) $row->meta_value );
			$max_id_seen = max( $max_id_seen, $mid );

			if ( '' === $val ) {
				continue;
			}

			$masked = 'Redacted';
			if ( '_billing_email' === $key ) {
				$masked = 'order_' . $post_id . '@sanitized.invalid';
			} elseif ( '_billing_phone' === $key || '_shipping_phone' === $key ) {
				$masked = '000-000-0000';
			} elseif ( '_customer_ip_address' === $key ) {
				$masked = '127.0.0.1';
			} elseif ( '_billing_last_name' === $key || '_shipping_last_name' === $key ) {
				$masked = 'Customer #' . $post_id;
			} elseif ( '_billing_address_1' === $key || '_shipping_address_1' === $key ) {
				$masked = '123 Privacy Masked St';
			}

			// Skip if already masked.
			if ( $val === $masked || false !== strpos( $val, '@sanitized.invalid' ) ) {
				continue;
			}

			++$pii_found;

			if ( count( $samples ) < self::MAX_SAMPLES_PER_BATCH ) {
				$samples[] = array(
					'scope'       => 'wp_postmeta (Order #' . $post_id . ')',
					'record_id'   => $mid,
					'field'       => $key,
					'replacement' => $masked,
				);
			}

			if ( ! $dry_run ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				$updated = $wpdb->update(
					$wpdb->postmeta,
					array( 'meta_value' => $masked ),
					array( 'meta_id' => $mid ),
					array( '%s' ),
					array( '%d' )
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

				if ( false !== $updated && $updated > 0 ) {
					++$rows_sanitized;
				}
			}
		}

		return array(
			'rows_inspected' => $rows_inspected,
			'pii_found'      => $pii_found,
			'rows_sanitized' => $rows_sanitized,
			'samples'        => $samples,
			'max_id_seen'    => $max_id_seen,
		);
	}

	/**
	 * Step 2: Anonymizes comment author PII in wp_comments.
	 *
	 * @param int  $last_id    Cursor comment_ID.
	 * @param int  $batch_size Number of rows to process.
	 * @param bool $dry_run    Whether to run in preview mode.
	 * @return array
	 */
	private function process_comments_batch( $last_id, $batch_size, $dry_run ) {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$comments = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT comment_ID, comment_author, comment_author_email, comment_author_IP FROM {$wpdb->comments} WHERE comment_ID > %d ORDER BY comment_ID ASC LIMIT %d",
				$last_id,
				$batch_size
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $comments ) ) {
			$comments = array();
		}

		$rows_inspected = count( $comments );
		$pii_found      = 0;
		$rows_sanitized = 0;
		$samples        = array();
		$max_id_seen    = $last_id;

		foreach ( $comments as $comment ) {
			$cid         = (int) $comment->comment_ID;
			$max_id_seen = max( $max_id_seen, $cid );

			if ( false !== strpos( (string) $comment->comment_author_email, '@sanitized.invalid' ) ) {
				continue;
			}

			++$pii_found;
			$masked_email  = 'comment_' . $cid . '@sanitized.invalid';
			$masked_author = 'Anon Commenter #' . $cid;

			if ( count( $samples ) < self::MAX_SAMPLES_PER_BATCH ) {
				$samples[] = array(
					'scope'       => 'wp_comments',
					'record_id'   => $cid,
					'field'       => 'comment_author / email / IP',
					'replacement' => $masked_email,
				);
			}

			if ( ! $dry_run ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				$updated = $wpdb->update(
					$wpdb->comments,
					array(
						'comment_author'       => $masked_author,
						'comment_author_email' => $masked_email,
						'comment_author_url'   => '',
						'comment_author_IP'    => '127.0.0.1',
					),
					array( 'comment_ID' => $cid ),
					array( '%s', '%s', '%s', '%s' ),
					array( '%d' )
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

				if ( false !== $updated && $updated > 0 ) {
					++$rows_sanitized;
				}
			}
		}

		return array(
			'rows_inspected' => $rows_inspected,
			'pii_found'      => $pii_found,
			'rows_sanitized' => $rows_sanitized,
			'samples'        => $samples,
			'max_id_seen'    => $max_id_seen,
		);
	}

	/**
	 * Step 2: Anonymizes WooCommerce HPOS Orders (wp_wc_orders) if table exists.
	 *
	 * @param int  $last_id    Cursor order id.
	 * @param int  $batch_size Number of rows to process.
	 * @param bool $dry_run    Whether to run in preview mode.
	 * @return array
	 */
	private function process_hpos_orders_batch( $last_id, $batch_size, $dry_run ) {
		global $wpdb;

		$table_name = $wpdb->prefix . 'wc_orders';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) );
		if ( $table_name !== $table_exists ) {
			return array(
				'rows_inspected' => 0,
				'pii_found'      => 0,
				'rows_sanitized' => 0,
				'samples'        => array(),
				'max_id_seen'    => $last_id,
			);
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$orders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, billing_email, ip_address FROM {$table_name} WHERE id > %d ORDER BY id ASC LIMIT %d",
				$last_id,
				$batch_size
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $orders ) ) {
			$orders = array();
		}

		$rows_inspected = count( $orders );
		$pii_found      = 0;
		$rows_sanitized = 0;
		$samples        = array();
		$max_id_seen    = $last_id;

		foreach ( $orders as $order ) {
			$oid         = (int) $order->id;
			$max_id_seen = max( $max_id_seen, $oid );
			$email       = (string) $order->billing_email;

			if ( '' === $email || false !== strpos( $email, '@sanitized.invalid' ) ) {
				continue;
			}

			++$pii_found;
			$masked_email = 'order_' . $oid . '@sanitized.invalid';

			if ( count( $samples ) < self::MAX_SAMPLES_PER_BATCH ) {
				$samples[] = array(
					'scope'       => 'wc_orders (HPOS)',
					'record_id'   => $oid,
					'field'       => 'billing_email / ip_address',
					'replacement' => $masked_email,
				);
			}

			if ( ! $dry_run ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$updated = $wpdb->update(
					$table_name,
					array(
						'billing_email' => $masked_email,
						'ip_address'    => '127.0.0.1',
						'user_agent'    => 'Sanitized',
					),
					array( 'id' => $oid ),
					array( '%s', '%s', '%s' ),
					array( '%d' )
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

				if ( false !== $updated && $updated > 0 ) {
					++$rows_sanitized;
				}
			}
		}

		return array(
			'rows_inspected' => $rows_inspected,
			'pii_found'      => $pii_found,
			'rows_sanitized' => $rows_sanitized,
			'samples'        => $samples,
			'max_id_seen'    => $max_id_seen,
		);
	}

	/**
	 * Step 3: Anonymizes WooCommerce HPOS Order Addresses (wp_wc_order_addresses) if table exists.
	 *
	 * @param int  $last_id    Cursor address id.
	 * @param int  $batch_size Number of rows to process.
	 * @param bool $dry_run    Whether to run in preview mode.
	 * @return array
	 */
	private function process_hpos_addresses_batch( $last_id, $batch_size, $dry_run ) {
		global $wpdb;

		$table_name = $wpdb->prefix . 'wc_order_addresses';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) );
		if ( $table_name !== $table_exists ) {
			return array(
				'rows_inspected' => 0,
				'pii_found'      => 0,
				'rows_sanitized' => 0,
				'samples'        => array(),
				'max_id_seen'    => $last_id,
			);
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$addresses = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, order_id, first_name, last_name, email, phone FROM {$table_name} WHERE id > %d ORDER BY id ASC LIMIT %d",
				$last_id,
				$batch_size
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $addresses ) ) {
			$addresses = array();
		}

		$rows_inspected = count( $addresses );
		$pii_found      = 0;
		$rows_sanitized = 0;
		$samples        = array();
		$max_id_seen    = $last_id;

		foreach ( $addresses as $addr ) {
			$aid         = (int) $addr->id;
			$order_id    = (int) $addr->order_id;
			$max_id_seen = max( $max_id_seen, $aid );

			if ( 'Redacted' === (string) $addr->first_name && false !== strpos( (string) $addr->email, '@sanitized.invalid' ) ) {
				continue;
			}

			++$pii_found;
			$masked_email = 'order_' . $order_id . '@sanitized.invalid';

			if ( count( $samples ) < self::MAX_SAMPLES_PER_BATCH ) {
				$samples[] = array(
					'scope'       => 'wc_order_addresses (HPOS)',
					'record_id'   => $aid,
					'field'       => 'name / address / email / phone',
					'replacement' => 'Redacted Customer #' . $order_id,
				);
			}

			if ( ! $dry_run ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$updated = $wpdb->update(
					$table_name,
					array(
						'first_name' => 'Redacted',
						'last_name'  => 'Customer #' . $order_id,
						'company'    => 'Redacted',
						'address_1'  => '123 Privacy Masked St',
						'address_2'  => '',
						'email'      => $masked_email,
						'phone'      => '000-000-0000',
					),
					array( 'id' => $aid ),
					array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' ),
					array( '%d' )
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

				if ( false !== $updated && $updated > 0 ) {
					++$rows_sanitized;
				}
			}
		}

		return array(
			'rows_inspected' => $rows_inspected,
			'pii_found'      => $pii_found,
			'rows_sanitized' => $rows_sanitized,
			'samples'        => $samples,
			'max_id_seen'    => $max_id_seen,
		);
	}
}
