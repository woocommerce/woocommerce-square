<?php
/**
 * Tests for how WooCommerce\Square\Gateway\API\Responses\Create_Payment reads the Square payment status.
 *
 * @package WooCommerce\Square
 */

namespace WooCommerce\Square\Tests\Unit\Gateway;

use WooCommerce\Square\Gateway\API\Responses\Create_Payment;
use WP_UnitTestCase;

class Create_Payment_Status_Test extends WP_UnitTestCase {

	/**
	 * Builds a create payment response for a payment with the given status and source details.
	 *
	 * @param string      $status         Square payment status.
	 * @param string      $source         Either `card`, `wallet` or `bank_account`.
	 * @param string|null $details_status Status of the card or wallet details, if any.
	 * @return Create_Payment
	 */
	private function make_response( $status, $source, $details_status = null ) {
		$payment = new \Square\Models\Payment();
		$payment->setStatus( $status );

		if ( 'card' === $source ) {
			$details = new \Square\Models\CardPaymentDetails();
			$details->setStatus( $details_status );
			$payment->setSourceType( 'CARD' );
			$payment->setCardDetails( $details );
		} elseif ( 'wallet' === $source ) {
			$details = new \Square\Models\DigitalWalletDetails();
			$details->setStatus( $details_status );
			$payment->setSourceType( 'WALLET' );
			$payment->setWalletDetails( $details );
		} else {
			$payment->setSourceType( 'BANK_ACCOUNT' );
			$payment->setBankAccountDetails( new \Square\Models\BankAccountPaymentDetails() );
		}

		$data = new \Square\Models\CreatePaymentResponse();
		$data->setPayment( $payment );

		return new Create_Payment( $data );
	}

	/**
	 * @return array[]
	 */
	public function provide_payments() {
		return array(
			'captured card'         => array( 'COMPLETED', 'card', 'CAPTURED', true, false ),
			'authorized card'       => array( 'APPROVED', 'card', 'AUTHORIZED', true, true ),
			'failed card'           => array( 'FAILED', 'card', 'FAILED', false, false ),
			'captured wallet'       => array( 'COMPLETED', 'wallet', 'CAPTURED', true, false ),
			'authorized wallet'     => array( 'APPROVED', 'wallet', 'AUTHORIZED', true, true ),
			'voided wallet'         => array( 'CANCELED', 'wallet', 'VOIDED', false, false ),
			'completed bank debit'  => array( 'COMPLETED', 'bank_account', null, true, false ),
			'pending bank debit'    => array( 'PENDING', 'bank_account', null, true, true ),
			'failed bank debit'     => array( 'FAILED', 'bank_account', null, false, false ),
			'status not known here' => array( 'SOMETHING_NEW', 'bank_account', null, true, true ),
		);
	}

	/**
	 * Only a COMPLETED payment is paid: a canceled or failed one is declined and anything else is held, whatever its source.
	 *
	 * @dataProvider provide_payments
	 *
	 * @param string      $status            Square payment status.
	 * @param string      $source            Payment source.
	 * @param string|null $details_status    Status of the card or wallet details, if any.
	 * @param bool        $expected_approved Whether the transaction should be approved.
	 * @param bool        $expected_held     Whether the transaction should be held.
	 */
	public function test_payment_status_decides_approved_and_held( $status, $source, $details_status, $expected_approved, $expected_held ) {
		$response = $this->make_response( $status, $source, $details_status );

		$this->assertSame( $expected_approved, $response->transaction_approved() );
		$this->assertSame( $expected_held, $response->transaction_held() );
		$this->assertSame( 'COMPLETED' === $status ? '' : 'Square payment status: ' . $status, $response->get_status_message() );
	}

	public function test_response_with_errors_is_neither_approved_nor_held() {
		$error = new \Square\Models\Error( 'PAYMENT_METHOD_ERROR', 'GENERIC_DECLINE' );
		$error->setDetail( 'Card declined.' );

		$response = new Create_Payment( array( $error ) );

		$this->assertFalse( $response->transaction_approved() );
		$this->assertFalse( $response->transaction_held() );
		$this->assertSame( 'Card declined.', $response->get_status_message() );
	}
}
