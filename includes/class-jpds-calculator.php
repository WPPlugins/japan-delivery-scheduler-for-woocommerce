<?php
/**
 * Delivery date calculation.
 *
 * @package JapanDeliveryScheduler
 */

defined( 'ABSPATH' ) || exit;

/**
 * Computes the ship date, the selectable delivery dates and validates a chosen date.
 *
 * Every method takes "now" as an argument so that results are reproducible; callers
 * get the real time from now().
 */
class JPDS_Calculator {

	/**
	 * Safety limit when searching for the next shipping day.
	 */
	const MAX_SEARCH_DAYS = 366;

	/**
	 * Settings store.
	 *
	 * @var JPDS_Settings
	 */
	private $settings;

	/**
	 * Shipping holiday rules.
	 *
	 * @var JPDS_Schedule
	 */
	private $schedule;

	/**
	 * Date formatter for messages.
	 *
	 * @var JPDS_Date_Formatter
	 */
	private $formatter;

	/**
	 * Site time zone.
	 *
	 * @var DateTimeZone
	 */
	private $timezone;

	/**
	 * Constructor.
	 *
	 * @param JPDS_Settings       $settings  Settings store.
	 * @param JPDS_Schedule       $schedule  Shipping holiday rules.
	 * @param JPDS_Date_Formatter $formatter Date formatter.
	 * @param DateTimeZone        $timezone  Site time zone.
	 */
	public function __construct( JPDS_Settings $settings, JPDS_Schedule $schedule, JPDS_Date_Formatter $formatter, DateTimeZone $timezone ) {
		$this->settings  = $settings;
		$this->schedule  = $schedule;
		$this->formatter = $formatter;
		$this->timezone  = $timezone;
	}

	/**
	 * Current time in the site time zone.
	 *
	 * @return DateTimeImmutable
	 */
	public function now() {
		$now = new DateTimeImmutable( 'now', $this->timezone );

		/**
		 * Filters "now" for delivery calculations. Intended for automated tests.
		 *
		 * @since 1.0.0
		 *
		 * @param DateTimeImmutable $now Current time in the site time zone.
		 */
		$filtered = apply_filters( 'jpds_now', $now );
		return $filtered instanceof DateTimeImmutable ? $filtered->setTimezone( $this->timezone ) : $now;
	}

	/**
	 * Whether the order cut-off time has passed on $now's day.
	 *
	 * @param DateTimeImmutable $now Current time.
	 * @return bool
	 */
	public function is_after_cutoff( DateTimeImmutable $now ) {
		return $this->local( $now )->format( 'H:i' ) >= $this->settings->get( 'cutoff_time' );
	}

	/**
	 * First day shipments can go out: today before the cut-off, otherwise tomorrow,
	 * moved past shipping holidays.
	 *
	 * @param DateTimeImmutable $now Current time.
	 * @return DateTimeImmutable|null Midnight of the ship date; null if none within MAX_SEARCH_DAYS.
	 */
	public function get_ship_date( DateTimeImmutable $now ) {
		$day = $this->local( $now )->setTime( 0, 0 );
		if ( $this->is_after_cutoff( $now ) ) {
			$day = $day->modify( '+1 day' );
		}
		for ( $i = 0; $i < self::MAX_SEARCH_DAYS; $i++ ) {
			if ( ! $this->schedule->is_shipping_holiday( $day ) ) {
				return $day;
			}
			$day = $day->modify( '+1 day' );
		}
		return null;
	}

	/**
	 * Earliest delivery date: ship date plus transit days, counted as calendar days.
	 *
	 * @param DateTimeImmutable $now Current time.
	 * @return DateTimeImmutable|null
	 */
	public function get_earliest_delivery( DateTimeImmutable $now ) {
		$ship = $this->get_ship_date( $now );
		if ( null === $ship ) {
			return null;
		}

		/**
		 * Filters the number of transit days added to the ship date.
		 *
		 * @since 1.0.0
		 *
		 * @param int   $days    Transit days from the settings.
		 * @param array $context Calculation context: 'now' and 'ship_date' (DateTimeImmutable).
		 */
		$days = (int) apply_filters(
			'jpds_transit_days',
			(int) $this->settings->get( 'transit_days' ),
			array(
				'now'       => $now,
				'ship_date' => $ship,
			)
		);
		return $ship->modify( '+' . max( 0, $days ) . ' days' );
	}

