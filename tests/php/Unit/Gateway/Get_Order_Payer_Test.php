<?php
/**
 * Tests that the gateways only accept posted payment details from someone who may pay for the order.
 *
 * @package WooCommerce\Square
 */

namespace WooCommerce\Square\Tests\Unit\Gateway;

use WooCommerce\Square\Gateway;
use WooCommerce\Square\Gateway\Cash_App_Pay_Gateway;
use WooCommerce\Square\Plugin;
use WooCommerce\Square\WC_Order_Square;
use WP_UnitTestCase;

class Get_Order_Payer_Test extends WP_UnitTestCase {

	/**
	 * Removes the posted payment details.
	 */
	public function tearDown(): void {
		$_POST = array();

		parent::tearDown();
	}

	/**
	 * Builds a gateway whose customers all have a Square customer ID.
	 *
	 * @param string $class_name Gateway class.
	 * @param string $id         Gateway ID.
	 * @return Gateway|Cash_App_Pay_Gateway|\PHPUnit\Framework\MockObject\MockObject
	 */
	private function make_gateway( $class_name, $id ) {
		$gateway = $this->getMockBuilder( $class_name )
			->disableOriginalConstructor()
			->onlyMethods( array( 'get_id', 'get_payment_type', 'get_customer_id' ) )
			->getMock();

		$gateway->method( 'get_id' )->willReturn( $id );
		$gateway->method( 'get_payment_type' )->willReturn( 'credit-card' );
		$gateway->method( 'get_customer_id' )->willReturn( 'SQUARE_CUSTOMER_OF_THE_ORDER' );

		return $gateway;
	}

	/**
	 * Builds the card gateway.
	 *
	 * @return Gateway|\PHPUnit\Framework\MockObject\MockObject
	 */
	private function make_card_gateway() {
		return $this->make_gateway( Gateway::class, Plugin::GATEWAY_ID );
	}

	/**
	 * Creates an order and the request of someone paying for it.
	 *
	 * @param int   $order_user_id User the order belongs to, 0 for a guest order.
	 * @param int   $payer_user_id User posting the payment details, 0 for a visitor who is not logged in.
	 * @param array $posted        Posted payment details.
	 * @return WC_Order_Square
	 */
	private function make_order_paid_by( $order_user_id, $payer_user_id, array $posted ) {
		$order = wc_create_order( array( 'customer_id' => $order_user_id ) );

		wp_set_current_user( $payer_user_id );

		$_POST = $posted;

		return new WC_Order_Square( $order->get_id() );
	}

	/**
	 * @testWith ["wc-square-credit-card-payment-nonce", "ccof:card-of-the-order-customer"]
	 *           ["square-gift-card-payment-nonce", "ccof:card-of-the-order-customer"]
	 *           ["wc-square-credit-card-payment-token", "1"]
	 *
	 * @param string $field Posted field holding the payment source.
	 * @param string $value Posted payment source.
	 */
	public function test_card_gateway_refuses_payment_source_posted_by_another_customer( $field, $value ) {
		$order = $this->make_order_paid_by( self::factory()->user->create(), self::factory()->user->create(), array( $field => $value ) );

		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Invalid order.' );

		$this->make_card_gateway()->get_order( $order );
	}

	public function test_card_gateway_refuses_payment_source_posted_by_a_logged_out_visitor() {
		$order = $this->make_order_paid_by( self::factory()->user->create(), 0, array( 'wc-square-credit-card-payment-nonce' => 'ccof:card-of-the-order-customer' ) );

		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Invalid order.' );

		$this->make_card_gateway()->get_order( $order->get_id() );
	}

	/**
	 * @testWith ["wc-square-cash-app-pay-payment-nonce"]
	 *           ["square-gift-card-payment-nonce"]
	 *
	 * @param string $field Posted field holding the payment source.
	 */
	public function test_cash_app_pay_gateway_refuses_payment_source_posted_by_another_customer( $field ) {
		$order = $this->make_order_paid_by( self::factory()->user->create(), self::factory()->user->create(), array( $field => 'ccof:card-of-the-order-customer' ) );

		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Invalid order.' );

		$this->make_gateway( Cash_App_Pay_Gateway::class, Plugin::CASH_APP_PAY_GATEWAY_ID )->get_order( $order );
	}

	public function test_customer_of_the_order_pays_as_their_square_customer() {
		$user_id = self::factory()->user->create();
		$order   = $this->make_order_paid_by( $user_id, $user_id, array( 'wc-square-credit-card-payment-nonce' => 'cnon:new-card' ) );

		$order = $this->make_card_gateway()->get_order( $order );

		$this->assertSame( 'cnon:new-card', $order->payment->nonce->credit_card );
		$this->assertSame( 'SQUARE_CUSTOMER_OF_THE_ORDER', $order->square_customer_id );
	}

	public function test_user_granted_pay_for_order_may_pay() {
		$payer_id = self::factory()->user->create();
		$order    = $this->make_order_paid_by( self::factory()->user->create(), $payer_id, array( 'wc-square-credit-card-payment-nonce' => 'cnon:new-card' ) );

		$grant = function ( $allcaps, $caps, $args ) use ( $payer_id ) {
			if ( 'pay_for_order' === $args[0] && $payer_id === $args[1] ) {
				$allcaps['pay_for_order'] = true;
			}

			return $allcaps;
		};

		add_filter( 'user_has_cap', $grant, 20, 3 );

		$order = $this->make_card_gateway()->get_order( $order );

		remove_filter( 'user_has_cap', $grant, 20 );

		$this->assertSame( 'cnon:new-card', $order->payment->nonce->credit_card );
	}

	public function test_guest_order_is_paid_by_a_logged_out_visitor() {
		$gateway = $this->getMockBuilder( Gateway::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'get_id', 'get_payment_type', 'get_api', 'debug_log' ) )
			->getMock();

		$gateway->method( 'get_id' )->willReturn( Plugin::GATEWAY_ID );
		$gateway->method( 'get_payment_type' )->willReturn( 'credit-card' );
		$gateway->method( 'get_api' )->willThrowException( new \Exception( 'No Square customer is created in this test.' ) );
		$gateway->method( 'debug_log' )->willReturn( false );

		$order = $this->make_order_paid_by( 0, 0, array( 'wc-square-credit-card-payment-nonce' => 'cnon:new-card' ) );

		$order = $gateway->get_order( $order );

		$this->assertSame( 'cnon:new-card', $order->payment->nonce->credit_card );
	}

	public function test_order_without_posted_payment_details_is_not_tied_to_the_current_user() {
		$order = $this->make_order_paid_by( self::factory()->user->create(), 0, array() );

		// e.g. a scheduled payment with a stored token, or a capture by the merchant.
		$order = $this->make_card_gateway()->get_order( $order );

		$this->assertSame( 'SQUARE_CUSTOMER_OF_THE_ORDER', $order->square_customer_id );
	}
}
