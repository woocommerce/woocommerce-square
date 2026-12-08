<?php
/**
 * Tests that Digital_Wallet::get_product_payment_request() does not pass posted attributes to the cart for a simple product.
 *
 * Posted attributes are only valid for a variation; for any other product type WC_Cart::add_to_cart() stores them verbatim
 * and they become order item meta at checkout, which let a shopper inject hidden keys such as _reduced_stock.
 *
 * @package WooCommerce\Square
 */

namespace WooCommerce\Square\Tests\Unit\Gateway;

use WC_Product_Simple;
use WooCommerce\Square\Gateway\Digital_Wallet;
use WP_UnitTestCase;

class Digital_Wallet_Add_To_Cart_Test extends WP_UnitTestCase {

	/**
	 * Builds a Digital_Wallet with a stub gateway (disabled, so the constructor registers no storefront hooks).
	 *
	 * @return Digital_Wallet
	 */
	private function make_wallet() {
		$gateway = new class() {
			public function get_option( $key, $fallback = '' ) {
				return $fallback;
			}
		};

		return new Digital_Wallet( $gateway );
	}

	/**
	 * Creates a purchasable, stock-managed simple product.
	 *
	 * @return int product ID.
	 */
	private function make_simple_product() {
		$product = new WC_Product_Simple();
		$product->set_name( 'Poster' );
		$product->set_status( 'publish' );
		$product->set_regular_price( '5' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 9 );

		return $product->save();
	}

	public function set_up() {
		parent::set_up();

		if ( is_null( WC()->cart ) ) {
			wc_load_cart();
		}

		WC()->cart->empty_cart();
	}

	public function tear_down() {
		WC()->cart->empty_cart();
		parent::tear_down();
	}

	/**
	 * A simple product added through the wallet action carries no posted attributes on its cart item.
	 */
	public function test_simple_product_drops_posted_attributes() {
		$product_id = $this->make_simple_product();
		$wallet     = $this->make_wallet();

		$forged = array(
			'_reduced_stock'                  => '1000',
			'_square-gift-card-purchase-type' => 'load',
			'square-gift-card-gan'            => '7783329999999999',
		);

		// The add_to_cart path may finish by building a payment request, which needs gateway config we don't stub here;
		// the cart item is created before that, so ignore any later exception and assert on the cart.
		try {
			$wallet->get_product_payment_request( $product_id, 1, $forged, true );
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		$items = WC()->cart->get_cart();
		$this->assertCount( 1, $items, 'the product should be in the cart' );

		$item = reset( $items );
		$this->assertSame( array(), $item['variation'], 'no posted attributes should be stored on the cart item' );
		$this->assertSame( 1, $item['quantity'] );
		$this->assertSame( $product_id, $item['product_id'] );
	}
}
