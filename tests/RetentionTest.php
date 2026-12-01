<?php
/**
 * How long a plugin's rows are kept.
 *
 * @package SugarCommerce\Data
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Tests;

use Acme\Database\Queries\Event;
use Acme\Database\Queries\Widget;
use SugarCommerce\Data\Retention;

/**
 * A job that deletes by date is one wrong comparison away from deleting
 * everything, so each test makes rows on each side of the line and asks for
 * both afterwards.
 */
final class RetentionTest extends TestCase {

	/**
	 * Start from no events and no widgets, and nothing scheduled.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'acme_events' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'acme_widgets' ) );

		wp_cache_flush();
		_set_cron_array( [] );
	}

	/**
	 * Events made so many days ago.
	 *
	 * @param int    $days   How long ago.
	 * @param string $status Its state.
	 *
	 * @return int Its id.
	 */
	private function event( int $days, string $status = 'done' ): int {
		global $wpdb;

		$id = (int) acme_add_event( [ 'event_ref' => 'ret_' . wp_generate_password( 12, false ), 'status' => $status ] );

		$wpdb->update( $wpdb->prefix . 'acme_events', [ 'date_created' => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ], [ 'id' => $id ] );
		wp_cache_flush();

		return $id;
	}

	/**
	 * Whether an event is still there, past every cache.
	 *
	 * @param int $id The event.
	 *
	 * @return bool
	 */
	private static function exists( int $id ): bool {
		global $wpdb;

		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', $wpdb->prefix . 'acme_events', $id ) );
	}

	/**
	 * A registry with events kept so many days, but never a failed one.
	 *
	 * @param array<string, mixed> $table  Over the events' settings.
	 * @param array<string, mixed> $config The registry's settings.
	 *
	 * @return Retention
	 */
	private function events( array $table = [], array $config = [] ): Retention {
		return ( new Retention( 'acme', $config ) )->register(
			'event',
			$table + [
				'query'  => Event::class,
				'days'   => 30,
				'except' => [ 'status' => [ 'failed' ] ],
			]
		);
	}

	public function test_rows_inside_the_window_stay_and_those_outside_go(): void {
		$old    = $this->event( 31 );
		$older  = $this->event( 400 );
		$edge   = $this->event( 29 );
		$fresh  = $this->event( 0 );
		$failed = $this->event( 400, 'failed' );

		$retention = $this->events();

		$this->assertSame( 2, $retention->sweep() );

		$this->assertFalse( self::exists( $old ) );
		$this->assertFalse( self::exists( $older ) );
		$this->assertTrue( self::exists( $edge ) );
		$this->assertTrue( self::exists( $fresh ) );
		$this->assertTrue( self::exists( $failed ), 'A row the table rules out is never removed, however old.' );

		$this->assertSame( 0, $retention->sweep(), 'Nothing left to do.' );
	}

	public function test_a_table_must_be_in_what_it_says(): void {
		$done    = $this->event( 40, 'done' );
		$pending = $this->event( 40, 'pending' );

		$this->assertSame( 1, $this->events( [ 'where' => [ 'status' => [ 'done' ] ] ] )->sweep() );
		$this->assertFalse( self::exists( $done ) );
		$this->assertTrue( self::exists( $pending ) );
	}

	public function test_days_go_through_the_filter_and_nought_keeps_everything(): void {
		$days  = 60;
		$forty = $this->event( 40 );

		$retention = $this->events(
			[
				'days'   => static function () use ( &$days ): int {
					return $days;
				},
				'filter' => 'acme_event_retention_days',
			]
		);

		$this->assertSame( 60, $retention->days( 'event' ) );
		$this->assertSame( 0, $retention->sweep() );
		$this->assertTrue( self::exists( $forty ) );

		add_filter( 'acme_event_retention_days', static fn( int $days ): int => intdiv( $days, 2 ) );

		$this->assertSame( 30, $retention->days( 'event' ), 'A filter changes the days.' );
		$this->assertSame( [ 'event' => 30 ], $retention->periods() );
		$this->assertSame( 1, $retention->sweep() );
		$this->assertFalse( self::exists( $forty ) );

		$this->event( 4000 );
		$days = 0;

		$this->assertSame( 0, $retention->days( 'event' ) );
		$this->assertSame( '', $retention->before( 'event' ) );
		$this->assertSame( 0, $retention->sweep(), 'Nought keeps everything.' );
		$this->assertSame( 0, $retention->count() );

		$days = -5;
		$this->assertSame( 0, $retention->days( 'event' ), 'Less than nought is nought.' );
		$this->assertSame( 0, $retention->days( 'nobody' ) );
	}

