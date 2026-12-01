<?php
/**
 * The distinct values of a column, kept.
 *
 * @package SugarCommerce\Data
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Tests;

use SugarCommerce\Data\Distinct;

/**
 * A kept list is only worth having if it is right, so each test changes the
 * table through the plugin's own functions and asks the list afterwards; and
 * a row written by hand, which no hook sees, shows when the table was read.
 */
final class DistinctTest extends TestCase {

	/**
	 * Start from no widgets and no kept lists.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'acme_widgets' ) );

		foreach ( [ 'acme_currencies', 'acme_currencies_active', 'acme_currencies_archived' ] as $option ) {
			delete_option( $option );
		}

		wp_cache_flush();
	}

	/**
	 * The widgets' currencies, listening.
	 *
	 * @param array<string, mixed> $config Over the defaults.
	 *
	 * @return Distinct
	 */
	private function currencies( array $config = [] ): Distinct {
		$kept = new Distinct(
			'acme_currencies',
			$config + [
				'table'  => 'acme_widgets',
				'column' => 'currency',
				'prefix' => 'acme',
				'object' => 'widget',
			]
		);

		$kept->listen();

		return $kept;
	}

	/**
	 * The currencies, one list for live widgets and one for archived.
	 *
	 * @param array<string, mixed> $config Over the defaults.
	 *
	 * @return Distinct
	 */
	private function split( array $config = [] ): Distinct {
		return $this->currencies(
			$config + [
				'split' => [
					'column' => 'status',
					'lists'  => [
						'active'   => 'active',
						'archived' => 'archived',
					],
				],
			]
		);
	}

	/**
	 * A widget, through the plugin's function.
	 *
	 * @param string $currency Its currency.
	 * @param string $status   Its state.
	 *
	 * @return int
	 */
	private function widget( string $currency, string $status = 'active' ): int {
		return (int) acme_add_widget(
			[
				'name'     => 'Widget',
				'currency' => $currency,
				'status'   => $status,
			]
		);
	}

	/**
	 * A widget written by hand, which no hook sees.
	 *
	 * @param string $currency Its currency.
	 * @param string $status   Its state.
	 *
	 * @return void
	 */
	private function unseen( string $currency, string $status = 'active' ): void {
		global $wpdb;

		$wpdb->insert(
			$wpdb->prefix . 'acme_widgets',
			[
				'name'     => 'By hand',
				'currency' => $currency,
				'status'   => $status,
			]
		);
	}

	/**
	 * Worked out once, distinct and in order, without the empty ones, and
	 * then read from the option.
	 *
	 * @return void
	 */
	public function test_it_is_worked_out_once_and_kept(): void {
		$this->unseen( 'GBP' );
		$this->unseen( 'EUR' );
		$this->unseen( 'GBP' );

		$kept = $this->currencies();

		$this->assertSame( [ 'EUR', 'GBP' ], $kept->get() );

		$this->unseen( 'AUD' );

		$this->assertSame( [ 'EUR', 'GBP' ], $kept->get(), 'The table was read again.' );
		$this->assertSame( [ 'EUR', 'GBP' ], get_option( 'acme_currencies' )['values'] );
	}

	/**
	 * A new row with a value the list lacks puts it in, in order, without
	 * reading the table.
	 *
	 * @return void
	 */
	public function test_a_new_value_joins_the_list_where_it_stands(): void {
		$this->unseen( 'GBP' );

		$kept = $this->currencies();
		$kept->get();

		$this->unseen( 'AUD' );
		$this->widget( 'EUR' );

		$this->assertSame( [ 'EUR', 'GBP' ], $kept->get() );
	}

	/**
	 * A new row with no list kept yet makes none: a list of one value would
	 * say that is all there is.
	 *
	 * @return void
	 */
	public function test_a_new_row_makes_no_list(): void {
		$this->unseen( 'GBP' );

		$kept = $this->currencies();

		$this->widget( 'EUR' );

		$this->assertFalse( get_option( 'acme_currencies' ) );
		$this->assertSame( [ 'EUR', 'GBP' ], $kept->get() );
	}

	/**
	 * A row deleted without its place noted forgets every list.
	 *
	 * @return void
	 */
	public function test_a_row_deleted_unseen_forgets_every_list(): void {
		$this->widget( 'GBP' );

		$kept = $this->split();
		$kept->get( 'active' );
		$kept->get( 'archived' );

		$kept->deleted( 12345 );

		$this->assertFalse( get_option( 'acme_currencies_active' ) );
		$this->assertFalse( get_option( 'acme_currencies_archived' ) );
	}

	/**
	 * Adding to a list does not make it younger.
	 *
	 * @return void
	 */
	public function test_adding_keeps_the_age_of_the_list(): void {
		$kept = $this->currencies();
		$kept->get();

		update_option(
			'acme_currencies',
			[
				'values' => [ 'GBP' ],
				'built'  => time() - 3600,
			]
		);

		$this->widget( 'EUR' );

		$this->assertSame( time() - 3600, get_option( 'acme_currencies' )['built'] );
	}

	/**
	 * A row is cleaned before its value joins.
	 *
	 * @return void
	 */
	public function test_a_new_value_is_cleaned(): void {
		$kept = $this->currencies( [ 'clean' => static fn( $value ): string => strtoupper( trim( (string) $value ) ) ] );
		$kept->get();

		$kept->added( [ 'currency' => ' jpy ' ] );

		$this->assertSame( [ 'JPY' ], $kept->get() );
	}

