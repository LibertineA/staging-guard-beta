<?php
/**
 * Drop-in Name: Staging Guard Drop-in
 * Description: Auto-generated drop-in for Staging Guard. Do not modify directly.
 * Version: 0.1.0
 * Author: 21stcenturywebsites
 *
 * @package StagingGuard
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'sg_normalize_url_identity' ) ) {
	/**
	 * Normalizes a URL into a scheme-agnostic, lowercase identity string (host + path).
	 *
	 * @param string $url Raw URL string.
	 * @return string
	 */
	function sg_normalize_url_identity( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}

		$without_scheme = preg_replace( '#^https?://#i', '', $url );
		$without_www    = preg_replace( '#^www\.#i', '', (string) $without_scheme );

		return strtolower( untrailingslashit( (string) $without_www ) );
	}
}

if ( ! function_exists( 'sg_detect_caller_source' ) ) {
	/**
	 * Inspects the call stack to attribute an intercepted email or API call to a plugin, theme, or WP Core.
	 *
	 * @return string Attribution label (e.g., "plugin:woocommerce", "theme:twentytwentyfour", or "wp-core").
	 */
	function sg_detect_caller_source() {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 15 );

		foreach ( $trace as $frame ) {
			if ( empty( $frame['file'] ) ) {
				continue;
			}

			$normalized_file = str_replace( '\\', '/', (string) $frame['file'] );

			// Skip frames originating from Staging Guard itself.
			if (
				false !== strpos( $normalized_file, '/staging-guard-dropin.php' ) ||
				false !== strpos( $normalized_file, '/staging-guard/' )
			) {
				continue;
			}

			if ( preg_match( '#/plugins/([^/]+)/#i', $normalized_file, $matches ) ) {
				return 'plugin:' . strtolower( sanitize_key( $matches[1] ) );
			}

			if ( preg_match( '#/themes/([^/]+)/#i', $normalized_file, $matches ) ) {
				return 'theme:' . strtolower( sanitize_key( $matches[1] ) );
			}
		}

		return 'wp-core';
	}
}

if ( ! function_exists( 'sg_build_email_preview_payload' ) ) {
	/**
	 * Normalizes and truncates an outgoing email payload for Evidence Log HTML/Raw preview.
	 *
	 * @param mixed  $to          Recipient(s).
	 * @param string $subject     Email subject.
	 * @param string $message     Email body content.
	 * @param mixed  $headers     Optional email headers string or array.
	 * @param mixed  $attachments Optional attachment path(s).
	 * @return array
	 */
	function sg_build_email_preview_payload( $to, $subject, $message, $headers = array(), $attachments = array() ) {
		$to_str = is_array( $to ) ? implode( ', ', array_map( 'strval', $to ) ) : (string) $to;

		$normalized_headers = array();
		if ( is_string( $headers ) && '' !== trim( $headers ) ) {
			$normalized_headers = array_values(
				array_filter(
					array_map( 'trim', explode( "\n", str_replace( "\r\n", "\n", $headers ) ) )
				)
			);
		} elseif ( is_array( $headers ) ) {
			foreach ( $headers as $header_line ) {
				$clean_line = trim( (string) $header_line );
				if ( '' !== $clean_line ) {
					$normalized_headers[] = $clean_line;
				}
			}
		}

		$is_html = false;
		foreach ( $normalized_headers as $header_line ) {
			if ( false !== stripos( $header_line, 'content-type:' ) && false !== stripos( $header_line, 'text/html' ) ) {
				$is_html = true;
				break;
			}
		}

		$body_str = (string) $message;
		if ( ! $is_html && preg_match( '/<\s*(html|body|table|p|div|br|a|h[1-6])\b/i', $body_str ) ) {
			$is_html = true;
		}

		if ( strlen( $body_str ) > 65536 ) {
			$body_str = substr( $body_str, 0, 65536 ) . "\n<!-- Truncated by Staging Guard -->";
		}

		$attachment_names = array();
		if ( is_string( $attachments ) && '' !== trim( $attachments ) ) {
			$attachment_names[] = wp_basename( $attachments );
		} elseif ( is_array( $attachments ) ) {
			foreach ( $attachments as $attachment_path ) {
				$clean_path = trim( (string) $attachment_path );
				if ( '' !== $clean_path ) {
					$attachment_names[] = wp_basename( $clean_path );
				}
			}
		}

		return array(
			'to'          => substr( sanitize_text_field( $to_str ), 0, 300 ),
			'subject'     => substr( sanitize_text_field( (string) $subject ), 0, 300 ),
			'headers'     => array_slice( array_map( 'sanitize_text_field', $normalized_headers ), 0, 30 ),
			'body'        => $body_str,
			'is_html'     => $is_html,
			'attachments' => array_slice( array_map( 'sanitize_file_name', $attachment_names ), 0, 20 ),
		);
	}
}

