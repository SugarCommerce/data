<?php
/**
 * Placeholders for a list.
 *
 * @package SugarCommerce\Data
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Tests;

use InvalidArgumentException;
use SugarCommerce\Data\Sql;

/**
 * One placeholder a value, and an empty list a query MySQL still runs.
 */
final class SqlTest extends TestCase {

	/**
	 * One a value, of the type asked for.
	 */
	public function test_one_placeholder_a_value(): void {
		$this->assertSame( '%d, %d, %d', Sql::in( [ 4, 5, 6 ] ) );
		$this->assertSame( '%s', Sql::in( [ 'a' ], '%s' ) );
		$this->assertSame( '%s, %s', Sql::in( [ 'x' => 'a', 'y' => 'b' ], '%s' ), 'Keys do not matter.' );
	}

	/**
	 * An empty list is NULL: the query runs and matches nothing, where
	 * `IN ()` would be an error.
	 */
	public function test_an_empty_list_matches_no_row(): void {
		global $wpdb;

		$this->assertSame( 'NULL', Sql::in( [] ) );

		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ID IN ( ' . Sql::in( [] ) . ' )', $wpdb->users ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The test is the query.

		$this->assertSame( '', $wpdb->last_error );
		$this->assertSame( '0', $found );
	}

	/**
	 * The list's values are what prepare() is handed.
	 */
	public function test_the_values_go_to_prepare(): void {
		global $wpdb;

		$ids   = [ 1, 999999 ];
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ID IN ( ' . Sql::in( $ids ) . ' )', $wpdb->users, ...$ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The test is the query.

		$this->assertSame( '1', $found );
	}

	/**
	 * Anything but a placeholder prepare() knows is refused, never put
	 * into the SQL.
	 */
	public function test_an_unknown_placeholder_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );

		Sql::in( [ 1 ], '1); DROP TABLE x; --' );
	}
}
