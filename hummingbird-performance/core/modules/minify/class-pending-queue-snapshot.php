<?php
/**
 * Class Pending_Queue_Snapshot
 *
 * A snapshot of the pending queue
 *
 * @package Hummingbird\Core\Modules\Minify
 */

namespace Hummingbird\Core\Modules\Minify;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Pending_Queue_Snapshot
 *
 * @since 4.1.0
 */
class Pending_Queue_Snapshot {

	/**
	 * Groups rebuilt from the entries, keyed by the key each entry is stored under.
	 *
	 * @var Minify_Group[]
	 */
	private $groups;

	/**
	 * Stored keys of the entries that were dropped as unrecognised.
	 *
	 * @var array
	 */
	private $dropped_keys;

	/**
	 * Queued-at time of the oldest entry, or null when no entry carries one.
	 *
	 * @var int|null
	 */
	private $oldest_time;

	/**
	 * Whether the stored value was not a set of entries, so the read cannot be trusted.
	 *
	 * @var bool
	 */
	private $failed;

	/**
	 * Constructor.
	 *
	 * Entries that will not decode, and entries written in an older format, are dropped. The keys
	 * of the stored object are the groups' queue keys, so an entry is one group and needs no
	 * deduplication.
	 *
	 * A stored value that is not a set of entries is a read that cannot be trusted, not an empty
	 * set: the read is marked failed so a completion decision is not made on it.
	 *
	 * Each entry's queued-at timestamp is recorded for the diagnostic surface; it is not a group
	 * input, so it is stripped before the group is rebuilt. Each group is keyed by the key its entry
	 * is stored under, so the runner can acknowledge the entry it read.
	 *
	 * @param array|false $entries  Stored entries keyed by entry key, or false when the stored value is not a set.
	 */
	public function __construct( $entries ) {
		$this->groups       = array();
		$this->dropped_keys = array();
		$this->oldest_time  = null;
		$this->failed       = false === $entries;

		if ( $this->failed ) {
			return;
		}

		foreach ( $entries as $entry_key => $entry ) {
			$item = Pending_Queue::decode_entry( $entry );

			if ( ! is_array( $item ) ) {
				$this->dropped_keys[] = $entry_key;
				continue;
			}

			if ( isset( $item['ts'] ) ) {
				$queued_at = (int) $item['ts'];

				if ( null === $this->oldest_time || $queued_at < $this->oldest_time ) {
					$this->oldest_time = $queued_at;
				}
			}

			unset( $item['ts'] );

			$this->groups[ $entry_key ] = new Minify_Group( $item );
		}
	}

	/**
	 * Get the groups, keyed by the key each one is stored under.
	 *
	 * @return Minify_Group[]
	 */
	public function get_groups() {
		return $this->groups;
	}

	/**
	 * Get the stored keys of the entries that were dropped.
	 *
	 * @return array
	 */
	public function get_dropped_keys() {
		return $this->dropped_keys;
	}

	/**
	 * Get how many entries were dropped.
	 *
	 * @return int
	 */
	public function get_dropped_count() {
		return count( $this->dropped_keys );
	}

	/**
	 * Age in seconds of the oldest entry.
	 *
	 * Null when the set was empty or no entry in it carried a timestamp, so the surface never
	 * reports an age it does not have.
	 *
	 * @return int|null
	 */
	public function get_oldest_age() {
		if ( null === $this->oldest_time ) {
			return null;
		}

		return max( 0, time() - $this->oldest_time );
	}

	/**
	 * Whether the read cannot be trusted, so no completion decision may be made on it.
	 *
	 * @return bool
	 */
	public function is_failed() {
		return $this->failed;
	}
}