	/**
	 * A row moved to another value, or deleted, forgets its list.
	 *
	 * @return void
	 */
	public function test_a_row_moved_or_deleted_forgets_its_list(): void {
		$moved = $this->widget( 'GBP' );
		$gone  = $this->widget( 'EUR' );

		$kept = $this->currencies();

		$this->assertSame( [ 'EUR', 'GBP' ], $kept->get() );

		acme_update_widget( $moved, [ 'currency' => 'USD' ] );

		$this->assertFalse( get_option( 'acme_currencies' ) );
		$this->assertSame( [ 'EUR', 'USD' ], $kept->get() );

		acme_delete_widget( $gone );

		$this->assertFalse( get_option( 'acme_currencies' ) );
		$this->assertSame( [ 'USD' ], $kept->get() );
	}

	/**
	 * A change that does not name the column leaves the list alone.
	 *
	 * @return void
	 */
	public function test_another_change_leaves_it_alone(): void {
		$id   = $this->widget( 'GBP' );
		$kept = $this->currencies();
		$kept->get();

		acme_update_widget( $id, [ 'name' => 'Renamed' ] );

		$this->assertNotFalse( get_option( 'acme_currencies' ) );
	}

	/**
	 * A list is believed for its lifetime and no longer.
	 *
	 * @return void
	 */
	public function test_an_old_list_is_worked_out_again(): void {
		$this->unseen( 'GBP' );

		$kept = $this->currencies( [ 'lifetime' => 60 ] );
		$kept->get();

		$this->unseen( 'AUD' );

		$this->assertSame( [ 'GBP' ], $kept->get() );

		update_option(
			'acme_currencies',
			[
				'values' => [ 'GBP' ],
				'built'  => time() - 61,
			]
		);

		$this->assertSame( [ 'AUD', 'GBP' ], $kept->get() );
	}

	/**
	 * A split table keeps a list for each value, and a change to one leaves
	 * the other.
	 *
	 * @return void
	 */
	public function test_a_split_table_keeps_one_list_each(): void {
		$this->widget( 'GBP' );
		$archived = $this->widget( 'EUR', 'archived' );

		$kept = $this->split();

		$this->assertSame( [ 'GBP' ], $kept->get( 'active' ) );
		$this->assertSame( [ 'EUR' ], $kept->get( 'archived' ) );
		$this->assertSame( [], $kept->get( 'draft' ) );
		$this->assertSame( [], $kept->get() );

		$this->widget( 'JPY', 'archived' );

		$this->assertSame( [ 'EUR', 'JPY' ], $kept->get( 'archived' ) );
		$this->assertSame( [ 'GBP' ], $kept->get( 'active' ) );

		acme_delete_widget( $archived );

		$this->assertFalse( get_option( 'acme_currencies_archived' ) );
		$this->assertNotFalse( get_option( 'acme_currencies_active' ), 'An archived widget going forgot the active list.' );
	}

	/**
	 * A row moved between lists joins the new one and forgets the old.
	 *
	 * @return void
	 */
	public function test_a_row_moved_between_lists(): void {
		$id   = $this->widget( 'GBP' );
		$kept = $this->split();

		$this->widget( 'EUR', 'archived' );

		$kept->get( 'active' );
		$kept->get( 'archived' );

		acme_update_widget( $id, [ 'status' => 'archived' ] );

		$this->assertFalse( get_option( 'acme_currencies_active' ) );
		$this->assertSame( [ 'EUR', 'GBP' ], get_option( 'acme_currencies_archived' )['values'] );
	}

	/**
	 * Which list a row is in can be said by a callback.
	 *
	 * @return void
	 */
	public function test_the_list_can_be_said_by_a_callback(): void {
		$kept = $this->currencies(
			[
				'split' => [
					'column' => 'status',
					'lists'  => [
						'live' => 'active',
						'gone' => 'archived',
					],
					'of'     => static fn( $status ): string => 'active' === $status ? 'live' : 'gone',
				],
			]
		);

		$kept->get( 'live' );
		$kept->get( 'gone' );

		$kept->added(
			[
				'currency' => 'CHF',
				'status'   => 'paused',
			]
		);

		$this->assertSame( [ 'CHF' ], $kept->get( 'gone' ) );
		$this->assertSame( [], $kept->get( 'live' ) );
	}

	/**
	 * Nothing is read before the table is ready.
	 *
	 * @return void
	 */
	public function test_nothing_before_the_table_is_ready(): void {
		$this->unseen( 'GBP' );

		$kept = $this->currencies( [ 'ready' => '__return_false' ] );

		$this->assertSame( [], $kept->get() );
		$this->assertFalse( get_option( 'acme_currencies' ) );
	}

	/**
	 * forget() drops every list.
	 *
	 * @return void
	 */
	public function test_forget_drops_every_list(): void {
		$this->widget( 'GBP' );

		$kept = $this->split();
		$kept->get( 'active' );
		$kept->get( 'archived' );

		$kept->forget();

		$this->assertFalse( get_option( 'acme_currencies_active' ) );
		$this->assertFalse( get_option( 'acme_currencies_archived' ) );
	}
}
