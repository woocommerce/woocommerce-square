<?php
/**
 * Tests for the held inventory changes in WooCommerce\Square\Handlers\Order.
 *
 * When Square cannot say during checkout whether it holds a count for an item, the order handler holds
 * the stock change and a background action sends it later. These tests pin what that action sends,
 * what it drops, and what it keeps for the next run.
 *
 * @package WooCommerce\Square
 */

namespace WooCommerce\Square\Tests\Unit\Handlers;

use WP_UnitTestCase;
use WooCommerce\Square\Handlers\Order;
use WooCommerce\Square\Handlers\Product;
use WooCommerce\Square\Tests\Unit\Handlers\Fixtures\Scripted_Inventory_Api;
use WooCommerce\Square\Tests\Unit\Sync\Fixtures\Scripted_Api_Plugin;

require_once __DIR__ . '/Fixtures/Scripted_Inventory_Api.php';
require_once dirname( __DIR__ ) . '/Sync/Fixtures/Scripted_Api_Plugin.php';

class Order_Pending_Inventory_Test extends WP_UnitTestCase {

	const LOCATION_ID = 'TEST_LOCATION';

	/** @var Scripted_Inventory_Api */
	private $api;

	/** @var Order order handler, built without its constructor so no hooks are added */
	private $handler;

	/** @var string the location ID setting before the test */
	private $previous_location;

	public function setUp(): void {
		parent::setUp();

		if ( ! class_exists( '\WC_Product_Simple' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'WooCommerce and Action Scheduler are required for the held inventory change tests.' );
		}

		if ( ! taxonomy_exists( Product::SYNCED_WITH_SQUARE_TAXONOMY ) ) {
			$this->markTestSkipped( 'The Square synced taxonomy is not registered in this environment.' );
		}

		$this->api = new Scripted_Inventory_Api();
		Scripted_Api_Plugin::install( $this->api );

		$settings                = wc_square()->get_settings_handler();
		$this->previous_location = $settings->get_option( $this->location_option() );
		$settings->update_option( $this->location_option(), self::LOCATION_ID );

		add_filter( 'wc_square_access_token', array( $this, 'access_token' ) );
		add_filter( 'wc_square_inventory_sync_enabled', '__return_true' );

		$this->handler = ( new \ReflectionClass( Order::class ) )->newInstanceWithoutConstructor();
	}

	public function tearDown(): void {
		if ( $this->api ) {
			wc_square()->get_settings_handler()->update_option( $this->location_option(), $this->previous_location );
			Scripted_Api_Plugin::restore();
			as_unschedule_all_actions( Order::RESOLVE_INVENTORY_BASELINE_HOOK );
		}

		remove_filter( 'wc_square_access_token', array( $this, 'access_token' ) );
		remove_filter( 'wc_square_inventory_sync_enabled', '__return_true' );

		parent::tearDown();
	}

	/**
	 * Connects the store for the length of a test.
	 *
	 * @return string
	 */
	public function access_token() {
		return 'test-access-token';
	}

	/**
	 * @return string the settings key of the location ID for the current environment.
	 */
	private function location_option() {
		return wc_square()->get_settings_handler()->get_environment() . '_location_id';
	}

	/**
	 * Builds a saved simple product linked to a Square variation and set to sync.
	 *
	 * @param string $square_id Square variation ID.
	 * @param int    $quantity  stock quantity.
	 * @return \WC_Product_Simple
	 */
	private function make_synced_product( $square_id, $quantity ) {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Held change product' );
		$product->set_regular_price( '10' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $quantity );
		$product->save();

		update_post_meta( $product->get_id(), Product::SQUARE_VARIATION_ID_META_KEY, $square_id );
		wp_set_object_terms( $product->get_id(), 'yes', Product::SYNCED_WITH_SQUARE_TAXONOMY );

		return $product;
	}

