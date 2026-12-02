<?php
/**
 * Serialization-aware and JSON-escaped-aware Search & Replace Engine.
 *
 * @package StagingGuard\Core
 */

// phpcs:disable WordPress.Files.FileName

namespace StagingGuard\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Replacer
 *
 * Performs recursive serialization-safe and JSON-escaped-safe string replacement.
 */
class Replacer {

	/**
	 * Maximum recursion depth to prevent infinite loops on circular references.
	 *
	 * @var int
	 */
	private const MAX_DEPTH = 20;

	/**
	 * Search string.
	 *
	 * @var string
	 */
	private $search;

	/**
	 * Replacement string.
	 *
	 * @var string
	 */
	private $replace;

	/**
	 * JSON-escaped search string (e.g., https:\/\/staging.example.com).
	 *
	 * @var string|null
	 */
	private $escaped_search = null;

	/**
	 * JSON-escaped replacement string (e.g., https:\/\/example.com).
	 *
	 * @var string|null
	 */
	private $escaped_replace = null;

	/**
	 * Whether only a dry run (audit/count) should be performed without mutating data.
	 *
	 * @var bool
	 */
	private $dry_run;

	/**
	 * Counter for matches found during the last run() call.
	 *
	 * @var int
	 */
	private $last_match_count = 0;

	/**
	 * Constructor.
	 *
	 * @param string $search  The string to search for.
	 * @param string $replace The replacement string.
	 * @param bool   $dry_run Whether to run in dry-run (read-only) mode.
	 */
	public function __construct( $search, $replace = '', $dry_run = true ) {
		$this->search  = (string) $search;
		$this->replace = (string) $replace;
		$this->dry_run = (bool) $dry_run;

		// Smart JSON-escape support for page builders like Elementor and Gutenberg.
		if ( false !== strpos( $this->search, '/' ) && false === strpos( $this->search, '\/' ) ) {
			$this->escaped_search  = str_replace( '/', '\/', $this->search );
			$this->escaped_replace = str_replace( '/', '\/', $this->replace );
		}
	}

	/**
	 * Quick check if a raw database string potentially contains the search term
	 * (either standard or JSON-escaped) before attempting expensive unserialization.
	 *
	 * @param mixed $raw_value Value from the database column.
	 * @return bool
	 */
	public function might_contain_match( $raw_value ) {
		if ( ! is_string( $raw_value ) || '' === $raw_value || '' === $this->search ) {
			return false;
		}

		if ( false !== strpos( $raw_value, $this->search ) ) {
			return true;
		}

		if ( null !== $this->escaped_search && false !== strpos( $raw_value, $this->escaped_search ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Executes the serialization-aware search and replace on a single database field value.
	 *
	 * @param mixed $data Raw value from the database.
	 * @return array {
	 *     @type mixed $value   The updated (or original) value.
	 *     @type int   $matches Number of occurrences found in this value.
	 *     @type bool  $changed Whether the value was actually modified.
	 * }
	 */
	public function run( $data ) {
		$this->last_match_count = 0;

		if ( ! $this->might_contain_match( $data ) ) {
			return array(
				'value'   => $data,
				'matches' => 0,
				'changed' => false,
			);
		}

		$new_value = $this->recursive_unserialize_replace( $data, false, 0 );
		$changed   = ( ! $this->dry_run && $this->last_match_count > 0 && $new_value !== $data );

		return array(
			'value'   => $this->dry_run ? $data : $new_value,
			'matches' => $this->last_match_count,
			'changed' => $changed,
		);
	}

	/**
	 * Recursively unserializes data, performs smart string replacement,
	 * and re-serializes while maintaining accurate byte lengths.
	 *
	 * @param mixed $data       The data to process.
	 * @param bool  $serialized Whether the current layer needs to be re-serialized on return.
	 * @param int   $depth      Current recursion depth.
	 * @return mixed
	 */
	private function recursive_unserialize_replace( $data, $serialized = false, $depth = 0 ) {
		// Edge Case Protection: Prevent infinite recursion on circular references.
		if ( $depth > self::MAX_DEPTH ) {
			return $data;
		}

		try {
			// 1. Handle serialized strings (including nested serialized strings inside arrays/objects).
			if ( is_string( $data ) && is_serialized( $data ) ) {
				// Suppress warnings for malformed serialized strings or missing classes.
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
				$unserialized = @unserialize( trim( $data ) );

				if ( false !== $unserialized || 'b:0;' === trim( $data ) ) {
					$data = $this->recursive_unserialize_replace( $unserialized, true, $depth + 1 );
				}
			} elseif ( is_array( $data ) ) {
				// 2. Recursively iterate over arrays.
				$temp = array();
				foreach ( $data as $key => $value ) {
					$temp[ $key ] = $this->recursive_unserialize_replace( $value, false, $depth + 1 );
				}
				$data = $temp;
				unset( $temp );
			} elseif ( is_object( $data ) ) {
				// 3. Safely handle objects (skip __PHP_Incomplete_Class to avoid fatal errors).
				if ( ! ( $data instanceof \__PHP_Incomplete_Class ) ) {
					$props = get_object_vars( $data );
					foreach ( $props as $key => $value ) {
						$data->$key = $this->recursive_unserialize_replace( $value, false, $depth + 1 );
					}
				}
			} elseif ( is_string( $data ) ) {
				// 4. Perform literal + JSON-escaped replacement on leaf strings.
				$data = $this->replace_in_string( $data );
			}

			if ( $serialized ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
				return serialize( $data );
			}
		} catch ( \Throwable $e ) {
			// Zero-Break Guarantee: If anything fails during unserialize/replace, return original data intact.
			return $data;
		}

		return $data;
	}

	/**
	 * Replaces standard and JSON-escaped occurrences in a plain string and counts matches.
	 *
	 * @param string $subject The string to search and replace within.
	 * @return string
	 */
	private function replace_in_string( $subject ) {
		if ( '' === $subject || '' === $this->search ) {
			return $subject;
		}

		// 1. Standard literal match & replace.
		$standard_count = substr_count( $subject, $this->search );
		if ( $standard_count > 0 ) {
			$this->last_match_count += $standard_count;
			if ( ! $this->dry_run ) {
				$subject = str_replace( $this->search, $this->replace, $subject );
			}
		}

		// 2. JSON-escaped match & replace (e.g., Elementor _elementor_data).
		if ( null !== $this->escaped_search ) {
			$escaped_count = substr_count( $subject, $this->escaped_search );
			if ( $escaped_count > 0 ) {
				$this->last_match_count += $escaped_count;
				if ( ! $this->dry_run ) {
					$subject = str_replace( $this->escaped_search, $this->escaped_replace, $subject );
				}
			}
		}

		return $subject;
	}
}
