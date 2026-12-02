<?php
/**
 * REST API Route for the Pre-Launch Readiness Audit & One-Click Go-Live Checklist.
 *
 * @package StagingGuard\Api
 */

// phpcs:disable WordPress.Files.FileName

namespace StagingGuard\Api;

use StagingGuard\Core\Activator;
use StagingGuard\Core\Edition;
use StagingGuard\Core\Environment;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Checklist_Route
 *
 * Evaluates 7 critical pre-launch readiness checks and provides a one-click Go-Live switch.
 */
class Checklist_Route {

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
	 * Registers GET and POST REST API endpoints for the Pre-Launch Checklist.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			'staging-guard/v1',
			'/checklist',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_checklist' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);

		register_rest_route(
			'staging-guard/v1',
			'/checklist/go-live',
			array(
				'methods'             => \WP_REST_Server::CREATABLE, // POST.
				'callback'            => array( $this, 'execute_go_live' ),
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
	 * Evaluates all 7 Pre-Launch Checklist items and calculates the overall readiness score.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_checklist() {
		$config = $this->load_config();
		$result = $this->evaluate_checks( $config );

		return rest_ensure_response( $result );
	}

	/**
	 * Performs the 7 pre-launch readiness checks against the current configuration and WP state.
	 *
	 * @param array $config Current Staging Guard configuration.
	 * @return array
	 */
	private function evaluate_checks( array $config ) {
		$env_state     = Environment::evaluate( $config );
		$is_staging_on = ! empty( $env_state['effective_is_staging'] );
		$items         = array();

		// 1. Staging Guard Protection Status.
		$items[] = array(
			'id'             => 'sg_protection_state',
			'title'          => 'Staging Guard Protection State',
			'status'         => $is_staging_on ? 'fail' : 'pass',
			'current_value'  => $is_staging_on ? 'Staging Shields Active (' . $env_state['protection_reason'] . ')' : 'Production Mode (Shields Bypassed)',
			'recommendation' => $is_staging_on
				? 'Switch Staging Guard to Production Mode (or click "Prepare for Launch" above) before handing over the site.'
				: 'Staging Guard protections are disengaged for production traffic.',
		);

		// 2. WordPress Core Search Engine Visibility (blog_public) & SEO Shield.
		$blog_public   = (string) get_option( 'blog_public', '1' );
		$seo_shield_on = $is_staging_on && ! empty( $config['seo_shield'] );
		$seo_ready     = ( '1' === $blog_public && ! $seo_shield_on );

		$seo_value_parts = array();
		if ( '1' !== $blog_public ) {
			$seo_value_parts[] = 'WP Reading Settings blocks search engines (blog_public=0)';
		}
		if ( $seo_shield_on ) {
			$seo_value_parts[] = 'Staging Guard X-Robots-Tag noindex is active';
		}
		if ( empty( $seo_value_parts ) ) {
			$seo_value_parts[] = 'Indexable (blog_public=1, noindex headers disabled)';
		}

		$items[] = array(
			'id'             => 'search_engine_visibility',
			'title'          => 'Search Engine Indexability (SEO)',
			'status'         => $seo_ready ? 'pass' : 'fail',
			'current_value'  => implode( ' | ', $seo_value_parts ),
			'recommendation' => $seo_ready
				? 'Search engines are permitted to crawl and index the site.'
				: 'Enable search engine indexing in Settings -> Reading and disable the Staging Guard SEO Shield.',
		);

		// 3. Outbound Email Delivery & Admin Email Check.
		$email_mode       = isset( $config['email_mode'] ) ? (string) $config['email_mode'] : 'none';
		$email_intercept  = $is_staging_on && 'none' !== $email_mode;
		$admin_email      = (string) get_option( 'admin_email', '' );
		$is_dev_admin_em  = (bool) preg_match( '/(@localhost|@example\.|\.local$|\.test$)/i', $admin_email );
		$email_status     = 'pass';
		$email_rec        = 'Outbound emails are flowing normally and admin email looks valid.';
		$email_curr_value = sprintf( 'Delivery: Normal | Admin Email: %s', $admin_email );

		if ( $email_intercept ) {
			$email_status     = 'fail';
			$email_curr_value = sprintf( 'Quarantine Active (%s) | Admin Email: %s', $email_mode, $admin_email );
			$email_rec        = 'Disable Email Quarantine so real customer and system notifications can be delivered.';
		} elseif ( $is_dev_admin_em ) {
			$email_status     = 'warning';
			$email_curr_value = sprintf( 'Delivery: Normal | Placeholder Admin Email: %s', $admin_email );
			$email_rec        = 'Update the WordPress administration email address in Settings -> General to a live mailbox.';
		}

		$items[] = array(
			'id'             => 'email_delivery_readiness',
			'title'          => 'Outbound Email & Admin Mailbox',
			'status'         => $email_status,
			'current_value'  => $email_curr_value,
			'recommendation' => $email_rec,
		);

		// 4. WooCommerce & Payment Gateway Live Mode.
		$wc_active       = class_exists( 'WooCommerce' );
		$sandbox_forced  = $is_staging_on && ( ! isset( $config['payment_sandbox'] ) || ! empty( $config['payment_sandbox'] ) );
		$stripe_settings = get_option( 'woocommerce_stripe_settings', array() );
		$paypal_settings = get_option( 'woocommerce_paypal_settings', array() );
		$stripe_test     = is_array( $stripe_settings ) && isset( $stripe_settings['testmode'] ) && 'yes' === $stripe_settings['testmode'];
		$paypal_test     = is_array( $paypal_settings ) && isset( $paypal_settings['testmode'] ) && 'yes' === $paypal_settings['testmode'];

		if ( ! $wc_active && ! $sandbox_forced ) {
			$items[] = array(
				'id'             => 'payment_gateway_live',
				'title'          => 'Payment Gateways Live Mode',
				'status'         => 'pass',
				'current_value'  => 'Not Applicable (WooCommerce not active & Payment Sandbox off)',
				'recommendation' => 'No e-commerce payment gateways detected on this installation.',
			);
		} elseif ( $sandbox_forced || $stripe_test || $paypal_test ) {
			$reasons = array();
			if ( $sandbox_forced ) {
				$reasons[] = 'Staging Guard Payment Sandbox Enforcer is active';
			}
			if ( $stripe_test ) {
				$reasons[] = 'Stripe testmode=yes';
			}
			if ( $paypal_test ) {
				$reasons[] = 'PayPal testmode=yes';
			}

			$items[] = array(
				'id'             => 'payment_gateway_live',
				'title'          => 'Payment Gateways Live Mode',
				'status'         => 'fail',
				'current_value'  => implode( ', ', $reasons ),
				'recommendation' => 'Disable the Payment Gateway Sandbox Enforcer and verify live API keys in WooCommerce -> Settings -> Payments.',
			);
		} else {
			$items[] = array(
				'id'             => 'payment_gateway_live',
				'title'          => 'Payment Gateways Live Mode',
				'status'         => 'pass',
				'current_value'  => 'Live Payment Mode Ready',
				'recommendation' => 'Payment gateways are not forced into sandbox mode.',
			);
		}

		// 5. HTTPS / SSL Protocol Verification.
		$home_url  = home_url();
		$site_url  = site_url();
		$has_https = ( 0 === strpos( $home_url, 'https://' ) && 0 === strpos( $site_url, 'https://' ) );

		$items[] = array(
			'id'             => 'https_ssl_status',
			'title'          => 'SSL / HTTPS Protocol Enforcement',
			'status'         => $has_https ? 'pass' : 'warning',
			'current_value'  => $home_url,
			'recommendation' => $has_https
				? 'Site URL and Home URL both enforce HTTPS.'
				: 'Ensure a valid SSL certificate is installed and update Site/Home URLs to https:// before launch.',
		);

		// 6. WordPress Debug & Error Display (WP_DEBUG / WP_DEBUG_DISPLAY).
		$wp_debug         = defined( 'WP_DEBUG' ) && WP_DEBUG;
		$wp_debug_display = defined( 'WP_DEBUG_DISPLAY' ) && WP_DEBUG_DISPLAY;
		$debug_status     = 'pass';
		$debug_value      = 'WP_DEBUG: false';
		$debug_rec        = 'Debug output is disabled for public visitors.';

		if ( $wp_debug && $wp_debug_display ) {
			$debug_status = 'fail';
			$debug_value  = 'WP_DEBUG: true | WP_DEBUG_DISPLAY: true';
			$debug_rec    = 'Disable WP_DEBUG and WP_DEBUG_DISPLAY in wp-config.php so PHP warnings and file paths are never exposed to visitors.';
		} elseif ( $wp_debug ) {
			$debug_status = 'warning';
			$debug_value  = 'WP_DEBUG: true (Display off)';
			$debug_rec    = 'Consider setting WP_DEBUG to false in wp-config.php for optimal production performance.';
		}

		$items[] = array(
			'id'             => 'wp_debug_status',
			'title'          => 'Production Debug & Error Hiding',
			'status'         => $debug_status,
			'current_value'  => $debug_value,
			'recommendation' => $debug_rec,
		);

		// 7. Domain & URL Launch Alignment.
		$current_identity = Environment::normalize_url_identity( $home_url );
		$prod_url         = isset( $config['production_url'] ) ? trim( (string) $config['production_url'] ) : '';
		$prod_identity    = Environment::normalize_url_identity( $prod_url );
		$looks_staging    = (bool) preg_match( '/(^localhost|\/test|\bstaging\b|\bdev\b|\.local\b|\.test\b)/i', $current_identity );

		if ( '' !== $prod_identity && $current_identity === $prod_identity && ! $looks_staging ) {
			$url_status = 'pass';
			$url_val    = sprintf( 'Matches Production URL (%s)', $home_url );
			$url_rec    = 'Current site URL matches the designated Production URL.';
		} elseif ( $looks_staging ) {
			$url_status = 'warning';
			$url_val    = sprintf( 'Staging/Local URL pattern detected (%s)', $home_url );
			$url_rec    = 'After migrating to the live domain, run the Pre-Flight Database Scanner to replace residual staging URLs.';
		} elseif ( '' !== $prod_identity && $current_identity !== $prod_identity ) {
			$url_status = 'warning';
			$url_val    = sprintf( 'Current (%s) differs from Production (%s)', $home_url, $prod_url );
			$url_rec    = 'Site is not yet running on the configured Production URL.';
		} else {
			$url_status = 'pass';
			$url_val    = $home_url;
			$url_rec    = 'Domain appears to be a live hostname.';
		}

		$items[] = array(
			'id'             => 'domain_url_alignment',
			'title'          => 'Domain & URL Launch Alignment',
			'status'         => $url_status,
			'current_value'  => $url_val,
			'recommendation' => $url_rec,
		);

		$pass_count  = 0;
		$total_items = count( $items );
		foreach ( $items as $item ) {
			if ( 'pass' === $item['status'] ) {
				++$pass_count;
			}
		}

		$readiness_score = $total_items > 0 ? (int) round( ( $pass_count / $total_items ) * 100 ) : 100;

		return array(
			'readiness_score' => $readiness_score,
			'passed_count'    => $pass_count,
			'total_count'     => $total_items,
			'all_passed'      => ( $pass_count === $total_items ),
			'checked_at'      => gmdate( 'Y-m-d H:i:s' ) . ' UTC',
			'items'           => $items,
		);
	}

	/**
	 * One-click Go-Live transition: Disables staging shields and enables search engine indexing.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function execute_go_live() {
		$current_config = $this->load_config();

		$updated_config = array_merge(
			$current_config,
			array(
				'is_staging'        => false,
				'environment_mode'  => 'production',
				'last_known_url'    => home_url(),
				'seo_shield'        => false,
				'email_mode'        => 'none',
				'payment_sandbox'   => false,
				'firewall'          => false,
				'block_wc_webhooks' => false,
				'edition_tier'      => Edition::get_tier(),
			)
		);

		$upload_dir = wp_upload_dir( null, false );
		$sg_dir     = $upload_dir['basedir'] . '/staging-guard';

		if ( ! file_exists( $sg_dir ) ) {
			wp_mkdir_p( $sg_dir );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$result = file_put_contents( $this->config_file, wp_json_encode( $updated_config ), LOCK_EX );

		if ( false === $result ) {
			return new \WP_Error(
				'go_live_write_error',
				'Failed to save Go-Live configuration. Please check directory permissions.',
				array( 'status' => 500 )
			);
		}

		// Enable WordPress native search engine indexing (Settings -> Reading).
		update_option( 'blog_public', '1' );

		Activator::deploy_mu_plugin();

		$updated_config['environment_status'] = Environment::evaluate( $updated_config );

		return rest_ensure_response(
			array(
				'success'   => true,
				'message'   => 'Site switched to Production Mode! Staging shields disabled and search engine indexing enabled.',
				'config'    => $updated_config,
				'checklist' => $this->evaluate_checks( $updated_config ),
			)
		);
	}
}
