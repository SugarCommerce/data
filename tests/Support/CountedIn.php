<?php
/**
 * The In parser, counting how often it is made.
 *
 * @package SugarCommerce\Data
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Tests\Support;

use BerlinDB\Database\Parsers\In;

/**
 * BerlinDB's In parser, counted.
 */
class CountedIn extends In {

	/**
	 * How many have been made.
	 *
	 * @var int
	 */
	public static int $built = 0;

	/**
	 * Count it, then make it.
	 *
	 * @param array<string, mixed> $query_vars Query vars.
	 * @param mixed                $caller     The query.
	 */
	public function __construct( array $query_vars = [], mixed $caller = null ) {
		++self::$built;

		parent::__construct( $query_vars, $caller );
	}
}
