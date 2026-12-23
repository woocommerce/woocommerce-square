<?php
/**
 * Fake Square API for the pending inventory change tests.
 *
 * @package WooCommerce\Square
 */

namespace WooCommerce\Square\Tests\Unit\Handlers\Fixtures;

/**
 * Answers the inventory calls the order handler makes, from scripted pages, and records what was sent.
 *
 * Count lookups (types = PHYSICAL_COUNT) and history lookups (no types) take their pages from separate
 * queues. When a queue is empty, the call answers with an empty page and no cursor.
 */
class Scripted_Inventory_Api {

	/** @var array[] pages for count lookups: each is { changes: InventoryChange[], cursor: string|null } */
	public $count_pages = array();

	/** @var array[] pages for history lookups, same shape */
	public $history_pages = array();

	/** @var \Exception|null thrown by every count lookup when set */
	public $count_exception;

	/** @var \Exception|null thrown by batch_change_inventory() when set */
	public $change_exception;

	/** @var callable|null runs inside batch_change_inventory() before it records, to simulate a concurrent order */
	public $during_change;

	/** @var array[] arguments of every batch_retrieve_inventory_changes() call */
	public $retrieve_calls = array();

	/** @var \Square\Models\InventoryChange[][] changes of every successful batch_change_inventory() call */
	public $sent = array();

	/**
	 * @param array $args request arguments.
	 * @return object response with get_data().
	 * @throws \Exception when a count lookup is set to fail.
	 */
	public function batch_retrieve_inventory_changes( array $args = array() ) {

		$this->retrieve_calls[] = $args;
		$is_count_lookup        = isset( $args['types'] ) && array( 'PHYSICAL_COUNT' ) === $args['types'];

		if ( $is_count_lookup && $this->count_exception ) {
			throw $this->count_exception;
		}

		$page = $is_count_lookup ? array_shift( $this->count_pages ) : array_shift( $this->history_pages );
		$page = $page ? $page : array(
			'changes' => array(),
			'cursor'  => null,
		);

		$data = new \Square\Models\BatchRetrieveInventoryChangesResponse();
		$data->setChanges( $page['changes'] );
		$data->setCursor( $page['cursor'] );

		return new class( $data ) {
			private $data;

			public function __construct( $data ) {
				$this->data = $data;
			}

			public function get_data() {
				return $this->data;
			}
		};
	}

	/**
	 * @param string                          $idempotency_key unused.
	 * @param \Square\Models\InventoryChange[] $changes        changes to send.
	 * @throws \Exception when set to fail.
	 */
	public function batch_change_inventory( $idempotency_key, $changes ) {

		if ( $this->during_change ) {
			call_user_func( $this->during_change );
		}

		if ( $this->change_exception ) {
			throw $this->change_exception;
		}

		$this->sent[] = $changes;
	}

	/**
	 * Builds a PHYSICAL_COUNT change as Square returns it.
	 *
	 * @param string $object_id   Square variation ID.
	 * @param int    $occurred_at Unix timestamp.
	 * @return \Square\Models\InventoryChange
	 */
	public static function physical_count( $object_id, $occurred_at ) {

		$count = new \Square\Models\InventoryPhysicalCount();
		$count->setCatalogObjectId( $object_id );
		$count->setQuantity( '1' );
		$count->setOccurredAt( gmdate( 'Y-m-d\TH:i:s\Z', $occurred_at ) );

		$change = new \Square\Models\InventoryChange();
		$change->setType( 'PHYSICAL_COUNT' );
		$change->setPhysicalCount( $count );

		return $change;
	}
}
