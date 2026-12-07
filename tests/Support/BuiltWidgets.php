<?php
/**
 * The widgets query, its rows constructed their own way.
 *
 * @package SugarCommerce\Data
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Tests\Support;

use Acme\Database\Queries\Widget;

/**
 * The widgets query, handing back BuiltWidget rows.
 */
class BuiltWidgets extends Widget {

	/**
	 * The row class.
	 *
	 * @var string
	 */
	protected $item_shape = BuiltWidget::class;
}
