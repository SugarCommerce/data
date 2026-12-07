<?php
/**
 * A row read from the table, made the short way.
 *
 * @package SugarCommerce\Data
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Tests;

use Acme\Database\Queries\Widget as WidgetQuery;
use Acme\Database\Rows\Widget;
use SugarCommerce\Data\Tests\Support\BuiltWidget;
use SugarCommerce\Data\Tests\Support\BuiltWidgets;

/**
 * Hydrate: a row whose class leaves BerlinDB's construction as it is is
 * made from its columns and its own init(), and is the row BerlinDB would
 * have made; one that constructs itself is made by BerlinDB.
 */
final class HydrateTest extends TestCase {

	/**
	 * What a row holds, read from the inside: every property, public or
	 * not.
	 *
	 * @param object $row The row.
	 *
	 * @return array<string, mixed>
	 */
	private static function inside( object $row ): array {
		return ( fn(): array => get_object_vars( $this ) )->call( $row );
	}

	/**
	 * A widget read through its query has its columns, its id an integer,
	 * its concern's methods, and is booted -- and keeps no copy of what it
	 * was made from.
	 *
	 * @return void
	 */
	public function test_a_row_is_made_from_its_columns(): void {
		$id  = (int) acme_add_widget(
			[
				'name'     => 'Hydrated',
				'price'    => 4900,
				'currency' => 'GBP',
			]
		);
		$row = ( new WidgetQuery() )->get_item( $id );

		$this->assertInstanceOf( Widget::class, $row );
		$this->assertSame( $id, $row->id );
		$this->assertSame( 'Hydrated', $row->name );
		$this->assertSame( 'Hydrated!', $row->label( '!' ) );
		$this->assertTrue( $row->is_booted() );
		$this->assertTrue( $row->exists() );
		$this->assertSame( [], self::inside( $row )['args'], 'The row kept a copy of its arguments.' );
	}

	/**
	 * Made the short way, a row is the row BerlinDB makes from the same
	 * columns: every property the same but the copy BerlinDB keeps.
	 *
	 * @return void
	 */
	public function test_it_is_the_row_berlindb_makes(): void {
		global $wpdb;

		$id  = (int) acme_add_widget( [ 'name' => 'Same' ] );
		$raw = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->prefix . 'acme_widgets', $id ) );

		$made  = self::inside( ( new WidgetQuery() )->get_item( $id ) );
		$built = self::inside( new Widget( $raw ) );

		unset( $made['args'], $built['args'] );

		$this->assertSame( $built, $made );
	}

	/**
	 * A row class with a constructor of its own is made by BerlinDB, and
	 * its constructor runs.
	 *
	 * @return void
	 */
	public function test_a_row_that_constructs_itself_is_constructed(): void {
		$id  = (int) acme_add_widget( [ 'name' => 'Built' ] );
		$row = ( new BuiltWidgets() )->get_item( $id );

		$this->assertInstanceOf( BuiltWidget::class, $row );
		$this->assertTrue( $row->built );
		$this->assertSame( $id, $row->id );
		$this->assertSame( 'Built', $row->name );
	}
}
