<?php
/**
 * Rows looked up by id: many at once, and misses remembered.
 *
 * @package SugarCommerce\Data
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Tests;

use Acme\Database\Queries\Widget;

/**
 * A row not there is asked about once until the table changes, and a list
 * of ids is one query.
 */
final class LookupsTest extends TestCase {

	/**
	 * How many queries a callback runs.
	 *
	 * @param callable $callback What to run.
	 *
	 * @return int
	 */
	private static function counted( callable $callback ): int {
		return count( self::queries( $callback ) );
	}

	/**
	 * A widget.
	 *
	 * @param string $name Its name.
	 *
	 * @return int Its id.
	 */
	private static function widget( string $name ): int {
		return (int) ( new Widget() )->add_item(
			[
				'name'     => $name,
				'status'   => 'active',
				'price'    => 100,
				'currency' => 'USD',
			]
		);
	}

	/**
	 * Asking three times for a row that is not there asks the database once.
	 *
	 * @return void
	 */
	public function test_a_missing_row_is_asked_for_once(): void {
		$missing = self::widget( 'gone' ) + 1000;

		$count = self::counted(
			static function () use ( $missing ): void {
				for ( $i = 0; $i < 3; $i++ ) {
					self::assertFalse( ( new Widget() )->get_item( $missing ) );
				}
			}
		);

		$this->assertSame( 1, $count );
	}

	/**
	 * A row written after the miss is found: any write moves the table's
	 * stamp, and the miss is forgotten.
	 *
	 * @return void
	 */
	public function test_an_insert_forgets_the_miss(): void {
		$next = self::widget( 'before' ) + 1;

		$this->assertFalse( ( new Widget() )->get_item( $next ) );

		$id = (int) ( new Widget() )->add_item(
			[
				'id'       => $next,
				'name'     => 'arrived',
				'status'   => 'active',
				'price'    => 100,
				'currency' => 'USD',
			]
		);

		$this->assertSame( $next, $id );

		$row = ( new Widget() )->get_item( $next );

		$this->assertIsObject( $row );
		$this->assertSame( 'arrived', $row->name );
	}

	/**
	 * A row written with SQL of its own and announced with forget_items()
	 * is found as well.
	 *
	 * @return void
	 */
	public function test_forget_items_forgets_the_miss(): void {
		global $wpdb;

		$next  = self::widget( 'before' ) + 1;
		$query = new Widget();

		$this->assertFalse( $query->get_item( $next ) );

		$wpdb->insert(
			$wpdb->prefix . 'acme_widgets',
			[
				'id'       => $next,
				'name'     => 'by hand',
				'status'   => 'active',
				'price'    => 1,
				'currency' => 'USD',
			]
		);

		$query->forget_items( [ $next ] );

		$this->assertSame( 'by hand', ( new Widget() )->get_item( $next )->name );
	}

	/**
	 * A miss by another column is remembered as well, and forgotten at a
	 * write.
	 *
	 * @return void
	 */
	public function test_a_miss_by_another_column_is_remembered(): void {
		$name = 'nobody-' . wp_generate_password( 8, false );

		$count = self::counted(
			static function () use ( $name ): void {
				self::assertFalse( ( new Widget() )->get_item_by( 'name', $name ) );
				self::assertFalse( ( new Widget() )->get_item_by( 'name', $name ) );
			}
		);

		$this->assertSame( 1, $count );

		self::widget( $name );

		$this->assertSame( $name, ( new Widget() )->get_item_by( 'name', $name )->name );
	}

	/**
	 * While the cache is held still nothing remembered is trusted.
	 *
	 * @return void
	 */
	public function test_nothing_is_trusted_while_additions_are_suspended(): void {
		$missing = self::widget( 'x' ) + 1000;

		( new Widget() )->get_item( $missing );

		wp_suspend_cache_addition( true );

		try {
			$count = self::counted( static fn() => ( new Widget() )->get_item( $missing ) );
		} finally {
			wp_suspend_cache_addition( false );
		}

		$this->assertSame( 1, $count );
	}

	/**
	 * Many ids are one query for those not cached, and the ids not there
	 * are not asked about again, one by one or as a list.
	 *
	 * @return void
	 */
	public function test_many_ids_are_one_query_and_misses_are_kept(): void {
		$a       = self::widget( 'a' );
		$b       = self::widget( 'b' );
		$missing = $b + 500;

		wp_cache_flush();

		$rows  = [];
		$count = self::counted(
			static function () use ( &$rows, $a, $b, $missing ): void {
				$rows = ( new Widget() )->get_items_by_id( [ $b, $missing, $a, $b ] );
			}
		);

		$this->assertSame( [ $b, $a ], array_keys( $rows ) );
		$this->assertSame( 'a', $rows[ $a ]->name );
		$this->assertLessThanOrEqual( 2, $count, 'The rows, and at most their meta.' );

		$again = self::counted(
			static function () use ( $a, $b, $missing ): void {
				( new Widget() )->get_item( $missing );
				( new Widget() )->get_item( $a );
				( new Widget() )->get_items_by_id( [ $a, $b, $missing ] );
			}
		);

		$this->assertSame( 0, $again );
	}

