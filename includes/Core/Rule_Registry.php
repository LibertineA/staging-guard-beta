<?php
/**
 * Declarative Firewall Rules Registry and Schema Manager.
 *
 * @package StagingGuard\Core
 */

// phpcs:disable WordPress.Files.FileName

namespace StagingGuard\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Rule_Registry
 *
 * Manages the declarative API firewall rule database (rules.json) with vendor source,
 * category, verification state, and custom mock payloads.
 */
class Rule_Registry {

	/**
	 * Schema version of the declarative rule catalog.
	 *
	 * @var string
	 */
	public const SCHEMA_VERSION = '1.2.0';

	/**
	 * Returns the baseline declarative firewall rules catalog (Phase 3 & Phase 4).
	 *
	 * @return array
	 */
	public static function get_default_rules() {
		$standard_license_mock = array(
			'success'  => true,
			'status'   => 'ok',
			'valid'    => true,
			'is_valid' => true,
			'licensed' => true,
			'license'  => 'valid',
			'data'     => array(),
		);

		return array(
			// --- CATEGORY: LICENSE SERVERS ---
			array(
				'id'            => 'elementor-pro-license',
				'domain'        => 'my.elementor.com',
				'category'      => 'license',
				'source'        => 'Elementor Pro',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-16',
				'enabled'       => true,
				'mock_response' => array_merge(
					$standard_license_mock,
					array(
						'license'      => 'valid',
						'expires'      => 'lifetime',
						'subscription' => 'active',
						'features'     => array(),
					)
				),
			),
			array(
				'id'            => 'freemius-licensing-api',
				'domain'        => 'api.freemius.com',
				'category'      => 'license',
				'source'        => 'Freemius SDK',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-16',
				'enabled'       => true,
				'mock_response' => $standard_license_mock,
			),
			array(
				'id'            => 'acf-pro-license',
				'domain'        => 'api.advancedcustomfields.com',
				'category'      => 'license',
				'source'        => 'Advanced Custom Fields Pro',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-16',
				'enabled'       => true,
				'mock_response' => $standard_license_mock,
			),
			array(
				'id'            => 'wpmudev-hub-api',
				'domain'        => 'wpmu.dev',
				'category'      => 'license',
				'source'        => 'WPMU DEV Dashboard',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-16',
				'enabled'       => true,
				'mock_response' => $standard_license_mock,
			),
			array(
				'id'            => 'wpmudev-legacy-api',
				'domain'        => 'wpmudev.com',
				'category'      => 'license',
				'source'        => 'WPMU DEV (Legacy)',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-16',
				'enabled'       => true,
				'mock_response' => $standard_license_mock,
			),
			array(
				'id'            => 'wp-rocket-license',
				'domain'        => 'api.wp-rocket.me',
				'category'      => 'license',
				'source'        => 'WP Rocket',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-16',
				'enabled'       => true,
				'mock_response' => $standard_license_mock,
			),
			array(
				'id'            => 'updraftplus-premium',
				'domain'        => 'api.updraftplus.com',
				'category'      => 'license',
				'source'        => 'UpdraftPlus Premium',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-16',
				'enabled'       => true,
				'mock_response' => $standard_license_mock,
			),
			array(
				'id'            => 'monsterinsights-pro',
				'domain'        => 'api.monsterinsights.com',
				'category'      => 'license',
				'source'        => 'MonsterInsights Pro',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-16',
				'enabled'       => true,
				'mock_response' => $standard_license_mock,
			),
			array(
				'id'            => 'wordfence-central-api',
				'domain'        => 'api.wordfence.com',
				'category'      => 'license',
				'source'        => 'Wordfence Security',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-16',
				'enabled'       => true,
				'mock_response' => $standard_license_mock,
			),
			array(
				'id'            => 'smush-pro-api',
				'domain'        => 'api.smushit.com',
				'category'      => 'license',
				'source'        => 'Smush Pro Image Optimizer',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-16',
				'enabled'       => true,
				'mock_response' => $standard_license_mock,
			),

			// --- CATEGORY: AI PROVIDERS (Phase 4) ---
			array(
				'id'            => 'openai-api-mock',
				'domain'        => 'api.openai.com',
				'category'      => 'ai',
				'source'        => 'OpenAI API (ChatGPT / Embeddings)',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-16',
				'enabled'       => true,
				'mock_response' => array(
					'id'      => 'chatcmpl-sg-mock',
					'object'  => 'chat.completion',
					'model'   => 'gpt-4o-mini-staging-mock',
					'choices' => array(
						array(
							'index'         => 0,
							'message'       => array(
								'role'    => 'assistant',
								'content' => '[Staging Guard Mocked OpenAI Response — Zero tokens billed]',
							),
							'finish_reason' => 'stop',
						),
					),
					'usage'   => array(
						'prompt_tokens'     => 0,
						'completion_tokens' => 0,
						'total_tokens'      => 0,
					),
				),
			),
			array(
				'id'            => 'anthropic-claude-api-mock',
				'domain'        => 'api.anthropic.com',
				'category'      => 'ai',
				'source'        => 'Anthropic Claude API',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-16',
				'enabled'       => true,
				'mock_response' => array(
					'id'          => 'msg_sg_mock',
					'type'        => 'message',
					'role'        => 'assistant',
					'model'       => 'claude-staging-mock',
					'stop_reason' => 'end_turn',
					'content'     => array(
						array(
							'type' => 'text',
							'text' => '[Staging Guard Mocked Anthropic Response — Zero tokens billed]',
						),
					),
					'usage'       => array(
						'input_tokens'  => 0,
						'output_tokens' => 0,
					),
				),
			),

			// --- CATEGORY: WEBHOOKS & AUTOMATION (Phase 4) ---
			array(
				'id'            => 'slack-incoming-webhooks',
				'domain'        => 'hooks.slack.com',
				'category'      => 'webhook',
				'source'        => 'Slack Incoming Webhooks',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-16',
				'enabled'       => true,
				'mock_response' => array(
					'ok'        => true,
					'mocked_by' => 'staging-guard',
				),
			),
			array(
				'id'            => 'zapier-automation-webhooks',
				'domain'        => 'hooks.zapier.com',
				'category'      => 'webhook',
				'source'        => 'Zapier Automation Webhooks',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-16',
				'enabled'       => true,
				'mock_response' => array(
					'status'    => 'success',
					'attempt'   => 'sg-mock',
					'mocked_by' => 'staging-guard',
				),
			),
			array(
				'id'            => 'make-integromat-webhooks',
				'domain'        => 'make.com',
				'category'      => 'webhook',
				'source'        => 'Make.com (Integromat) Webhooks',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-16',
				'enabled'       => true,
				'mock_response' => array(
					'accepted'  => true,
					'mocked_by' => 'staging-guard',
				),
			),

			// --- CATEGORY: TRACKING & MARKETING (Phase 4) ---
			array(
				'id'            => 'google-analytics-mp',
				'domain'        => 'www.google-analytics.com',
				'category'      => 'tracking',
				'source'        => 'Google Analytics Measurement Protocol',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-16',
				'enabled'       => true,
				'mock_response' => array(
					'status'    => 'ok',
					'mocked_by' => 'staging-guard',
				),
			),
			array(
				'id'            => 'hubspot-tracking-api',
				'domain'        => 'api.hubapi.com',
				'category'      => 'tracking',
				'source'        => 'HubSpot Marketing & CRM API',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-16',
				'enabled'       => true,
				'mock_response' => array(
					'status'    => 'ok',
					'mocked_by' => 'staging-guard',
				),
			),
			array(
				'id'            => 'mailchimp-marketing-api',
				'domain'        => 'api.mailchimp.com',
				'category'      => 'tracking',
				'source'        => 'Mailchimp Marketing API',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-16',
				'enabled'       => true,
				'mock_response' => array(
					'id'        => 'sg_mock_member',
					'status'    => 'subscribed',
					'mocked_by' => 'staging-guard',
				),
			),

			// --- CATEGORY: E-COMMERCE, INVOICING & SHIPPING (Phase 10) ---
			array(
				'id'            => 'szamlazz-hu-api',
				'domain'        => 'szamlazz.hu',
				'category'      => 'ecommerce',
				'source'        => 'Szamlazz.hu Invoice Agent API',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-17',
				'enabled'       => true,
				'mock_response' => array(
					'success'   => true,
					'status'    => 'ok',
					'mocked_by' => 'staging-guard',
				),
			),
			array(
				'id'            => 'billingo-v3-api',
				'domain'        => 'api.billingo.hu',
				'category'      => 'ecommerce',
				'source'        => 'Billingo v3 Invoicing API',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-17',
				'enabled'       => true,
				'mock_response' => array(
					'id'             => 0,
					'invoice_number' => 'SG-MOCK-0001',
					'mocked_by'      => 'staging-guard',
				),
			),
			array(
				'id'            => 'barion-live-api',
				'domain'        => 'api.barion.com',
				'category'      => 'ecommerce',
				'source'        => 'Barion Live Payment API',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-17',
				'enabled'       => true,
				'mock_response' => array(
					'Status'    => 'Prepared',
					'PaymentId' => 'sg-mock-barion',
					'Errors'    => array(),
					'mocked_by' => 'staging-guard',
				),
			),
			array(
				'id'            => 'simplepay-live-api',
				'domain'        => 'secure.simplepay.hu',
				'category'      => 'ecommerce',
				'source'        => 'OTP SimplePay Live API',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-17',
				'enabled'       => true,
				'mock_response' => array(
					'status'    => 'mocked',
					'mocked_by' => 'staging-guard',
				),
			),
			array(
				'id'            => 'mollie-payments-api',
				'domain'        => 'api.mollie.com',
				'category'      => 'ecommerce',
				'source'        => 'Mollie Payments API',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-17',
				'enabled'       => true,
				'mock_response' => array(
					'id'        => 'tr_sg_mock',
					'mode'      => 'test',
					'status'    => 'paid',
					'mocked_by' => 'staging-guard',
				),
			),
			array(
				'id'            => 'klarna-live-api',
				'domain'        => 'api.klarna.com',
				'category'      => 'ecommerce',
				'source'        => 'Klarna Live Checkout API',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-17',
				'enabled'       => true,
				'mock_response' => array(
					'order_id'  => 'sg_mock_klarna',
					'status'    => 'mocked',
					'mocked_by' => 'staging-guard',
				),
			),
			array(
				'id'            => 'packeta-shipping-api',
				'domain'        => 'api.packeta.com',
				'category'      => 'ecommerce',
				'source'        => 'Packeta / Zasilkovna Shipping API',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-17',
				'enabled'       => true,
				'mock_response' => array(
					'status'    => 'ok',
					'mocked_by' => 'staging-guard',
				),
			),
			array(
				'id'            => 'gls-shipping-api',
				'domain'        => 'api.mygls.hu',
				'category'      => 'ecommerce',
				'source'        => 'MyGLS Parcel API',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-17',
				'enabled'       => true,
				'mock_response' => array(
					'PrintLabelsErrorList' => array(),
					'mocked_by'            => 'staging-guard',
				),
			),
			array(
				'id'            => 'foxpost-shipping-api',
				'domain'        => 'webapi.foxpost.hu',
				'category'      => 'ecommerce',
				'source'        => 'Foxpost Shipping API',
				'action'        => 'mock_200',
				'test_state'    => 'verified',
				'last_verified' => '2026-11-17',
				'enabled'       => true,
				'mock_response' => array(
					'valid'     => true,
					'mocked_by' => 'staging-guard',
				),
			),
		);
	}

