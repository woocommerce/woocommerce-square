<?php
/**
 * Tests that Payment_Gateway_Helper::payment_type_to_name() returns a name safe to put into HTML, such as an order note.
 *
 * @package WooCommerce\Square
 */

namespace WooCommerce\Square\Tests\Unit\Framework;

use WooCommerce\Square\Framework\PaymentGateway\Payment_Gateway_Helper;
use WP_UnitTestCase;

class Payment_Type_To_Name_Test extends WP_UnitTestCase {

	/**
	 * An unknown type is posted by the shopper and written into an HTML order note, so it must be escaped.
	 */
	public function test_unknown_type_is_escaped() {
		$name = Payment_Gateway_Helper::payment_type_to_name( '< div id="x">HIT< /div>' );

		// The fallback must not return raw markup.
		$this->assertStringNotContainsString( '<', $name );
		$this->assertStringNotContainsString( '"', $name );
		$this->assertStringContainsString( '&lt;', $name );
	}

	/**
	 * A known card type still returns its normal display name.
	 */
	public function test_known_type_is_unchanged() {
		$this->assertSame( 'Visa', Payment_Gateway_Helper::payment_type_to_name( 'visa' ) );
	}

	/**
	 * A real but unknown brand has no HTML characters, so escaping leaves its display unchanged.
	 */
	public function test_unknown_brand_without_html_is_unchanged() {
		$this->assertSame( 'China Unionpay', Payment_Gateway_Helper::payment_type_to_name( 'china-unionpay' ) );
	}

	/**
	 * An empty type maps to the generic account label.
	 */
	public function test_empty_type_is_account_label() {
		$this->assertSame( 'Account', Payment_Gateway_Helper::payment_type_to_name( '' ) );
	}
}