	/**
	 * Selectable delivery dates, starting at the earliest delivery date.
	 *
	 * @param DateTimeImmutable $now Current time.
	 * @return string[] Dates in Y-m-d; empty when no ship date can be found.
	 */
	public function get_options( DateTimeImmutable $now ) {
		$options  = array();
		$earliest = $this->get_earliest_delivery( $now );
		if ( null !== $earliest ) {
			$count = (int) $this->settings->get( 'selectable_days' );
			for ( $i = 0; $i < $count; $i++ ) {
				$options[] = $earliest->modify( '+' . $i . ' days' )->format( 'Y-m-d' );
			}
		}

		/**
		 * Filters the delivery dates offered at checkout.
		 *
		 * @since 1.0.0
		 *
		 * @param string[]          $options Dates in Y-m-d.
		 * @param DateTimeImmutable $now     Current time.
		 */
		$options = apply_filters( 'jpds_delivery_options', $options, $now );
		return is_array( $options ) ? array_values( $options ) : array();
	}

	/**
	 * Seconds until the options change: until today's cut-off if it has not passed,
	 * otherwise until next midnight.
	 *
	 * @param DateTimeImmutable $now Current time.
	 * @return int
	 */
	public function get_expires_in( DateTimeImmutable $now ) {
		$local = $this->local( $now );
		if ( $this->is_after_cutoff( $now ) ) {
			$next = $local->setTime( 0, 0 )->modify( '+1 day' );
		} else {
			list( $hour, $minute ) = array_map( 'intval', explode( ':', (string) $this->settings->get( 'cutoff_time' ) ) );
			$next                  = $local->setTime( $hour, $minute );
		}
		return max( 1, $next->getTimestamp() - $local->getTimestamp() );
	}

	/**
	 * Validates a submitted delivery date.
	 *
	 * @param string            $value Submitted value; empty means "not specified".
	 * @param DateTimeImmutable $now   Current time.
	 * @return WP_Error|null Null when valid.
	 */
	public function validate( $value, DateTimeImmutable $now ) {
		$value = trim( (string) $value );

		if ( '' === $value ) {
			if ( $this->settings->get( 'required' ) ) {
				return new WP_Error( 'jpds_required_delivery_date', __( 'Please choose a preferred delivery date.', 'japan-delivery-scheduler' ) );
			}
			return null;
		}

		$options = $this->get_options( $now );
		if ( in_array( $value, $options, true ) ) {
			return null;
		}

		if ( empty( $options ) ) {
			return new WP_Error( 'jpds_invalid_delivery_date', __( 'A preferred delivery date cannot be chosen at the moment.', 'japan-delivery-scheduler' ) );
		}

		$first = $this->formatter->format( reset( $options ) );
		$last  = $this->formatter->format( end( $options ) );

		if ( $this->is_after_cutoff( $now ) && in_array( $value, $this->get_options( $this->local( $now )->setTime( 0, 0 ) ), true ) ) {
			return new WP_Error(
				'jpds_invalid_delivery_date',
				sprintf(
					/* translators: 1: cut-off time such as 14:00, 2: first selectable date, 3: last selectable date. */
					__( 'The order cut-off time (%1$s) has passed. Please choose a preferred delivery date between %2$s and %3$s.', 'japan-delivery-scheduler' ),
					$this->settings->get( 'cutoff_time' ),
					$first,
					$last
				)
			);
		}

		return new WP_Error(
			'jpds_invalid_delivery_date',
			sprintf(
				/* translators: 1: first selectable date, 2: last selectable date. */
				__( 'Please choose a preferred delivery date between %1$s and %2$s.', 'japan-delivery-scheduler' ),
				$first,
				$last
			)
		);
	}

	/**
	 * Converts a time to the site time zone.
	 *
	 * @param DateTimeImmutable $time Any time.
	 * @return DateTimeImmutable
	 */
	private function local( DateTimeImmutable $time ) {
		return $time->setTimezone( $this->timezone );
	}
}
