<?php
/**
 * Class Housekeeper
 *
 * Housekeeping duties to clean old minification files
 *
 * @package Hummingbird\Core\Modules\Minify
 */

namespace Hummingbird\Core\Modules\Minify;

use Hummingbird\Core\Filesystem;
use Hummingbird\Core\Settings;
use Hummingbird\Core\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Housekeeper
 */
class Housekeeper {

	/**
	 * Init method.
	 */
	public function init() {
		if ( ! wp_next_scheduled( 'wphb_minify_clear_files' ) ) {
			wp_schedule_event( time(), 'daily', 'wphb_minify_clear_files' );
		}

		add_action( 'wphb_minify_clear_files', array( $this, 'clear_expired_groups' ) );
	}

	/**
	 * Clear all minified and expired groups
	 *
	 * Sometimes minification module will not clear them by itself because they
	 * belong to a plugin or theme that is deactivated so minification won't get them anymore.
	 * This cron job will clear the expired files once a day
	 */
	public static function clear_expired_groups() {
		$maybe_clear_page_cache = false;
		$groups_ids             = Minify_Group::get_minify_groups_ids();
		$groups_titles          = Minify_Group::get_minify_groups_titles();

		foreach ( $groups_ids as $group_id ) {
			$instance = Minify_Group::get_instance_by_post_id( $group_id );
			if ( ! ( $instance instanceof Minify_Group ) ) {
				continue;
			}

			$title        = $instance->get_post_title();
			$canonical_id = isset( $groups_titles[ $title ] ) ? (int) $groups_titles[ $title ] : 0;

			if ( $canonical_id && $canonical_id !== (int) $group_id ) {
				// A duplicate of the canonical post for this title is redundant, whatever its expiry.
				$canonical_path = Minify_Group::get_stored_path( $canonical_id );
				$duplicate_path = Minify_Group::get_stored_path( $group_id );

				if ( $duplicate_path && $duplicate_path !== $canonical_path && file_exists( $duplicate_path ) ) {
					wp_delete_file( $duplicate_path );
				}

				// Clear the reference first: the delete hook would otherwise remove the file the canonical still owns.
				Minify_Group::delete_stored_path( $group_id );
				wp_delete_post( $group_id, true );
				Minify_Group::clear_groups_cache();

				$maybe_clear_page_cache = true;
				continue;
			}

			if ( $instance->is_expired() && $instance->file_id ) {
				$instance->delete_file();
				if ( in_array( (string) $instance->file_id, Minify_Group::query_minify_post_ids(), true ) ) {
					Utils::get_module( 'minify' )->log( 'In Housekeeper Deleting the minify group file id : ' . $instance->file_id );
					wp_delete_post( $instance->file_id, true );
				}
				$maybe_clear_page_cache = true;
			}
		}

		$referenced_files = array();
		foreach ( Minify_Group::query_minify_post_ids() as $group_id ) {
			$path = Minify_Group::get_stored_path( $group_id );
			if ( $path ) {
				$referenced_files[] = wp_basename( $path );
			}
		}

		// Older versions wrote unprefixed names, and only to the default directory.
		$name_pattern = Minify_Group::get_file_name_pattern( empty( Settings::get_setting( 'file_path', 'minify' ) ) );
		$swept        = Filesystem::instance()->purge_orphaned_ao_files( $referenced_files, $name_pattern );

		if ( $maybe_clear_page_cache || $swept ) {
			self::maybe_clear_page_cache();
		}
	}

	/**
	 * When clearing expired assets, it is important that the page cache is also purged,
	 * otherwise that leads to various errors on the site.
	 *
	 * @since 2.0.0
	 */
	private static function maybe_clear_page_cache() {
		if ( Settings::get_setting( 'enabled', 'page_cache' ) ) {
			Utils::get_module( 'page_cache' )->clear_cache();
		}
	}

}
