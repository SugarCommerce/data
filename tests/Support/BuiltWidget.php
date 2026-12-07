<?php
/**
 * A widget row that is constructed its own way.
 *
 * @package SugarCommerce\Data
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Tests\Support;

use Acme\Database\Rows\Widget;

/**
 * A widget row with a constructor of its own, which must run.
 */
class BuiltWidget extends Widget {

	/**
	 * Set by the constructor.
	 *
	 * @var bool
	 */
	public bool $built = false;

	/**
	 * A row that says it was constructed.
	 *
	 * @param mixed $item Row from the database.
	 */
	public function __construct( $item = [] ) {
		parent::__construct( $item );

		$this->built = true;
	}
}
