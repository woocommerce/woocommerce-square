<?php
/**
 * Tests that Order_Importer does not let the poll move an unpaid order into a paid status.
 *
 * Square reports OPEN for an order it has not captured, and OPEN maps to `processing` (a paid status). Only COMPLETED
 * means Square considers the order paid, so an unpaid order must not be promoted for any other state.
 *
 * @package WooCommerce\Square
 */

namespace WooCommerce\Square\Tests\Unit\Sync;

use ReflectionMethod;
use WC_Order;
use WooCommerce\Square\Sync\Order_Importer;
use WP_UnitTestCase;

class Order_Importer_Test extends WP_UnitTestCase {

	/**
	 * Calls the private Order_Importer::would_mark_unpaid_order_as_paid().
	 *
	 * @param string $wc_status     the order's current status.
	 * @param string $new_wc_status the status mapped from the Square state.
	 * @param string $square_state  the Square order state.
	 * @return bool
	 */
	private function would_mark_unpaid_order_as_paid( $wc_status, $new_wc_status, $square_state ) {
		$order = new WC_Order();
		$order->set_status( $wc_status );

		$method = new ReflectionMethod( Order_Importer::class, 'would_mark_unpaid_order_as_paid' );
		$method->setAccessible( true );

		return $method->invoke( new Order_Importer(), $order, $new_wc_status, $square_state );
	}

	/**
	 * An unpaid order mapped to a paid status from a non-COMPLETED state must be blocked.
	 *
	 * @dataProvider provider_unpaid_to_paid
	 *
	 * @param string $wc_status current status.
	 * @param string $square_state Square state.
	 */
	public function test_unpaid_order_promoted_from_open_is_blocked( $wc_status, $square_state ) {
		$this->assertTrue( $this->would_mark_unpaid_order_as_paid( $wc_status, 'processing', $square_state ) );
	}

	public function provider_unpaid_to_paid() {
		return array(
			'on-hold from OPEN' => array( 'on-hold', 'OPEN' ),
			'pending from OPEN' => array( 'pending', 'OPEN' ),
			'failed from OPEN'  => array( 'failed', 'OPEN' ),
		);
	}

	/**
	 * A genuine completion (COMPLETED → completed) is allowed even for an unpaid order.
	 */
	public function test_completed_state_is_allowed() {
		$this->assertFalse( $this->would_mark_unpaid_order_as_paid( 'on-hold', 'completed', 'COMPLETED' ) );
	}

	/**
	 * An already-paid order is not considered as being newly marked paid.
	 */
	public function test_already_paid_order_is_not_blocked() {
		$this->assertFalse( $this->would_mark_unpaid_order_as_paid( 'processing', 'completed', 'COMPLETED' ) );
	}

	/**
	 * A non-paid target status (e.g. cancelled) is never blocked by this guard.
	 */
	public function test_non_paid_target_status_is_not_blocked() {
		$this->assertFalse( $this->would_mark_unpaid_order_as_paid( 'on-hold', 'cancelled', 'CANCELED' ) );
	}
}
