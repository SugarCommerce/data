<?php
/**
 * Site-wide pieces kept in one row.
 *
 * @package SugarCommerce\Data
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Tests;

use SugarCommerce\Data\Kept;

/**
 * Each test is several requests in one process: save() ends one, reset()
 * starts the next with nothing in memory, and the options cache is emptied
 * as a new request's would be.
 */
final class KeptTest extends TestCase {

	/**
	 * How many times each piece was worked out.
	 *
	 * @var array<string, int>
	 */
	private array $built = [];

	/**
	 * Start with nothing kept.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		delete_option( 'acme_kept' );
		delete_option( 'acme_kept_generation' );
		remove_all_actions( 'shutdown' );

		$this->built = [];
	}

	/**
	 * A piece's builder that counts its calls.
	 *
	 * @param string $key   The piece.
	 * @param mixed  $value What it is.
	 *
	 * @return callable(): mixed
	 */
	private function builder( string $key, mixed $value ): callable {
		return function () use ( $key, $value ) {
			$this->built[ $key ] = ( $this->built[ $key ] ?? 0 ) + 1;

			return $value;
		};
	}

	/**
	 * End a request and begin the next.
	 *
	 * @param Kept $kept The pieces.
	 *
	 * @return void
	 */
	private function next_request( Kept $kept ): void {
		$kept->save();
		$kept->reset();

		wp_cache_delete( 'acme_kept', 'options' );
	}

	/**
	 * Worked out once, then read back -- every piece in one query.
	 *
	 * @return void
	 */
	public function test_pieces_are_kept_in_one_row(): void {
		$kept = new Kept( 'acme_kept' );

		$this->assertSame( [ 'a' ], $kept->remember( 'menu', $this->builder( 'menu', [ 'a' ] ) ) );
		$this->assertSame( 4, $kept->remember( 'count', $this->builder( 'count', 4 ) ) );
		$this->assertFalse( $kept->remember( 'none', $this->builder( 'none', false ) ) );

		$this->next_request( $kept );

		global $wpdb;

		$before = $wpdb->num_queries;

		$this->assertSame( [ 'a' ], $kept->remember( 'menu', $this->builder( 'menu', [ 'b' ] ) ) );
		$this->assertSame( 4, $kept->remember( 'count', $this->builder( 'count', 5 ) ) );
		$this->assertFalse( $kept->remember( 'none', $this->builder( 'none', true ) ) );

		$this->assertSame( 1, $wpdb->num_queries - $before );
		$this->assertSame( '0', get_option( 'acme_kept_generation' ), 'Written down, so it is loaded with the others.' );
		$this->assertSame(
			[
				'menu'  => 1,
				'count' => 1,
				'none'  => 1,
			],
			$this->built
		);
	}

