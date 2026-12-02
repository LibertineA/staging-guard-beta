<?php
/**
 * Uninstall cleanup routine for WP Staging Guard.
 *
 * Removes the deployed MU-Plugin drop-in, transients, and protected configuration directory.
 *
 * @package StagingGuard
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// 1. Remove the deployed MU-Plugin drop-in.
if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
	$sg_dropin = WPMU_PLUGIN_DIR . '/staging-guard-dropin.php';
	if ( file_exists( $sg_dropin ) ) {
		wp_delete_file( $sg_dropin );
	}
}

// 2. Remove transients.
delete_transient( 'sg_mu_plugin_copy_failed' );

// 3. Remove protected uploads/staging-guard files and directory.
$sg_upload_dir = wp_upload_dir( null, false );
if ( isset( $sg_upload_dir['basedir'] ) ) {
	$sg_dir = $sg_upload_dir['basedir'] . '/staging-guard';
	if ( is_dir( $sg_dir ) ) {
		$sg_files = array(
			$sg_dir . '/config.json',
			$sg_dir . '/rules.json',
			$sg_dir . '/evidence-log.json',
			$sg_dir . '/.htaccess',
			$sg_dir . '/index.php',
		);

		foreach ( $sg_files as $sg_file ) {
			if ( file_exists( $sg_file ) ) {
				wp_delete_file( $sg_file );
			}
		}

		// Remove directory only if it is completely empty ('.' and '..').
		$sg_remaining = scandir( $sg_dir );
		if ( is_array( $sg_remaining ) && 2 === count( $sg_remaining ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			rmdir( $sg_dir );
		}
	}
}