	public function test_nothing_goes_while_paused(): void {
		$held  = true;
		$table = false;
		$old   = $this->event( 100 );

		$retention = $this->events(
			[
				'paused' => static function () use ( &$table ): bool {
					return $table;
				},
			],
			[
				'paused' => static function () use ( &$held ): bool {
					return $held;
				},
			]
		);

		$this->assertSame( 0, $retention->sweep() );
		$this->assertSame( 0, $retention->clear( 'event' ) );
		$this->assertSame( 0, $retention->count(), 'Nothing is due while nothing may go.' );
		$this->assertSame( [], $retention->due() );
		$this->assertTrue( self::exists( $old ) );

		$held  = false;
		$table = true;
		$this->assertSame( 0, $retention->sweep(), 'A table can be held on its own.' );

		$table = false;
		$this->assertSame( 1, $retention->sweep() );
	}

	public function test_a_backlog_goes_a_batch_at_a_time_up_to_the_limit(): void {
		for ( $i = 0; $i < 10; $i++ ) {
			$this->event( 40 + $i );
		}

		$asked     = [];
		$query     = new Event();
		$retention = ( new Retention( 'acme' ) )->register(
			'event',
			[
				'days'  => 30,
				'batch' => 3,
				'limit' => 7,
				'sweep' => static function ( string $before, int $limit ) use ( $query, &$asked ): int {
					$asked[] = $limit;

					return $query->sweep( 'date_created', $before, [], [], $limit );
				},
			]
		);

		$this->assertSame( 7, $retention->sweep() );
		$this->assertSame( [ 3, 3, 1 ], $asked, 'Three, three and one.' );
		$this->assertSame( 3, $retention->sweep() );
		$this->assertSame( 0, $retention->sweep() );

		for ( $i = 0; $i < 4; $i++ ) {
			$this->event( 40 );
		}

		$this->assertSame( 2, $retention->clear( 'event', 2 ), 'A run can be given a limit of its own.' );
	}

	public function test_a_run_starts_no_batch_once_its_budget_is_spent(): void {
		for ( $i = 0; $i < 10; $i++ ) {
			$this->event( 40 + $i );
		}

		$now       = 1000.0;
		$retention = $this->events(
			[
				'batch'  => 2,
				'budget' => 5,
			],
			[
				'clock' => static function () use ( &$now ): float {
					// Each batch takes three seconds.
					$now += 3;

					return $now;
				},
			]
		);

		$this->assertSame( 4, $retention->sweep(), 'Two batches: the second ends past the budget.' );
		$this->assertSame( 6, acme_count_events() );
	}

	public function test_a_sweep_is_handed_the_moment_and_the_batch(): void {
		$asked     = [];
		$retention = ( new Retention( 'acme' ) )->register(
			'entries',
			[
				'days'  => 1,
				'batch' => 50,
				'sweep' => static function ( string $before, int $limit ) use ( &$asked ): int {
					$asked[] = [ $before, $limit ];

					return 0;
				},
			]
		);

		$this->assertSame( 0, $retention->sweep() );
		$this->assertCount( 1, $asked );
		$this->assertEqualsWithDelta( time() - DAY_IN_SECONDS, strtotime( $asked[0][0] . ' UTC' ), 2 );
		$this->assertSame( 50, $asked[0][1] );
		$this->assertSame( [], $retention->due(), 'A sweep has no rows to show.' );
		$this->assertSame( 0, $retention->count() );
	}

