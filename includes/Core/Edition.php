<?php
/**
 * Edition Tiering and Commercial Licensing Manager (Freemius / EDD Ready).
 *
 * @package StagingGuard\Core
 */

// phpcs:disable WordPress.Files.FileName

namespace StagingGuard\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Edition
 *
 * Determines the active product tier (free, pro, agency) and gates commercial features.
 */
class Edition {

	/**
	 * Returns the current active product tier ('free', 'pro', or 'agency').
	 *
	 * Integrates automatically with Freemius SDK (`sg_fs()`) if loaded,
	 * or falls back to the `SG_EDITION` constant defined at build time.
	 *
	 * @return string
	 */
	public static function get_tier() {
		// 1. Check Freemius SDK integration if present (called dynamically to avoid static-analysis undefined-function warnings).
		if ( function_exists( 'sg_fs' ) ) {
			$freemius = call_user_func( 'sg_fs' );
			if ( is_object( $freemius ) && method_exists( $freemius, 'can_use_premium_code' ) ) {
				if ( $freemius->can_use_premium_code() ) {
					return 'pro';
				}
				return 'free';
			}
		}

		// 2. Check build-time constant SG_EDITION.
		$tier = defined( 'SG_EDITION' ) ? strtolower( (string) SG_EDITION ) : 'agency';
		if ( ! in_array( $tier, array( 'free', 'pro', 'agency' ), true ) ) {
			$tier = 'agency';
		}

		/**
		 * Filters the active Staging Guard edition tier (e.g., for EDD Software Licensing).
		 *
		 * @param string $tier Current tier ('free', 'pro', or 'agency').
		 */
		return (string) apply_filters( 'staging_guard_edition_tier', $tier );
	}

	/**
	 * Checks whether Pro or Agency features are unlocked.
	 *
	 * @return bool
	 */
	public static function is_pro() {
		$tier = self::get_tier();
		return in_array( $tier, array( 'pro', 'agency' ), true );
	}

	/**
	 * Checks whether Agency-tier features (Hub & White-Labeling) are unlocked.
	 *
	 * @return bool
	 */
	public static function is_agency() {
		return 'agency' === self::get_tier();
	}

	/**
	 * Returns the structured edition metadata and feature capability map for the React UI.
	 *
	 * @return array
	 */
	public static function get_info() {
		$tier      = self::get_tier();
		$is_pro    = self::is_pro();
		$is_agency = self::is_agency();

		return array(
			'tier'         => $tier,
			'is_pro'       => $is_pro,
			'is_agency'    => $is_agency,
			'label'        => strtoupper( $tier ) . ' EDITION',
			'capabilities' => array(
				'seo_shield'        => true,
				'email_quarantine'  => true,
				'evidence_log'      => true,
				'license_firewall'  => true,
				'payment_sandbox'   => $is_pro,
				'extended_firewall' => $is_pro,
				'preflight_scanner' => $is_pro,
				'gdpr_sanitizer'    => $is_pro,
				'agency_hub'        => $is_pro,
				'whitelabel'        => $is_pro,
			),
		);
	}
}
