<?php
/**
 * Tests how the card gateway reads a posted saved payment method into the order.
 *
 * @package WooCommerce\Square
 */

namespace WooCommerce\Square\Tests\Unit\Gateway;

use WooCommerce\Square\Framework\PaymentGateway\PaymentTokens\Square_Credit_Card_Payment_Token;
use WooCommerce\Square\Gateway;
use WooCommerce\Square\Gateway\Card_Handler;
use WooCommerce\Square\Plugin;
use WooCommerce\Square\WC_Order_Square;
use WP_UnitTestCase;

class Get_Order_Saved_Token_Test extends WP_UnitTestCase {

	/**
	 * Removes the posted payment details.
	 */
	public function tearDown(): void {
		$_POST = array();

		parent::tearDown();
	}

	/**
	 * Builds the card gateway with a tokens handler that knows the given Square cards of the customer.
	 *
	 * @param Square_Credit_Card_Payment_Token[] $square_cards Square cards of the order customer.
	 * @return Gateway|\PHPUnit\Framework\MockObject\MockObject
	 */
	private function make_card_gateway( array $square_cards = array() ) {
		$tokens_handler = $this->getMockBuilder( Card_Handler::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'get_token', 'set_default_token' ) )
			->getMock();

		$tokens_handler->method( 'get_token' )->willReturnCallback(
			function ( $user_id, $token ) use ( $square_cards ) {
				foreach ( $square_cards as $square_card ) {
					if ( $square_card->get_token() === $token ) {
						return $square_card;
					}
				}

				return null;
			}
		);
		$tokens_handler->method( 'set_default_token' )->willReturn( true );

		$gateway = $this->getMockBuilder( Gateway::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'get_id', 'get_payment_type', 'get_customer_id', 'get_payment_tokens_handler' ) )
			->getMock();

		$gateway->method( 'get_id' )->willReturn( Plugin::GATEWAY_ID );
		$gateway->method( 'get_payment_type' )->willReturn( 'credit-card' );
		$gateway->method( 'get_customer_id' )->willReturn( 'SQUARE_CUSTOMER_OF_THE_ORDER' );
		$gateway->method( 'get_payment_tokens_handler' )->willReturn( $tokens_handler );

		return $gateway;
	}

	/**
	 * Saves a payment token for the user.
	 *
	 * @param \WC_Payment_Token_CC $token      Token object to save.
	 * @param int                  $user_id    Owner of the token.
	 * @param string               $gateway_id Gateway the token was saved by.
	 * @param string               $value      Token value.
	 * @return \WC_Payment_Token_CC
	 */
	private function save_card( \WC_Payment_Token_CC $token, $user_id, $gateway_id, $value ) {
		$token->set_gateway_id( $gateway_id );
		$token->set_user_id( $user_id );
		$token->set_token( $value );
		$token->set_last4( '1111' );
		$token->set_card_type( 'visa' );
		$token->set_expiry_month( '12' );
		$token->set_expiry_year( '2030' );
		$token->save();

		return $token;
	}

	/**
	 * Creates an order of the given customer, who is also the one checking out with the posted fields.
	 *
	 * @param int   $user_id Customer of the order.
	 * @param array $posted  Posted payment fields.
	 * @return WC_Order_Square
	 */
	private function make_order( $user_id, array $posted ) {
		$order = wc_create_order( array( 'customer_id' => $user_id ) );

		wp_set_current_user( $user_id );

		$_POST = $posted;

		return new WC_Order_Square( $order->get_id() );
	}

	public function test_saved_square_card_of_the_customer_is_used_for_the_payment() {
		$user_id     = self::factory()->user->create();
		$square_card = $this->save_card( new Square_Credit_Card_Payment_Token(), $user_id, Plugin::GATEWAY_ID, 'ccof:saved-card' );
		$order       = $this->make_order( $user_id, array( 'wc-square-credit-card-payment-token' => (string) $square_card->get_id() ) );

		$order = $this->make_card_gateway( array( $square_card ) )->get_order( $order );

		$this->assertSame( 'ccof:saved-card', $order->payment->token );
		$this->assertSame( '1111', $order->payment->last_four );
	}

	public function test_saved_card_id_that_does_not_exist_stops_the_payment_with_a_notice() {
		$user_id = self::factory()->user->create();
		$order   = $this->make_order( $user_id, array( 'wc-square-credit-card-payment-token' => '999999' ) );

		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Payment error, please try another payment method or contact us to complete your transaction.' );

		$this->make_card_gateway()->get_order( $order );
	}

	public function test_saved_card_of_another_gateway_stops_the_payment_with_a_notice() {
		$user_id    = self::factory()->user->create();
		$other_card = $this->save_card( new \WC_Payment_Token_CC(), $user_id, 'another_gateway', 'card-of-another-gateway' );
		$order      = $this->make_order( $user_id, array( 'wc-square-credit-card-payment-token' => (string) $other_card->get_id() ) );

		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Payment error, please try another payment method or contact us to complete your transaction.' );

		$this->make_card_gateway()->get_order( $order );
	}
}