	public function test_every_table_is_swept_in_turn_and_told_what_went(): void {
		global $wpdb;

		$this->event( 40 );
		$this->event( 40, 'failed' );

		$widget = (int) acme_add_widget( [ 'name' => 'Old' ] );
		acme_add_widget( [ 'name' => 'New' ] );
		acme_update_widget_meta( $widget, 'colour', 'red' );
		$wpdb->update( $wpdb->prefix . 'acme_widgets', [ 'date_created' => gmdate( 'Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS ) ], [ 'id' => $widget ] );
		wp_cache_flush();

		$told      = [];
		$retention = $this->events(
			[
				'swept' => static function ( int $removed ) use ( &$told ): void {
					$told[] = $removed;
				},
			]
		)->register(
			'widget',
			[
				'query' => static fn(): Widget => new Widget(),
				'days'  => 365,
			]
		);

		$this->assertSame( [ 'event', 'widget' ], $retention->ids() );
		$this->assertSame( 2, $retention->sweep() );
		$this->assertSame( [ 1 ], $told );
		$this->assertSame( 1, acme_count_widgets() );
		$this->assertSame( '', acme_get_widget_meta( $widget, 'colour', true ), 'Its meta went with it.' );

		$this->assertSame( 0, $retention->sweep() );
		$this->assertSame( [ 1 ], $told, 'Not told when nothing went.' );
	}

	public function test_what_is_due_is_what_a_sweep_would_remove(): void {
		$old    = $this->event( 40 );
		$older  = $this->event( 50 );
		$failed = $this->event( 400, 'failed' );
		$this->event( 1 );

		$retention = $this->events( [ 'name' => static fn( object $row ): string => 'Event ' . $row->event_ref ] );
		$due       = $retention->due();

		$this->assertSame( [ $old, $older ], array_column( $due, 'id' ) );
		$this->assertSame( [ 'event', 'event' ], array_column( $due, 'kind' ) );
		$this->assertStringStartsWith( 'Event ret_', $due[0]['name'] );
		$this->assertSame( 2, $retention->count() );
		$this->assertCount( 1, $retention->due( 1 ), 'No more than asked for.' );
		$this->assertNotContains( $failed, array_column( $due, 'id' ) );

		$this->assertSame( 'event ' . $old, $this->events()->due()[0]['name'], 'Named by its table and id when nothing says.' );
	}

	public function test_only_a_due_row_of_a_previewed_table_can_be_removed(): void {
		$old    = $this->event( 40 );
		$fresh  = $this->event( 1 );
		$failed = $this->event( 400, 'failed' );
		$gone   = [];

		$retention = $this->events(
			[
				'delete' => static function ( int $id ) use ( &$gone ): bool {
					$gone[] = $id;

					return acme_delete_event( $id );
				},
			]
		)->register(
			'hidden',
			[
				'query'   => Event::class,
				'days'    => 1,
				'preview' => false,
			]
		);

		foreach ( [ 'hidden', 'events', '', 'event; DROP' ] as $kind ) {
			$this->assertFalse(
				$retention->remove(
					[
						'id'   => $old,
						'kind' => $kind,
					]
				),
				$kind
			);
		}

		$this->assertFalse( $retention->remove( [ 'kind' => 'event' ] ) );
		$this->assertFalse( $retention->remove( [ 'id' => $fresh, 'kind' => 'event' ] ), 'Not old enough.' );
		$this->assertFalse( $retention->remove( [ 'id' => $failed, 'kind' => 'event' ] ), 'Ruled out.' );
		$this->assertSame( [], $gone );

		$this->assertTrue( $retention->remove( [ 'id' => $old, 'kind' => 'event' ] ) );
		$this->assertSame( [ $old ], $gone, 'Through the plugin’s own delete.' );
		$this->assertFalse( self::exists( $old ) );
		$this->assertTrue( self::exists( $fresh ) );
		$this->assertTrue( self::exists( $failed ) );

		$this->assertSame( 0, $retention->count(), 'The hidden table is not counted.' );
	}

	public function test_the_daily_job_is_scheduled_and_a_cut_short_run_asks_for_more(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->event( 40 + $i );
		}

		$retention = $this->events(
			[
				'batch' => 2,
				'limit' => 2,
			],
			[ 'job' => 'acme_test_prune' ]
		);

		$this->assertSame( 2, $retention->sweep() );
		$this->assertFalse( wp_next_scheduled( 'acme_test_prune', [ 'more' ] ), 'Not hooked: nothing scheduled behind the plugin’s back.' );

		$retention->listen();
		$this->assertNotFalse( has_action( 'admin_init', [ $retention, 'schedule' ] ), 'Kept scheduled from the admin.' );
		$retention->schedule();
		$this->assertNotFalse( wp_next_scheduled( 'acme_test_prune' ) );

		do_action( 'acme_test_prune' );
		$this->assertNotFalse( wp_next_scheduled( 'acme_test_prune', [ 'more' ] ), 'A full batch: more in a minute.' );
		$this->assertSame( 1, acme_count_events() );

		$retention->unschedule();
		$this->assertFalse( wp_next_scheduled( 'acme_test_prune' ) );
		$this->assertFalse( wp_next_scheduled( 'acme_test_prune', [ 'more' ] ) );

		$this->assertSame( 'acme_retention', ( new Retention( 'acme' ) )->job() );
	}

	public function test_a_row_is_listed_and_counted_from_the_sweeps_own_where(): void {
		$old    = $this->event( 40 );
		$failed = $this->event( 40, 'failed' );
		$this->event( 1 );

		$query = new Event();
		$cut   = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );

		$this->assertSame( [ $old, $failed ], $query->sweep_ids( 'date_created', $cut ) );
		$this->assertSame( [ $old ], $query->sweep_ids( 'date_created', $cut, except: [ 'status' => 'failed' ] ) );
		$this->assertSame( [ $old ], $query->sweep_ids( 'date_created', $cut, limit: 1 ) );
		$this->assertSame( 2, $query->sweep_count( 'date_created', $cut ) );
		$this->assertSame( 1, $query->sweep_count( 'date_created', $cut, [ 'status' => [ 'failed' ] ] ) );
		$this->assertSame( 0, $query->sweep_count( 'date_created', $cut, [ 'status' => [] ] ), 'In nothing is nothing.' );
		$this->assertSame( 0, $query->sweep_count( 'nope', $cut ), 'Not a column.' );
		$this->assertSame( [], $query->sweep_ids( 'date_created', $cut, [ 'nope' => 1 ] ) );
		$this->assertSame( 3, acme_count_events(), 'Nothing was removed.' );
	}
}
