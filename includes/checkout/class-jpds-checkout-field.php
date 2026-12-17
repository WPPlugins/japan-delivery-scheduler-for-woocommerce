<?php
/**
 * Checkout logic shared by the classic and block checkouts.
 *
 * @package JapanDeliveryScheduler
 */

defined( 'ABSPATH' ) || exit;

/**
 * Decides when the delivery fields show, builds their options, validates submitted
 * values and stores them on the order.
 */
class JPDS_Checkout_Field {

	const META_DATE       = '_jpds_delivery_date';
	const META_TIME       = '_jpds_delivery_time';
	const META_TIME_LABEL = '_jpds_delivery_time_label';

	/**
	 * Settings store.
	 *
	 * @var JPDS_Settings
	 */
	private $settings;

	/**
	 * Delivery date calculator.
	 *
	 * @var JPDS_Calculator
	 */
	private $calculator;

	/**
	 * Date formatter.
	 *
	 * @var JPDS_Date_Formatter
	 */
	private $formatter;

	/**
	 * Time slot service.
	 *
	 * @var JPDS_Time_Slots
	 */
	private $time_slots;

	/**
	 * Whether the "no ship date" warning was logged in this request.
	 *
	 * @var bool
	 */
	private $logged_no_options = false;

	/**
	 * Constructor.
	 *
	 * @param JPDS_Settings       $settings   Settings store.
	 * @param JPDS_Calculator     $calculator Delivery date calculator.
	 * @param JPDS_Date_Formatter $formatter  Date formatter.
	 * @param JPDS_Time_Slots     $time_slots Time slot service.
	 */
	public function __construct( JPDS_Settings $settings, JPDS_Calculator $calculator, JPDS_Date_Formatter $formatter, JPDS_Time_Slots $time_slots ) {
		$this->settings   = $settings;
		$this->calculator = $calculator;
		$this->formatter  = $formatter;
		$this->time_slots = $time_slots;
	}

