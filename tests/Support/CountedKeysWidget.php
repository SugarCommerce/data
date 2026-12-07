<?php
/**
 * The widgets query, its parser's query vars counted.
 *
 * @package SugarCommerce\Data
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Tests\Support;

use Acme\Database\Queries\Widget;

/**
 * The widgets query, its only parser's query vars counted.
 */
class CountedKeysWidget extends Widget {

	/**
	 * The one parser.
	 *
	 * @var array<int, string>
	 */
	protected $query_var_parsers = [ CountedKeysIn::class ];
}
