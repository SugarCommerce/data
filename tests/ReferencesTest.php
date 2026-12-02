<?php
/**
 * What the plugin's rows are called somewhere else.
 *
 * @package SugarCommerce\Data
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Tests;

use SugarCommerce\Data\References;

/**
 * Each test writes through References and reads back -- through it, and
 * where it matters through the table itself -- so a cache that answers
 * what the database no longer holds shows.
 */
final class ReferencesTest extends TestCase {

	/**
	 * The table, made for the suite.
	 *
	 * @return void
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		global $wpdb;

		$table = $wpdb->prefix . 'acme_refs';

		$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- The suite's own table.

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- The suite's own table.
		$wpdb->query(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				object_type varchar(20) NOT NULL DEFAULT '',
				object_id bigint(20) unsigned NOT NULL DEFAULT 0,
				gateway varchar(20) NOT NULL DEFAULT '',
				mode varchar(4) NOT NULL DEFAULT '',
				ref_type varchar(20) NOT NULL DEFAULT '',
				ref_id varchar(100) NOT NULL DEFAULT '',
				date_created datetime NOT NULL,
				date_modified datetime NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY ref (gateway, mode, ref_type, ref_id),
				KEY object (object_type, object_id)
			)"
		);
		// phpcs:enable
	}

	/**
	 * An empty table and an empty cache.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'acme_refs' ) );

		wp_cache_flush();
	}

	/**
	 * The references, by the column name a payments plugin would use.
	 *
	 * @return References
	 */
	private function refs(): References {
		return new References( 'acme_refs', 'gateway' );
	}

