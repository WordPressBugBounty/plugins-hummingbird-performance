<?php
/**
 * Source collector class.
 *
 * Manages the collection of all sources that WP Hummingbird is going to compress
 *
 * @package Hummingbird\Core\Modules\Minify
 */

namespace Hummingbird\Core\Modules\Minify;

use Hummingbird\Core\Modules\Background\Thread_Safe_Options;
use Hummingbird\Core\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Sources_Collector
 */
class Sources_Collector {

	/**
	 * Where to store styles.
	 *
	 * @var string $styles_option
	 */
	private static $styles_option = 'wphb_styles_collection';

	/**
	 * Where to store scripts.
	 *
	 * @var string $scripts_option
	 */
	private static $scripts_option = 'wphb_scripts_collection';

	/**
	 * Collected assets so far.
	 *
	 * @var array $collected
	 */
	private $collected;

	/**
	 * Collection options that are ready to take a per-handle write this request.
	 *
	 * @var array $prepared_options
	 */
	private $prepared_options = array();

	/**
	 * Sources_Collector constructor.
	 */
	public function __construct() {
		$this->collected = self::get_collection();
	}

	/**
	 * Save collection to the database.
	 *
	 * @deprecated 4.1.0 Handles are written as they are collected and removed as they are cleared.
	 */
	public function save_collection() {
		_deprecated_function( __METHOD__, '4.1.0' );
	}

	/**
	 * Add asset to collection.
	 *
	 * The handle is written on its own key, so a request recording a handle cannot overwrite one
	 * another request recorded at the same time.
	 *
	 * @param array|string $registered  Array of registered assets.
	 * @param string       $type        Type of asset.
	 */
	public function add_to_collection( $registered, $type ) {
		$registered = (array) $registered;

		if ( isset( $this->collected[ $type ][ $registered['handle'] ] ) && $registered === $this->collected[ $type ][ $registered['handle'] ] ) {
			return;
		}

		$encoded = wp_json_encode( $registered );
		if ( false === $encoded ) {
			return;
		}

		$this->collected[ $type ][ $registered['handle'] ] = $registered;

		$option = self::get_option_name( $type );
		$this->prepare_option( $option );
		self::get_store()->set_values( $option, array( $registered['handle'] => $encoded ) );
	}

	/**
	 * Get collection.
	 *
	 * @return array
	 */
	public static function get_collection() {
		$store = self::get_store();

		return array(
			'styles'  => self::decode_collection( $store->get_option( self::$styles_option, array() ) ),
			'scripts' => self::decode_collection( $store->get_option( self::$scripts_option, array() ) ),
		);
	}

	/**
	 * Clear collection.
	 */
	public static function clear_collection() {
		delete_option( self::$styles_option );
		delete_option( self::$scripts_option );
	}

	/**
	 * Get handles from both styles and scripts.
	 *
	 * @return array
	 */
	public static function get_handles() {
		$collection = self::get_collection();
		$handles    = array();
		foreach ( $collection['styles'] as $style ) {
			$handles[] = $style['handle'];
		}
		foreach ( $collection['scripts'] as $script ) {
			$handles[] = $script['handle'];
		}

		return $handles;
	}

	/**
	 * Convert both collection options from the legacy serialized format.
	 *
	 * Runs from the installer upgrade and, on the front end, before the first write. Reading the old
	 * format already works (see `decode_collection()`), so a reader never has to write.
	 */
	public static function convert_legacy_collections() {
		self::convert_legacy_collection( self::$styles_option );
		self::convert_legacy_collection( self::$scripts_option );
	}

	/**
	 * Remove asset from collection.
	 *
	 * The handle is removed by key in a single statement, so the removal is visible to another
	 * request immediately and touches nothing else.
	 *
	 * @param string $handle  Asset handle.
	 * @param string $type    Asset type.
	 */
	public static function clear_handle_from_collection( $handle, $type ) {
		$option = self::get_option_name( $type );
		$store  = self::get_store();
		$stored = $store->get_option( $option, array() );

		if ( ! is_array( $stored ) || ! isset( $stored[ $handle ] ) ) {
			return;
		}

		$store->remove_data( $option, $handle );
	}

