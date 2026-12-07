<?php
/**
 * The In parser, counting how often it is asked for its query vars.
 *
 * @package SugarCommerce\Data
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Tests\Support;

use BerlinDB\Database\Parsers\In;

/**
 * The In parser, counting how often it is asked for its query vars -- once
 * for each query set up in full.
 */
class CountedKeysIn extends In {

	/**
	 * How many times its query vars were asked for.
	 *
	 * @var int
	 */
	public static int $asked = 0;

	/**
	 * Its query vars, counted.
	 *
	 * @return list<string>
	 */
	#[\Override]
	public function get_query_var_keys(): array {
		++self::$asked;

		return parent::get_query_var_keys();
	}
}
