<?php
/**
 * Every argument is part of a cached result's key, and a search narrowed
 * to columns is narrowed to them.
 *
 * @package SugarCommerce\Data
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Tests;

use Acme\Database\Queries\Widget;

/**
 * The same query with one argument different never shares a cached answer.
 */
final class KeyedTest extends TestCase {

	/**
	 * The widget named "apple", status "active".
	 *
	 * @var int
	 */
	private int $by_name;

	/**
	 * The widget named "pear", status "applied".
	 *
	 * @var int
	 */
	private int $by_status;

	/**
	 * Two widgets a search for "appl" finds in different columns, and one
	 * it does not find.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->by_name   = self::widget( 'apple', 'active' );
		$this->by_status = self::widget( 'pear', 'applied' );
		self::widget( 'plum', 'active' );
	}

	/**
	 * A widget.
	 *
	 * @param string $name   Its name.
	 * @param string $status Its status.
	 *
	 * @return int Its id.
	 */
	private static function widget( string $name, string $status ): int {
		return (int) ( new Widget() )->add_item(
			[
				'name'     => $name,
				'status'   => $status,
				'price'    => 100,
				'currency' => 'USD',
			]
		);
	}

	/**
	 * The ids a query finds, sorted.
	 *
	 * @param array<string, mixed> $args The query.
	 * @param Widget|null          $on   The query object, when reused.
	 *
	 * @return array<int, int>
	 */
	private static function ids( array $args, ?Widget $on = null ): array {
		$ids = array_map( 'intval', ( $on ?? new Widget() )->query( $args + [ 'fields' => 'ids' ] ) );
		sort( $ids );

		return $ids;
	}

	/**
	 * Columns named bare narrow the search to them.
	 *
	 * @return void
	 */
	public function test_search_columns_take_column_names(): void {
		$this->assertSame( [ $this->by_name ], self::ids( [ 'search' => 'appl', 'search_columns' => [ 'name' ] ] ) );
		$this->assertSame( [ $this->by_status ], self::ids( [ 'search' => 'appl', 'search_columns' => [ 'status' ] ] ) );
		$this->assertSame( [ $this->by_status ], self::ids( [ 'search' => 'appl', 'search_columns' => [ 'status_search' ] ] ) );
		$this->assertSame( [ $this->by_name, $this->by_status ], self::ids( [ 'search' => 'appl', 'search_columns' => [ 'name', 'status' ] ] ) );
		$this->assertSame( [ $this->by_name, $this->by_status ], self::ids( [ 'search' => 'appl', 'search_columns' => [] ] ) );
	}

	/**
	 * A search none of whose columns can be searched finds nothing, never
	 * every row.
	 *
	 * @return void
	 */
	public function test_a_search_with_no_searchable_column_finds_nothing(): void {
		$this->assertSame( [], self::ids( [ 'search' => 'appl', 'search_columns' => [ 'price', 'nope' ] ] ) );
		$this->assertSame( 0, ( new Widget() )->query( [ 'search' => 'appl', 'search_columns' => [ 'nope' ], 'count' => true ] ) );
	}

	/**
	 * The same search over different columns, in either order and as rows,
	 * ids or a count, each gets its own answer.
	 *
	 * @return void
	 */
	public function test_search_columns_are_in_the_cache_key(): void {
		$both = [ $this->by_name, $this->by_status ];

		$this->assertSame( [ $this->by_status ], self::ids( [ 'search' => 'appl', 'search_columns' => [ 'status' ] ] ) );
		$this->assertSame( $both, self::ids( [ 'search' => 'appl' ] ) );
		$this->assertSame( [ $this->by_name ], self::ids( [ 'search' => 'appl', 'search_columns' => [ 'name' ] ] ) );
		$this->assertSame( 1, ( new Widget() )->query( [ 'search' => 'appl', 'search_columns' => [ 'name' ], 'count' => true ] ) );
		$this->assertSame( 2, ( new Widget() )->query( [ 'search' => 'appl', 'count' => true ] ) );

		$rows = ( new Widget() )->query( [ 'search' => 'appl', 'search_columns' => [ 'status' ] ] );
		$this->assertSame( [ $this->by_status ], array_map( static fn( $row ): int => (int) $row->id, $rows ) );
	}

	/**
	 * A var a hook reads and never registers still keys the cached result.
	 *
	 * @return void
	 */
	public function test_an_unregistered_var_is_in_the_cache_key(): void {
		$clauses = static function ( array $clauses, $query ): array {
			$only = $query->get_query_var( 'acme_only' );

			if ( is_int( $only ) ) {
				$clauses['where'] .= ' AND acme_w.id = ' . $only;
			}

			return $clauses;
		};

		add_filter( 'acme_widgets_query_clauses', $clauses, 10, 2 );

		try {
			$all = self::ids( [ 'status' => 'active' ] );

			$this->assertCount( 2, $all );
			$this->assertSame( [ $this->by_name ], self::ids( [ 'status' => 'active', 'acme_only' => $this->by_name ] ) );
			$this->assertSame( $all, self::ids( [ 'status' => 'active' ] ) );
		} finally {
			remove_filter( 'acme_widgets_query_clauses', $clauses, 10 );
		}
	}

	/**
	 * A var a hook registers with set_query_var() is not the object's
	 * default for the next run.
	 *
	 * @return void
	 */
	public function test_a_registered_var_does_not_stick_to_the_object(): void {
		$remember = static function ( $query ): void {
			$only = $query->get_query_var( 'acme_only' );

			if ( is_int( $only ) ) {
				$query->set_query_var( 'acme_only', $only );
			}
		};
		$clauses  = static function ( array $clauses, $query ): array {
			$only = $query->get_query_var( 'acme_only' );

			if ( is_int( $only ) ) {
				$clauses['where'] .= ' AND acme_w.id = ' . $only;
			}

			return $clauses;
		};

		add_action( 'acme_parse_widgets_query', $remember );
		add_filter( 'acme_widgets_query_clauses', $clauses, 10, 2 );

		try {
			$query = new Widget();

			$this->assertSame( [ $this->by_name ], self::ids( [ 'status' => 'active', 'acme_only' => $this->by_name ], $query ) );
			$this->assertCount( 2, self::ids( [ 'status' => 'active' ], $query ) );
		} finally {
			remove_action( 'acme_parse_widgets_query', $remember );
			remove_filter( 'acme_widgets_query_clauses', $clauses, 10 );
		}
	}

	/**
	 * An argument that cannot be written into a key runs uncached rather
	 * than failing.
	 *
	 * @return void
	 */
	public function test_an_argument_that_cannot_be_keyed_is_not_cached(): void {
		$args = [ 'search' => 'appl', 'acme_callback' => static fn(): bool => true ];

		$this->assertCount( 2, self::ids( $args ) );
		$this->assertNotEmpty( self::queries( static fn() => self::ids( $args ) ) );
	}
}