	/**
	 * How many rows the table holds.
	 *
	 * @return int
	 */
	private function rows(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'acme_refs' ) );
	}

	public function test_an_id_is_written_and_read_back(): void {
		$refs = $this->refs();

		$this->assertTrue( $refs->set( 'order', 7, 'stripe', 'payment', 'pi_1', 'live' ) );
		$this->assertSame( 'pi_1', $refs->get( 'order', 7, 'stripe', 'payment', 'live' ) );
		$this->assertSame( 'pi_1', $refs->get( 'order', 7, 'stripe', 'payment' ), 'No mode asked: whichever it has.' );
		$this->assertSame( '', $refs->get( 'order', 7, 'stripe', 'payment', 'test' ) );
		$this->assertSame( '', $refs->get( 'order', 7, 'paypal', 'payment' ), 'Another service has none.' );
	}

	public function test_each_mode_keeps_its_own(): void {
		$refs = $this->refs();

		$refs->set( 'price', 3, 'stripe', 'price', 'price_test', 'test' );
		$refs->set( 'price', 3, 'stripe', 'price', 'price_live', 'live' );

		$this->assertSame( 'price_test', $refs->get( 'price', 3, 'stripe', 'price', 'test' ) );
		$this->assertSame( 'price_live', $refs->get( 'price', 3, 'stripe', 'price', 'live' ) );
		$this->assertSame( 2, $this->rows() );
	}

	public function test_writing_again_replaces_in_place(): void {
		$refs = $this->refs();

		$refs->set( 'price', 3, 'stripe', 'price', 'price_a', 'test' );
		$refs->get( 'price', 3, 'stripe', 'price', 'test' );
		$refs->set( 'price', 3, 'stripe', 'price', 'price_b', 'test' );

		$this->assertSame( 'price_b', $refs->get( 'price', 3, 'stripe', 'price', 'test' ), 'Not the cached first one.' );
		$this->assertSame( 1, $this->rows() );
		$this->assertNull( $refs->find( 'stripe', 'price', 'price_a' ), 'The old id belongs to nothing now.' );
	}

	public function test_an_id_belongs_to_one_object(): void {
		$refs = $this->refs();

		$this->assertTrue( $refs->set( 'order', 1, 'stripe', 'session', 'cs_1', 'live' ) );
		$this->assertTrue( $refs->set( 'order', 1, 'stripe', 'session', 'cs_1', 'live' ), 'Its own again is fine.' );
		$this->assertFalse( $refs->set( 'order', 2, 'stripe', 'session', 'cs_1', 'live' ), 'Another order may not have it.' );
		$this->assertSame( '', $refs->get( 'order', 2, 'stripe', 'session' ) );

		// The same id as another type, or at another service, is another thing.
		$this->assertTrue( $refs->set( 'cart', 9, 'stripe', 'checkout', 'cs_1', 'live' ) );
		$this->assertTrue( $refs->set( 'order', 2, 'paypal', 'session', 'cs_1', 'live' ) );
	}

	public function test_the_unique_index_refuses_what_the_check_did_not_see(): void {
		global $wpdb;

		$refs = $this->refs();

		// Another request's write, landing between this one's look and its
		// insert: put straight into the table, past the look.
		$wpdb->insert(
			$wpdb->prefix . 'acme_refs',
			[
				'object_type'   => 'order',
				'object_id'     => 1,
				'gateway'       => 'stripe',
				'mode'          => 'live',
				'ref_type'      => 'session',
				'ref_id'        => 'cs_race',
				'date_created'  => gmdate( 'Y-m-d H:i:s' ),
				'date_modified' => gmdate( 'Y-m-d H:i:s' ),
			]
		);

		// And the look that would have seen it, made blind to it: the
		// moment before the other request committed.
		$blind = static fn( string $query ): string => str_starts_with( ltrim( $query ), 'SELECT object_type' ) ? 'SELECT 1 FROM DUAL WHERE 0' : $query;

		add_filter( 'query', $blind );

		$this->expectOutputString( '' );

		$written = $refs->set( 'order', 2, 'stripe', 'session', 'cs_race', 'live' );

		remove_filter( 'query', $blind );

		$this->assertFalse( $written, 'Refused by the index.' );
		$this->assertSame( 1, $this->rows() );
		$this->assertSame( '', $refs->get( 'order', 2, 'stripe', 'session' ) );
		$this->assertSame( 'cs_race', $refs->get( 'order', 1, 'stripe', 'session' ) );
	}

	public function test_an_id_finds_its_object(): void {
		$refs = $this->refs();

		$refs->set( 'customer', 4, 'stripe', 'customer', 'cus_live', 'live' );
		$refs->set( 'customer', 4, 'stripe', 'customer', 'cus_test', 'test' );

		$this->assertSame(
			[
				'object_type' => 'customer',
				'object_id'   => 4,
				'mode'        => 'test',
			],
			$refs->find( 'stripe', 'customer', 'cus_test' )
		);
		$this->assertNull( $refs->find( 'stripe', 'customer', 'cus_test', 'live' ), 'Not that mode’s.' );
		$this->assertNull( $refs->find( 'stripe', 'customer', 'cus_test', '', 'order' ), 'Not that type’s.' );
		$this->assertNull( $refs->find( 'paypal', 'customer', 'cus_test' ) );
		$this->assertNull( $refs->find( 'stripe', 'customer', '' ) );
	}

	public function test_clearing_forgets_one_and_leaves_the_rest(): void {
		$refs = $this->refs();

		$refs->set( 'discount', 5, 'stripe', 'coupon', 'co_t', 'test' );
		$refs->set( 'discount', 5, 'stripe', 'coupon', 'co_l', 'live' );
		$refs->set( 'discount', 5, 'stripe', 'promotion', 'promo_t', 'test' );
		$refs->get( 'discount', 5, 'stripe', 'coupon', 'test' );

		$this->assertTrue( $refs->clear( 'discount', 5, 'stripe', 'coupon', 'test' ) );
		$this->assertSame( '', $refs->get( 'discount', 5, 'stripe', 'coupon', 'test' ) );
		$this->assertSame( 'co_l', $refs->get( 'discount', 5, 'stripe', 'coupon', 'live' ) );
		$this->assertSame( 'promo_t', $refs->get( 'discount', 5, 'stripe', 'promotion', 'test' ) );
		$this->assertFalse( $refs->clear( 'discount', 5, 'stripe', 'coupon', 'test' ), 'Nothing left to forget.' );

		$this->assertTrue( $refs->clear( 'discount', 5, 'stripe', 'coupon' ), 'Every mode’s.' );
		$this->assertSame( '', $refs->get( 'discount', 5, 'stripe', 'coupon' ) );
	}

	public function test_forgetting_an_object_takes_all_of_its_ids(): void {
		$refs = $this->refs();

		$refs->set( 'order', 8, 'stripe', 'session', 'cs_8', 'test' );
		$refs->set( 'order', 8, 'stripe', 'payment', 'pi_8', 'test' );
		$refs->set( 'order', 9, 'stripe', 'payment', 'pi_9', 'test' );
		$refs->all( 'order', 8 );

		$this->assertSame( 2, $refs->forget( 'order', 8 ) );
		$this->assertSame( [], $refs->all( 'order', 8 ) );
		$this->assertSame( 'pi_9', $refs->get( 'order', 9, 'stripe', 'payment' ) );
		$this->assertTrue( $refs->set( 'order', 10, 'stripe', 'session', 'cs_8', 'test' ), 'Its ids are free again.' );
	}

	public function test_a_list_is_read_in_one_query(): void {
		global $wpdb;

		$refs = $this->refs();

		foreach ( [ 1, 2, 3 ] as $id ) {
			$refs->set( 'order', $id, 'stripe', 'payment', 'pi_' . $id, 'live' );
		}

		wp_cache_flush();

		$before = $wpdb->num_queries;

		$refs->prime( 'order', [ 1, 2, 3, 4 ] );

		$this->assertSame( 1, $wpdb->num_queries - $before );

		$before = $wpdb->num_queries;

		$this->assertSame( 'pi_2', $refs->get( 'order', 2, 'stripe', 'payment' ) );
		$this->assertSame( '', $refs->get( 'order', 4, 'stripe', 'payment' ), 'One with none is remembered as none.' );
		$this->assertSame( 0, $wpdb->num_queries - $before );

		$refs->prime( 'order', [ 1, 2 ] );

		$this->assertSame( 0, $wpdb->num_queries - $before, 'Nothing read again.' );
	}

	public function test_nothing_is_written_for_nothing(): void {
		$refs = $this->refs();

		$this->assertFalse( $refs->set( 'order', 0, 'stripe', 'payment', 'pi_1', 'live' ) );
		$this->assertFalse( $refs->set( 'order', 1, 'stripe', 'payment', '', 'live' ) );
		$this->assertFalse( $refs->set( 'order', 1, '', 'payment', 'pi_1', 'live' ) );
		$this->assertFalse( $refs->set( '', 1, 'stripe', 'payment', 'pi_1', 'live' ) );
		$this->assertSame( 0, $this->rows() );
		$this->assertSame( [], $refs->all( 'order', 0 ) );
	}
}
