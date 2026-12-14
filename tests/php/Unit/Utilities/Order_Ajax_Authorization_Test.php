<?php
/**
 * Tests that Order_Ajax_Authorization::is_authorized_for_pay_for_order() requires the order key, not just the capability.
 *
 * This is the gate Payment_Form::render_supplementary_billing_info() relies on: WooCommerce grants pay_for_order to any
 * visitor for an order with no customer, so the order key in the request is what actually authorizes reading a guest order.
 *
 * @package WooCommerce\Square
 */

namespace WooCommerce\Square\Tests\Unit\Utilities;

use WC_Order;
use WooCommerce\Square\Utilities\Order_Ajax_Authorization;
use WP_UnitTestCase;

class Order_Ajax_Authorization_Test extends WP_UnitTestCase {

	/**
	 * Clears the request key between tests.
	 */
	public function tear_down() {
		unset( $_GET['key'], $_POST['order_key'] );
		parent::tear_down();
	}

	/**
	 * Builds an in-memory guest order with a known key (no DB write needed).
	 *
	 * @param string $key order key to set.
	 * @return WC_Order
	 */
	private function guest_order( $key = 'wc_order_guestkey123' ) {
		$order = new WC_Order();
		$order->set_customer_id( 0 );
		$order->set_order_key( $key );

		return $order;
	}

	/**
	 * A guest order with no key in the request is refused — the leak this fix closes.
	 */
	public function test_guest_order_without_key_is_not_authorized() {
		$this->assertFalse( Order_Ajax_Authorization::is_authorized_for_pay_for_order( $this->guest_order() ) );
	}

	/**
	 * A guest order is authorized when the request carries the matching key (the real pay page, via $_GET['key']).
	 */
	public function test_guest_order_with_matching_get_key_is_authorized() {
		$order       = $this->guest_order();
		$_GET['key'] = 'wc_order_guestkey123';

		$this->assertTrue( Order_Ajax_Authorization::is_authorized_for_pay_for_order( $order ) );
	}

	/**
	 * A wrong key does not authorize a guest order.
	 */
	public function test_guest_order_with_wrong_key_is_not_authorized() {
		$order       = $this->guest_order();
		$_GET['key'] = 'wc_order_wrongkey';

		$this->assertFalse( Order_Ajax_Authorization::is_authorized_for_pay_for_order( $order ) );
	}

	/**
	 * The key is also read from $_POST['order_key'], the source available on AJAX requests.
	 */
	public function test_order_key_is_read_from_post() {
		$order              = $this->guest_order();
		$_POST['order_key'] = 'wc_order_guestkey123';

		$this->assertTrue( Order_Ajax_Authorization::is_authorized_for_pay_for_order( $order ) );
	}

	/**
	 * A non-order value is never authorized.
	 */
	public function test_non_order_is_not_authorized() {
		$this->assertFalse( Order_Ajax_Authorization::is_authorized_for_pay_for_order( false ) );
		$this->assertFalse( Order_Ajax_Authorization::is_authorized_for_pay_for_order( null ) );
	}
}
