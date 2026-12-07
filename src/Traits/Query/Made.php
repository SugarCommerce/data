<?php
/**
 * What a query works out of its class as it is made, worked out once.
 *
 * @package     SugarCommerce\Data
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Traits\Query;

use BerlinDB\Database\Kern\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * What a query works out of its class as it is made, worked out once.
 *
 * BerlinDB works out, for every query object it makes, its table's names,
 * its cache group and the default of every query var each of its parsers
 * claims -- a walk of every column, for each parser -- and a plugin makes a
 * query object for every row it gets by id: an account page of a few
 * hundred orders made eight thousand of them, a quarter of a second of
 * working out the same answers. None of it depends on more than the class,
 * its Schema and the names it was given, so the first query of a class
 * works it out and every later one is handed it, with its own copy of the
 * parsers.
 *
 * @since 1.0.0
 */
trait Made {

	/**
	 * What each query class works out of itself as it is made, once.
	 *
	 * Its class, Schema and names => its table's names, its cache group,
	 * its row's class, its parsers and every query var's default.
	 *
	 * @var array<string, array<string, mixed>>
	 * @since 1.0.0
	 */
	private static array $made = [];

	/**
	 * Set this query up as the last one of its class was: not while
	 * something filters the parsers, which may answer differently for each
	 * query.
	 *
	 * @return bool Whether it was set up; false to set it up in full.
	 * @since 1.0.0
	 */
	protected function set_up_as_made(): bool {
		$key = $this->made_key();

		if ( null === $key || ! isset( self::$made[ $key ] ) ) {
			return false;
		}

		$made = self::$made[ $key ];

		$this->resolve_schema( $this->table_schema, 'get_columns', 'error', 'query_schema_unavailable', 'Query schema could not be loaded.' );

		$this->table_name              = $made['table_name'];
		$this->table_alias             = $made['table_alias'];
		$this->cache_group             = $made['cache_group'];
		$this->item_shape              = $made['item_shape'];
		$this->query_var_parsers       = $made['query_var_parsers'];
		$this->query_var_defaults      = $made['query_var_defaults'];
		$this->query_var_default_value = $made['query_var_default_value'];
		$this->parsers                 = [];

		foreach ( $made['parsers'] as $name => $parser ) {
			$copy         = clone $parser;
			$copy->caller = $this;

			$this->parsers[ $name ] = $copy;
		}

		return true;
	}

	/**
	 * Keep what setting this query up worked out, for the next of its class.
	 *
	 * @param string|null $key What it was set up from (made_key(), asked
	 *                         before it was set up).
	 *
	 * @return void
	 * @since 1.0.0
	 */
	protected function keep_as_made( ?string $key ): void {
		if ( null === $key ) {
			return;
		}

		$parsers = [];

		// Kept without the query that made them, so they hold on to none.
		foreach ( $this->parsers as $name => $parser ) {
			$copy         = clone $parser;
			$copy->caller = null;

			$parsers[ $name ] = $copy;
		}

		self::$made[ $key ] = [
			'table_name'              => $this->table_name,
			'table_alias'             => $this->table_alias,
			'cache_group'             => $this->cache_group,
			'item_shape'              => $this->item_shape,
			'query_var_parsers'       => $this->query_var_parsers,
			'query_var_defaults'      => $this->query_var_defaults,
			'query_var_default_value' => $this->query_var_default_value,
			'parsers'                 => $parsers,
		];
	}

	/**
	 * What a query is set up from: its class, its one Schema and the names
	 * it was given. Null for one whose Schema is not shared, or whose
	 * parsers something filters.
	 *
	 * @return string|null
	 * @since 1.0.0
	 */
	protected function made_key(): ?string {
		if ( ! $this->table_schema instanceof Schema ) {
			return null;
		}

		$filter = $this->apply_hook_prefix( 'query_var_parsers' );

		if ( '' !== $filter && has_filter( $filter ) ) {
			return null;
		}

		return implode(
			'|',
			[
				static::class,
				$this->table_schema::class,
				(string) $this->table_name,
				(string) $this->table_alias,
				(string) $this->cache_group,
				(string) $this->item_name_plural,
				(string) $this->item_shape,
				(string) $this->prefix,
				implode( ',', (array) $this->query_var_parsers ),
			]
		);
	}
}
