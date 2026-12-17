<?php
/**
 * Checkout block script integration.
 *
 * @package JapanDeliveryScheduler
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;

/**
 * Loads the delivery field script and style together with the Checkout block.
 *
 * Only instantiated from woocommerce_blocks_checkout_block_registration, when the
 * interface is guaranteed to exist.
 */
class JPDS_Blocks_Integration implements IntegrationInterface {

	/**
	 * Integration name.
	 *
	 * @return string
	 */
	public function get_name() {
		return JPDS_Blocks_Checkout::STORE_NAMESPACE;
	}

	/**
	 * Scripts are registered on init by JPDS_Blocks_Checkout; only the style is enqueued here.
	 */
	public function initialize() {
		wp_enqueue_style( 'jpds-blocks-checkout' );
	}

	/**
	 * Frontend script handles.
	 *
	 * @return string[]
	 */
	public function get_script_handles() {
		return array( 'jpds-blocks-checkout' );
	}

	/**
	 * Editor script handles.
	 *
	 * @return string[]
	 */
	public function get_editor_script_handles() {
		return array( 'jpds-blocks-editor' );
	}

	/**
	 * No static data: everything comes from the cart extension data.
	 *
	 * @return array
	 */
	public function get_script_data() {
		return array();
	}
}
