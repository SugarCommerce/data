<?php
/**
 * How long a plugin's rows are kept.
 *
 * @package     SugarCommerce\Data
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Data;

use SugarCommerce\Data\Traits\Retention\Preview;
use SugarCommerce\Data\Traits\Retention\Schedule;

defined( 'ABSPATH' ) || exit;

/**
 * Rows older than so many days cleared out, table by table, a bounded batch
 * at a time.
 *
 * A plugin registers each table it tidies -- baskets nobody paid for after
 * half a year, a webhook's record after ninety days, a log after a year --
 * and the registry does the rest the same way for each: the cut-off from the
 * days, a batch at a time within a limit and a time budget, nothing while
 * paused, and a preview of what is due that shares the deletion's WHERE.
 *
 * Settings, for the registry, each optional, and each a default a table can
 * override:
 *
 * - `batch`: the most rows one statement removes; 1,000;
 * - `limit`: the most rows one run of a table removes; 0 for as many as the
 *   budget allows;
 * - `budget`: the most seconds one run of a table spends; 20. No batch is
 *   started once it is spent;
 * - `paused`: `( ): bool`, nothing is removed while it says so -- a legal
 *   hold, the tables not installed;
 * - `job`: the daily WP-Cron hook, `{prefix}_retention` unless it says.
 *   Nothing is scheduled unless the plugin calls listen() or schedule();
 * - `clock`: `( ): float`, seconds now; microtime(). For tests.
 *
 * A table, register( $id, [ ... ] ):
 *
 * - `query`: its Query -- an object, a class name or `( ): Query`;
 * - `column`: the date a row is aged by; `date_created`;
 * - `where`, `except`: column => value or list, a row must or must not have;
 * - or in place of those three, `sweep`: `( string $before, int $limit ): int`,
 *   for something that is not rows by a date -- entries inside a record,
 *   a store that is not a table;
 * - `days`: an int or `( ): int`; 0 (or less) keeps everything;
 * - `filter`: a hook the days go through, if any;
 * - `preview`: whether due(), count() and remove() offer it; true for a
 *   `query`, never for a `sweep`;
 * - `name`: `( object $row ): string`, what due() calls a row;
 * - `delete`: `( int $id ): bool`, how remove() removes one -- the plugin's
 *   own delete function, so its hooks fire; the query's delete_item();
 * - `swept`: `( int $removed ): void`, after a run removed something;
 * - `batch`, `limit`, `budget`, `paused`: as above, for this table.
 *
 * @since 1.0.0
 */
final class Retention {

	use Preview;
	use Schedule;

	/**
	 * The tables, in the order they were registered.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $tables = [];

	/**
	 * Whether the daily job is hooked, so a run cut short can ask for more.
	 *
	 * @var bool
	 */
	private bool $listening = false;

	/**
	 * Set up a registry.
	 *
	 * @param string               $prefix The plugin's prefix: the job's name.
	 * @param array<string, mixed> $config The settings.
	 *
	 * @since 1.0.0
	 */
	public function __construct( private string $prefix, private array $config = [] ) {}

	/**
	 * Add a table, or replace one of the same id.
	 *
	 * @param string               $id    What the table is called here, and the `kind` of its rows in due().
	 * @param array<string, mixed> $table How it is kept.
	 *
	 * @return static
	 * @since 1.0.0
	 */
	public function register( string $id, array $table ): static {
		$this->tables[ $id ] = $table + [
			'column'  => 'date_created',
			'where'   => [],
			'except'  => [],
			'days'    => 0,
			'filter'  => '',
			'preview' => ! isset( $table['sweep'] ),
		];

		return $this;
	}

	/**
	 * Take a table out.
	 *
	 * @param string $id The table.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function unregister( string $id ): void {
		unset( $this->tables[ $id ] );
	}

	/**
	 * The tables registered, in order.
	 *
	 * @return array<int, string>
	 * @since 1.0.0
	 */
	public function ids(): array {
		return array_map( 'strval', array_keys( $this->tables ) );
	}

	/**
	 * Whether a table is registered.
	 *
	 * @param string $id The table.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function has( string $id ): bool {
		return isset( $this->tables[ $id ] );
	}

	/**
	 * How many days a table's rows are kept.
	 *
	 * @param string $id The table.
	 *
	 * @return int 0 for ever, and for a table nobody registered.
	 * @since 1.0.0
	 */
	public function days( string $id ): int {
		if ( ! $this->has( $id ) ) {
			return 0;
		}

		$days   = $this->tables[ $id ]['days'];
		$days   = (int) ( is_callable( $days ) ? $days() : $days );
		$filter = (string) $this->tables[ $id ]['filter'];

		if ( '' !== $filter ) {
			$days = (int) apply_filters( $filter, $days );
		}

		return max( 0, $days );
	}

	/**
	 * Every table's days, by id.
	 *
	 * @return array<string, int>
	 * @since 1.0.0
	 */
	public function periods(): array {
		$days = [];

		foreach ( $this->ids() as $id ) {
			$days[ $id ] = $this->days( $id );
		}

		return $days;
	}