	/**
	 * Map an asset type to the option it is stored in.
	 *
	 * @param string $type  Asset type.
	 * @return string
	 */
	private static function get_option_name( $type ) {
		return 'styles' === $type ? self::$styles_option : self::$scripts_option;
	}

	/**
	 * The atomic option store.
	 *
	 * @return Thread_Safe_Options
	 */
	private static function get_store() {
		return new Thread_Safe_Options();
	}

	/**
	 * Rewrite one collection option from the legacy serialized format, keeping every handle.
	 *
	 * The old value is not valid JSON, so a keyed write cannot land on it until it is gone. All the
	 * handles go back in one call, which merges into an object a concurrent request seeded in the
	 * meantime.
	 *
	 * @param string $option  Option name.
	 */
	private static function convert_legacy_collection( $option ) {
		$store  = self::get_store();
		$stored = $store->get_option( $option, array() );

		// Already the new format, or absent: leave it, so the conversion can run any number of times.
		if ( is_array( $stored ) ) {
			return;
		}

		$legacy = self::decode_serialized_collection( $stored );

		// Not a legacy collection: drop the value, as the write guard did before it converted.
		if ( null === $legacy ) {
			$store->delete_option( $option );
			return;
		}

		$values = array();
		foreach ( $legacy as $handle => $registered ) {
			$encoded = wp_json_encode( $registered );

			if ( false !== $encoded ) {
				$values[ $handle ] = $encoded;
			}
		}

		$store->delete_option( $option );

		if ( empty( $values ) ) {
			return;
		}

		if ( false === $store->set_values( $option, $values ) ) {
			Utils::get_module( 'minify' )->log( 'Could not convert the ' . $option . ' option to the new collection format; the site will refill it from traffic.' );
		}
	}

	/**
	 * Decode a legacy serialized collection into the handle-keyed map.
	 *
	 * Objects are not instantiated, so a handle whose value is not an array is skipped; the old
	 * writer stored the `(array)` cast of each asset's dependency.
	 *
	 * @param mixed $stored  Stored option value.
	 * @return array|null  The map, or null when the value is not a legacy collection.
	 */
	private static function decode_serialized_collection( $stored ) {
		if ( ! is_string( $stored ) || ! is_serialized( $stored ) ) {
			return null;
		}

		$unserialized = @unserialize( $stored, array( 'allowed_classes' => false ) );

		if ( ! is_array( $unserialized ) ) {
			return null;
		}

		$collection = array();
		foreach ( $unserialized as $handle => $registered ) {
			if ( is_array( $registered ) ) {
				$collection[ $handle ] = $registered;
			}
		}

		return $collection;
	}

	/**
	 * Decode a stored collection into the handle-keyed map callers expect.
	 *
	 * The new format stores each handle as a JSON-encoded string, because the store writes scalars
	 * atomically while the recorded asset is an array. A legacy serialized value is decoded without
	 * being written.
	 *
	 * @param mixed $stored  Stored option value.
	 * @return array
	 */
	private static function decode_collection( $stored ) {
		if ( is_string( $stored ) ) {
			$legacy = self::decode_serialized_collection( $stored );

			return null === $legacy ? array() : $legacy;
		}

		if ( ! is_array( $stored ) ) {
			return array();
		}

		$collection = array();
		foreach ( $stored as $handle => $registered ) {
			if ( ! is_string( $registered ) ) {
				continue;
			}

			$registered = json_decode( $registered, true );

			if ( is_array( $registered ) ) {
				$collection[ $handle ] = $registered;
			}
		}

		return $collection;
	}

	/**
	 * Make a collection option able to take a per-handle write.
	 *
	 * A collection stored in the older format is a serialized array, which is not a JSON object, so a
	 * keyed write cannot land on it. Convert it once per request, per option.
	 *
	 * @param string $option  Option name.
	 */
	private function prepare_option( $option ) {
		if ( isset( $this->prepared_options[ $option ] ) ) {
			return;
		}

		self::convert_legacy_collection( $option );

		$this->prepared_options[ $option ] = true;
	}

}
