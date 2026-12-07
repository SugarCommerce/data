<?php
/**
 * The distinct values of a column, kept.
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
 * A short list kept in an option, so a filter dropdown does not read a table.
 *
 * "Which countries is anybody in" is every row of a table boiled down to a
 * dozen codes, and a list screen asks it on every page. The answer changes
 * when a row arrives with a new value and hardly ever otherwise, so it is
 * worked out once with a SELECT DISTINCT and kept -- one list for the table,
 * or one for each value of a column that splits it (test and live orders,
 * which are never shown together).
 *
 * Kept as an autoloaded option, not a transient: a transient with an expiry
 * is not loaded with the others, so on a site without a persistent object
 * cache reading one is a query or two -- to save one query.
 *
 * Kept right by the plugin's own writes, and narrowly (listen() hooks the
 * `{prefix}_add_{object}`, `_update_` and `_delete_` actions the generated
 * functions fire):
 *
 * - a row added with a value the list has not got: the value is put in the
 *   list where it stands. Nothing is read;
 * - a row moved to another value or list, or deleted: the list it was in is
 *   forgotten, because that may have been the last row with its value and
 *   only the table knows. It is worked out again when next wanted;
 * - anything else leaves it alone.
 *
 * A write that goes round those functions (SQL by hand, an import straight
 * into the table) is not seen, so a list is only believed for `lifetime`,
 * and then worked out again whether or not anything was noticed.
 *
 * Settings:
 *
 * - `table`: the table, without `$wpdb->prefix`. Required;
 * - `column`: the column whose values are kept. Required;
 * - `split`: `[ 'column' => 'is_test', 'lists' => [ 'test' => 1, 'live' => 0 ] ]`
 *   for one list per value of a column, each kept under `{option}_{list}`;
 *   and `of`: `( mixed $value ): string`, the list a row with that value
 *   is in -- by default the one whose value it equals, a missing value
 *   being nought;
 * - `prefix`, `object`: whose write actions listen() hooks, and whose
 *   `{prefix}_get_{object}()` reads a row before and after it changes;
 * - `row`: `( int $id ): object|array|null`, in place of that reader;
 * - `clean`: `( mixed $value ): string`, a new row's value made safe;
 * - `ready`: `( ): bool`, whether the table can be read yet; an empty list
 *   until it says so;
 * - `lifetime`: seconds a list is believed; a day.
 *
 * @since 1.0.0
 */
final class Distinct {

	/**
	 * The option a list is kept in, or the start of each list's.
	 *
	 * @var string
	 */
	private string $option;

	/**
	 * The settings.
	 *
	 * @var array<string, mixed>
	 */
	private array $config;

	/**
	 * Where a row was before it was changed or deleted: its list, and its value.
	 *
	 * @var array<int, array{0: string, 1: string}> By id.
	 */
	private array $before = [];

	/**
	 * A kept list of a column's distinct values.
	 *
	 * @param string               $option The option it is kept in; a split
	 *                                     table's lists are `{option}_{list}`.
	 * @param array<string, mixed> $config As the class describes.
	 *
	 * @since 1.0.0
	 */
	public function __construct( string $option, array $config ) {
		$this->option = $option;
		$this->config = $config + [
			'table'    => '',
			'column'   => '',
			'split'    => [],
			'prefix'   => '',
			'object'   => '',
			'row'      => null,
			'clean'    => null,
			'ready'    => null,
			'lifetime' => DAY_IN_SECONDS,
		];
	}

