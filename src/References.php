<?php
/**
 * What the plugin's rows are called somewhere else.
 *
 * @package     SugarCommerce\Data
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Data;

defined( 'ABSPATH' ) || exit;

/**
 * A row's ids at outside services, in one table beside the plugin's own.
 *
 * An order is a checkout session and a payment at one payment service and
 * an order and a capture at another; a price is a product and a price at
 * each, in test and in live. Kept as columns, that is a column per id per
 * service on every table, and a second service is a migration. Kept here,
 * it is a row: `object_type`, `object_id`, the service, the `mode` it
 * exists in, `ref_type` and `ref_id`.
 *
 * The table is the plugin's -- generated like any other -- with:
 *
 * - a unique index on (service, mode, ref_type, ref_id). An outside id is
 *   one thing's, so a second row claiming it is refused by the database.
 *   That refusal is the point: two webhooks racing to make one order both
 *   get past "is there one already?", and only one of them can then record
 *   the id. set() answers false to the other;
 * - an index on (object_type, object_id), for reading an object's ids.
 *
 * What a join table costs, and how it is paid for:
 *
 * - **reading forwards**, an object's ids, is one query for all of them,
 *   kept in the object cache until one is written. A list of fifty rows
 *   reads them for all fifty in one query with prime();
 * - **reading backwards**, which object an id is, is one query on the
 *   unique index; the row it names is then read through its own cache.
 *
 * One id per object, service, mode and type: set() replaces what was
 * there. Writing nothing is refused -- clear() says it on purpose -- since
 * an id lost by accident is an object minted twice the next time anything
 * asks for it.
 *
 * @since 1.0.0
 */
final class References {

	/**
	 * The table, without `$wpdb->prefix`.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * The column naming the outside service.
	 *
	 * @var string
	 */
	private string $service;

	/**
	 * The object cache group.
	 *
	 * @var string
	 */
	private string $group;

