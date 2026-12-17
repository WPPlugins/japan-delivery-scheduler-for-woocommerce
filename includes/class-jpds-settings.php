<?php
/**
 * Settings, shipping schedule and holiday storage.
 *
 * @package JapanDeliveryScheduler
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads, sanitizes and saves the plugin's options.
 *
 * Stored settings are merged over defaults() on read, so a missing key always
 * falls back to its (translated) default.
 */
class JPDS_Settings {

	const OPTION_SETTINGS = 'jpds_settings';
	const OPTION_SCHEDULE = 'jpds_schedule';
	const OPTION_HOLIDAYS = 'jpds_holidays';
	const OPTION_IMPORTED = 'jpds_holidays_imported';
	const OPTION_VERSION  = 'jpds_version';

	const MAX_TRANSIT_DAYS    = 60;
	const MAX_SELECTABLE_DAYS = 90;
	const MAX_LABEL_LENGTH    = 50;

	const DEFAULT_DATE_FORMAT = 'md_w';

	/**
	 * Request cache of the merged settings.
	 *
	 * @var array|null
	 */
	private $settings = null;

	/**
	 * Request cache of the schedule.
	 *
	 * @var array|null
	 */
	private $schedule = null;

	/**
	 * Request cache of the holidays.
	 *
	 * @var array|null
	 */
	private $holidays = null;

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public function defaults() {
		return array(
			'enabled'                => true,
			'cutoff_time'            => '14:00',
			'transit_days'           => 4,
			'selectable_days'        => 14,
			'required'               => false,
			'unspecified_label'      => '',
			'date_format'            => self::DEFAULT_DATE_FORMAT,
			'time_enabled'           => false,
			'time_slots'             => self::default_time_slots(),
			'time_required'          => false,
			'time_unspecified_label' => '',
		);
	}

	/**
	 * Default delivery time slots: the five Yamato Transport slots.
	 *
	 * @return array<int, array{id:string,label:string}>
	 */
	public static function default_time_slots() {
		return array(
			array(
				'id'    => 'am',
				'label' => __( 'Morning', 'japan-delivery-scheduler' ),
			),
			array(
				'id'    => '14-16',
				'label' => __( '14:00–16:00', 'japan-delivery-scheduler' ),
			),
			array(
				'id'    => '16-18',
				'label' => __( '16:00–18:00', 'japan-delivery-scheduler' ),
			),
			array(
				'id'    => '18-20',
				'label' => __( '18:00–20:00', 'japan-delivery-scheduler' ),
			),
			array(
				'id'    => '19-21',
				'label' => __( '19:00–21:00', 'japan-delivery-scheduler' ),
			),
		);
	}

	/**
	 * Date formats the merchant can choose for customer-facing dates.
	 *
	 * @return array<string, array{format:string,weekday:bool}> Key => PHP date format and whether the weekday follows.
	 */
	public static function date_formats() {
		/* translators: PHP date format of a delivery date with the year. Japanese: Y年n月j日 */
		$long = _x( 'F j, Y', 'delivery date format', 'japan-delivery-scheduler' );
		/* translators: PHP date format of a delivery date without the year. Japanese: n月j日 */
		$short = _x( 'F j', 'delivery date format', 'japan-delivery-scheduler' );

		$formats = array(
			'ymd'         => array( $long, false ),
			'ymd_w'       => array( $long, true ),
			'ymd_slash'   => array( 'Y/m/d', false ),
			'ymd_slash_w' => array( 'Y/m/d', true ),
			'ymd_dash'    => array( 'Y-m-d', false ),
			'md'          => array( $short, false ),
			'md_w'        => array( $short, true ),
			'md_slash'    => array( 'm/d', false ),
			'md_slash_w'  => array( 'm/d', true ),
		);
		return array_map(
			function ( $f ) {
				return array(
					'format'  => $f[0],
					'weekday' => $f[1],
				);
			},
			$formats
		);
	}

	/**
	 * Maps a stored date format to a key of date_formats().
	 *
	 * Before 1.0.0 the format was free text and the weekday was always added, so the
	 * old default Y年n月j日 maps to the same look; anything else falls back to the default.
	 *
	 * @param mixed $value Stored value.
	 * @return string
	 */
	public static function normalize_date_format( $value ) {
		$value = is_string( $value ) ? $value : '';
		if ( array_key_exists( $value, self::date_formats() ) ) {
			return $value;
		}
		return 'Y年n月j日' === $value ? 'ymd_w' : self::DEFAULT_DATE_FORMAT;
	}