	/**
	 * The moment before which a table's row is old enough to go.
	 *
	 * @param string $id The table.
	 *
	 * @return string UTC, `Y-m-d H:i:s`; '' while it is kept for ever.
	 * @since 1.0.0
	 */
	public function before( string $id ): string {
		$days = $this->days( $id );

		return $days > 0 ? gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) : '';
	}

	/**
	 * Whether nothing may be removed from a table now.
	 *
	 * @param string $id The table.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function paused( string $id ): bool {
		foreach ( [ $this->config['paused'] ?? null, $this->tables[ $id ]['paused'] ?? null ] as $paused ) {
			if ( is_callable( $paused ) && (bool) $paused() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Remove what is past one table's period: a batch at a time, until none
	 * is left, the limit is reached or the budget is spent.
	 *
	 * @param string   $id    The table.
	 * @param int|null $limit The most to remove this run, over the table's own.
	 *
	 * @return int How many went.
	 * @since 1.0.0
	 */
	public function clear( string $id, ?int $limit = null ): int {
		[ $removed, $full ] = $this->run( $id, $limit );

		$this->more( $full );

		return $removed;
	}

	/**
	 * Remove what is past its period from every table, in the order they
	 * were registered, each within its own limit and budget.
	 *
	 * When the daily job is hooked and a table stopped with a full batch
	 * behind it, the job runs again in a minute rather than in a day, so a
	 * site that has just shortened a period catches up without one run
	 * holding a lock on a large table.
	 *
	 * @param mixed $more `more` when the job is catching up; unused.
	 *
	 * @return int How many went, from every table.
	 * @since 1.0.0
	 */
	public function sweep( mixed $more = null ): int {
		unset( $more );

		$removed = 0;
		$behind  = false;

		foreach ( $this->ids() as $id ) {
			[ $gone, $full ] = $this->run( $id );

			$removed += $gone;
			$behind   = $behind || $full;
		}

		$this->more( $behind );

		return $removed;
	}

	/**
	 * One table's run.
	 *
	 * @param string   $id    The table.
	 * @param int|null $limit Over the table's own limit.
	 *
	 * @return array{0: int, 1: bool} How many went, and whether the last batch was full.
	 * @since 1.0.0
	 */
	private function run( string $id, ?int $limit = null ): array {
		$before = $this->before( $id );

		if ( '' === $before || $this->paused( $id ) ) {
			return [ 0, false ];
		}

		$sweep = $this->sweeper( $id );

		if ( null === $sweep ) {
			return [ 0, false ];
		}

		$batch   = max( 1, (int) $this->setting( $id, 'batch', 1000 ) );
		$limit   = max( 0, $limit ?? (int) $this->setting( $id, 'limit', 0 ) );
		$until   = $this->now() + max( 0.0, (float) $this->setting( $id, 'budget', 20 ) );
		$removed = 0;

		do {
			$want     = $limit > 0 ? min( $batch, $limit - $removed ) : $batch;
			$got      = max( 0, (int) $sweep( $before, $want ) );
			$removed += $got;
			$full     = $got >= $want;
		} while ( $full && ( $limit < 1 || $removed < $limit ) && $this->now() < $until );

		$swept = $this->tables[ $id ]['swept'] ?? null;

		if ( $removed > 0 && is_callable( $swept ) ) {
			$swept( $removed );
		}

		return [ $removed, $full ];
	}

	/**
	 * What removes a batch of a table's rows.
	 *
	 * @param string $id The table.
	 *
	 * @return callable|null `( string $before, int $limit ): int`.
	 * @since 1.0.0
	 */
	private function sweeper( string $id ): ?callable {
		$sweep = $this->tables[ $id ]['sweep'] ?? null;

		if ( is_callable( $sweep ) ) {
			return $sweep;
		}

		$query = $this->query( $id );

		if ( null === $query ) {
			return null;
		}

		[ $column, , $where, $except ] = $this->condition( $id );

		return static fn( string $before, int $limit ): int => $query->sweep( $column, $before, $where, $except, $limit );
	}

	/**
	 * A table's query, if it has one.
	 *
	 * @param string $id The table.
	 *
	 * @return Query|null
	 * @since 1.0.0
	 */
	private function query( string $id ): ?Query {
		$query = $this->tables[ $id ]['query'] ?? null;

		if ( is_string( $query ) && class_exists( $query ) ) {
			$query = new $query();
		} elseif ( $query instanceof \Closure ) {
			$query = $query();
		}

		return $query instanceof Query ? $query : null;
	}

	/**
	 * A table's condition, as sweep() and its kin take it.
	 *
	 * @param string $id The table.
	 *
	 * @return array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, mixed>} Column, before, where, except.
	 * @since 1.0.0
	 */
	private function condition( string $id ): array {
		return [
			(string) $this->tables[ $id ]['column'],
			$this->before( $id ),
			(array) $this->tables[ $id ]['where'],
			(array) $this->tables[ $id ]['except'],
		];
	}

	/**
	 * A table's setting, or the registry's.
	 *
	 * @param string $id        The table.
	 * @param string $key       The setting.
	 * @param mixed  $otherwise When neither says.
	 *
	 * @return mixed
	 * @since 1.0.0
	 */
	private function setting( string $id, string $key, mixed $otherwise ): mixed {
		return $this->tables[ $id ][ $key ] ?? $this->config[ $key ] ?? $otherwise;
	}

	/**
	 * Seconds, now.
	 *
	 * @return float
	 * @since 1.0.0
	 */
	private function now(): float {
		$clock = $this->config['clock'] ?? null;

		return is_callable( $clock ) ? (float) $clock() : microtime( true );
	}
}
