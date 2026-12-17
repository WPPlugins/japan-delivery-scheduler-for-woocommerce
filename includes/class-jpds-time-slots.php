<?php
/**
 * Delivery time slots.
 *
 * @package JapanDeliveryScheduler
 */

defined( 'ABSPATH' ) || exit;

/**
 * Exposes the configured delivery time slots and validates a chosen slot.
 */
class JPDS_Time_Slots {

	/**
	 * Settings store.
	 *
	 * @var JPDS_Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param JPDS_Settings $settings Settings store.
	 */
	public function __construct( JPDS_Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Whether time slot selection is turned on.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return (bool) $this->settings->get( 'time_enabled' );
	}

	/**
	 * Slots in display order.
	 *
	 * @return array<int, array{id:string,label:string}>
	 */
	public function get_slots() {
		/**
		 * Filters the delivery time slots offered at checkout.
		 *
		 * @since 1.0.0
		 *
		 * @param array $slots List of [ 'id' => string, 'label' => string ].
		 */
		$slots = apply_filters( 'jpds_time_slots', (array) $this->settings->get( 'time_slots' ) );
		return is_array( $slots ) ? array_values( $slots ) : array();
	}

	/**
	 * Label of a slot.
	 *
	 * @param string $id Slot id.
	 * @return string|null Null when the slot does not exist.
	 */
	public function get_label( $id ) {
		foreach ( $this->get_slots() as $slot ) {
			if ( isset( $slot['id'], $slot['label'] ) && (string) $slot['id'] === (string) $id ) {
				return (string) $slot['label'];
			}
		}
		return null;
	}

	/**
	 * Validates a submitted slot id.
	 *
	 * @param string $id Submitted id; empty means "not specified".
	 * @return WP_Error|null Null when valid.
	 */
	public function validate( $id ) {
		$id = trim( (string) $id );
		if ( '' === $id ) {
			if ( $this->settings->get( 'time_required' ) ) {
				return new WP_Error( 'jpds_required_delivery_time', __( 'Please choose a preferred delivery time.', 'japan-delivery-scheduler' ) );
			}
			return null;
		}
		if ( null === $this->get_label( $id ) ) {
			return new WP_Error( 'jpds_invalid_delivery_time', __( 'Please choose your preferred delivery time again.', 'japan-delivery-scheduler' ) );
		}
		return null;
	}
}
