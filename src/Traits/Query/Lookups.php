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
 * **Rows by a column, in one query.** A BerlinDB query asks for the ids
 * first and the rows second, so that it can keep its answer as a list of
 * ids -- two queries every time, and the list kept is never asked for
 * again by a page that reads each kind of row once. get_items_where_in()
 * reads the rows whose column is one of some values (a page of products'
 * prices by `product_id`) in one `IN ()` query, into the same cache
 * get_item() reads -- with their meta, where the table has some. Which
 * rows it found is remembered for the request under the table's change
 * stamp, so the same question asked again -- by the block that draws
 * what a page read ahead -- reads nothing.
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
	 * Ids as a list to look up: whole numbers above zero, each once, in the
	 * order given.
	 *
	 *     Query::id_list( [ '3', 0, 3, -1, 7 ] ); // [ 3, 7 ]
	 *
	 * @param array<mixed> $ids The ids, as they came.
	 *
	 * @return array<int, int>
	 * @since 1.0.0
	 */
	public static function id_list( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
	}

	/**
	 * A query's filters alone: its arguments without what pages, orders or
	 * shapes the rows (`count`, `fields`, `number`, `offset`, `orderby`,
	 * `order`) -- for a count or a sum over everything that matches.
	 *
	 *     Query::filters( [ 'status' => 'paid', 'number' => 20, 'orderby' => 'id' ] ); // [ 'status' => 'paid' ]
	 *
	 * @param array<string, mixed> $args The query's arguments.
	 *
	 * @return array<string, mixed>
	 * @since 1.0.0
	 */
	public static function filters( array $args ): array {
		return array_diff_key( $args, array_flip( array( 'count', 'fields', 'number', 'offset', 'orderby', 'order' ) ) );
	}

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
	 * Rows whose column is one of some values, read in one query.
	 *
	 * Every matching row is read -- no number, no order: the caller sorts
	 * them as it shows them -- and kept by id, as get_item() keeps a row,
	 * with its meta where the table has some. Each is the row get_item()
	 * would return. `$where` narrows them by more columns, each equal to a
	 * value. A column the table does not have finds nothing. `$meta` false
	 * leaves their meta unread, for a caller that never asks it.
	 *
	 * @param string                    $column The column.
	 * @param array<int, int|string>    $values Its values.
	 * @param array<string, int|string> $where  More columns, each equal to
	 *                                          a value.
	 * @param bool                      $meta   Whether to read their meta.
	 *
	 * @return array<int|string, object> By id, in the order of the ids.
	 * @since 1.0.0
	 */
	public function get_items_where_in( string $column, array $values, array $where = [], bool $meta = true ): array {
		$values = array_values( array_unique( array_filter( $values, static fn( $value ): bool => ( is_int( $value ) && $value > 0 ) || ( is_string( $value ) && '' !== $value ) ) ) );
		$in     = [] === $values ? '' : $this->get_in_sql( $column, $values );

		if ( '' === $in ) {
			return [];
		}

		// Asked already, the table unchanged since: the rows by id, from
		// the cache.
		$key   = $this->absent_key( $column, (string) wp_json_encode( [ $values, $where ] ) );
		$known = null === $key ? false : wp_cache_get( 'in:' . $key, self::$absent_group );

		if ( is_array( $known ) && ! wp_suspend_cache_addition() && empty( $GLOBALS['_wp_suspend_cache_invalidation'] ) ) {
			return $this->get_items_by_id( $known );
		}

		$clauses = [ "{$column} IN {$in}" ];

		foreach ( $where as $name => $value ) {
			$equals = is_scalar( $value ) ? $this->get_in_sql( (string) $name, [ $value ] ) : '';

			if ( '' === $equals ) {
				return [];
			}

			$clauses[] = "{$name} IN {$equals}";
		}

		$rows    = $this->get_items_raw( implode( ' AND ', $clauses ) );
		$primary = $this->get_primary_column_name();
		$ids     = [];

		foreach ( $rows as $row ) {
			if ( isset( $row->{$primary} ) ) {
				$ids[] = is_numeric( $row->{$primary} ) ? (int) $row->{$primary} : (string) $row->{$primary};
			}
		}

		sort( $ids );

		if ( null !== $key && $this->can_remember_absent() ) {
			if ( ! self::$absent_ready ) {
				wp_cache_add_non_persistent_groups( [ self::$absent_group ] );
				self::$absent_ready = true;
			}

			wp_cache_set( 'in:' . $key, $ids, self::$absent_group );
		}

		if ( [] === $ids ) {
			return [];
		}

		// Kept where BerlinDB's own read keeps a row (its id, in the
		// query's group, as Shared::cached_row() finds it), when the table
		// caches rows by id; then the meta read with them -- the rows are
		// cached, so priming reads only the meta.
		if ( in_array( $primary, $this->get_column_names( [ 'cache_key' => true ] ), true ) ) {
			foreach ( $rows as $row ) {
				if ( isset( $row->{$primary} ) ) {
					wp_cache_add( $row->{$primary}, $row, $this->cache_group );
				}
			}
		}

		if ( $meta ) {
			$this->prime_items( $ids );
		}

		$items = [];

		foreach ( $ids as $id ) {
			$item = $this->get_item( $id );

			if ( is_object( $item ) ) {
				$items[ $id ] = $item;
			}
		}

		return $items;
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
