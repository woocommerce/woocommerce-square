<?php
/**
 * Tests for how the inventory pull step works through its queue of variation IDs.
 *
 * @package WooCommerce\Square
 */

namespace WooCommerce\Square\Tests\Unit\Sync;

use Square\Models\BatchRetrieveInventoryCountsResponse;
use Square\Models\InventoryCount;
use WP_UnitTestCase;
use WooCommerce\Square\API\Response;
use WooCommerce\Square\Sync\Manual_Synchronization;
use WooCommerce\Square\Tests\Unit\Sync\Fixtures\Scripted_Api_Plugin;
use WooCommerce\Square\Tests\Unit\Sync\Fixtures\Scripted_Inventory_Api;

require_once __DIR__ . '/Fixtures/Scripted_Api_Plugin.php';
require_once __DIR__ . '/Fixtures/Scripted_Inventory_Api.php';

/**
 * IDs may only leave the queue once their counts have been handled. A resumed sync continues from the
 * queue and skips finished products, so an ID dropped any earlier would never be pulled again.
 */
class Pull_Inventory_Queue_Test extends WP_UnitTestCase {

	/** @var Scripted_Inventory_Api */
	private $api;

	/** @var \stdClass */
	private $job;

	public function setUp(): void {
		parent::setUp();

		if ( ! function_exists( 'wc_square' ) || ! wc_square() || ! function_exists( 'wc_get_product' ) ) {
			$this->markTestSkipped( 'The plugin and WooCommerce are required for the inventory pull tests.' );
		}

		$this->api = new Scripted_Inventory_Api();
		Scripted_Api_Plugin::install( $this->api );
	}

	public function tearDown(): void {
		Scripted_Api_Plugin::restore();
		parent::tearDown();
	}

	/**
	 * Runs the pull step once on a job with the given attributes.
	 *
	 * @param array $attrs job attributes.
	 */
	private function pull( array $attrs = array() ) {
		if ( ! $this->job ) {
			$this->job = (object) array_merge(
				array(
					'id'         => 'pull-queue-test',
					'next_steps' => array( 'pull_inventory' ),
				),
				$attrs
			);
		}

		$step = new \ReflectionMethod( Manual_Synchronization::class, 'pull_inventory' );
		$step->setAccessible( true );
		$step->invoke( new Manual_Synchronization( $this->job ) );
	}

	/**
	 * @param int $count number of IDs.
	 * @return string[]
	 */
	private function variation_ids( $count ) {
		return array_map(
			function ( $number ) {
				return 'VAR' . $number;
			},
			range( 1, $count )
		);
	}

	public function test_a_failed_request_keeps_its_batch_in_the_queue() {
		$ids                      = $this->variation_ids( 130 );
		$this->api->counts_script = array(
			function () {
				throw new \Exception( 'cURL error 28: Operation timed out' );
			},
		);

		try {
			$this->pull( array( 'pull_inventory_variation_ids' => $ids ) );
			$this->fail( 'The step must report the failed request.' );
		} catch ( \Exception $exception ) {
			$this->assertStringContainsString( 'timed out', $exception->getMessage() );
		}

		$this->assertCount( 125, $this->api->counts_requests[0]['catalog_object_ids'] );
		$this->assertEqualsCanonicalizing( $ids, $this->job->pull_inventory_variation_ids );
	}

	public function test_each_batch_leaves_the_queue_once_it_is_handled() {
		$ids = $this->variation_ids( 130 );

		$this->pull( array( 'pull_inventory_variation_ids' => $ids ) );

		$this->assertEqualsCanonicalizing( array_slice( $ids, 125 ), $this->job->pull_inventory_variation_ids );

		$this->pull();
		$this->assertSame( array(), $this->job->pull_inventory_variation_ids );

		$this->pull();
		$this->assertSame( array(), $this->job->next_steps, 'The step is complete once the queue is empty.' );
		$this->assertCount( 2, $this->api->counts_requests );
	}

	public function test_a_batch_without_any_counts_leaves_the_queue() {
		$ids                      = $this->variation_ids( 130 );
		$this->api->counts_script = array(
			function () {
				return new Response( new BatchRetrieveInventoryCountsResponse() );
			},
		);

		$this->pull( array( 'pull_inventory_variation_ids' => $ids ) );

		$this->assertEqualsCanonicalizing( array_slice( $ids, 125 ), $this->job->pull_inventory_variation_ids );
		$this->assertEqualsCanonicalizing( array_slice( $ids, 0, 125 ), $this->job->processed_square_variation_ids );
	}

	/** A worker stopped partway through a batch leaves its response behind; only the handled IDs are done. */
	public function test_an_interrupted_batch_keeps_its_unhandled_ids_in_the_queue() {
		$response = new BatchRetrieveInventoryCountsResponse();
		$response->setCounts( array( new InventoryCount() ) );

		$this->pull(
			array(
				'pull_inventory_variation_ids' => array( 'VAR1', 'VAR2', 'VAR3' ),
				'in_progress_pull_inventory'   => array(
					'response_data'           => wp_json_encode( $response ),
					'processed_variation_ids' => array( 'VAR1' ),
				),
			)
		);

		$this->assertEqualsCanonicalizing( array( 'VAR2', 'VAR3' ), $this->job->pull_inventory_variation_ids );
		$this->assertSame( array(), $this->job->in_progress_pull_inventory );
	}

	/** Zero counts that Square cannot confirm hold the whole batch for the next run. */
	public function test_unverified_zero_counts_keep_the_batch_in_the_queue() {
		$ids                      = $this->variation_ids( 130 );
		$this->api->counts_script = array(
			function () {
				$count = new InventoryCount();
				$count->setCatalogObjectId( 'VAR1' );
				$count->setState( 'IN_STOCK' );
				$count->setQuantity( '0' );

				$response = new BatchRetrieveInventoryCountsResponse();
				$response->setCounts( array( $count ) );

				return new Response( $response );
			},
		);

		$this->pull( array( 'pull_inventory_variation_ids' => $ids ) );

		$this->assertEqualsCanonicalizing( $ids, $this->job->pull_inventory_variation_ids );
		$this->assertFalse( isset( $this->job->processed_square_variation_ids ) );
	}
}
