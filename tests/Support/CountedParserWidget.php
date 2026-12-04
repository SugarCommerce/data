<?php
/**
 * The widgets query, with a counted parser.
 *
 * @package SugarCommerce\Data
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Tests\Support;

use Acme\Database\Queries\Widget;

/**
 * The widgets query, its only parser counted.
 */
class CountedParserWidget extends Widget {

	/**
	 * The one parser.
	 *
	 * @var array<int, string>
	 */
	protected $query_var_parsers = [ CountedIn::class ];
}
