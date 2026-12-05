<?php
/**
 * Rows looked up by id: many in one query, and a row that is not there
 * remembered as not there.
 *
 * @package     SugarCommerce\Data
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Traits\Query;

defined( 'ABSPATH' ) || exit;

/**
 * Rows looked up by id: many in one query, and a row that is not there
 * remembered as not there.
 *
 * **Not there is an answer.** BerlinDB caches a row it found and nothing
 * for one it did not, so asking for a deleted product a thousand times is
 * a thousand queries -- an order line outlives its product, and a page
 * listing old purchases asks about it for every line. A lookup by a
 * cached column that finds nothing is remembered for the rest of the
 * request (a non-persistent group), under the table's change stamp: any
 * write to the table through BerlinDB -- an insert above all -- moves the
 * stamp, and the miss is never consulted again. A lookup that failed with
 * a database error is not remembered.
 *
 * **Many at once.** get_items_by_id() reads every row not cached yet in
 * one `IN ()` query -- with their meta, where the table has some -- and
 * remembers each id that was not found, so a page of lines can ask for
 * their products by id afterwards and never reach the database.
 *
 * @since 1.0.0
 */
trait Lookups {

	/**
	 * The cache group misses are remembered in. Never persistent: a miss
	 * is good for one request.
	 *
	 * @var string
	 * @since 1.0.0
	 */
	private static string $absent_group = 'sugarcommerce_data_absent';

	/**
	 * Whether the group has been made non-persistent in this request.
	 *
	 * @var bool
	 * @since 1.0.0
	 */
	private static bool $absent_ready = false;

	/**
	 * Rows by their ids, the ones not cached read in one query.
	 *
	 * Each is the row get_item() would return -- cut to the columns the
	 * current user may read, shaped as the query shapes it -- keyed by id
	 * in the order asked. An id with no row is left out, and remembered as
	 * having none for the request.
	 *
	 * @param array<int, int|string> $ids The ids.
	 *
	 * @return array<int|string, object> By id.
	 * @since 1.0.0
	 */
	public function get_items_by_id( array $ids ): array {
		$primary = $this->get_primary_column_name();
		$ids     = array_values( array_unique( array_filter( $ids, static fn( $id ): bool => ( is_int( $id ) && $id > 0 ) || ( is_string( $id ) && '' !== $id ) ) ) );

		if ( [] === $ids ) {
			return [];
		}

		// A table that caches no rows by id has nothing to prime: each is
		// read as BerlinDB reads it.
		if ( in_array( $primary, $this->get_column_names( [ 'cache_key' => true ] ), true ) ) {
			$cached = wp_cache_get_multiple( $ids, $this->cache_group );
			$todo   = [];

			foreach ( $ids as $id ) {
				if ( false === ( $cached[ $id ] ?? false ) && ! $this->is_absent( $primary, $id ) ) {
					$todo[] = $id;
				}
			}

			if ( [] !== $todo ) {
				$this->prime_items( $todo );

				if ( $this->can_remember_absent() ) {
					$found = wp_cache_get_multiple( $todo, $this->cache_group );

					foreach ( $todo as $id ) {
						if ( false === ( $found[ $id ] ?? false ) ) {
							$this->remember_absent( $primary, $id );
						}
					}
				}
			}
		}

		$rows = [];

		foreach ( $ids as $id ) {
			$row = $this->get_item( $id );

			if ( is_object( $row ) ) {
				$rows[ $id ] = $row;
			}
		}

		return $rows;
	}

	/**
	 * Whether a lookup is known to find nothing, at the table as it is now.
	 *
	 * @param mixed $column The column.
	 * @param mixed $value  Its value.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	protected function is_absent( mixed $column, mixed $value ): bool {
		// While the cache is held still -- an import -- a write may not move
		// the stamp, so nothing remembered is trusted.
		if ( wp_suspend_cache_addition() || ! empty( $GLOBALS['_wp_suspend_cache_invalidation'] ) ) {
			return false;
		}

		$key = $this->absent_key( $column, $value );

		return null !== $key && false !== wp_cache_get( $key, self::$absent_group );
	}

	/**
	 * Remember that a lookup found nothing, until the table next changes.
	 *
	 * @param mixed $column The column.
	 * @param mixed $value  Its value.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	protected function remember_absent( mixed $column, mixed $value ): void {
		$key = $this->absent_key( $column, $value );

		if ( null === $key ) {
			return;
		}

		if ( ! self::$absent_ready ) {
			wp_cache_add_non_persistent_groups( [ self::$absent_group ] );
			self::$absent_ready = true;
		}

		wp_cache_set( $key, 1, self::$absent_group );
	}

	/**
	 * Whether a miss just read may be remembered: the cache is taking
	 * additions, and the read did not fail.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	protected function can_remember_absent(): bool {
		global $wpdb;

		return ! wp_suspend_cache_addition() && '' === (string) ( $wpdb->last_error ?? '' );
	}

	/**
	 * The key a miss is remembered under: the table's group, its change
	 * stamp, the column and the value. Null for a value that is not one.
	 *
	 * @param mixed $column The column.
	 * @param mixed $value  Its value.
	 *
	 * @return string|null
	 * @since 1.0.0
	 */
	private function absent_key( mixed $column, mixed $value ): ?string {
		if ( ! is_string( $column ) || '' === $column || ( ! is_int( $value ) && ! is_string( $value ) ) || '' === $value ) {
			return null;
		}

		// The stamp BerlinDB moves on every write to the table.
		$stamp = (string) wp_cache_get_last_changed( $this->cache_group );

		return $this->cache_group . ':' . md5( $stamp . '|' . $column . '|' . $value );
	}
}
