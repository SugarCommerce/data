<?php
/**
 * Every argument a query is given is part of what its results are cached
 * under, and a search narrowed to columns is narrowed to them.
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
 * Every argument a query is given is part of what its results are cached
 * under, and a search narrowed to columns is narrowed to them.
 *
 * **The cache key.** BerlinDB caches a query's ids under a hash of the
 * query vars it has registered -- the columns' shorthands and its own
 * controls -- and leaves out anything else. A var a parser or a hook reads
 * without registering it changes the rows and not the key: `search_columns`
 * is one, so a search narrowed to some columns and the same search over
 * all of them shared one cached answer, whichever ran first. Here every
 * argument the caller passed is registered for the run, so it is in the
 * key; one that cannot be written down (a closure) turns the result cache
 * off for that run instead.
 *
 * **Nothing sticks.** A hook that registers a var with set_query_var()
 * makes its value the query object's default from then on, and a later
 * run on the same object without the var was filtered by it all the same.
 * The defaults are put back as they were after every run.
 *
 * **search_columns by name.** BerlinDB matches `search_columns` against
 * its own `{column}_search` keys, so `[ 'email', 'name' ]` matched none
 * and the search was dropped -- every row came back. Both spellings are
 * taken; anything not a searchable column is left out, and a search none
 * of whose columns are left finds nothing rather than everything.
 *
 * @since 1.0.0
 */
trait Keyed {

	/**
	 * Run a BerlinDB query with every argument in its cache key, and the
	 * object's defaults as they were afterwards.
	 *
	 * @param array<string, mixed> $query The query vars.
	 * @param callable             $run   What runs it, given the vars.
	 *
	 * @return mixed What $run returned.
	 * @since 1.0.0
	 */
	protected function keyed( array $query, callable $run ): mixed {
		$query    = $this->with_search_columns( $query );
		$defaults = $this->query_var_defaults;

		foreach ( $query as $key => $value ) {
			if ( ! is_string( $key ) || array_key_exists( $key, $defaults ) ) {
				continue;
			}

			try {
				serialize( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Only asks whether BerlinDB's key can hold it.
			} catch ( \Throwable ) {
				// Not in the key, so not cached: a cached answer could be
				// another value's.
				$query['cache_results'] = false;
				continue;
			}

			// Registered at the "not given" default, so only this run, which
			// gives it, has it.
			$this->query_var_defaults[ $key ] = $this->query_var_default_value;
		}

		try {
			return $run( $query );
		} finally {
			$this->query_var_defaults = $defaults;
		}
	}

	/**
	 * `search_columns` as BerlinDB matches them: `{column}_search`, for
	 * searchable columns only.
	 *
	 * A column may be named bare or with the suffix. A search left with no
	 * column to look in is stopped, so it finds nothing.
	 *
	 * @param array<string, mixed> $query The query vars.
	 *
	 * @return array<string, mixed>
	 * @since 1.0.0
	 */
	private function with_search_columns( array $query ): array {
		$given = $query['search_columns'] ?? null;

		if ( empty( $given ) || $this->is_query_var_default_value( $given ) ) {
			return $query;
		}

		$searchable = $this->get_column_names( [ 'searchable' => true ] );
		$columns    = [];

		foreach ( (array) $given as $column ) {
			if ( ! is_string( $column ) ) {
				continue;
			}

			if ( in_array( $column, $searchable, true ) ) {
				$columns[] = "{$column}_search";
			} elseif ( str_ends_with( $column, '_search' ) && in_array( substr( $column, 0, -7 ), $searchable, true ) ) {
				$columns[] = $column;
			}
		}

		$query['search_columns'] = array_values( array_unique( $columns ) );

		$search = $query['search'] ?? '';

		if ( [] === $query['search_columns'] && is_scalar( $search ) && '' !== (string) $search && ! $this->is_query_var_default_value( $search ) ) {
			// BerlinDB's own way to say a filter matches nothing; the run is
			// neither cached nor sent to the database.
			$query['query_filter_short_circuit'] = [
				'source' => 'search',
				'reason' => 'None of the search_columns given is a searchable column.',
			];
		}

		return $query;
	}
}
