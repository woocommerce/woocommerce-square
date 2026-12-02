<?php
/**
 * Tests for the quantity handling of WooCommerce\Square\Gateway\Digital_Wallet::get_product_payment_request().
 *
 * The quantity reaches this method from an anonymous AJAX request and is passed on to WC_Cart::add_to_cart(),
 * which expects a valid stock amount. A fraction of a unit must not get there: the line would be worth a
 * fraction of the price and the cart total could round to zero.
 *
 * @package WooCommerce\Square
 */

namespace WooCommerce\Square\Tests\Unit\Gateway;

use WooCommerce\Square\Gateway\Digital_Wallet;
use WP_UnitTestCase;

class Digital_Wallet_Product_Quantity_Test extends WP_UnitTestCase {

	/**
	 * Whether this test registered the intval stock-amount filter, so tearDown only removes what it added.
	 *
	 * @var bool
	 */
	private $added_intval_filter = false;

	public function setUp(): void {
		parent::setUp();

		if ( ! class_exists( '\WC_Product_Simple' ) ) {
			$this->markTestSkipped( 'WooCommerce is required for the digital wallet payment request tests.' );
		}

		// WooCommerce registers this filter in production so stock amounts are whole numbers. The unit-test
		// scaffolding does not, so register it here to mirror a default store; the decimal-store tests swap it.
		if ( false === has_filter( 'woocommerce_stock_amount', 'intval' ) ) {
			add_filter( 'woocommerce_stock_amount', 'intval' );
			$this->added_intval_filter = true;
		}

		wp_set_current_user( 0 );
	}

	public function tearDown(): void {
		if ( $this->added_intval_filter ) {
			remove_filter( 'woocommerce_stock_amount', 'intval' );
		}

		parent::tearDown();
	}

	/**
	 * Builds a saved, published simple product.
	 *
	 * @param bool $sold_individually Whether the product is sold individually.
	 * @return \WC_Product_Simple
	 */
	private function make_product( $sold_individually = false ) {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Course' );
		$product->set_status( 'publish' );
		$product->set_regular_price( '100' );
		$product->set_virtual( true );
		$product->set_sold_individually( $sold_individually );
		$product->save();

		return $product;
	}

	/**
	 * Returns the payment request for the given quantity.
	 *
	 * @param \WC_Product $product     Product.
	 * @param mixed       $quantity    Quantity, as read from the request.
	 * @param bool        $add_to_cart Whether the product is added to the cart.
	 * @return array
	 * @throws \Exception When the request is refused.
	 */
	private function get_payment_request( $product, $quantity, $add_to_cart = false ) {
		// The constructor only stores the gateway and adds hooks; neither is needed to build the request for a product.
		$digital_wallet = ( new \ReflectionClass( Digital_Wallet::class ) )->newInstanceWithoutConstructor();

		return $digital_wallet->get_product_payment_request( $product->get_id(), $quantity, array(), $add_to_cart );
	}

	/**
	 * @return array[]
	 */
	public function provide_invalid_quantities() {
		$cases = array();

		foreach ( array( '0.00004', '0.9', '-1', '-0.5', 'abc' ) as $quantity ) {
			$cases[ "$quantity, payment request" ] = array( $quantity, false );
			$cases[ "$quantity, add to cart" ]     = array( $quantity, true );
		}

		return $cases;
	}

	/**
	 * @dataProvider provide_invalid_quantities
	 *
	 * @param string $quantity    Quantity, as read from the request.
	 * @param bool   $add_to_cart Whether the product is added to the cart.
	 */
	public function test_quantity_that_is_not_a_positive_stock_amount_is_refused( $quantity, $add_to_cart ) {
		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Please enter a valid quantity.' );

		$this->get_payment_request( $this->make_product(), $quantity, $add_to_cart );
	}

	public function test_quantity_is_made_a_whole_number() {
		$payment_request = $this->get_payment_request( $this->make_product(), '2.9' );

		$this->assertSame( '200.00', $payment_request['total']['amount'] );
	}

	public function test_sold_individually_product_ignores_the_quantity() {
		$payment_request = $this->get_payment_request( $this->make_product( true ), '0.00004' );

		$this->assertSame( '100.00', $payment_request['total']['amount'] );
	}

	public function test_fraction_that_rounds_the_charge_to_zero_is_refused_on_a_decimal_store() {
		// A store that allows decimal quantities keeps the positive fraction through wc_stock_amount(), so
		// the fraction stays above zero. A priced product must still not check out for a charge that rounds
		// to zero, so it is refused.
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );

		try {
			$this->expectException( \Exception::class );
			$this->expectExceptionMessage( 'Please enter a valid quantity.' );
			$this->get_payment_request( $this->make_product(), '0.00004' );
		} finally {
			remove_filter( 'woocommerce_stock_amount', 'floatval' );
			add_filter( 'woocommerce_stock_amount', 'intval' );
		}
	}

	public function test_a_free_product_is_not_blocked_by_the_zero_charge_guard() {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Freebie' );
		$product->set_status( 'publish' );
		$product->set_regular_price( '0' );
		$product->set_virtual( true );
		$product->save();

		$payment_request = $this->get_payment_request( $product, '1' );

		// A genuinely free product checks out at 0.00; the guard only applies to a chargeable unit price.
		$this->assertSame( '0.00', $payment_request['total']['amount'] );
	}

	public function test_decimal_quantity_with_a_non_zero_charge_is_kept_when_the_store_allows_it() {
		// On a store that allows decimal quantities, a fraction that still produces a real, proportionate
		// charge is a legitimate order (0.5 of a $100 product is $50), so it is kept.
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );

		try {
			$payment_request = $this->get_payment_request( $this->make_product(), '0.5' );
		} finally {
			remove_filter( 'woocommerce_stock_amount', 'floatval' );
			add_filter( 'woocommerce_stock_amount', 'intval' );
		}

		$this->assertSame( '50.00', $payment_request['total']['amount'] );
	}

	public function test_whole_quantity_through_add_to_cart_charges_the_full_price() {
		// Drive the add-to-cart path so the quantity reaches WC_Cart, not just the payment-request builder:
		// a quantity of 1 must add the product to the cart and total the full price.
		$product = $this->make_product();

		$payment_request = $this->get_payment_request( $product, '1', true );

		$this->assertSame( '100.00', $payment_request['total']['amount'] );
		$this->assertSame( 1, WC()->cart->get_cart_item_quantities()[ $product->get_id() ] ?? 0 );
	}
}
