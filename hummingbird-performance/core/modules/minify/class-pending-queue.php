<?php
/**
 * Class Pending_Queue
 *
 * Storage and entry format of the groups waiting to be processed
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
 * Class Pending_Queue
 *
 * @since 4.1.0
 */
class Pending_Queue {

	/**
	 * Option the entries are stored in.
	 *
	 * @var string
	 */
	const OPTION = 'wphb_process_queue';

	/**
	 * Format version of the entries.
	 *
	 * Entries carrying any other version are dropped by the reader rather than migrated.
	 *
	 * @var int
	 */
	const FORMAT_VERSION = 3;

	/**
	 * Thread-safe options.
	 *
	 * @var Thread_Safe_Options
	 */
	private $options;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->options = new Thread_Safe_Options();
	}

	/**
	 * Save a list of groups to a persistent option in database.
	 *
	 * If a timeout happens during groups processing, we won't lose the data needed to process the rest of groups.
	 *
	 * Each group is stored under its own queue key, with an insert-only-if-absent write, so a group
	 * already pending keeps the time it was first queued and a concurrent write for a different
	 * group cannot overwrite it.
	 *
	 * @param array $items  Array of items.
	 */
	public function add( $items ) {
		// Nothing to be added.
		if ( empty( $items ) ) {
			return;
		}

		$entries   = array();
		$queued_at = time();
		foreach ( $items as $item ) {
			if ( ! $item instanceof Minify_Group ) {
				continue;
			}

			$queue_key = $item->get_queue_key();

			// The key becomes a JSON path key, which the option layer puts into the query unescaped.
			if ( ! ctype_xdigit( $queue_key ) ) {
				Utils::get_module( 'minify' )->log( 'Pending group ' . $queue_key . ' was not added: the queue key is not hexadecimal.' );
				continue;
			}

			$entry = self::encode_entry( $item, $queued_at );

			if ( false !== $entry ) {
				$entries[ $queue_key ] = $entry;
			}
		}

		if ( empty( $entries ) ) {
			return;
		}

		// An absent option is seeded by the insert. A value that is not a JSON object, such as the
		// serialized queue of older versions, is one the insert cannot add to, so it is replaced.
		$stored = $this->options->get_option( self::OPTION, false );

		if ( false !== $stored && ! is_array( $stored ) ) {
			$this->delete();
		}

		$this->options->insert_values( self::OPTION, $entries );
	}

	/**
	 * Remove an entry from the persistent queue
	 *
	 * Removes the entry stored under the given key in a single atomic statement, with no read
	 * before it. The entry is acknowledged by the key it was stored under, so an entry whose
	 * stored key differs from the group's recomputed key is still removed, and no value is
	 * compared. The queue is left alone when nothing carries the key, so an acknowledgement
	 * cannot rewrite what another process wrote.
	 *
	 * @param string $key  Stored entry key.
	 *
	 * @return bool Whether an entry was removed.
	 */
	public function remove( $key ) {
		return $this->options->remove_data( self::OPTION, $key );
	}

	/**
	 * Read the pending queue.
	 *
	 * @return Pending_Queue_Snapshot
	 */
	public function read() {
		return new Pending_Queue_Snapshot( $this->get_entries() );
	}

	/**
	 * Whether the stored value is an empty set of entries.
	 *
	 * A value that cannot be read as a set is not empty, so it still gets a run to clear it.
	 *
	 * @return bool
	 */
	public function is_empty() {
		return array() === $this->get_entries();
	}

	/**
	 * Discard a pending set stored in an older format.
	 *
	 * An old value is not converted: page views re-queue the groups they need. Discarding it
	 * before the runner reads it lets the run complete instead of treating the value as a failed
	 * read and scheduling itself again. The serialized base queue is replaced only when it is
	 * still the value that was read, so an add that lands in between survives.
	 */
	public function discard_legacy() {
		$stored = $this->options->get_option( self::OPTION, false );

		if ( is_string( $stored ) ) {
			$this->options->replace_value_if_equals( self::OPTION, $stored, '{}' );
		} elseif ( false !== $stored && ! is_array( $stored ) ) {
			$this->delete();
		}
	}

	/**
	 * Deletes the persistent queue completely
	 */
	public function delete() {
		$this->options->delete_option( self::OPTION );
		wp_cache_delete( self::OPTION, 'options' );
	}

	/**
	 * Decode one stored queue entry.
	 *
	 * @param mixed $entry  Stored entry.
	 * @return array|false  Snapshot values, or false when the entry is unusable.
	 */
	public static function decode_entry( $entry ) {
		if ( ! is_string( $entry ) ) {
			return false;
		}

		$item = json_decode( $entry, true );

		if ( ! is_array( $item ) || ! isset( $item['v'], $item['hash'] ) || self::FORMAT_VERSION !== $item['v'] || ! is_string( $item['hash'] ) ) {
			return false;
		}

		unset( $item['v'] );

		return $item;
	}

	/**
	 * Encode a group as a stored queue entry.
	 *
	 * @param Minify_Group $group      Group.
	 * @param int          $queued_at  Time the group was queued.
	 * @return string|false
	 */
	private static function encode_entry( $group, $queued_at ) {
		return wp_json_encode(
			array_merge(
				array(
					'v'  => self::FORMAT_VERSION,
					'ts' => $queued_at,
				),
				$group->get_snapshot()
			)
		);
	}

	/**
	 * Read the stored queue entries, undecoded, without the option cache.
	 *
	 * A stored value the writer has not replaced yet is a read that cannot be trusted: anything that
	 * is not a JSON object (a serialized queue, a corrupted value) is not a set of entries.
	 *
	 * @return array|false  Entry values keyed by group hash, or false when the stored value is not a set.
	 */
	private function get_entries() {
		$entries = $this->options->get_option( self::OPTION, array() );

		return is_array( $entries ) ? $entries : false;
	}
}
