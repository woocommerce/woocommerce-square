<?php
/**
 * Tests for WooCommerce\Square\Utilities\Money_Utility and the other conversion of an amount to its smallest unit,
 * WooCommerce\Square\Framework\PaymentGateway\Payment_Gateway::verify_order_total().
 *
 * @package WooCommerce\Square
 */

namespace WooCommerce\Square\Tests\Unit\Utilities;

use WooCommerce\Square\Gateway;
use WooCommerce\Square\Utilities\Money_Utility;
use WooCommerce\Square\WC_Order_Square;
use WP_UnitTestCase;

class Money_Utility_Test extends WP_UnitTestCase {

	/**
	 * 2^64 + 4096 cents: casting this amount in cents to an integer used to wrap around to 4096.
	 *
	 * @var string
	 */
	const WRAPPING_AMOUNT = '184467440737095552.00';

	public function test_amount_to_cents_converts_an_amount() {
		$this->assertSame( 200000, Money_Utility::amount_to_cents( '2000.00', 'USD' ) );
		$this->assertSame( 1999, Money_Utility::amount_to_cents( 19.99, 'USD' ) );
		$this->assertSame( -500, Money_Utility::amount_to_cents( -5, 'USD' ) );
		$this->assertSame( 500, Money_Utility::amount_to_cents( 500, 'JPY' ) );
		$this->assertSame( 2 ** 53, Money_Utility::amount_to_cents( 2 ** 53, 'JPY' ) );
	}

	/**
	 * @dataProvider provide_amounts_that_cannot_be_converted
	 *
	 * @param mixed $amount Amount to convert.
	 */
	public function test_amount_to_cents_refuses_an_amount_that_does_not_fit( $amount ) {
		$this->expectException( \InvalidArgumentException::class );

		Money_Utility::amount_to_cents( $amount, 'USD' );
	}

	/**
	 * @dataProvider provide_amounts_that_cannot_be_converted
	 *
	 * @param mixed $amount Amount to convert.
	 */
	public function test_amount_to_money_refuses_an_amount_that_does_not_fit( $amount ) {
		$this->expectException( \InvalidArgumentException::class );

		Money_Utility::amount_to_money( $amount, 'USD' );
	}

	/**
	 * @return array[]
	 */
	public function provide_amounts_that_cannot_be_converted() {
		return array(
			'wraps around to 4096 cents' => array( self::WRAPPING_AMOUNT ),
			'negative'                   => array( '-' . self::WRAPPING_AMOUNT ),
			'not exact to the cent'      => array( 2 ** 53 ),
			'infinite'                   => array( INF ),
			'not a number'               => array( NAN ),
		);
	}

	public function test_verify_order_total_does_not_match_a_total_that_would_wrap_around() {
		$gateway = $this->getMockBuilder( Gateway::class )->disableOriginalConstructor()->onlyMethods( array() )->getMock();

		$verify_order_total = new \ReflectionMethod( $gateway, 'verify_order_total' );
		$verify_order_total->setAccessible( true );

		$order = $this->getMockBuilder( WC_Order_Square::class )->disableOriginalConstructor()->onlyMethods( array( 'get_total' ) )->getMock();

		$order->payment                               = new \stdClass();
		$order->payment->partial_total                = new \stdClass();
		$order->payment->partial_total->gift_card     = 20.00;
		$order->payment->partial_total->other_gateway = 20.96;

		$order->method( 'get_total' )->willReturnOnConsecutiveCalls( '40.96', self::WRAPPING_AMOUNT );

		$this->assertTrue( $verify_order_total->invoke( $gateway, $order ) );
		$this->assertFalse( $verify_order_total->invoke( $gateway, $order ) );
	}
}