	/**
	 * Listen for the plugin's writes that can change a list.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function listen(): void {
		$hook = $this->config['prefix'] . '_%s_' . $this->config['object'];

		add_action(
			sprintf( $hook, 'add' ),
			function ( $id, $data = [] ): void {
				$this->added( (array) $data );
			},
			10,
			2
		);

		add_action(
			sprintf( $hook, 'before_update' ),
			function ( $id, $data = [] ): void {
				$this->changing( (int) $id, (array) $data );
			},
			10,
			2
		);

		add_action(
			sprintf( $hook, 'update' ),
			function ( $id ): void {
				$this->changed( (int) $id );
			}
		);

		add_action(
			sprintf( $hook, 'before_delete' ),
			function ( $id ): void {
				$this->remember( (int) $id );
			}
		);

		add_action(
			sprintf( $hook, 'delete' ),
			function ( $id ): void {
				$this->deleted( (int) $id );
			}
		);
	}

	/**
	 * The distinct values, in order.
	 *
	 * @param string $list Which list, for a split table: a key of `lists`.
	 *
	 * @return array<int, string> Empty for a list there is not.
	 * @since 1.0.0
	 */
	public function get( string $list = '' ): array {
		$key = $this->key( $list );

		if ( null === $key || ( is_callable( $this->config['ready'] ) && ! call_user_func( $this->config['ready'] ) ) ) {
			return [];
		}

		$kept = $this->kept( $key );

		if ( null !== $kept ) {
			return $kept;
		}

		global $wpdb;

		$column = (string) $this->config['column'];
		$values = [ $column, $wpdb->prefix . $this->config['table'], $column ];
		$query  = "SELECT DISTINCT %i FROM %i WHERE %i != ''";

		if ( '' !== $list ) {
			$value    = $this->config['split']['lists'][ $list ];
			$query   .= ' AND %i = ' . ( is_int( $value ) ? '%d' : '%s' );
			$values[] = (string) $this->config['split']['column'];
			$values[] = $value;
		}

		$query   .= ' ORDER BY %i';
		$values[] = $column;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Built from literals just above; kept just below.
		$found  = (array) $wpdb->get_col( $wpdb->prepare( $query, $values ) );
		$values = array_values( array_filter( array_map( 'strval', $found ) ) );

		$this->keep( $key, $values, time() );

		return $values;
	}

	/**
	 * Forget every list, to be worked out again when next wanted.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function forget(): void {
		foreach ( $this->keys() as $key ) {
			delete_option( $key );
		}
	}

	/**
	 * A row was added: its value joins its list, if the list has not got it.
	 *
	 * @param array<string, mixed> $data What it was added with.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function added( array $data ): void {
		$value = $data[ $this->config['column'] ] ?? '';
		$value = is_callable( $this->config['clean'] ) ? (string) call_user_func( $this->config['clean'], $value ) : ( is_scalar( $value ) ? (string) $value : '' );

		if ( '' !== $value ) {
			$this->append( $this->list_key( $data ), $value );
		}
	}

	/**
	 * A row is about to be changed: note where it is, if the change names
	 * the column or the one that splits the table.
	 *
	 * @param int                  $id   The row.
	 * @param array<string, mixed> $data The change.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function changing( int $id, array $data ): void {
		$split = (string) ( $this->config['split']['column'] ?? '' );

		if ( array_key_exists( $this->config['column'], $data ) || ( '' !== $split && array_key_exists( $split, $data ) ) ) {
			$this->remember( $id );
		}
	}

	/**
	 * Note where a row is, before it is changed or deleted.
	 *
	 * @param int $id The row.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function remember( int $id ): void {
		$where = $this->where( $id );

		if ( null !== $where ) {
			$this->before[ $id ] = $where;
		}
	}

	/**
	 * A row was changed: did it move value, or list?
	 *
	 * @param int $id The row.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function changed( int $id ): void {
		$was = $this->before[ $id ] ?? null;
		$now = null === $was ? null : $this->where( $id );

		unset( $this->before[ $id ] );

		if ( null === $was || null === $now || $was === $now ) {
			return;
		}

		// Where it has gone has it now.
		if ( '' !== $now[1] ) {
			$this->append( $now[0], $now[1] );
		}

		// Where it was may have lost its last.
		if ( '' !== $was[0] && '' !== $was[1] ) {
			delete_option( $was[0] );
		}
	}

	/**
	 * A row was deleted: its value may have lost its last.
	 *
	 * @param int $id The row it was.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function deleted( int $id ): void {
		$was = $this->before[ $id ] ?? null;

		unset( $this->before[ $id ] );

		// Not known where it was: forget rather than be wrong.
		if ( null === $was ) {
			$this->forget();
		} elseif ( '' !== $was[0] && '' !== $was[1] ) {
			delete_option( $was[0] );
		}
	}

	/**
	 * Which list a row is in, and its value.
	 *
	 * @param int $id The row.
	 *
	 * @return array{0: string, 1: string}|null Null for a row that is not there.
	 * @since 1.0.0
	 */
	private function where( int $id ): ?array {
		$reader = $this->config['row'] ?? null;

		if ( ! is_callable( $reader ) ) {
			$reader = $this->config['prefix'] . '_get_' . $this->config['object'];
		}

		$row = is_callable( $reader ) ? call_user_func( $reader, $id ) : null;

		if ( ! is_object( $row ) && ! is_array( $row ) ) {
			return null;
		}

		$value = self::field( $row, (string) $this->config['column'] );

		return [ (string) $this->list_key( $row ), is_scalar( $value ) ? (string) $value : '' ];
	}

