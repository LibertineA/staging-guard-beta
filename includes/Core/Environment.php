<?php
/**
 * Environment Identity and Domain Kill-Switch Evaluator.
 *
 * @package StagingGuard\Core
 */

// phpcs:disable WordPress.Files.FileName

namespace StagingGuard\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Environment
 *
 * Evaluates WP_ENVIRONMENT_TYPE, site URL fingerprints, and clone kill-switch states.
 */
class Environment {

	/**
	 * Normalizes a URL into a scheme-agnostic, lowercase identity string (host + path).
	 *
	 * Handles both domain/subdomain changes (staging.example.com vs example.com)
	 * and subdirectory installs (localhost/testwp vs localhost/livewp).
	 *
	 * @param string $url Raw URL string.
	 * @return string Normalized URL identity.
	 */
	public static function normalize_url_identity( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}

		$without_scheme = preg_replace( '#^https?://#i', '', $url );
		$without_www    = preg_replace( '#^www\.#i', '', (string) $without_scheme );

		return strtolower( untrailingslashit( (string) $without_www ) );
	}

	/**
	 * Evaluates the current environment state and determines whether staging protections must run.
	 *
	 * @param array $config Configuration array loaded from config.json.
	 * @return array {
	 *     @type string $wp_env_type                   WordPress environment type (production, staging, development, local).
	 *     @type string $current_url                   Current home_url().
	 *     @type string $current_identity              Normalized current URL identity.
	 *     @type string $production_url                Configured production URL.
	 *     @type string $last_known_url                Last saved home_url() when config was updated.
	 *     @type string $environment_mode              Configured mode: auto, staging, or production.
	 *     @type bool   $kill_switch_enabled           Whether domain clone kill-switch is active.
	 *     @type bool   $clone_detected                Whether an unexpected URL change (clone) was detected.
	 *     @type bool   $production_failsafe_triggered Whether protections were auto-disabled on production URL.
	 *     @type bool   $effective_is_staging          Final decision whether Staging Guard protections are active.
	 *     @type string $protection_reason             Human-readable explanation of the active state.
	 * }
	 */
	public static function evaluate( array $config ) {
		$current_url         = function_exists( 'home_url' ) ? home_url() : '';
		$current_identity    = self::normalize_url_identity( $current_url );
		$production_url      = isset( $config['production_url'] ) ? trim( (string) $config['production_url'] ) : '';
		$production_identity = self::normalize_url_identity( $production_url );
		$last_known_url      = isset( $config['last_known_url'] ) ? trim( (string) $config['last_known_url'] ) : '';
		$last_known_identity = self::normalize_url_identity( $last_known_url );

		$wp_env_type = function_exists( 'wp_get_environment_type' )
			? wp_get_environment_type()
			: 'production';

		$allowed_modes    = array( 'auto', 'staging', 'production' );
		$raw_mode         = isset( $config['environment_mode'] ) ? (string) $config['environment_mode'] : 'auto';
		$environment_mode = in_array( $raw_mode, $allowed_modes, true ) ? $raw_mode : 'auto';

		$kill_switch_enabled = isset( $config['kill_switch_enabled'] )
			? (bool) $config['kill_switch_enabled']
			: true;

		// Detect unexpected domain/path change (cloning from known URL or non-matching production URL).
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

		// Detect when a staging site has been pushed to the registered production URL.
		$production_failsafe_triggered = (
			$kill_switch_enabled &&
			'' !== $production_identity &&
			$current_identity === $production_identity &&
			'staging' !== $environment_mode
		);

		$effective_is_staging = false;
		$protection_reason    = 'Inactive (Production Environment)';

		if ( 'staging' === $environment_mode ) {
			$effective_is_staging = true;
			$protection_reason    = 'Forced Staging Mode (Manual Override)';
		} elseif ( 'production' === $environment_mode ) {
			if ( $clone_detected ) {
				$effective_is_staging = true;
				$protection_reason    = 'Kill-Switch Activated: Site URL changed from registered URL';
			} else {
				$effective_is_staging = false;
				$protection_reason    = 'Forced Production Mode (Protections Bypassed)';
			}
		} elseif ( $production_failsafe_triggered ) {
			$effective_is_staging = false;
			$protection_reason    = 'Production Fail-Safe: Current URL matches Production URL';
		} elseif ( $clone_detected ) {
			$effective_is_staging = true;
			$protection_reason    = 'Kill-Switch Activated: Cloned domain/URL detected';
		} elseif ( in_array( $wp_env_type, array( 'staging', 'development', 'local' ), true ) ) {
			$effective_is_staging = true;
			$protection_reason    = sprintf( 'Auto-Detected via WP_ENVIRONMENT_TYPE (%s)', $wp_env_type );
		} elseif ( ! empty( $config['is_staging'] ) ) {
			$effective_is_staging = true;
			$protection_reason    = 'Enabled via Staging Guard Toggle';
		}

		return array(
			'wp_env_type'                   => $wp_env_type,
			'current_url'                   => $current_url,
			'current_identity'              => $current_identity,
			'production_url'                => $production_url,
			'last_known_url'                => $last_known_url,
			'environment_mode'              => $environment_mode,
			'kill_switch_enabled'           => $kill_switch_enabled,
			'clone_detected'                => $clone_detected,
			'production_failsafe_triggered' => $production_failsafe_triggered,
			'effective_is_staging'          => $effective_is_staging,
			'protection_reason'             => $protection_reason,
		);
	}
}