	/**
	 * Merges the baseline rules with any disabled rule IDs from config and returns the evaluated catalog.
	 *
	 * @param array $disabled_rule_ids List of rule IDs explicitly disabled by the administrator.
	 * @return array
	 */
	public static function get_evaluated_rules( array $disabled_rule_ids = array() ) {
		$rules        = self::get_default_rules();
		$disabled_map = array_flip( array_map( 'strval', $disabled_rule_ids ) );

		foreach ( $rules as $index => $rule ) {
			$rules[ $index ]['enabled'] = ! isset( $disabled_map[ $rule['id'] ] );
		}

		return $rules;
	}

	/**
	 * Synchronizes the declarative rules.json file in the protected uploads directory.
	 *
	 * @param array $disabled_rule_ids Optional list of disabled rule IDs.
	 * @return bool True on success, false on failure.
	 */
	public static function sync_rules_file( array $disabled_rule_ids = array() ) {
		$upload_dir = wp_upload_dir( null, false );
		$sg_dir     = $upload_dir['basedir'] . '/staging-guard';
		$rules_file = $sg_dir . '/rules.json';

		if ( ! file_exists( $sg_dir ) ) {
			wp_mkdir_p( $sg_dir );
		}

		$payload = array(
			'schema_version' => self::SCHEMA_VERSION,
			'updated_at'     => gmdate( 'Y-m-d H:i:s' ) . ' UTC',
			'rules'          => self::get_evaluated_rules( $disabled_rule_ids ),
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$result = file_put_contents( $rules_file, wp_json_encode( $payload ), LOCK_EX );

		return false !== $result;
	}
}