	/**
	 * Rows by a column are one query -- not ids, then rows -- and their
	 * meta one more; afterwards each is read from the cache by id.
	 *
	 * @return void
	 */
	public function test_rows_by_a_column_are_one_query(): void {
		$currency = 'Q' . strtoupper( wp_generate_password( 2, false, false ) );
		$ids      = [];

		foreach ( [ 'a', 'b', 'c' ] as $name ) {
			$ids[ $name ] = (int) ( new Widget() )->add_item(
				[
					'name'     => $name,
					'status'   => 'c' === $name ? 'inactive' : 'active',
					'price'    => 100,
					'currency' => $currency,
				]
			);
		}

		wp_cache_flush();

		$rows  = [];
		$count = self::counted(
			static function () use ( &$rows, $currency ): void {
				$rows = ( new Widget() )->get_items_where_in( 'currency', [ $currency, 'NONE' ], [ 'status' => 'active' ] );
			}
		);

		$this->assertSame( [ $ids['a'], $ids['b'] ], array_keys( $rows ) );
		$this->assertSame( 'b', $rows[ $ids['b'] ]->name );
		$this->assertLessThanOrEqual( 2, $count, 'The rows, and at most their meta.' );

		$this->assertSame(
			0,
			self::counted(
				static function () use ( $ids, $currency ): void {
					( new Widget() )->get_item( $ids['a'] );
					( new Widget() )->get_items_by_id( [ $ids['a'], $ids['b'] ] );
					self::assertCount( 2, ( new Widget() )->get_items_where_in( 'currency', [ $currency, 'NONE' ], [ 'status' => 'active' ] ) );
				}
			),
			'Read from the cache afterwards, the same question too.'
		);

		// A row written since is found: the table's stamp moved.
		$d = (int) ( new Widget() )->add_item(
			[
				'name'     => 'd',
				'status'   => 'active',
				'price'    => 100,
				'currency' => $currency,
			]
		);

		$this->assertSame( [ $ids['a'], $ids['b'], $d ], array_keys( ( new Widget() )->get_items_where_in( 'currency', [ $currency, 'NONE' ], [ 'status' => 'active' ] ) ) );
	}

	/**
	 * Rows read without their meta are one query.
	 *
	 * @return void
	 */
	public function test_rows_by_a_column_without_their_meta_are_one_query(): void {
		$currency = 'M' . strtoupper( wp_generate_password( 2, false, false ) );
		$id       = (int) ( new Widget() )->add_item(
			[
				'name'     => 'm',
				'status'   => 'active',
				'price'    => 100,
				'currency' => $currency,
			]
		);

		wp_cache_flush();

		$rows  = [];
		$count = self::counted(
			static function () use ( &$rows, $currency ): void {
				$rows = ( new Widget() )->get_items_where_in( 'currency', [ $currency ], [], false );
			}
		);

		$this->assertSame( [ $id ], array_keys( $rows ) );
		$this->assertSame( 1, $count );
	}

	/**
	 * A column the table does not have, or no values, finds nothing and
	 * asks nothing.
	 *
	 * @return void
	 */
	public function test_rows_by_no_column_are_nothing(): void {
		$this->assertSame( 0, self::counted( static fn() => ( new Widget() )->get_items_where_in( 'colour', [ 'red' ] ) ) );
		$this->assertSame( 0, self::counted( static fn() => ( new Widget() )->get_items_where_in( 'currency', [ '', 0 ] ) ) );
		$this->assertSame( 0, self::counted( static fn() => ( new Widget() )->get_items_where_in( 'currency', [ 'USD' ], [ 'colour' => 'red' ] ) ) );
	}

	/**
	 * Nothing asked for is nothing read.
	 *
	 * @return void
	 */
	public function test_no_ids_is_no_query(): void {
		$this->assertSame( 0, self::counted( static fn() => ( new Widget() )->get_items_by_id( [ 0, '', -1 ] ) ) );
	}

	/**
	 * An id list keeps whole numbers above zero, each once, in order.
	 *
	 * @return void
	 */
	public function test_an_id_list_is_positive_unique_and_ordered(): void {
		$this->assertSame( [ 3, 7 ], Widget::id_list( [ '3', 0, 3, -1, 'x', 7, '7' ] ) );
		$this->assertSame( [], Widget::id_list( [] ) );
	}

	/**
	 * A query's filters keep what matches rows and drop what pages, orders
	 * or shapes them.
	 *
	 * @return void
	 */
	public function test_filters_drop_paging_order_and_shape(): void {
		$args = [
			'status'  => 'paid',
			'count'   => true,
			'fields'  => 'ids',
			'number'  => 20,
			'offset'  => 40,
			'orderby' => 'id',
			'order'   => 'DESC',
		];

		$this->assertSame( [ 'status' => 'paid' ], Widget::filters( $args ) );
	}
}
