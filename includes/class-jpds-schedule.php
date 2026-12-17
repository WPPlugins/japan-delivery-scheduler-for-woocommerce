<?php
/**
 * Shipping holiday rules.
 *
 * @package JapanDeliveryScheduler
 */

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether a given date is a shipping holiday.
 *
 * Rules, first match wins (REQUIREMENTS 2.1):
 * removed → ships; added → closed; closed weekday → closed; holiday → closed; otherwise ships.
 */
class JPDS_Schedule {

	const REASON_REMOVED = 'removed';
	const REASON_ADDED   = 'added';
	const REASON_WEEKDAY = 'weekday';
	const REASON_HOLIDAY = 'holiday';
	const REASON_NONE    = 'none';

	/**
	 * Settings store.
	 *
	 * @var JPDS_Settings
	 */
	private $settings;

	/**
	 * Holiday source.
	 *
	 * @var JPDS_Holiday_Provider
	 */
	private $holidays;

	/**
	 * Lookup sets built from the schedule: weekdays, added, removed.
	 *
	 * @var array|null
	 */
	private $sets = null;

	/**
	 * Constructor.
	 *
	 * @param JPDS_Settings         $settings Settings store.
	 * @param JPDS_Holiday_Provider $holidays Holiday source.
	 */
	public function __construct( JPDS_Settings $settings, JPDS_Holiday_Provider $holidays ) {
		$this->settings = $settings;
		$this->holidays = $holidays;
	}

	/**
	 * Why a date is (or is not) a shipping holiday.
	 *
	 * @param DateTimeInterface $date Date to check.
	 * @return string One of the REASON_* constants.
	 */
	public function get_reason( DateTimeInterface $date ) {
		$sets = $this->get_sets();
		$ymd  = $date->format( 'Y-m-d' );

		if ( isset( $sets['removed'][ $ymd ] ) ) {
			return self::REASON_REMOVED;
		}
		if ( isset( $sets['added'][ $ymd ] ) ) {
			return self::REASON_ADDED;
		}
		if ( isset( $sets['weekdays'][ (int) $date->format( 'N' ) ] ) ) {
			return self::REASON_WEEKDAY;
		}
		// National holidays are shipping holidays only while the "National holidays" switch is on.
		if ( $sets['holidays_closed'] && $this->holidays->is_holiday( $ymd ) ) {
			return self::REASON_HOLIDAY;
		}
		return self::REASON_NONE;
	}

	/**
	 * Whether no shipments go out on a date.
	 *
	 * @param DateTimeInterface $date Date to check.
	 * @return bool
	 */
	public function is_shipping_holiday( DateTimeInterface $date ) {
		$reason = $this->get_reason( $date );
		$closed = in_array( $reason, array( self::REASON_ADDED, self::REASON_WEEKDAY, self::REASON_HOLIDAY ), true );

		/**
		 * Filters whether a date is a shipping holiday.
		 *
		 * @since 1.0.0
		 *
		 * @param bool   $closed Whether the date is a shipping holiday.
		 * @param string $ymd    Date in Y-m-d.
		 * @param string $reason Why: removed, added, weekday, holiday or none.
		 */
		return (bool) apply_filters( 'jpds_is_shipping_holiday', $closed, $date->format( 'Y-m-d' ), $reason );
	}

	/**
	 * Builds the lookup sets once per request.
	 *
	 * @return array{weekdays:array<int,bool>,holidays_closed:bool,added:array<string,bool>,removed:array<string,bool>}
	 */
	private function get_sets() {
		if ( null === $this->sets ) {
			$schedule   = $this->settings->get_schedule();
			$this->sets = array(
				'weekdays'        => array_fill_keys( array_map( 'intval', (array) $schedule['weekdays'] ), true ),
				'holidays_closed' => ! empty( $schedule['holidays_closed'] ),
				'added'           => array_fill_keys( (array) $schedule['added'], true ),
				'removed'         => array_fill_keys( (array) $schedule['removed'], true ),
			);
		}
		return $this->sets;
	}
}
