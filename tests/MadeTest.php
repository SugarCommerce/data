<?php
/**
 * What a query works out of its class as it is made, worked out once.
 *
 * @package SugarCommerce\Data
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Tests;

use Acme\Database\Queries\Widget;
use SugarCommerce\Data\Tests\Support\CountedKeysIn;
use SugarCommerce\Data\Tests\Support\CountedKeysWidget;

/**
 * A query of a class set up as the first was, with parsers of its own --
 * and set up in full while something filters the parsers.
 */
final class MadeTest extends TestCase {

	/**
	 * A query's set-up, read from the inside.
	 *
	 * @param object $query The query.
	 *
	 * @return array<string, mixed>
	 */
	private static function made( object $query ): array {
		return ( fn(): array => [
			'table_name'  => $this->table_name,
			'table_alias' => $this->table_alias,
			'cache_group' => $this->cache_group,
			'defaults'    => $this->query_var_defaults,
			'sentinel'    => $this->query_var_default_value,
			'parsers'     => $this->parsers,
		] )->call( $query );
	}

	/**
	 * However many queries of a class are made, its query vars are worked
	 * out once; each later one has the same names and defaults, and parsers
	 * of its own that point at it.
	 *
	 * @return void
	 */
	public function test_every_query_of_a_class_is_set_up_once(): void {
		$first = new CountedKeysWidget();
		$asked = CountedKeysIn::$asked;
		$made  = self::made( $first );

		for ( $i = 0; $i < 50; $i++ ) {
			$query = new CountedKeysWidget();
			$now   = self::made( $query );

			$this->assertSame( $query, $now['parsers']['in']->caller );
			$this->assertNotSame( $made['parsers']['in'], $now['parsers']['in'] );

			foreach ( [ 'table_name', 'table_alias', 'cache_group', 'defaults', 'sentinel' ] as $key ) {
				$this->assertSame( $made[ $key ], $now[ $key ], $key );
			}
		}

		$this->assertSame( $asked, CountedKeysIn::$asked, 'A later query worked out its query vars again.' );
		$this->assertSame( $first, self::made( $first )['parsers']['in']->caller );
		$this->assertArrayHasKey( 'id__in', $made['defaults'] );
	}

	/**
	 * A query set up as the last was finds what one set up in full finds.
	 *
	 * @return void
	 */
	public function test_a_query_set_up_as_made_finds_the_same_rows(): void {
		$ids = [];

		foreach ( [ 'Made one', 'Made two', 'Made three' ] as $name ) {
			$ids[] = (int) ( new Widget() )->add_item( [ 'name' => $name ] );
		}

		$args  = [
			'id__in'  => [ $ids[0], $ids[2] ],
			'orderby' => 'id',
			'order'   => 'ASC',
		];
		$names = static fn( array $rows ): array => array_values( wp_list_pluck( $rows, 'name' ) );

		new CountedKeysWidget();

		$this->assertSame( [ 'Made one', 'Made three' ], $names( ( new CountedKeysWidget() )->query( $args ) ) );
		$this->assertSame( [ 'Made one', 'Made three' ], $names( ( new Widget() )->query( $args ) ) );
		$this->assertSame( 'Made two', ( new Widget() )->get_item( $ids[1] )->name );
	}

	/**
	 * While something filters the parsers, every query is set up in full.
	 *
	 * @return void
	 */
	public function test_filtered_parsers_are_worked_out_for_each_query(): void {
		new CountedKeysWidget();

		$filter = static fn( $parsers ) => $parsers;

		add_filter( 'acme_query_var_parsers', $filter );

		try {
			$asked = CountedKeysIn::$asked;

			new CountedKeysWidget();
			new CountedKeysWidget();

			$this->assertSame( $asked + 2, CountedKeysIn::$asked );
		} finally {
			remove_filter( 'acme_query_var_parsers', $filter );
		}
	}
}