	/**
	 * Whether the cart is delivered at all: it needs shipping and not every chosen
	 * shipping method is local pickup.
	 *
	 * @return bool
	 */
	public function needs_delivery() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->cart->needs_shipping() ) {
			return false;
		}
		$chosen = WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods', array() ) : array();
		if ( empty( $chosen ) ) {
			return true;
		}
		$pickup = $this->pickup_method_ids();
		foreach ( $chosen as $rate_id ) {
			if ( ! in_array( strtok( (string) $rate_id, ':' ), $pickup, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the delivery date field shows.
	 *
	 * @param DateTimeImmutable $now Current time.
	 * @return bool
	 */
	public function show_date( DateTimeImmutable $now ) {
		$show = $this->settings->get( 'enabled' ) && $this->needs_delivery() && ! empty( $this->date_values( $now ) );

		/**
		 * Filters whether a delivery field shows at checkout.
		 *
		 * @since 1.0.0
		 *
		 * @param bool   $show  Whether the field shows.
		 * @param string $field 'date' or 'time'.
		 */
		return (bool) apply_filters( 'jpds_should_show_field', $show, 'date' );
	}

	/**
	 * Whether the delivery time field shows.
	 *
	 * @return bool
	 */
	public function show_time() {
		$show = $this->time_slots->is_enabled() && $this->needs_delivery() && ! empty( $this->time_slots->get_slots() );

		/**
		 * This filter is documented in includes/checkout/class-jpds-checkout-field.php
		 *
		 * @since 1.0.0
		 */
		return (bool) apply_filters( 'jpds_should_show_field', $show, 'time' );
	}

	/**
	 * Selectable dates as value => label in the chosen date format.
	 *
	 * @param DateTimeImmutable $now Current time.
	 * @return array<string, string>
	 */
	public function date_options( DateTimeImmutable $now ) {
		$options = array();
		foreach ( $this->date_values( $now ) as $ymd ) {
			$options[ $ymd ] = $this->formatter->format( $ymd );
		}
		return $options;
	}

	/**
	 * Time slots as id => label.
	 *
	 * @return array<string, string>
	 */
	public function time_options() {
		$options = array();
		foreach ( $this->time_slots->get_slots() as $slot ) {
			$options[ (string) $slot['id'] ] = (string) $slot['label'];
		}
		return $options;
	}

	/**
	 * Labels used by both checkouts.
	 *
	 * @return array<string, string|bool>
	 */
	public function labels() {
		return array(
			'dateLabel'       => __( 'Preferred delivery date', 'japan-delivery-scheduler' ),
			'timeLabel'       => __( 'Preferred delivery time', 'japan-delivery-scheduler' ),
			'dateUnspecified' => $this->settings->get_unspecified_label( 'date' ),
			'timeUnspecified' => $this->settings->get_unspecified_label( 'time' ),
			'dateRequired'    => (bool) $this->settings->get( 'required' ),
			'timeRequired'    => (bool) $this->settings->get( 'time_required' ),
			'choose'          => __( 'Please choose', 'japan-delivery-scheduler' ),
		);
	}

	/**
	 * Message shown when a previously chosen date is no longer offered.
	 *
	 * @param DateTimeImmutable $now Current time.
	 * @return string
	 */
	public function changed_notice( DateTimeImmutable $now ) {
		$values = $this->date_values( $now );
		if ( empty( $values ) ) {
			return '';
		}
		return sprintf(
			/* translators: 1: first selectable date, 2: last selectable date. */
			__( 'The available delivery dates have changed. Please choose a date between %1$s and %2$s again.', 'japan-delivery-scheduler' ),
			$this->formatter->format( reset( $values ) ),
			$this->formatter->format( end( $values ) )
		);
	}

	/**
	 * Validates submitted values for the fields that are shown.
	 *
	 * @param string            $date    Submitted date (empty = not specified).
	 * @param string            $time_id Submitted time slot id (empty = not specified).
	 * @param DateTimeImmutable $now     Current time.
	 * @return WP_Error[] Empty when valid.
	 */
	public function validate( $date, $time_id, DateTimeImmutable $now ) {
		$errors = array();
		if ( $this->show_date( $now ) ) {
			$error = $this->calculator->validate( (string) $date, $now );
			if ( $error ) {
				$errors[] = $error;
			}
		}
		if ( $this->show_time() ) {
			$error = $this->time_slots->validate( (string) $time_id );
			if ( $error ) {
				$errors[] = $error;
			}
		}
		return $errors;
	}

	/**
	 * Stores validated values on the order. Empty values are not stored.
	 *
	 * @param WC_Order          $order   Order being created.
	 * @param string            $date    Submitted date.
	 * @param string            $time_id Submitted time slot id.
	 * @param DateTimeImmutable $now     Current time.
	 */
	public function save_to_order( $order, $date, $time_id, DateTimeImmutable $now ) {
		$date    = trim( (string) $date );
		$time_id = trim( (string) $time_id );

		if ( '' !== $date && $this->show_date( $now ) && null === $this->calculator->validate( $date, $now ) ) {
			$order->update_meta_data( self::META_DATE, $date );
		}
		if ( '' !== $time_id && $this->show_time() ) {
			$label = $this->time_slots->get_label( $time_id );
			if ( null !== $label ) {
				$order->update_meta_data( self::META_TIME, $time_id );
				$order->update_meta_data( self::META_TIME_LABEL, $label );
			}
		}
	}

	/**
	 * Seconds until the date options change.
	 *
	 * @param DateTimeImmutable $now Current time.
	 * @return int
	 */
	public function expires_in( DateTimeImmutable $now ) {
		return $this->calculator->get_expires_in( $now );
	}

	/**
	 * Current time used for checkout.
	 *
	 * @return DateTimeImmutable
	 */
	public function now() {
		return $this->calculator->now();
	}

	/**
	 * Selectable dates in Y-m-d; logs once when the schedule leaves no ship date.
	 *
	 * @param DateTimeImmutable $now Current time.
	 * @return string[]
	 */
	private function date_values( DateTimeImmutable $now ) {
		$values = $this->calculator->get_options( $now );
		if ( empty( $values ) && ! $this->logged_no_options && $this->settings->get( 'enabled' ) && function_exists( 'wc_get_logger' ) ) {
			$this->logged_no_options = true;
			wc_get_logger()->warning(
				'No shipping day found within a year: every day is a shipping holiday. The delivery date field is hidden.',
				array( 'source' => 'japan-delivery-scheduler' )
			);
		}
		return $values;
	}

	/**
	 * Shipping method ids that mean local pickup.
	 *
	 * @return string[]
	 */
	private function pickup_method_ids() {
		$ids = array( 'local_pickup', 'pickup_location' );
		if ( class_exists( \Automattic\WooCommerce\StoreApi\Utilities\LocalPickupUtils::class ) ) {
			$ids = array_merge( $ids, \Automattic\WooCommerce\StoreApi\Utilities\LocalPickupUtils::get_local_pickup_method_ids() );
		}
		return array_unique( $ids );
	}
}
