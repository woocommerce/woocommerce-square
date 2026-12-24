<?php
/**
 * Scripted stand in for the Square inventory API used by the inventory pull tests.
 *
 * @package WooCommerce\Square
 */

namespace WooCommerce\Square\Tests\Unit\Sync\Fixtures;

use Square\Models\BatchRetrieveCatalogObjectsResponse;
use Square\Models\BatchRetrieveInventoryCountsResponse;
use WooCommerce\Square\API\Response;

/**
 * Records every counts request and answers it from a script. A request with no scripted answer returns
 * an empty list of counts, and no catalog object is ever found. Any other API call fails.
 */
class Scripted_Inventory_Api {

	/** @var array[] recorded counts requests */
	public $counts_requests = array();

	/** @var callable[] answers for the next counts requests, in order */
	public $counts_script = array();

	/**
	 * @param array $args request arguments.
	 * @return Response
	 */
	public function batch_retrieve_inventory_counts( $args ) {
		$this->counts_requests[] = $args;

		if ( ! empty( $this->counts_script ) ) {
			$answer = array_shift( $this->counts_script );
			return $answer();
		}

		$data = new BatchRetrieveInventoryCountsResponse();
		$data->setCounts( array() );

		return new Response( $data );
	}

	/**
	 * @return Response
	 */
	public function batch_retrieve_catalog_objects() {
		return new Response( new BatchRetrieveCatalogObjectsResponse() );
	}

	/**
	 * @param string $name method name.
	 * @param array  $args arguments.
	 * @throws \LogicException always.
	 */
	public function __call( $name, $args ) {
		throw new \LogicException( 'Unexpected Square API call in test: ' . $name ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}
}
