<?php
/**
 * Checkout block integration: wiring, block placement and Store API.
 *
 * @package JapanDeliveryScheduler
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema;

/**
 * Puts the delivery fields into the Checkout block.
 *
 * - Registers the inner block japan-delivery-scheduler/delivery-date and its scripts.
 * - Places it before the order notes when the merchant has not placed it (DESIGN 7.3).
 * - Exposes the options through cart extension data, which the Store API recalculates
 *   on every cart response (address, shipping method, extensionCartUpdate).
 * - Validates and saves the submitted values when the order is placed.
 */
class JPDS_Blocks_Checkout {

	const STORE_NAMESPACE = 'japan-delivery-scheduler';
	const BLOCK_NAME      = 'japan-delivery-scheduler/delivery-date';

	/**
	 * Shared checkout logic.
	 *
	 * @var JPDS_Checkout_Field
	 */
	private $field;

	/**
	 * Constructor.
	 *
	 * @param JPDS_Checkout_Field $field Shared checkout logic.
	 */
	public function __construct( JPDS_Checkout_Field $field ) {
		$this->field = $field;

		add_action( 'init', array( $this, 'register_block' ) );
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			$this->register_store_api();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( $this, 'register_store_api' ) );
		}
		add_action( 'woocommerce_blocks_checkout_block_registration', array( $this, 'register_integration' ) );
		add_filter( 'render_block_data', array( $this, 'place_block' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'process_order' ), 10, 2 );
	}

	/**
	 * Registers the scripts and the inner block type (so it appears in the editor
	 * inserter and WooCommerce adds its data attributes on render).
	 */
	public function register_block() {
		wp_register_script(
			'jpds-blocks-checkout',
			JPDS_URL . 'assets/blocks/checkout.js',
			array( 'wc-blocks-checkout', 'wc-blocks-data-store', 'wp-element', 'wp-data', 'wp-i18n' ),
			JPDS_VERSION,
			true
		);
		wp_register_script(
			'jpds-blocks-editor',
			JPDS_URL . 'assets/blocks/editor.js',
			array( 'wp-blocks', 'wp-element', 'wp-i18n', 'wp-block-editor' ),
			JPDS_VERSION,
			true
		);
		wp_register_style( 'jpds-blocks-checkout', JPDS_URL . 'assets/blocks/checkout.css', array(), JPDS_VERSION );
		wp_set_script_translations( 'jpds-blocks-checkout', 'japan-delivery-scheduler', JPDS_PATH . 'languages' );
		wp_set_script_translations( 'jpds-blocks-editor', 'japan-delivery-scheduler', JPDS_PATH . 'languages' );

		register_block_type(
			JPDS_PATH . 'blocks/delivery-date',
			array(
				'editor_script_handles' => array( 'jpds-blocks-editor' ),
			)
		);
	}

	/**
	 * Hands the frontend script to the Checkout block.
	 *
	 * @param \Automattic\WooCommerce\Blocks\Integrations\IntegrationRegistry $registry Integration registry.
	 */
	public function register_integration( $registry ) {
		$registry->register( new JPDS_Blocks_Integration() );
	}

	/**
	 * Inserts the block before the order notes (fallback: terms, then actions) unless
	 * the merchant already placed it in the editor.
	 *
	 * @param array $parsed_block Parsed block being rendered.
	 * @return array
	 */
	public function place_block( $parsed_block ) {
		if ( 'woocommerce/checkout-fields-block' !== ( $parsed_block['blockName'] ?? '' ) || empty( $parsed_block['innerBlocks'] ) ) {
			return $parsed_block;
		}
		$names = array_column( $parsed_block['innerBlocks'], 'blockName' );
		if ( in_array( self::BLOCK_NAME, $names, true ) ) {
			return $parsed_block;
		}

		$anchor = false;
		foreach ( array( 'woocommerce/checkout-order-note-block', 'woocommerce/checkout-terms-block', 'woocommerce/checkout-actions-block' ) as $candidate ) {
			$anchor = array_search( $candidate, $names, true );
			if ( false !== $anchor ) {
				break;
			}
		}
		if ( false === $anchor ) {
			return $parsed_block;
		}

		$html = '<div data-block-name="' . esc_attr( self::BLOCK_NAME ) . '" class="wp-block-japan-delivery-scheduler-delivery-date"></div>';
		array_splice(
			$parsed_block['innerBlocks'],
			$anchor,
			0,
			array(
				array(
					'blockName'    => self::BLOCK_NAME,
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => $html,
					'innerContent' => array( $html ),
				),
			)
		);

		// Each null in innerContent stands for the next inner block: add one before the anchor's.
		$seen = -1;
		foreach ( $parsed_block['innerContent'] as $i => $chunk ) {
			if ( null === $chunk && ++$seen === $anchor ) {
				array_splice( $parsed_block['innerContent'], $i, 0, array( null, "\n\n" ) );
				break;
			}
		}
		return $parsed_block;
	}

	/**
	 * Registers the cart/checkout extension data and the refresh callback.
	 */
	public function register_store_api() {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}

		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => CartSchema::IDENTIFIER,
				'namespace'       => self::STORE_NAMESPACE,
				'data_callback'   => array( $this, 'cart_data' ),
				'schema_callback' => array( $this, 'cart_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);

		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => CheckoutSchema::IDENTIFIER,
				'namespace'       => self::STORE_NAMESPACE,
				'schema_callback' => array( $this, 'checkout_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);

		// Target of extensionCartUpdate(): nothing to change, the call just makes the
		// Store API return a freshly calculated cart.
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => self::STORE_NAMESPACE,
				'callback'  => '__return_null',
			)
		);
	}

	/**
	 * Delivery field data added to every cart response.
	 *
	 * @return array
	 */
	public function cart_data() {
		$now    = $this->field->now();
		$labels = $this->field->labels();

		$date_options = array();
		$show_date    = $this->field->show_date( $now );
		if ( $show_date ) {
			foreach ( $this->field->date_options( $now ) as $value => $label ) {
				$date_options[] = array(
					'value' => (string) $value,
					'label' => $label,
				);
			}
		}

		$time_options = array();
		$show_time    = $this->field->show_time();
		if ( $show_time ) {
			foreach ( $this->field->time_options() as $value => $label ) {
				$time_options[] = array(
					'value' => (string) $value,
					'label' => $label,
				);
			}
		}

		return array(
			'date' => array(
				'show'          => $show_date,
				'options'       => $date_options,
				'expiresIn'     => $show_date ? (int) $this->field->expires_in( $now ) : 0,
				'required'      => (bool) $labels['dateRequired'],
				'unspecified'   => (string) $labels['dateUnspecified'],
				'changedNotice' => $show_date ? $this->field->changed_notice( $now ) : '',
			),
			'time' => array(
				'show'        => $show_time,
				'options'     => $time_options,
				'required'    => (bool) $labels['timeRequired'],
				'unspecified' => (string) $labels['timeUnspecified'],
			),
		);
	}

	/**
	 * Schema of the cart extension data.
	 *
	 * @return array
	 */
	public function cart_schema() {
		$option_list = array(
			'type'  => 'array',
			'items' => array(
				'type'       => 'object',
				'properties' => array(
					'value' => array( 'type' => 'string' ),
					'label' => array( 'type' => 'string' ),
				),
			),
		);
		return array(
			'date' => array(
				'description' => __( 'Preferred delivery date field.', 'japan-delivery-scheduler' ),
				'type'        => 'object',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
				'properties'  => array(
					'show'          => array( 'type' => 'boolean' ),
					'options'       => $option_list,
					'expiresIn'     => array( 'type' => 'integer' ),
					'required'      => array( 'type' => 'boolean' ),
					'unspecified'   => array( 'type' => 'string' ),
					'changedNotice' => array( 'type' => 'string' ),
				),
			),
			'time' => array(
				'description' => __( 'Preferred delivery time field.', 'japan-delivery-scheduler' ),
				'type'        => 'object',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
				'properties'  => array(
					'show'        => array( 'type' => 'boolean' ),
					'options'     => $option_list,
					'required'    => array( 'type' => 'boolean' ),
					'unspecified' => array( 'type' => 'string' ),
				),
			),
		);
	}

	/**
	 * Schema of the values posted with the order.
	 *
	 * @return array
	 */
	public function checkout_schema() {
		return array(
			'delivery_date' => array(
				'description' => __( 'Preferred delivery date (Y-m-d), empty for not specified.', 'japan-delivery-scheduler' ),
				'type'        => array( 'string', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'optional'    => true,
			),
			'delivery_time' => array(
				'description' => __( 'Preferred delivery time slot id, empty for not specified.', 'japan-delivery-scheduler' ),
				'type'        => array( 'string', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'optional'    => true,
			),
		);
	}

	/**
	 * Validates and saves the delivery values when the order is placed.
	 *
	 * Only POST (place order) is handled: this hook also runs on PUT requests that
	 * update a draft order, where throwing would break the checkout.
	 *
	 * @param WC_Order        $order   Order being placed.
	 * @param WP_REST_Request $request Store API request.
	 * @throws RouteException When a value is not valid.
	 */
	public function process_order( $order, $request ) {
		if ( 'POST' !== $request->get_method() ) {
			return;
		}
		$extensions = (array) $request->get_param( 'extensions' );
		$data       = isset( $extensions[ self::STORE_NAMESPACE ] ) ? (array) $extensions[ self::STORE_NAMESPACE ] : array();
		$date       = isset( $data['delivery_date'] ) ? sanitize_text_field( (string) $data['delivery_date'] ) : '';
		$time       = isset( $data['delivery_time'] ) ? sanitize_text_field( (string) $data['delivery_time'] ) : '';
		$now        = $this->field->now();

		$errors = $this->field->validate( $date, $time, $now );
		if ( ! empty( $errors ) ) {
			$messages = array_map(
				function ( $error ) {
					return $error->get_error_message();
				},
				$errors
			);
			throw new RouteException( esc_html( $errors[0]->get_error_code() ), esc_html( implode( ' ', $messages ) ), 400 );
		}

		$this->field->save_to_order( $order, $date, $time, $now );
	}
}
