<?php
/**
 * What a clear-out would remove: due(), count(), remove().
 *
 * @package     SugarCommerce\Data
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Traits\Retention;

use SugarCommerce\Data\Query;

defined( 'ABSPATH' ) || exit;

/**
 * What a clear-out would remove, for a screen that shows it first: due(),
 * count() and remove(), each from the sweep's own WHERE, so what is shown is
 * what would go.
 *
 * @since 1.0.0
 */
trait Preview {

	/**
	 * Rows old enough to go, from the tables that preview, in order: for a
	 * screen that lists them and removes them one by one.
	 *
	 * @param int $number How many at most.
	 *
	 * @return array<int, array{id: int, kind: string, name: string}> `kind` is the table's id.
	 * @since 1.0.0
	 */
	public function due( int $number = 50 ): array {
		$due = [];

		foreach ( $this->previewed() as $id => $query ) {
			$room = $number - count( $due );

			if ( $room < 1 ) {
				break;
			}

			foreach ( $query->sweep_ids( ...$this->condition( $id ), limit: $room ) as $row_id ) {
				$due[] = [
					'id'   => $row_id,
					'kind' => $id,
					'name' => $this->name( $id, $query, $row_id ),
				];
			}
		}

		return $due;
	}

	/**
	 * How many rows are old enough to go, from the tables that preview.
	 *
	 * @return int
	 * @since 1.0.0
	 */
	public function count(): int {
		$count = 0;

		foreach ( $this->previewed() as $id => $query ) {
			$count += $query->sweep_count( ...$this->condition( $id ) );
		}

		return $count;
	}

	/**
	 * Remove one row that due() listed, if it is still due.
	 *
	 * Only a table that previews, by the id it was registered under, and
	 * only a row its condition still matches: what arrives here from a
	 * screen came through a browser.
	 *
	 * @param array<string, mixed> $item `id` and `kind`.
	 *
	 * @return bool Whether it was removed.
	 * @since 1.0.0
	 */
	public function remove( array $item ): bool {
		$id    = (int) ( $item['id'] ?? 0 );
		$kind  = (string) ( $item['kind'] ?? '' );
		$query = $this->previewed()[ $kind ] ?? null;

		if ( $id < 1 || ! $query instanceof Query ) {
			return false;
		}

		[ $column, $before, $where, $except ] = $this->condition( $kind );

		$where = [ $query->get_primary_column_name() => [ $id ] ] + $where;

		if ( [ $id ] !== $query->sweep_ids( $column, $before, $where, $except, 1 ) ) {
			return false;
		}

		$delete = $this->tables[ $kind ]['delete'] ?? null;

		return is_callable( $delete ) ? (bool) $delete( $id ) : (bool) $query->delete_item( $id );
	}

	/**
	 * The tables that preview and are due anything: id => query.
	 *
	 * @return array<string, Query>
	 * @since 1.0.0
	 */
	private function previewed(): array {
		$queries = [];

		foreach ( $this->tables as $id => $table ) {
			if ( empty( $table['preview'] ) || '' === $this->before( (string) $id ) || $this->paused( (string) $id ) ) {
				continue;
			}

			$query = $this->query( (string) $id );

			if ( null !== $query ) {
				$queries[ (string) $id ] = $query;
			}
		}

		return $queries;
	}

	/**
	 * What due() calls a row.
	 *
	 * @param string $id     The table.
	 * @param Query  $query  Its query.
	 * @param int    $row_id The row.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private function name( string $id, Query $query, int $row_id ): string {
		$name = $this->tables[ $id ]['name'] ?? null;

		if ( is_callable( $name ) ) {
			$row = $query->get_item( $row_id );

			if ( is_object( $row ) ) {
				return (string) $name( $row );
			}
		}

		return $id . ' ' . $row_id;
	}
}