	/**
	 * All settings, stored values merged over defaults.
	 *
	 * @return array
	 */
	public function all() {
		if ( null === $this->settings ) {
			$stored         = get_option( self::OPTION_SETTINGS, array() );
			$this->settings = array_merge( $this->defaults(), is_array( $stored ) ? $stored : array() );

			$this->settings['date_format'] = self::normalize_date_format( $this->settings['date_format'] );
		}
		return $this->settings;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed Null for an unknown key.
	 */
	public function get( $key ) {
		$all = $this->all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : null;
	}

	/**
	 * Label of the "not specified" choice.
	 *
	 * @param string $type 'date' or 'time'.
	 * @return string The configured label, or the translated default.
	 */
	public function get_unspecified_label( $type ) {
		$label = (string) $this->get( 'time' === $type ? 'time_unspecified_label' : 'unspecified_label' );
		return '' !== $label ? $label : __( 'Not specified', 'japan-delivery-scheduler' );
	}

	/**
	 * Sanitizes and saves settings. Keys not present in $input keep their current value.
	 *
	 * @param array $input Raw values.
	 * @return true|WP_Error
	 */
	public function update( array $input ) {
		$settings = $this->sanitize_settings( array_merge( $this->all(), $input ) );

		if ( $settings['time_enabled'] && empty( $settings['time_slots'] ) ) {
			return new WP_Error( 'jpds_no_time_slots', __( 'Add at least one delivery time slot, or turn time slot selection off.', 'japan-delivery-scheduler' ) );
		}

		update_option( self::OPTION_SETTINGS, $settings, true );
		$this->settings = null;
		return true;
	}

	/**
	 * Shipping schedule: weekly closed weekdays, whether national holidays are closed,
	 * plus per-date overrides.
	 *
	 * @return array{weekdays:int[],holidays_closed:bool,added:string[],removed:string[]}
	 */
	public function get_schedule() {
		if ( null === $this->schedule ) {
			$stored         = get_option( self::OPTION_SCHEDULE, array() );
			$this->schedule = array_merge(
				array(
					'weekdays'        => array( 6, 7 ),
					'holidays_closed' => false,
					'added'           => array(),
					'removed'         => array(),
				),
				is_array( $stored ) ? $stored : array()
			);
		}
		return $this->schedule;
	}

	/**
	 * Sanitizes and saves the schedule.
	 *
	 * @param array $schedule Raw schedule.
	 */
	public function save_schedule( array $schedule ) {
		update_option( self::OPTION_SCHEDULE, $this->sanitize_schedule( $schedule ), true );
		$this->schedule = null;
	}

	/**
	 * Registered Japanese holidays.
	 *
	 * @return array<string, string> Y-m-d => name (name may be empty).
	 */
	public function get_holidays() {
		if ( null === $this->holidays ) {
			$stored         = get_option( self::OPTION_HOLIDAYS, array() );
			$this->holidays = is_array( $stored ) ? $stored : array();
		}
		return $this->holidays;
	}

	/**
	 * Sanitizes and saves holidays.
	 *
	 * @param array $holidays Raw Y-m-d => name map.
	 */
	public function save_holidays( array $holidays ) {
		update_option( self::OPTION_HOLIDAYS, $this->sanitize_holidays( $holidays ), true );
		$this->holidays = null;
	}

	/**
	 * Records that holiday data was imported from a CSV file now.
	 */
	public function mark_holidays_imported() {
		update_option( self::OPTION_IMPORTED, time(), false );
	}

	/**
	 * When holiday data was last imported from a CSV file.
	 *
	 * @return int|null Unix time, or null when never imported.
	 */
	public function get_holidays_imported() {
		$time = (int) get_option( self::OPTION_IMPORTED, 0 );
		return $time > 0 ? $time : null;
	}

	/**
	 * Sanitizes a full settings array.
	 *
	 * @param array $input Raw settings, already merged over current values.
	 * @return array
	 */
	public function sanitize_settings( array $input ) {
		$defaults = $this->defaults();
		$out      = array();

		foreach ( array( 'enabled', 'required', 'time_enabled', 'time_required' ) as $key ) {
			$out[ $key ] = isset( $input[ $key ] ) ? (bool) filter_var( $input[ $key ], FILTER_VALIDATE_BOOLEAN ) : $defaults[ $key ];
		}

		$cutoff             = isset( $input['cutoff_time'] ) ? trim( (string) $input['cutoff_time'] ) : '';
		$out['cutoff_time'] = preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $cutoff ) ? $cutoff : $defaults['cutoff_time'];

		$out['transit_days']    = $this->clamp_int( $input['transit_days'] ?? null, 0, self::MAX_TRANSIT_DAYS, $defaults['transit_days'] );
		$out['selectable_days'] = $this->clamp_int( $input['selectable_days'] ?? null, 1, self::MAX_SELECTABLE_DAYS, $defaults['selectable_days'] );

		$out['unspecified_label']      = $this->sanitize_label( $input['unspecified_label'] ?? '' );
		$out['time_unspecified_label'] = $this->sanitize_label( $input['time_unspecified_label'] ?? '' );

		$out['date_format'] = self::normalize_date_format( $input['date_format'] ?? '' );

		$out['time_slots'] = $this->sanitize_time_slots( isset( $input['time_slots'] ) && is_array( $input['time_slots'] ) ? $input['time_slots'] : array() );

		return $out;
	}

