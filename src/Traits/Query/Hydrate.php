<?php
/**
 * A row read from the table, made into its class the short way.
 *
 * @package     SugarCommerce\Data
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Traits\Query;

use BerlinDB\Database\Kern\Row;
use Closure;
use ReflectionClass;
use ReflectionMethod;

defined( 'ABSPATH' ) || exit;

/**
 * A row read from the table, made into its class the short way.
 *
 * BerlinDB makes every row it hands back as it makes a query or a column:
 * configured from its arguments. The row keeps a copy of the columns it
 * was given and a snapshot of every property it has, merges one over the
 * other and sets each property twice -- for a row whose class declares no
 * configuration at all, only its columns. A row then weighed about three
 * times what its values do, and the same row asked for twice is made
 * twice, so a page that reads a few hundred lines and the orders they
 * belong to carried megabytes of copies.
 *
 * A row class that leaves BerlinDB's construction as it is -- no
 * constructor, configuration or lifecycle step of its own -- is made here
 * instead: its columns set as properties, then its own init() (its casts),
 * as BerlinDB would end up. A class that changes any step of it is made by
 * BerlinDB, as before.
 *
 * @since 1.0.0
 */
trait Hydrate {

	/**
	 * Each row class, once looked at: how to make one without its
	 * constructor, or false for a class made as BerlinDB makes it.
	 *
	 * @var array<string, ReflectionClass<Row>|false>
	 * @since 1.0.0
	 */
	private static array $row_classes = [];

	/**
	 * Sets a new row's columns and finishes it, inside the row's scope.
	 *
	 * @var Closure|null
	 * @since 1.0.0
	 */
	private static ?Closure $fill_row = null;

	/**
	 * The steps of BerlinDB's construction a row class may change; one
	 * that does is made by BerlinDB.
	 *
	 * @since 1.0.0
	 */
	private const ROW_STEPS = [
		'__construct',
		'boot',
		'run',
		'start',
		'finish',
		'sunrise',
		'configure',
		'is_configuration',
		'is_strict_config',
		'stash_args',
		'parse_args',
		'special_args',
		'validate_args',
		'get_config_callbacks',
		'set_vars',
		'consume_args',
		'sunset',
	];

	/**
	 * A row of a class, made from what the table gave -- or null for a
	 * class BerlinDB must make itself.
	 *
	 * @param string $class The row's class.
	 * @param mixed  $item  The columns: an object or an array.
	 *
	 * @return Row|null
	 * @since 1.0.0
	 */
	protected static function made_row( string $class, mixed $item ): ?Row {
		if ( ! is_object( $item ) && ! is_array( $item ) ) {
			return null;
		}

		$class = ltrim( $class, '\\' );
		$made  = self::$row_classes[ $class ] ??= self::row_class( $class );

		if ( false === $made ) {
			return null;
		}

		self::$fill_row ??= Closure::bind(
			static function ( Row $row, array $columns ): void {
				foreach ( $columns as $key => $value ) {
					$row->{$key} = $value;
				}

				// Where BerlinDB's construction leaves a row: configured,
				// its own init() run, booted.
				$row->configured = true;
				$row->init();
				$row->booted = true;
			},
			null,
			Row::class
		);

		$row = $made->newInstanceWithoutConstructor();

		( self::$fill_row )( $row, (array) $item );

		return $row;
	}

	/**
	 * How to make a row of a class without its constructor, when its
	 * construction is BerlinDB's own.
	 *
	 * @param string $class The row's class.
	 *
	 * @return ReflectionClass<Row>|false
	 * @since 1.0.0
	 */
	private static function row_class( string $class ): ReflectionClass|false {
		if ( '' === $class || ! class_exists( $class ) || ! is_a( $class, Row::class, true ) ) {
			return false;
		}

		foreach ( self::ROW_STEPS as $step ) {
			if ( ! method_exists( $class, $step ) || Row::class !== ( new ReflectionMethod( $class, $step ) )->getDeclaringClass()->getName() ) {
				return false;
			}
		}

		return new ReflectionClass( $class );
	}
}