	/**
	 * Holds a stock change the way checkout does.
	 *
	 * @param int    $product_id product ID.
	 * @param string $square_id  Square variation ID.
	 * @param int    $qty        change, negative for a sale.
	 * @param float  $at         time the change was held.
	 */
	private function hold( $product_id, $square_id, $qty, $at ) {
		add_post_meta(
			$product_id,
			Order::PENDING_INVENTORY_ADJUSTMENT_META_KEY,
			array(
				'qty'    => $qty,
				'at'     => $at,
				'object' => self::LOCATION_ID . '|' . $square_id,
			)
		);
	}

	/**
	 * @param int $product_id product ID.
	 * @return int[] quantities of the changes still held, oldest first.
	 */
	private function held_quantities( $product_id ) {
		return wp_list_pluck( $this->call_private( 'get_pending_inventory_changes', $product_id ), 'qty' );
	}

	/**
	 * Calls a private static method of the order handler.
	 *
	 * @param string $method method name.
	 * @param mixed  ...$args arguments.
	 * @return mixed
	 */
	private function call_private( $method, ...$args ) {
		$reflection = new \ReflectionMethod( Order::class, $method );
		$reflection->setAccessible( true );

		return $reflection->invoke( null, ...$args );
	}

	/**
	 * @return \Square\Models\InventoryChange[] every change sent to Square, in order.
	 */
	private function sent_changes() {
		return array_merge( array(), ...$this->api->sent );
	}

	/**
	 * Square returns the oldest counts first, so the newest count can be on a later page.
	 */
	public function test_count_lookup_follows_the_cursor_to_the_newest_count() {
		$this->api->count_pages = array(
			array(
				'changes' => array( Scripted_Inventory_Api::physical_count( 'SQ_VAR', 1000 ) ),
				'cursor'  => 'page-2',
			),
			array(
				'changes' => array( Scripted_Inventory_Api::physical_count( 'SQ_VAR', 3000 ) ),
				'cursor'  => null,
			),
		);

		$latest = $this->call_private( 'get_latest_physical_count_time', 'SQ_VAR', 900.0 );

		$this->assertSame( 3000.0, $latest );
		$this->assertCount( 2, $this->api->retrieve_calls );
		$this->assertSame( 'page-2', $this->api->retrieve_calls[1]['cursor'] );
	}

	/**
	 * The lookup stops after the page limit instead of making unbounded API calls.
	 */
	public function test_count_lookup_stops_at_the_page_limit() {
		for ( $page = 1; $page <= Order::PHYSICAL_COUNT_LOOKUP_MAX_PAGES + 2; $page++ ) {
			$this->api->count_pages[] = array(
				'changes' => array( Scripted_Inventory_Api::physical_count( 'SQ_VAR', 1000 * $page ) ),
				'cursor'  => 'next',
			);
		}

		$latest = $this->call_private( 'get_latest_physical_count_time', 'SQ_VAR', 900.0 );

		$this->assertCount( Order::PHYSICAL_COUNT_LOOKUP_MAX_PAGES, $this->api->retrieve_calls );
		$this->assertSame( (float) ( 1000 * Order::PHYSICAL_COUNT_LOOKUP_MAX_PAGES ), $latest );
	}

	/**
	 * Square drops the object filter when the object does not exist, so counts for other objects must
	 * not count.
	 */
	public function test_count_lookup_ignores_counts_for_other_objects() {
		$this->api->count_pages = array(
			array(
				'changes' => array( Scripted_Inventory_Api::physical_count( 'OTHER_VAR', 5000 ) ),
				'cursor'  => null,
			),
		);

		$this->assertFalse( $this->call_private( 'get_latest_physical_count_time', 'SQ_VAR', 900.0 ) );
	}

	/**
	 * A failed lookup is an unknown, not "no count".
	 */
	public function test_count_lookup_returns_null_when_square_fails() {
		$this->api->count_exception = new \Exception( '[INTERNAL_SERVER_ERROR] Square is down' );

		$this->assertNull( $this->call_private( 'get_latest_physical_count_time', 'SQ_VAR', 900.0 ) );
	}