	/**
	 * The row is not loaded with every other option.
	 *
	 * @return void
	 */
	public function test_the_row_is_not_autoloaded(): void {
		$kept = new Kept( 'acme_kept' );

		$kept->remember( 'menu', $this->builder( 'menu', 1 ) );
		$kept->save();

		global $wpdb;

		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'acme_kept' ) );

		$this->assertContains( $autoload, [ 'no', 'off' ] );
	}

	/**
	 * A change: every piece is worked out again, and the request that made
	 * it keeps nothing.
	 *
	 * @return void
	 */
	public function test_a_change_retires_every_piece(): void {
		$kept = new Kept( 'acme_kept' );

		$kept->remember( 'menu', $this->builder( 'menu', 'old' ) );
		$this->next_request( $kept );

		$kept->forget();

		$this->assertSame( 'new', $kept->remember( 'menu', $this->builder( 'menu', 'new' ) ) );
		$this->assertSame( 'newer', $kept->remember( 'menu', $this->builder( 'menu', 'newer' ) ) );

		$this->next_request( $kept );

		$this->assertSame( 'newest', $kept->remember( 'menu', $this->builder( 'menu', 'newest' ) ) );
		$this->assertSame( 4, $this->built['menu'] );
	}

	/**
	 * A piece worked out before somebody else's change, and saved after
	 * it, is never read.
	 *
	 * @return void
	 */
	public function test_a_piece_from_before_a_change_is_never_read(): void {
		$visitor = new Kept( 'acme_kept' );
		$owner   = new Kept( 'acme_kept' );

		// The visitor reads the price before the owner changes it...
		$this->assertSame( 'old price', $visitor->remember( 'price', $this->builder( 'price', 'old price' ) ) );

		// ...the owner's request changes it and ends...
		$owner->forget();
		$owner->save();

		// ...and then the visitor's request ends.
		$visitor->save();

		$next = new Kept( 'acme_kept' );
		wp_cache_delete( 'acme_kept', 'options' );

		$this->assertSame( 'new price', $next->remember( 'price', $this->builder( 'price', 'new price' ) ) );
	}

	/**
	 * A piece is kept until its moment, and one whose moment has passed is
	 * not kept at all.
	 *
	 * @return void
	 */
	public function test_a_piece_lasts_until_its_moment(): void {
		$kept = new Kept( 'acme_kept' );

		$kept->remember( 'past', $this->builder( 'past', 1 ), time() - 1 );
		$kept->remember( 'soon', $this->builder( 'soon', 1 ), time() + 60 );
		$this->next_request( $kept );

		$kept->remember( 'past', $this->builder( 'past', 2 ), time() - 1 );
		$kept->remember( 'soon', $this->builder( 'soon', 2 ), time() + 60 );

		$this->assertSame( 2, $this->built['past'] );
		$this->assertSame( 1, $this->built['soon'] );

		$row = get_option( 'acme_kept' );

		$this->assertArrayNotHasKey( 'past', $row['pieces'] );

		// A moment worked out with the piece, and only then.
		$asked = 0;
		$until = function ( $value ) use ( &$asked ): int {
			++$asked;

			return time() + (int) $value;
		};

		$kept->remember( 'later', $this->builder( 'later', 30 ), $until );
		$kept->remember( 'later', $this->builder( 'later', 30 ), $until );
		$this->next_request( $kept );
		$kept->remember( 'later', $this->builder( 'later', 30 ), $until );

		$this->assertSame( 1, $asked );
		$this->assertSame( 1, $this->built['later'] );
		$this->assertLessThanOrEqual( time() + 30, get_option( 'acme_kept' )['pieces']['later']['expires'] );
		$this->assertLessThanOrEqual( time() + 60, $row['pieces']['soon']['expires'] );
	}

	/**
	 * A change made while a piece was being worked out: not kept.
	 *
	 * @return void
	 */
	public function test_a_piece_built_across_a_change_is_not_kept(): void {
		$kept = new Kept( 'acme_kept' );

		$kept->remember(
			'menu',
			function () use ( $kept ) {
				$kept->forget();

				return 'midway';
			}
		);

		$this->next_request( $kept );

		$this->assertSame( 'fresh', $kept->remember( 'menu', $this->builder( 'menu', 'fresh' ) ) );
	}

	/**
	 * Two requests' pieces both kept, and the row bounded.
	 *
	 * @return void
	 */
	public function test_requests_merge_and_the_row_is_bounded(): void {
		$one = new Kept( 'acme_kept', [ 'limit' => 2 ] );
		$two = new Kept( 'acme_kept', [ 'limit' => 2 ] );

		$one->remember( 'a', $this->builder( 'a', 1 ) );
		$two->remember( 'b', $this->builder( 'b', 1 ) );
		$one->save();
		$two->save();

		$this->assertEqualsCanonicalizing( [ 'a', 'b' ], array_keys( get_option( 'acme_kept' )['pieces'] ) );

		$this->next_request( $one );
		$one->remember( 'c', $this->builder( 'c', 1 ) );
		$one->save();

		$this->assertCount( 2, get_option( 'acme_kept' )['pieces'] );
		$this->assertArrayHasKey( 'c', get_option( 'acme_kept' )['pieces'] );
	}
}