	/**
	 * Use a table of references.
	 *
	 * @param string $table   The table, without `$wpdb->prefix`.
	 * @param string $service The column naming the service: `gateway`,
	 *                        `service`, `provider`.
	 * @param string $group   The object cache group; the table's name by default.
	 *
	 * @since 1.0.0
	 */
	public function __construct( string $table, string $service = 'service', string $group = '' ) {
		$this->table   = $table;
		$this->service = (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $service ) );
		$this->group   = '' !== $group ? $group : $table;
	}

	/**
	 * Every id an object has, at every service and in every mode.
	 *
	 * @param string $object_type The object type.
	 * @param int    $object_id   The object.
	 *
	 * @return array<int, array{service: string, mode: string, ref_type: string, ref_id: string}>
	 *         Oldest first.
	 * @since 1.0.0
	 */
	public function all( string $object_type, int $object_id ): array {
		if ( $object_id < 1 || '' === $object_type ) {
			return [];
		}

		$found = false;
		$rows  = wp_cache_get( self::key( $object_type, $object_id ), $this->group, false, $found );

		if ( $found && is_array( $rows ) ) {
			return $rows;
		}

		$this->prime( $object_type, [ $object_id ] );

		$rows = wp_cache_get( self::key( $object_type, $object_id ), $this->group );

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * One of an object's ids.
	 *
	 * @param string $object_type The object type.
	 * @param int    $object_id   The object.
	 * @param string $service     The service.
	 * @param string $ref_type    Which id.
	 * @param string $mode        The mode, or '' for whichever it has: for
	 *                            an object that only ever exists in one.
	 *                            Asked of one with an id in each, the newer.
	 *
	 * @return string Empty when there is none.
	 * @since 1.0.0
	 */
	public function get( string $object_type, int $object_id, string $service, string $ref_type, string $mode = '' ): string {
		$id = '';

		foreach ( $this->all( $object_type, $object_id ) as $row ) {
			if ( $row['service'] === $service && $row['ref_type'] === $ref_type && ( '' === $mode || $row['mode'] === $mode ) ) {
				$id = $row['ref_id'];
			}
		}

		return $id;
	}

	/**
	 * Record an object's id, in place of the one it had.
	 *
	 * @param string $object_type The object type.
	 * @param int    $object_id   The object.
	 * @param string $service     The service.
	 * @param string $ref_type    Which id.
	 * @param string $ref_id      The id.
	 * @param string $mode        The mode it exists in.
	 *
	 * @return bool False for an empty id, and when the id is already
	 *              another object's -- found before writing, or refused by
	 *              the unique index when two writes race.
	 * @since 1.0.0
	 */
	public function set( string $object_type, int $object_id, string $service, string $ref_type, string $ref_id, string $mode ): bool {
		global $wpdb;

		if ( $object_id < 1 || '' === $object_type || '' === $service || '' === $ref_type || '' === $ref_id ) {
			return false;
		}

		$held = $this->find( $service, $ref_type, $ref_id, $mode );

		if ( null !== $held ) {
			return $held['object_type'] === $object_type && $held['object_id'] === $object_id;
		}

		$now   = gmdate( 'Y-m-d H:i:s' );
		$slot  = $this->slot( $object_type, $object_id, $service, $ref_type, $mode );
		$table = $this->table();

		// The database is the judge of whether the id is free, and a no
		// from it is an answer, not something to print.
		$suppressed = $wpdb->suppress_errors( true );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A table of the plugin's own, cached per object above.
		if ( $slot > 0 ) {
			$written = $wpdb->update(
				$table,
				[
					'ref_id'        => $ref_id,
					'date_modified' => $now,
				],
				[ 'id' => $slot ]
			);
		} else {
			$written = $wpdb->insert(
				$table,
				[
					'object_type'   => $object_type,
					'object_id'     => $object_id,
					$this->service  => $service,
					'mode'          => $mode,
					'ref_type'      => $ref_type,
					'ref_id'        => $ref_id,
					'date_created'  => $now,
					'date_modified' => $now,
				]
			);
		}
		// phpcs:enable

		$wpdb->suppress_errors( $suppressed );

		$this->forget_cached( $object_type, $object_id );

		return false !== $written && $written > 0;
	}

	/**
	 * Forget an object's id.
	 *
	 * Nothing is done at the service: only the pointer goes.
	 *
	 * @param string $object_type The object type.
	 * @param int    $object_id   The object.
	 * @param string $service     The service.
	 * @param string $ref_type    Which id.
	 * @param string $mode        The mode, or '' for every mode's.
	 *
	 * @return bool Whether there was one to forget.
	 * @since 1.0.0
	 */
	public function clear( string $object_type, int $object_id, string $service, string $ref_type, string $mode = '' ): bool {
		global $wpdb;

		if ( $object_id < 1 ) {
			return false;
		}

		$where = [
			'object_type'  => $object_type,
			'object_id'    => $object_id,
			$this->service => $service,
			'ref_type'     => $ref_type,
		];

		if ( '' !== $mode ) {
			$where['mode'] = $mode;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A table of the plugin's own; the cache is dropped below.
		$deleted = (int) $wpdb->delete( $this->table(), $where );

		$this->forget_cached( $object_type, $object_id );

		return $deleted > 0;
	}

	/**
	 * Forget every id an object has: for an object being deleted.
	 *
	 * @param string $object_type The object type.
	 * @param int    $object_id   The object.
	 *
	 * @return int How many.
	 * @since 1.0.0
	 */
	public function forget( string $object_type, int $object_id ): int {
		global $wpdb;

		if ( $object_id < 1 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A table of the plugin's own; the cache is dropped below.
		$deleted = (int) $wpdb->delete(
			$this->table(),
			[
				'object_type' => $object_type,
				'object_id'   => $object_id,
			]
		);

		$this->forget_cached( $object_type, $object_id );

		return $deleted;
	}

	/**
	 * Which object an outside id belongs to.
	 *
	 * @param string $service     The service.
	 * @param string $ref_type    Which id.
	 * @param string $ref_id      The id.
	 * @param string $mode        The mode it is from, or '' for either.
	 * @param string $object_type Only an object of this type, or '' for any.
	 *
	 * @return array{object_type: string, object_id: int, mode: string}|null
	 * @since 1.0.0
	 */
	public function find( string $service, string $ref_type, string $ref_id, string $mode = '', string $object_type = '' ): ?array {
		global $wpdb;

		if ( '' === $service || '' === $ref_type || '' === $ref_id ) {
			return null;
		}

		$sql    = 'SELECT object_type, object_id, mode FROM %i WHERE %i = %s AND ref_type = %s AND ref_id = %s';
		$params = [ $this->table(), $this->service, $service, $ref_type, $ref_id ];

		if ( '' !== $mode ) {
			$sql     .= ' AND mode = %s';
			$params[] = $mode;
		}

		if ( '' !== $object_type ) {
			$sql     .= ' AND object_type = %s';
			$params[] = $object_type;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One read on the unique index; the SQL is built above from placeholders only.
		$row = $wpdb->get_row( $wpdb->prepare( $sql . ' ORDER BY id DESC LIMIT 1', $params ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return [
			'object_type' => (string) $row['object_type'],
			'object_id'   => (int) $row['object_id'],
			'mode'        => (string) $row['mode'],
		];
	}

	/**
	 * Read the ids of many objects of one type at once.
	 *
	 * For a list: fifty rows, one query, and each object's all() and get()
	 * answer from the cache after it.
	 *
	 * @param string     $object_type The object type.
	 * @param array<int> $object_ids  The objects.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function prime( string $object_type, array $object_ids ): void {
		global $wpdb;

		$ids = [];

		foreach ( $object_ids as $id ) {
			$id    = (int) $id;
			$found = false;

			if ( $id > 0 ) {
				wp_cache_get( self::key( $object_type, $id ), $this->group, false, $found );
			}

			if ( $id > 0 && ! $found ) {
				$ids[ $id ] = [];
			}
		}

		if ( [] === $ids ) {
			return;
		}

		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The only thing interpolated is a run of %d placeholders, one for each id.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read once, and kept in the object cache below.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT object_id, %i AS service, mode, ref_type, ref_id
				FROM %i
				WHERE object_type = %s
				AND object_id IN ({$in})
				ORDER BY id ASC",
				array_merge( [ $this->service, $this->table(), $object_type ], array_keys( $ids ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		foreach ( (array) $rows as $row ) {
			$ids[ (int) $row['object_id'] ][] = [
				'service'  => (string) $row['service'],
				'mode'     => (string) $row['mode'],
				'ref_type' => (string) $row['ref_type'],
				'ref_id'   => (string) $row['ref_id'],
			];
		}

		foreach ( $ids as $id => $refs ) {
			wp_cache_set( self::key( $object_type, (int) $id ), $refs, $this->group );
		}
	}

	/**
	 * The table's full name.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function table(): string {
		global $wpdb;

		return $wpdb->prefix . $this->table;
	}

	/**
	 * The row an object's id of one type and mode is kept in, if it has one.
	 *
	 * @param string $object_type The object type.
	 * @param int    $object_id   The object.
	 * @param string $service     The service.
	 * @param string $ref_type    Which id.
	 * @param string $mode        The mode.
	 *
	 * @return int The row's id, or nought.
	 * @since 1.0.0
	 */
	private function slot( string $object_type, int $object_id, string $service, string $ref_type, string $mode ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- About to be written; a cached answer could be stale.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE object_type = %s AND object_id = %d AND %i = %s AND ref_type = %s AND mode = %s ORDER BY id DESC LIMIT 1',
				$this->table(),
				$object_type,
				$object_id,
				$this->service,
				$service,
				$ref_type,
				$mode
			)
		);
	}

	/**
	 * Drop an object's cached ids.
	 *
	 * @param string $object_type The object type.
	 * @param int    $object_id   The object.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	private function forget_cached( string $object_type, int $object_id ): void {
		wp_cache_delete( self::key( $object_type, $object_id ), $this->group );
	}

	/**
	 * An object's cache key.
	 *
	 * @param string $object_type The object type.
	 * @param int    $object_id   The object.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function key( string $object_type, int $object_id ): string {
		return $object_type . ':' . $object_id;
	}
}