	/**
	 * Held changes are read from the database, so a row another request added is seen even when this
	 * request's meta cache was filled before it.
	 */
	public function test_held_changes_are_read_past_a_stale_meta_cache() {
		global $wpdb;

		$product = $this->make_synced_product( 'SQ_VAR', 5 );
		$this->hold( $product->get_id(), 'SQ_VAR', -1, 100.0 );

		get_post_meta( $product->get_id() ); // Fill the meta cache.

		// Another request holds a second change, without touching this request's cache.
		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $product->get_id(),
				'meta_key'   => Order::PENDING_INVENTORY_ADJUSTMENT_META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => maybe_serialize( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					array(
						'qty'    => -2,
						'at'     => 200.0,
						'object' => self::LOCATION_ID . '|SQ_VAR',
					)
				),
			)
		);

		$this->assertSame( array( -1, -2 ), $this->held_quantities( $product->get_id() ) );
	}

	/**
	 * A change held before a newer absolute count is already in that count. Only the later change is
	 * sent, as an adjustment.
	 */
	public function test_drops_changes_covered_by_a_newer_count_and_sends_the_rest() {
		$product = $this->make_synced_product( 'SQ_VAR', 5 );
		$this->hold( $product->get_id(), 'SQ_VAR', -1, 1000.0 );
		$this->hold( $product->get_id(), 'SQ_VAR', -2, 3000.0 );

		$this->api->count_pages = array(
			array(
				'changes' => array( Scripted_Inventory_Api::physical_count( 'SQ_VAR', 2000 ) ),
				'cursor'  => null,
			),
		);

		$this->handler->resolve_pending_inventory_adjustment( $product->get_id() );

		$sent = $this->sent_changes();
		$this->assertCount( 1, $sent );
		$this->assertSame( 'ADJUSTMENT', $sent[0]->getType() );
		$this->assertSame( '2', $sent[0]->getAdjustment()->getQuantity() );
		$this->assertSame( 'SOLD', $sent[0]->getAdjustment()->getToState() );
		$this->assertSame( array(), $this->held_quantities( $product->get_id() ) );
	}

	/**
	 * A transient Square failure keeps the changes and schedules a retry.
	 */
	public function test_keeps_changes_and_retries_when_square_fails() {
		$product = $this->make_synced_product( 'SQ_VAR', 5 );
		$this->hold( $product->get_id(), 'SQ_VAR', -1, 1000.0 );

		$this->api->count_exception = new \Exception( '[INTERNAL_SERVER_ERROR] Square is down' );

		$this->handler->resolve_pending_inventory_adjustment( $product->get_id() );

		$this->assertSame( array(), $this->api->sent );
		$this->assertSame( array( -1 ), $this->held_quantities( $product->get_id() ) );
		$this->assertNotFalse( as_next_scheduled_action( Order::RESOLVE_INVENTORY_BASELINE_HOOK, array( $product->get_id() ), 'square' ) );
	}

	/**
	 * When Square rejects the change itself, retrying cannot help: the changes are dropped.
	 */
	public function test_drops_changes_when_square_rejects_them() {
		$product = $this->make_synced_product( 'SQ_VAR', 5 );
		$this->hold( $product->get_id(), 'SQ_VAR', -1, 3000.0 );

		$this->api->count_pages      = array(
			array(
				'changes' => array( Scripted_Inventory_Api::physical_count( 'SQ_VAR', 2000 ) ),
				'cursor'  => null,
			),
		);
		$this->api->change_exception = new \Exception( '[NOT_FOUND] Object not found' );

		$this->handler->resolve_pending_inventory_adjustment( $product->get_id() );

		$this->assertSame( array(), $this->held_quantities( $product->get_id() ) );
		$this->assertFalse( as_next_scheduled_action( Order::RESOLVE_INVENTORY_BASELINE_HOOK, array( $product->get_id() ), 'square' ) );
	}

	/**
	 * With Square disconnected the changes can never be sent, so they are dropped.
	 */
	public function test_drops_changes_when_square_is_disconnected() {
		$product = $this->make_synced_product( 'SQ_VAR', 5 );
		$this->hold( $product->get_id(), 'SQ_VAR', -1, 1000.0 );

		remove_filter( 'wc_square_access_token', array( $this, 'access_token' ) );
		add_filter( 'wc_square_access_token', '__return_empty_string' );

		$this->handler->resolve_pending_inventory_adjustment( $product->get_id() );

		remove_filter( 'wc_square_access_token', '__return_empty_string' );

		$this->assertSame( array(), $this->api->sent );
		$this->assertSame( array(), $this->held_quantities( $product->get_id() ) );
	}

	/**
	 * A change held for another Square variation is dropped instead of applied to the current one.
	 */
	public function test_drops_changes_held_for_another_variation() {
		$product = $this->make_synced_product( 'SQ_VAR', 5 );
		$this->hold( $product->get_id(), 'OLD_VAR', -1, 1000.0 );

		$this->handler->resolve_pending_inventory_adjustment( $product->get_id() );

		$this->assertSame( array(), $this->api->sent );
		$this->assertSame( array(), $this->held_quantities( $product->get_id() ) );
		$this->assertSame( array(), $this->api->retrieve_calls );
	}

	/**
	 * An item Square never counted gets WooCommerce's quantity as an absolute count. For a variation
	 * whose stock the parent manages, that quantity is the parent's, read fresh: a sale another
	 * request made since this request cached the parent must be in the count.
	 */
	public function test_never_counted_variation_sends_the_parents_fresh_quantity() {
		global $wpdb;

		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Held change parent' );
		$parent->set_manage_stock( true );
		$parent->set_stock_quantity( 5 );
		$parent->save();
		wp_set_object_terms( $parent->get_id(), 'yes', Product::SYNCED_WITH_SQUARE_TAXONOMY );

		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( '10' );
		$variation->save();
		update_post_meta( $variation->get_id(), Product::SQUARE_VARIATION_ID_META_KEY, 'SQ_CHILD' );

		$this->assertSame( 'parent', wc_get_product( $variation->get_id() )->get_manage_stock(), 'Precondition: the parent manages the stock.' );

		$this->hold( $variation->get_id(), 'SQ_CHILD', -1, microtime( true ) - 10 );

		get_post_meta( $parent->get_id() ); // Cache the parent's meta in this request.

		// Another request sells 2 more from the parent, without touching this request's cache.
		$wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => '3' ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			array(
				'post_id'  => $parent->get_id(),
				'meta_key' => '_stock', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			)
		);

		$this->handler->resolve_pending_inventory_adjustment( $variation->get_id() );

		$sent = $this->sent_changes();
		$this->assertCount( 1, $sent );
		$this->assertSame( 'PHYSICAL_COUNT', $sent[0]->getType() );
		$this->assertSame( '3', $sent[0]->getPhysicalCount()->getQuantity() );
		$this->assertSame( array(), $this->held_quantities( $variation->get_id() ) );
	}

	/**
	 * A sale held while a never-counted item's count is on its way to Square is not in that count, so
	 * it stays held for the next run.
	 */
	public function test_never_counted_keeps_a_change_held_during_the_run() {
		$product = $this->make_synced_product( 'SQ_VAR', 5 );
		$this->hold( $product->get_id(), 'SQ_VAR', -1, microtime( true ) - 10 );

		$this->api->during_change = function () use ( $product ) {
			$this->hold( $product->get_id(), 'SQ_VAR', -2, microtime( true ) + 1 );
		};

		$this->handler->resolve_pending_inventory_adjustment( $product->get_id() );

		$this->assertSame( '5', $this->sent_changes()[0]->getPhysicalCount()->getQuantity() );
		$this->assertSame( array( -2 ), $this->held_quantities( $product->get_id() ) );
		$this->assertNotFalse( as_next_scheduled_action( Order::RESOLVE_INVENTORY_BASELINE_HOOK, array( $product->get_id() ), 'square' ) );
	}
}