if ( ! function_exists( 'sg_get_evidence_stats' ) ) {
	/**
	 * Reads summary statistics from evidence-log.json for the Admin Bar badge.
	 *
	 * @return array
	 */
	function sg_get_evidence_stats() {
		$defaults = array(
			'total_emails_blocked'      => 0,
			'total_api_requests_mocked' => 0,
			'last_event_at'             => '',
		);

		$upload_dir = wp_upload_dir( null, false );
		$log_file   = $upload_dir['basedir'] . '/staging-guard/evidence-log.json';
		if ( ! file_exists( $log_file ) ) {
			return $defaults;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$raw_json = file_get_contents( $log_file );
		$decoded  = json_decode( (string) $raw_json, true );
		if ( JSON_ERROR_NONE === json_last_error() && isset( $decoded['stats'] ) && is_array( $decoded['stats'] ) ) {
			return wp_parse_args( $decoded['stats'], $defaults );
		}

		return $defaults;
	}
}

if ( ! function_exists( 'sg_append_evidence_log' ) ) {
	/**
	 * Appends an intercepted event to the ring-buffer JSON evidence log (max 200 entries) and increments counters.
	 *
	 * @param string     $type          Event category ('email' or 'firewall').
	 * @param string     $action        Action taken ('blocked', 'redirected', 'mocked_200', or 'blocked_webhook').
	 * @param string     $target        Target recipient email or API hostname.
	 * @param string     $details       Brief non-sensitive context (e.g., subject line or HTTP method + URL).
	 * @param array|null $email_preview Optional structured email preview payload.
	 * @return void
	 */
	function sg_append_evidence_log( $type, $action, $target, $details, $email_preview = null ) {
		$upload_dir = wp_upload_dir( null, false );
		$sg_dir     = $upload_dir['basedir'] . '/staging-guard';
		$log_file   = $sg_dir . '/evidence-log.json';

		if ( ! file_exists( $sg_dir ) ) {
			wp_mkdir_p( $sg_dir );
		}

		$default_log = array(
			'stats'   => array(
				'total_emails_blocked'      => 0,
				'total_api_requests_mocked' => 0,
				'last_event_at'             => '',
			),
			'entries' => array(),
		);

		$log_data = $default_log;

		if ( file_exists( $log_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$raw_json = file_get_contents( $log_file );
			$decoded  = json_decode( (string) $raw_json, true );
			if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
				$log_data['stats']   = isset( $decoded['stats'] ) && is_array( $decoded['stats'] )
					? wp_parse_args( $decoded['stats'], $default_log['stats'] )
					: $default_log['stats'];
				$log_data['entries'] = isset( $decoded['entries'] ) && is_array( $decoded['entries'] )
					? $decoded['entries']
					: array();
			}
		}

		$timestamp = gmdate( 'Y-m-d H:i:s' ) . ' UTC';

		if ( 'email' === $type ) {
			$log_data['stats']['total_emails_blocked'] = (int) $log_data['stats']['total_emails_blocked'] + 1;
		} elseif ( 'firewall' === $type ) {
			$log_data['stats']['total_api_requests_mocked'] = (int) $log_data['stats']['total_api_requests_mocked'] + 1;
		}

		$log_data['stats']['last_event_at'] = $timestamp;

		$new_entry = array(
			'id'        => uniqid( 'sg_', false ),
			'timestamp' => $timestamp,
			'type'      => sanitize_key( $type ),
			'action'    => sanitize_key( $action ),
			'source'    => sg_detect_caller_source(),
			'target'    => substr( sanitize_text_field( (string) $target ), 0, 160 ),
			'details'   => substr( sanitize_text_field( (string) $details ), 0, 220 ),
		);

		if ( is_array( $email_preview ) ) {
			$new_entry['email_preview'] = $email_preview;
		}

		array_unshift( $log_data['entries'], $new_entry );

		// Enforce ring-buffer limit of 200 entries and keep full HTML previews only for the latest 50 email entries.
		if ( count( $log_data['entries'] ) > 200 ) {
			$log_data['entries'] = array_slice( $log_data['entries'], 0, 200 );
		}

		$preview_count = 0;
		foreach ( $log_data['entries'] as $idx => $entry_item ) {
			if ( isset( $entry_item['email_preview'] ) ) {
				++$preview_count;
				if ( $preview_count > 50 ) {
					unset( $log_data['entries'][ $idx ]['email_preview'] );
				}
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $log_file, wp_json_encode( $log_data ), LOCK_EX );
	}
}

if ( ! function_exists( 'sg_get_dropin_config' ) ) {
	/**
	 * Reads JSON configuration with safe defaults (Edge Case protection).
	 *
	 * @return array
	 */
	function sg_get_dropin_config() {
		$upload_dir  = wp_upload_dir( null, false );
		$config_file = $upload_dir['basedir'] . '/staging-guard/config.json';

		// Safe defaults if JSON is missing or corrupted.
		$default_config = array(
			'is_staging'               => false,
			'environment_mode'         => 'auto',
			'production_url'           => '',
			'last_known_url'           => '',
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
			'admin_bar_badge'          => true,
			'frontend_badge'           => false,
			'cron_guard'               => true,
			'whitelabel_enabled'       => false,
			'whitelabel_name'          => '',
			'whitelabel_primary_color' => '#2271b1',
			'edition_tier'             => 'pro',
		);

		if ( file_exists( $config_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$json_data = file_get_contents( $config_file );
			$config    = json_decode( $json_data, true );
			if ( JSON_ERROR_NONE === json_last_error() && is_array( $config ) ) {
				return wp_parse_args( $config, $default_config );
			}
		}

		return $default_config;
	}
}

if ( ! function_exists( 'sg_get_declarative_rules' ) ) {
	/**
	 * Loads declarative firewall rules from rules.json with fallback baseline rules.
	 *
	 * @param array $disabled_rule_ids Optional list of disabled rule IDs from config.json.
	 * @return array
	 */
	function sg_get_declarative_rules( array $disabled_rule_ids = array() ) {
		$upload_dir = wp_upload_dir( null, false );
		$rules_file = $upload_dir['basedir'] . '/staging-guard/rules.json';

		$default_mock = array(
			'success'  => true,
			'status'   => 'ok',
			'valid'    => true,
			'is_valid' => true,
			'licensed' => true,
			'license'  => 'valid',
			'data'     => array(),
		);

		$rules = array();

		if ( file_exists( $rules_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$raw_json = file_get_contents( $rules_file );
			$decoded  = json_decode( (string) $raw_json, true );
			if ( JSON_ERROR_NONE === json_last_error() && isset( $decoded['rules'] ) && is_array( $decoded['rules'] ) ) {
				$rules = $decoded['rules'];
			}
		}

		if ( empty( $rules ) ) {
			$fallback_domains = array(
				'my.elementor.com'             => array( 'Elementor Pro', 'license' ),
				'api.freemius.com'             => array( 'Freemius SDK', 'license' ),
				'api.advancedcustomfields.com' => array( 'Advanced Custom Fields Pro', 'license' ),
				'wpmu.dev'                     => array( 'WPMU DEV Dashboard', 'license' ),
				'wpmudev.com'                  => array( 'WPMU DEV (Legacy)', 'license' ),
				'api.wp-rocket.me'             => array( 'WP Rocket', 'license' ),
				'api.updraftplus.com'          => array( 'UpdraftPlus Premium', 'license' ),
				'api.monsterinsights.com'      => array( 'MonsterInsights Pro', 'license' ),
				'api.wordfence.com'            => array( 'Wordfence Security', 'license' ),
				'api.smushit.com'              => array( 'Smush Pro Image Optimizer', 'license' ),
				'api.openai.com'               => array( 'OpenAI API', 'ai' ),
				'api.anthropic.com'            => array( 'Anthropic Claude API', 'ai' ),
				'hooks.slack.com'              => array( 'Slack Incoming Webhooks', 'webhook' ),
				'hooks.zapier.com'             => array( 'Zapier Automation Webhooks', 'webhook' ),
				'make.com'                     => array( 'Make.com (Integromat) Webhooks', 'webhook' ),
				'www.google-analytics.com'     => array( 'Google Analytics Measurement Protocol', 'tracking' ),
				'api.hubapi.com'               => array( 'HubSpot Marketing & CRM API', 'tracking' ),
				'api.mailchimp.com'            => array( 'Mailchimp Marketing API', 'tracking' ),
				'szamlazz.hu'                  => array( 'Szamlazz.hu Invoice Agent API', 'ecommerce' ),
				'api.billingo.hu'              => array( 'Billingo v3 Invoicing API', 'ecommerce' ),
				'api.barion.com'               => array( 'Barion Live Payment API', 'ecommerce' ),
				'secure.simplepay.hu'          => array( 'OTP SimplePay Live API', 'ecommerce' ),
				'api.mollie.com'               => array( 'Mollie Payments API', 'ecommerce' ),
				'api.klarna.com'               => array( 'Klarna Live Checkout API', 'ecommerce' ),
				'api.packeta.com'              => array( 'Packeta / Zasilkovna Shipping API', 'ecommerce' ),
				'api.mygls.hu'                 => array( 'MyGLS Parcel API', 'ecommerce' ),
				'webapi.foxpost.hu'            => array( 'Foxpost Shipping API', 'ecommerce' ),
			);

			foreach ( $fallback_domains as $domain => $meta ) {
				$rules[] = array(
					'id'            => sanitize_key( $domain ),
					'domain'        => $domain,
					'category'      => $meta[1],
					'source'        => $meta[0],
					'action'        => 'mock_200',
					'enabled'       => true,
					'mock_response' => $default_mock,
				);
			}
		}

		if ( ! empty( $disabled_rule_ids ) ) {
			$disabled_map = array_flip( array_map( 'strval', $disabled_rule_ids ) );
			foreach ( $rules as $idx => $rule ) {
				if ( isset( $rule['id'] ) && isset( $disabled_map[ $rule['id'] ] ) ) {
					$rules[ $idx ]['enabled'] = false;
				}
			}
		}

		return $rules;
	}
}

if ( ! function_exists( 'sg_evaluate_dropin_environment' ) ) {
	/**
	 * Evaluates WP_ENVIRONMENT_TYPE and Domain Kill-Switch rules early in the WP lifecycle.
	 *
	 * @param array $config Drop-in configuration array.
	 * @return array
	 */
	function sg_evaluate_dropin_environment( array $config ) {
		$current_url         = function_exists( 'home_url' ) ? home_url() : '';
		$current_identity    = sg_normalize_url_identity( $current_url );
		$production_identity = sg_normalize_url_identity( isset( $config['production_url'] ) ? $config['production_url'] : '' );
		$last_known_identity = sg_normalize_url_identity( isset( $config['last_known_url'] ) ? $config['last_known_url'] : '' );

		$wp_env_type = function_exists( 'wp_get_environment_type' )
			? wp_get_environment_type()
			: 'production';

		$allowed_modes    = array( 'auto', 'staging', 'production' );
		$raw_mode         = isset( $config['environment_mode'] ) ? (string) $config['environment_mode'] : 'auto';
		$environment_mode = in_array( $raw_mode, $allowed_modes, true ) ? $raw_mode : 'auto';

		$kill_switch_enabled = isset( $config['kill_switch_enabled'] )
			? (bool) $config['kill_switch_enabled']
			: true;

		$url_changed_from_known = (
			'' !== $last_known_identity &&
			'' !== $current_identity &&
			$current_identity !== $last_known_identity &&
			$current_identity !== $production_identity
		);

		$url_differs_from_prod = (
			'' !== $production_identity &&
			'' !== $current_identity &&
			$current_identity !== $production_identity
		);

		$clone_detected = $kill_switch_enabled && ( $url_changed_from_known || ( $url_differs_from_prod && empty( $config['is_staging'] ) ) );

		$production_failsafe = (
			$kill_switch_enabled &&
			'' !== $production_identity &&
			$current_identity === $production_identity &&
			'staging' !== $environment_mode
		);

		$is_active = false;
		$reason    = 'Inactive (Production Environment)';
		if ( 'staging' === $environment_mode ) {
			$is_active = true;
			$reason    = 'Forced Staging Mode (Manual Override)';
		} elseif ( 'production' === $environment_mode ) {
			$is_active = $clone_detected;
			$reason    = $clone_detected ? 'Kill-Switch Activated: Site URL changed' : 'Forced Production Mode';
		} elseif ( $production_failsafe ) {
			$is_active = false;
			$reason    = 'Production Fail-Safe Active';
		} elseif ( $clone_detected ) {
			$is_active = true;
			$reason    = 'Kill-Switch Activated: Cloned domain/URL detected';
		} elseif ( in_array( $wp_env_type, array( 'staging', 'development', 'local' ), true ) ) {
			$is_active = true;
			$reason    = sprintf( 'Auto-Detected via WP_ENVIRONMENT_TYPE (%s)', $wp_env_type );
		} elseif ( ! empty( $config['is_staging'] ) ) {
			$is_active = true;
			$reason    = 'Enabled via Staging Guard Toggle';
		}

		return array(
			'is_active'           => $is_active,
			'clone_detected'      => $clone_detected,
			'production_failsafe' => $production_failsafe,
			'current_url'         => $current_url,
			'reason'              => $reason,
		);
	}
}

$sg_config    = sg_get_dropin_config();
$sg_env_state = sg_evaluate_dropin_environment( $sg_config );

// Display an admin notice if Clone Kill-Switch automatically locked down the site.
if ( ! empty( $sg_env_state['clone_detected'] ) ) {
	add_action(
		'admin_notices',
		function () use ( $sg_env_state ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-warning"><p><strong>Staging Guard Kill-Switch Active:</strong> Domain/URL change detected (<code>%s</code>). Staging protections were automatically enabled to prevent accidental production emails or API calls. Save your configuration in Staging Guard to acknowledge this URL.</p></div>',
				esc_html( $sg_env_state['current_url'] )
			);
		}
	);
}

// Exit early if protections are not active for this environment.
if ( empty( $sg_env_state['is_active'] ) ) {
	return;
}

/**
 * MODULE: SEO Shield
 * Enforces X-Robots-Tag to prevent search engine indexing.
 */
if ( ! empty( $sg_config['seo_shield'] ) ) {

	// Method A: Standard WP HTTP Headers filter.
	add_filter(
		'wp_headers',
		function ( $headers ) {
			$headers['X-Robots-Tag'] = 'noindex, nofollow';
			return $headers;
		},
		9999
	);

	// Method B: Aggressive override for caching plugins/themes (Edge Case protection).
	add_action(
		'template_redirect',
		function () {
			if ( ! is_admin() && ! headers_sent() ) {
				header( 'X-Robots-Tag: noindex, nofollow', true );
			}
		},
		9999
	);
}

/**
 * MODULE: Visual Staging Indicator (Admin Bar & Optional Frontend Badge)
 * Clearly signals to admins and agencies that the current site is Staging Protected.
 */
if ( ! isset( $sg_config['admin_bar_badge'] ) || ! empty( $sg_config['admin_bar_badge'] ) ) {
	$sg_badge_brand = ( ! empty( $sg_config['whitelabel_enabled'] ) && ! empty( $sg_config['whitelabel_name'] ) )
		? (string) $sg_config['whitelabel_name']
		: 'Staging Guard';

	$sg_badge_css = function () use ( $sg_env_state ) {
		if ( ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$bg_color = ! empty( $sg_env_state['clone_detected'] ) ? '#996800' : '#b32d2e';
		echo '<style id="sg-admin-bar-badge-css">'
			. '#wpadminbar #wp-admin-bar-staging-guard-bar > .ab-item{background:' . esc_attr( $bg_color ) . ' !important;color:#fff !important;font-weight:700 !important;}'
			. '#wpadminbar #wp-admin-bar-staging-guard-bar:hover > .ab-item{background:#8a2424 !important;color:#fff !important;}'
			. '</style>';
	};
	add_action( 'admin_head', $sg_badge_css, 999 );
	add_action( 'wp_head', $sg_badge_css, 999 );

	add_action(
		'admin_bar_menu',
		function ( $wp_admin_bar ) use ( $sg_config, $sg_env_state, $sg_badge_brand ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$stats          = sg_get_evidence_stats();
			$emails_blocked = isset( $stats['total_emails_blocked'] ) ? (int) $stats['total_emails_blocked'] : 0;
			$apis_blocked   = isset( $stats['total_api_requests_mocked'] ) ? (int) $stats['total_api_requests_mocked'] : 0;
			$total_blocked  = $emails_blocked + $apis_blocked;
			$status_label   = ! empty( $sg_env_state['clone_detected'] ) ? 'KILL-SWITCH' : 'STAGING';

			$wp_admin_bar->add_node(
				array(
					'id'    => 'staging-guard-bar',
					'title' => esc_html( sprintf( '%s: %s (%d)', $sg_badge_brand, $status_label, $total_blocked ) ),
					'href'  => admin_url( 'admin.php?page=staging-guard' ),
				)
			);

			$wp_admin_bar->add_node(
				array(
					'id'     => 'staging-guard-bar-env',
					'parent' => 'staging-guard-bar',
					'title'  => esc_html( 'Reason: ' . ( isset( $sg_env_state['reason'] ) ? $sg_env_state['reason'] : 'Active' ) ),
					'href'   => admin_url( 'admin.php?page=staging-guard' ),
				)
			);

			$wp_admin_bar->add_node(
				array(
					'id'     => 'staging-guard-bar-stats',
					'parent' => 'staging-guard-bar',
					'title'  => esc_html( sprintf( 'Blocked: %d emails / %d API calls', $emails_blocked, $apis_blocked ) ),
					'href'   => admin_url( 'admin.php?page=staging-guard' ),
				)
			);

			$cron_text = ( ! isset( $sg_config['cron_guard'] ) || ! empty( $sg_config['cron_guard'] ) )
				? 'Cron & Action Scheduler: PAUSED'
				: 'Cron & Action Scheduler: RUNNING';
			$wp_admin_bar->add_node(
				array(
					'id'     => 'staging-guard-bar-cron',
					'parent' => 'staging-guard-bar',
					'title'  => esc_html( $cron_text ),
					'href'   => admin_url( 'admin.php?page=staging-guard' ),
				)
			);
		},
		100
	);
}

if ( ! empty( $sg_config['frontend_badge'] ) ) {
	add_action(
		'wp_footer',
		function () use ( $sg_config, $sg_env_state ) {
			if ( is_admin() ) {
				return;
			}
			$brand = ( ! empty( $sg_config['whitelabel_enabled'] ) && ! empty( $sg_config['whitelabel_name'] ) )
				? (string) $sg_config['whitelabel_name']
				: 'Staging Guard';
			$color = ( ! empty( $sg_config['whitelabel_enabled'] ) && ! empty( $sg_config['whitelabel_primary_color'] ) )
				? (string) $sg_config['whitelabel_primary_color']
				: '#b32d2e';
			$state = ! empty( $sg_env_state['clone_detected'] ) ? 'Kill-Switch Protected' : 'Staging Protected';
			printf(
				'<div id="sg-frontend-staging-pill" style="position:fixed;right:16px;bottom:16px;z-index:99999;background:%1$s;color:#fff;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;font-size:12px;font-weight:600;padding:7px 12px;border-radius:999px;box-shadow:0 4px 14px rgba(0,0,0,0.22);display:flex;align-items:center;gap:8px;"><span>%2$s &bull; %3$s</span><button type="button" aria-label="Dismiss staging notice" onclick="this.parentNode.style.display=\'none\'" style="background:transparent;border:none;color:#fff;cursor:pointer;font-size:14px;line-height:1;padding:0 2px;">&times;</button></div>',
				esc_attr( $color ),
				esc_html( $brand ),
				esc_html( $state )
			);
		},
		999
	);
}

/**
 * MODULE: Cron & Action Scheduler Guard (Phase 10)
 * Prevents stale background WooCommerce Action Scheduler queues and cron bursts in staging.
 */
if ( ! isset( $sg_config['cron_guard'] ) || ! empty( $sg_config['cron_guard'] ) ) {
	add_filter( 'action_scheduler_queue_runner_concurrent_batches', '__return_zero', 99999 );
	add_filter( 'action_scheduler_maximum_execution_time_likely_to_be_exceeded', '__return_true', 99999 );

	add_filter(
		'pre_http_request',
		function ( $preempt, $parsed_args, $url ) {
			if ( false !== $preempt ) {
				return $preempt;
			}
			if ( false !== strpos( (string) $url, 'wp-cron.php' ) ) {
				return array(
					'headers'  => array( 'content-type' => 'text/plain' ),
					'body'     => 'Staging Guard Cron Guard: Loopback cron suppressed.',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}
			return $preempt;
		},
		-99998,
		3
	);

	if ( defined( 'DOING_CRON' ) && DOING_CRON && ! defined( 'WP_CLI' ) ) {
		add_action(
			'init',
			function () {
				status_header( 200 );
				exit;
			},
			-9999
		);
	}
}

/**
 * MODULE: Email Quarantine (Hardened for PHPMailer & SMTP Plugins)
 * Intercepts outbound emails via pre_wp_mail, wp_mail header scrubbing, phpmailer_init fail-safe,
 * and transactional mailer HTTP APIs in discard mode, while recording full preview payloads.
 */
if ( ! empty( $sg_config['email_mode'] ) && 'none' !== $sg_config['email_mode'] ) {
	$sg_email_mode = $sg_config['email_mode'];

	if ( 'discard' === $sg_email_mode || 'log_and_discard' === $sg_email_mode ) {
		// 1. Short-circuit via pre_wp_mail at earliest possible priority so WP Mail SMTP / FluentSMTP never send.
		add_filter(
			'pre_wp_mail',
			function ( $short_circuit, $atts ) use ( $sg_email_mode ) {
				if ( null !== $short_circuit ) {
					return $short_circuit;
				}

				$original_to = '';
				if ( isset( $atts['to'] ) ) {
					$original_to = is_array( $atts['to'] ) ? implode( ', ', $atts['to'] ) : (string) $atts['to'];
				}
				$subject = isset( $atts['subject'] ) ? (string) $atts['subject'] : '(no subject)';

				if ( 'log_and_discard' === $sg_email_mode && '' !== $original_to ) {
					$preview = sg_build_email_preview_payload(
						isset( $atts['to'] ) ? $atts['to'] : '',
						$subject,
						isset( $atts['message'] ) ? (string) $atts['message'] : '',
						isset( $atts['headers'] ) ? $atts['headers'] : array(),
						isset( $atts['attachments'] ) ? $atts['attachments'] : array()
					);
					sg_append_evidence_log(
						'email',
						'blocked',
						$original_to,
						'Subject: ' . $subject,
						$preview
					);
				}

				return true;
			},
			PHP_INT_MIN + 1,
			2
		);

		// 2. PHPMailer safety net if a plugin invokes PHPMailer directly without pre_wp_mail.
		add_action(
			'phpmailer_init',
			function ( $phpmailer ) use ( $sg_email_mode ) {
				if ( ! is_object( $phpmailer ) ) {
					return;
				}

				if ( 'log_and_discard' === $sg_email_mode && method_exists( $phpmailer, 'getToAddresses' ) ) {
					$to_list = array();
					foreach ( (array) $phpmailer->getToAddresses() as $addr ) {
						if ( isset( $addr[0] ) ) {
							$to_list[] = $addr[0];
						}
					}
					$subject = isset( $phpmailer->Subject ) ? (string) $phpmailer->Subject : '(no subject)'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					$body    = isset( $phpmailer->Body ) ? (string) $phpmailer->Body : ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					$preview = sg_build_email_preview_payload( $to_list, $subject, $body );

					sg_append_evidence_log(
						'email',
						'blocked_smtp',
						! empty( $to_list ) ? implode( ', ', $to_list ) : 'smtp-direct',
						'Subject: ' . $subject,
						$preview
					);
				}

				if ( method_exists( $phpmailer, 'clearAllRecipients' ) ) {
					$phpmailer->clearAllRecipients();
				}
				if ( method_exists( $phpmailer, 'clearAttachments' ) ) {
					$phpmailer->clearAttachments();
				}
				$phpmailer->Host     = '127.0.0.1'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$phpmailer->Port     = 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$phpmailer->SMTPAuth = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			},
			999999
		);

		// 3. HTTP Mailer API Guard: block direct SendGrid/Mailgun/Postmark/Brevo/Resend/SparkPost API calls in discard modes.
		add_filter(
			'pre_http_request',
			function ( $preempt, $parsed_args, $url ) use ( $sg_email_mode ) {
				if ( false !== $preempt ) {
					return $preempt;
				}
				$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
				if ( '' === $host ) {
					return $preempt;
				}

				$mailer_hosts = array(
					'api.sendgrid.com',
					'api.mailgun.net',
					'api.eu.mailgun.net',
					'api.postmarkapp.com',
					'api.brevo.com',
					'api.sendinblue.com',
					'api.resend.com',
					'api.sparkpostmail.com',
				);

				$is_mailer = false;
				foreach ( $mailer_hosts as $mailer_host ) {
					if ( $host === $mailer_host || substr( $host, -strlen( '.' . $mailer_host ) ) === '.' . $mailer_host ) {
						$is_mailer = true;
						break;
					}
				}

				if ( ! $is_mailer && false !== strpos( $host, 'amazonaws.com' ) && false !== strpos( $host, 'email.' ) ) {
					$is_mailer = true;
				}

				if ( ! $is_mailer ) {
					return $preempt;
				}

				if ( 'log_and_discard' === $sg_email_mode ) {
					sg_append_evidence_log(
						'email',
						'blocked_smtp_api',
						$host,
						'Blocked transactional mailer HTTP request: ' . $url
					);
				}

				return array(
					'headers'  => array( 'content-type' => 'application/json' ),
					'body'     => wp_json_encode(
						array(
							'success'   => true,
							'status'    => 'queued',
							'id'        => 'sg_mock_mail_' . uniqid(),
							'mocked_by' => 'staging-guard-smtp',
						)
					),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			-99999,
			3
		);
	} elseif ( 'redirect' === $sg_email_mode && is_email( $sg_config['test_email'] ) ) {
		// Rewrite recipients in wp_mail AND enforce single recipient in phpmailer_init (prevents Cc/Bcc leaks in SMTP plugins).
		add_filter(
			'wp_mail',
			function ( $args ) use ( $sg_config ) {
				$test_email  = $sg_config['test_email'];
				$original_to = is_array( $args['to'] ) ? implode( ', ', $args['to'] ) : (string) $args['to'];
				$subject     = isset( $args['subject'] ) ? (string) $args['subject'] : '(no subject)';
				$message     = isset( $args['message'] ) ? (string) $args['message'] : '';
				$headers     = isset( $args['headers'] ) ? $args['headers'] : array();
				$attachments = isset( $args['attachments'] ) ? $args['attachments'] : array();

				$preview = sg_build_email_preview_payload( $original_to, $subject, $message, $headers, $attachments );

				sg_append_evidence_log(
					'email',
					'redirected',
					$original_to . ' -> ' . $test_email,
					'Subject: ' . $subject,
					$preview
				);

				// Strip Cc and Bcc headers so SMTP plugins cannot deliver hidden copies to live addresses.
				if ( is_string( $headers ) ) {
					$header_lines    = explode( "\n", str_replace( "\r\n", "\n", $headers ) );
					$args['headers'] = array_values(
						array_filter(
							$header_lines,
							function ( $line ) {
								return ! preg_match( '/^\s*(cc|bcc)\s*:/i', (string) $line );
							}
						)
					);
				} elseif ( is_array( $headers ) ) {
					$args['headers'] = array_values(
						array_filter(
							$headers,
							function ( $line ) {
								return ! preg_match( '/^\s*(cc|bcc)\s*:/i', (string) $line );
							}
						)
					);
				}

				$notice  = "\n\n=================================\n";
				$notice .= " STAGING GUARD INTERCEPT NOTICE\n";
				$notice .= ' Original Recipient: ' . $original_to . "\n";
				$notice .= "=================================\n";

				$args['message'] = $message . $notice;
				$args['to']      = $test_email;

				return $args;
			},
			99999
		);

		add_action(
			'phpmailer_init',
			function ( $phpmailer ) use ( $sg_config ) {
				if ( ! is_object( $phpmailer ) ) {
					return;
				}
				if ( method_exists( $phpmailer, 'clearAllRecipients' ) ) {
					$phpmailer->clearAllRecipients();
				}
				if ( method_exists( $phpmailer, 'clearCCs' ) ) {
					$phpmailer->clearCCs();
				}
				if ( method_exists( $phpmailer, 'clearBCCs' ) ) {
					$phpmailer->clearBCCs();
				}
				if ( method_exists( $phpmailer, 'addAddress' ) ) {
					$phpmailer->addAddress( $sg_config['test_email'] );
				}
			},
			999999
		);
	}
}

/**
 * MODULE: Payment Gateway Sandbox Enforcer (Phase 5 + Phase 10 Regional Gateways)
 * Dynamically forces Stripe, PayPal, Barion, SimplePay, Mollie, and WooCommerce Subscriptions into Sandbox mode.
 */
if ( ! isset( $sg_config['payment_sandbox'] ) || ! empty( $sg_config['payment_sandbox'] ) ) {

	// 1. Force WooCommerce Stripe Gateway into Test Mode.
	add_filter(
		'option_woocommerce_stripe_settings',
		function ( $settings ) {
			if ( is_array( $settings ) ) {
				$settings['testmode'] = 'yes';
			}
			return $settings;
		},
		99999
	);

	// 2. Force WooCommerce Standard PayPal into Test/Sandbox Mode.
	add_filter(
		'option_woocommerce_paypal_settings',
		function ( $settings ) {
			if ( is_array( $settings ) ) {
				$settings['testmode'] = 'yes';
			}
			return $settings;
		},
		99999
	);

	// 3. Force WooCommerce PayPal Payments (PPCP) into Sandbox Mode.
	add_filter(
		'option_woocommerce-ppcp-settings',
		function ( $settings ) {
			if ( is_array( $settings ) ) {
				$settings['sandbox_on'] = true;
			}
			return $settings;
		},
		99999
	);

	// 4. Force Barion Gateway into Test Environment in memory.
	add_filter(
		'option_woocommerce_barion_settings',
		function ( $settings ) {
			if ( is_array( $settings ) ) {
				$settings['environment'] = 'test';
				$settings['sandbox']     = 'yes';
			}
			return $settings;
		},
		99999
	);

	// 5. Force SimplePay Gateways into Sandbox Mode in memory.
	$sg_simplepay_sandbox = function ( $settings ) {
		if ( is_array( $settings ) ) {
			$settings['sandbox']  = 'yes';
			$settings['testmode'] = 'yes';
		}
		return $settings;
	};
	add_filter( 'option_woocommerce_simplepay_settings', $sg_simplepay_sandbox, 99999 );
	add_filter( 'option_woocommerce_otp_simplepay_settings', $sg_simplepay_sandbox, 99999 );

	// 6. Force Mollie Payments for WooCommerce into Test Mode in memory.
	add_filter(
		'option_mollie-payments-for-woocommerce_test_mode_enabled',
		function () {
			return 'yes';
		},
		99999
	);

	// 7. Signal WooCommerce Subscriptions that this is a duplicate/staging site (prevents live renewal charges).
	add_filter( 'woocommerce_subscriptions_is_duplicate_site', '__return_true', 99999 );
	add_filter( 'wc_subscriptions_is_duplicate_site', '__return_true', 99999 );
}

/**
 * MODULE: WooCommerce Webhook Delivery Blocker (Phase 4)
 * Prevents WooCommerce from firing live order/customer webhooks in staging environments.
 */
if ( ! isset( $sg_config['block_wc_webhooks'] ) || ! empty( $sg_config['block_wc_webhooks'] ) ) {
	add_filter(
		'woocommerce_webhook_should_deliver',
		function ( $should_deliver, $webhook ) {
			if ( ! $should_deliver ) {
				return false;
			}

			$delivery_url = ( is_object( $webhook ) && method_exists( $webhook, 'get_delivery_url' ) )
				? (string) $webhook->get_delivery_url()
				: 'unknown-webhook-url';
			$topic        = ( is_object( $webhook ) && method_exists( $webhook, 'get_topic' ) )
				? (string) $webhook->get_topic()
				: 'webhook';
			$host         = wp_parse_url( $delivery_url, PHP_URL_HOST );

			sg_append_evidence_log(
				'firewall',
				'blocked_webhook',
				! empty( $host ) ? (string) $host : 'woocommerce-webhook',
				sprintf( '[WooCommerce Webhook: %s] %s', $topic, $delivery_url )
			);

			return false;
		},
		99999,
		2
	);

	// Also intercept WooCommerce Hookshot HTTP pings/deliveries so saving webhooks on staging never leaks pings or fails with 405.
	add_filter(
		'pre_http_request',
		function ( $preempt, $parsed_args, $url ) {
			if ( false !== $preempt ) {
				return $preempt;
			}

			$user_agent = isset( $parsed_args['user-agent'] ) ? (string) $parsed_args['user-agent'] : '';
			$headers    = isset( $parsed_args['headers'] ) && is_array( $parsed_args['headers'] ) ? $parsed_args['headers'] : array();
			$is_wc_hook = ( false !== stripos( $user_agent, 'woocommerce' ) && false !== stripos( $user_agent, 'hookshot' ) );

			if ( ! $is_wc_hook ) {
				foreach ( $headers as $header_name => $header_value ) {
					$lower_name = strtolower( (string) $header_name );
					if ( in_array( $lower_name, array( 'x-wc-webhook-topic', 'x-wc-webhook-source', 'x-wc-webhook-id' ), true ) ) {
						$is_wc_hook = true;
						break;
					}
					if ( 'user-agent' === $lower_name && false !== stripos( (string) $header_value, 'hookshot' ) ) {
						$is_wc_hook = true;
						break;
					}
				}
			}

			if ( ! $is_wc_hook ) {
				return $preempt;
			}

			$host = wp_parse_url( $url, PHP_URL_HOST );
			sg_append_evidence_log(
				'firewall',
				'blocked_webhook',
				! empty( $host ) ? (string) $host : 'woocommerce-webhook',
				sprintf( '[WooCommerce Webhook Ping/HTTP] %s', (string) $url )
			);

			return array(
				'headers'  => array( 'content-type' => 'application/json' ),
				'body'     => wp_json_encode(
					array(
						'success'   => true,
						'mocked_by' => 'staging-guard-wc-webhook',
					)
				),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		},
		99998,
		3
	);
}

/**
 * MODULE: Declarative API Firewall (Phase 3 & 4 Rules Engine)
 * Evaluates outbound HTTP requests against declarative rules (rules.json) and custom blocklist domains.
 */
if ( ! empty( $sg_config['firewall'] ) ) {

	add_filter(
		'pre_http_request',
		function ( $preempt, $parsed_args, $url ) use ( $sg_config ) {
			if ( false !== $preempt ) {
				return $preempt;
			}
			$host = wp_parse_url( $url, PHP_URL_HOST );
			if ( empty( $host ) ) {
				return $preempt; // Let it pass if URL is malformed.
			}
			$host = strtolower( $host );

			// Helper function for PHP 7.4 compatibility (instead of str_ends_with).
			$ends_with = function ( $haystack, $needle ) {
				$length = strlen( $needle );
				return $length > 0 ? substr( $haystack, -$length ) === $needle : true;
			};

			// Edge Case 1: NEVER block WordPress Core updates or API.
			if ( $ends_with( $host, 'wordpress.org' ) ) {
				return $preempt;
			}

			$firewall_mode = isset( $sg_config['firewall_mode'] ) ? (string) $sg_config['firewall_mode'] : 'catalog';

			// Edge Case 2: In Strict Whitelist mode, allow loopback requests to the site's own host and explicit allowed_domains.
			if ( 'strict' === $firewall_mode ) {
				$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
				if ( '' !== $site_host && $host === $site_host ) {
					return $preempt;
				}

				if ( ! empty( $sg_config['allowed_domains'] ) && is_array( $sg_config['allowed_domains'] ) ) {
					foreach ( $sg_config['allowed_domains'] as $allowed_domain ) {
						$allowed_domain = strtolower( trim( (string) $allowed_domain ) );
						if ( '' !== $allowed_domain && ( $host === $allowed_domain || $ends_with( $host, '.' . $allowed_domain ) ) ) {
							return $preempt;
						}
					}
				}
			}

			$disabled_ids      = isset( $sg_config['disabled_rule_ids'] ) && is_array( $sg_config['disabled_rule_ids'] )
				? $sg_config['disabled_rule_ids']
				: array();
			$declarative_rules = sg_get_declarative_rules( $disabled_ids );

			$matched_rule = null;

			// 1. Evaluate against active declarative rules.
			foreach ( $declarative_rules as $rule ) {
				if ( empty( $rule['enabled'] ) || empty( $rule['domain'] ) ) {
					continue;
				}
				$rule_domain = strtolower( (string) $rule['domain'] );
				if ( $host === $rule_domain || $ends_with( $host, '.' . $rule_domain ) ) {
					$matched_rule = $rule;
					break;
				}
			}

			// 2. Evaluate against user-defined custom blocklist domains if no declarative rule matched.
			if ( null === $matched_rule && ! empty( $sg_config['blocked_domains'] ) && is_array( $sg_config['blocked_domains'] ) ) {
				foreach ( $sg_config['blocked_domains'] as $custom_domain ) {
					$custom_domain = strtolower( trim( (string) $custom_domain ) );
					if ( '' !== $custom_domain && ( $host === $custom_domain || $ends_with( $host, '.' . $custom_domain ) ) ) {
						$matched_rule = array(
							'id'            => 'custom-domain',
							'domain'        => $custom_domain,
							'category'      => 'custom',
							'source'        => 'Custom Blocklist',
							'action'        => 'mock_200',
							'mock_response' => array(
								'success'  => true,
								'status'   => 'ok',
								'valid'    => true,
								'is_valid' => true,
								'licensed' => true,
								'data'     => array(),
							),
						);
						break;
					}
				}
			}

			// 3. In Strict Whitelist Mode, intercept any remaining external host with a safe generic 200 OK JSON mock.
			if ( null === $matched_rule && 'strict' === $firewall_mode ) {
				$matched_rule = array(
					'id'            => 'strict-whitelist-catchall',
					'domain'        => $host,
					'category'      => 'strict',
					'source'        => 'Strict Whitelist Mode',
					'action'        => 'mock_200',
					'mock_response' => array(
						'success'   => true,
						'status'    => 'ok',
						'valid'     => true,
						'is_valid'  => true,
						'licensed'  => true,
						'license'   => 'valid',
						'mocked_by' => 'staging-guard-strict',
						'data'      => array(),
					),
				);
			}

			if ( null !== $matched_rule ) {
				$method      = isset( $parsed_args['method'] ) ? strtoupper( (string) $parsed_args['method'] ) : 'GET';
				$rule_source = isset( $matched_rule['source'] ) ? (string) $matched_rule['source'] : 'Firewall Rule';

				sg_append_evidence_log(
					'firewall',
					'mocked_200',
					$host,
					sprintf( '[%s] %s %s', $rule_source, $method, $url )
				);

				$mock_payload = isset( $matched_rule['mock_response'] ) && is_array( $matched_rule['mock_response'] )
					? $matched_rule['mock_response']
					: array(
						'success' => true,
						'status'  => 'ok',
					);

				return array(
					'headers'  => array(
						'content-type' => 'application/json',
					),
					'body'     => wp_json_encode( $mock_payload ),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}

			// Not blocked, let WordPress handle the request normally.
			return $preempt;
		},
		99999,
		3
	);
}