	/**
	 * Sanitizes time slots: drops empty labels and malformed or duplicate ids, keeps order.
	 *
	 * @param array $slots Raw slots.
	 * @return array<int, array{id:string,label:string}>
	 */
	public function sanitize_time_slots( array $slots ) {
		$out  = array();
		$seen = array();
		foreach ( $slots as $slot ) {
			if ( ! is_array( $slot ) || ! isset( $slot['id'], $slot['label'] ) ) {
				continue;
			}
			$id    = (string) $slot['id'];
			$label = $this->sanitize_label( $slot['label'] );
			if ( '' === $label || ! preg_match( '/^[a-z0-9-]{1,20}$/', $id ) || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$out[]       = array(
				'id'    => $id,
				'label' => $label,
			);
		}
		return $out;
	}

	/**
	 * Sanitizes a schedule. A date in both lists keeps only "removed", since removed wins.
	 *
	 * @param array $schedule Raw schedule.
	 * @return array{weekdays:int[],holidays_closed:bool,added:string[],removed:string[]}
	 */
	public function sanitize_schedule( array $schedule ) {
		$weekdays = array();
		foreach ( (array) ( $schedule['weekdays'] ?? array() ) as $day ) {
			$day = (int) $day;
			if ( $day >= 1 && $day <= 7 ) {
				$weekdays[ $day ] = $day;
			}
		}
		sort( $weekdays );

		$removed = $this->sanitize_date_list( (array) ( $schedule['removed'] ?? array() ) );
		$added   = array_values( array_diff( $this->sanitize_date_list( (array) ( $schedule['added'] ?? array() ) ), $removed ) );

		return array(
			'weekdays'        => array_values( $weekdays ),
			'holidays_closed' => isset( $schedule['holidays_closed'] ) && (bool) filter_var( $schedule['holidays_closed'], FILTER_VALIDATE_BOOLEAN ),
			'added'           => $added,
			'removed'         => $removed,
		);
	}

	/**
	 * Sanitizes a holiday map.
	 *
	 * @param array $holidays Raw Y-m-d => name map.
	 * @return array<string, string>
	 */
	public function sanitize_holidays( array $holidays ) {
		$out = array();
		foreach ( $holidays as $date => $name ) {
			$date = (string) $date;
			if ( self::is_valid_date( $date ) ) {
				$out[ $date ] = $this->sanitize_label( is_scalar( $name ) ? $name : '' );
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Keeps valid Y-m-d strings, unique and sorted.
	 *
	 * @param array $dates Raw dates.
	 * @return string[]
	 */
	public function sanitize_date_list( array $dates ) {
		$out = array();
		foreach ( $dates as $date ) {
			$date = is_scalar( $date ) ? (string) $date : '';
			if ( self::is_valid_date( $date ) ) {
				$out[ $date ] = $date;
			}
		}
		sort( $out );
		return array_values( $out );
	}

	/**
	 * Whether a string is a real calendar date in Y-m-d form.
	 *
	 * @param string $date Candidate.
	 * @return bool
	 */
	public static function is_valid_date( $date ) {
		if ( ! is_string( $date ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) ) {
			return false;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * Sanitizes a short label and caps its length.
	 *
	 * @param mixed $label Raw label.
	 * @return string
	 */
	private function sanitize_label( $label ) {
		$label = sanitize_text_field( is_scalar( $label ) ? (string) $label : '' );
		return mb_substr( $label, 0, self::MAX_LABEL_LENGTH );
	}

	/**
	 * Casts to int within [min, max]; returns $fallback for non-numeric input.
	 *
	 * @param mixed $value    Raw value.
	 * @param int   $min      Lower bound.
	 * @param int   $max      Upper bound.
	 * @param int   $fallback Value for non-numeric input.
	 * @return int
	 */
	private function clamp_int( $value, $min, $max, $fallback ) {
		if ( ! is_numeric( $value ) ) {
			return $fallback;
		}
		return max( $min, min( $max, (int) $value ) );
	}
}