	/**
	 * One column of a row, or of what it was written with.
	 *
	 * @param object|array<string, mixed> $row  The row.
	 * @param string                      $name The column.
	 *
	 * @return mixed Null when it has none.
	 * @since 1.0.0
	 */
	private static function field( object|array $row, string $name ): mixed {
		return is_object( $row ) ? ( $row->{$name} ?? null ) : ( $row[ $name ] ?? null );
	}

	/**
	 * The option of the list a row belongs in.
	 *
	 * @param object|array<string, mixed> $row The row, or what it was written with.
	 *
	 * @return string|null Null when no list has its split value.
	 * @since 1.0.0
	 */
	private function list_key( object|array $row ): ?string {
		if ( empty( $this->config['split'] ) ) {
			return $this->option;
		}

		$value = self::field( $row, (string) $this->config['split']['column'] );
		$of    = $this->config['split']['of'] ?? null;

		if ( is_callable( $of ) ) {
			return $this->key( (string) call_user_func( $of, $value ) );
		}

		foreach ( (array) $this->config['split']['lists'] as $list => $equals ) {
			if ( (string) $equals === (string) ( $value ?? 0 ) || ( is_bool( $value ) && (int) $value === (int) $equals ) ) {
				return $this->key( (string) $list );
			}
		}

		return null;
	}

	/**
	 * Put a value in a kept list, where the list stands.
	 *
	 * Nothing is read from the table. A list that is not kept, or too old to
	 * believe, is left to be worked out when it is next wanted.
	 *
	 * @param string|null $key   The list's option.
	 * @param string      $value The value.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	private function append( ?string $key, string $value ): void {
		$kept = null === $key || '' === $key ? null : $this->kept( $key );

		if ( null === $kept || in_array( $value, $kept, true ) ) {
			return;
		}

		$kept[] = $value;

		sort( $kept );

		// As old as it was: adding to a list does not make the rest of it
		// any more recently checked.
		$this->keep( $key, $kept, (int) ( get_option( $key )['built'] ?? time() ) );
	}

	/**
	 * A kept list, if there is one young enough to believe.
	 *
	 * @param string $key The list's option.
	 *
	 * @return array<int, string>|null
	 * @since 1.0.0
	 */
	private function kept( string $key ): ?array {
		$kept = get_option( $key );

		if ( ! is_array( $kept ) || ! is_array( $kept['values'] ?? null ) || time() - (int) ( $kept['built'] ?? 0 ) >= (int) $this->config['lifetime'] ) {
			return null;
		}

		return array_values( array_map( 'strval', $kept['values'] ) );
	}

	/**
	 * Keep a list.
	 *
	 * @param string             $key    The list's option.
	 * @param array<int, string> $values The values.
	 * @param int                $built  When the table was last read for it.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	private function keep( string $key, array $values, int $built ): void {
		update_option(
			$key,
			[
				'values' => array_values( $values ),
				'built'  => $built,
			],
			true
		);
	}

	/**
	 * The option a list is kept in.
	 *
	 * @param string $list A key of `lists`; empty for a table not split.
	 *
	 * @return string|null Null for a list there is not.
	 * @since 1.0.0
	 */
	private function key( string $list ): ?string {
		if ( empty( $this->config['split'] ) ) {
			return '' === $list ? $this->option : null;
		}

		return array_key_exists( $list, (array) $this->config['split']['lists'] ) ? $this->option . '_' . $list : null;
	}

	/**
	 * Every list's option.
	 *
	 * @return array<int, string>
	 * @since 1.0.0
	 */
	private function keys(): array {
		if ( empty( $this->config['split'] ) ) {
			return [ $this->option ];
		}

		return array_map( fn( $list ): string => $this->option . '_' . $list, array_keys( (array) $this->config['split']['lists'] ) );
	}
}
