<?php
/**
 * Japanese holiday source.
 *
 * @package JapanDeliveryScheduler
 */

defined( 'ABSPATH' ) || exit;

/**
 * Provides the registered Japanese holidays.
 *
 * Holidays are kept apart from per-date shipping holidays so that an automatic
 * source can be added later through the jpds_jp_holidays filter.
 */
class JPDS_Holiday_Provider {

	/**
	 * Settings store.
	 *
	 * @var JPDS_Settings
	 */
	private $settings;

	/**
	 * Request cache.
	 *
	 * @var array<string, string>|null
	 */
	private $holidays = null;

	/**
	 * Constructor.
	 *
	 * @param JPDS_Settings $settings Settings store.
	 */
	public function __construct( JPDS_Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * All holidays.
	 *
	 * @return array<string, string> Y-m-d => name (name may be empty).
	 */
	public function get_holidays() {
		if ( null === $this->holidays ) {
			/**
			 * Filters the Japanese holidays used for shipping calculations.
			 *
			 * @since 1.0.0
			 *
			 * @param array<string, string> $holidays Y-m-d => holiday name.
			 */
			$holidays       = apply_filters( 'jpds_jp_holidays', $this->settings->get_holidays() );
			$this->holidays = is_array( $holidays ) ? $holidays : array();
		}
		return $this->holidays;
	}

	/**
	 * Whether a date is a registered holiday.
	 *
	 * @param string $ymd Date in Y-m-d.
	 * @return bool
	 */
	public function is_holiday( $ymd ) {
		return array_key_exists( $ymd, $this->get_holidays() );
	}

	/**
	 * Holiday name, or an empty string.
	 *
	 * @param string $ymd Date in Y-m-d.
	 * @return string
	 */
	public function get_name( $ymd ) {
		$holidays = $this->get_holidays();
		return isset( $holidays[ $ymd ] ) ? (string) $holidays[ $ymd ] : '';
	}
}
