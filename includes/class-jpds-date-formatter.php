<?php
/**
 * Date and delivery-line formatting.
 *
 * @package JapanDeliveryScheduler
 */

defined( 'ABSPATH' ) || exit;

/**
 * Formats stored Y-m-d dates for display and builds the combined "preferred delivery
 * date/time" line shown on orders and emails.
 *
 * Customers see the format chosen in the settings (1月1日（金）, 2027/01/01, ...); shop
 * screens always show the year and weekday (2027年1月1日（金）), since dates there are
 * read long after the order.
 */
class JPDS_Date_Formatter {

	/**
	 * Settings store.
	 *
	 * @var JPDS_Settings
	 */
	private $settings;

	/**
	 * Site time zone.
	 *
	 * @var DateTimeZone
	 */
	private $timezone;

	/**
	 * Constructor.
	 *
	 * @param JPDS_Settings $settings Settings store.
	 * @param DateTimeZone  $timezone Site time zone.
	 */
	public function __construct( JPDS_Settings $settings, DateTimeZone $timezone ) {
		$this->settings = $settings;
		$this->timezone = $timezone;
	}

	/**
	 * Formats a Y-m-d date with the format chosen in the settings, for customers.
	 *
	 * @param string $ymd Date in Y-m-d.
	 * @return string The input unchanged when it is not a valid date.
	 */
	public function format( $ymd ) {
		return $this->format_as( (string) $this->settings->get( 'date_format' ), $ymd );
	}

	/**
	 * Formats a Y-m-d date with the year and weekday, for shop screens, e.g. 2027年1月1日（金）.
	 *
	 * @param string $ymd Date in Y-m-d.
	 * @return string
	 */
	public function format_admin( $ymd ) {
		return $this->format_as( 'ymd_w', $ymd );
	}

	/**
	 * Formats a Y-m-d date with one of JPDS_Settings::date_formats().
	 *
	 * @param string $key Date format key; an unknown key uses the default.
	 * @param string $ymd Date in Y-m-d.
	 * @return string The input unchanged when it is not a valid date.
	 */
	public function format_as( $key, $ymd ) {
		$date = $this->to_date( $ymd );
		if ( null === $date ) {
			return (string) $ymd;
		}
		$formats = JPDS_Settings::date_formats();
		$format  = $formats[ JPDS_Settings::normalize_date_format( $key ) ];

		$text = wp_date( $format['format'], $date->getTimestamp(), $this->timezone );
		if ( ! $format['weekday'] ) {
			return $text;
		}

		global $wp_locale;
		$weekday = $wp_locale instanceof WP_Locale
			? $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( (int) $date->format( 'w' ) ) )
			: $date->format( 'D' );

		/* translators: %s: abbreviated weekday name after a date. Japanese uses full-width parentheses without a space: （%s） */
		return $text . sprintf( __( ' (%s)', 'japan-delivery-scheduler' ), $weekday );
	}

	/**
	 * PHP date format of format_admin() without the weekday, for the settings page script.
	 *
	 * @return string
	 */
	public function admin_date_format() {
		return JPDS_Settings::date_formats()['ymd_w']['format'];
	}

	/**
	 * Builds the delivery line for an order.
	 *
	 * A part is shown when the order has a value for it, or when the feature is on
	 * and the order needs shipping (then the value is "not specified").
	 *
	 * @param WC_Order $order     Order.
	 * @param bool     $for_admin Whether the line is for the shop (always with year and weekday).
	 * @return array{label:string,value:string}|null Null when there is nothing to show.
	 */
	public function format_order( $order, $for_admin = false ) {
		list( $date, $time_label, $show_date, $show_time ) = $this->order_parts( $order );
		return $this->format_parts( $date, $time_label, $show_date, $show_time, $for_admin );
	}

	/**
	 * The delivery date and time of an order as separate rows, for a label/value list
	 * such as the order confirmation page.
	 *
	 * @param WC_Order $order Order.
	 * @return array<int, array{label:string,value:string}> Empty when there is nothing to show.
	 */
	public function order_rows( $order ) {
		list( $date, $time_label, $show_date, $show_time ) = $this->order_parts( $order );
		$rows = array();
		if ( $show_date ) {
			$rows[] = array(
				'label' => __( 'Preferred delivery date', 'japan-delivery-scheduler' ),
				'value' => '' !== $date ? $this->format( $date ) : $this->settings->get_unspecified_label( 'date' ),
			);
		}
		if ( $show_time ) {
			$rows[] = array(
				'label' => __( 'Preferred delivery time', 'japan-delivery-scheduler' ),
				'value' => '' !== $time_label ? $time_label : $this->settings->get_unspecified_label( 'time' ),
			);
		}
		return $rows;
	}

	/**
	 * Stored values of an order and whether each part shows.
	 *
	 * @param WC_Order $order Order.
	 * @return array{0:string,1:string,2:bool,3:bool} Date, time label, show date, show time.
	 */
	private function order_parts( $order ) {
		$date       = (string) $order->get_meta( '_jpds_delivery_date' );
		$time_label = (string) $order->get_meta( '_jpds_delivery_time_label' );
		$shippable  = $order->needs_shipping_address() || count( $order->get_shipping_methods() ) > 0;

		return array(
			$date,
			$time_label,
			'' !== $date || ( $shippable && (bool) $this->settings->get( 'enabled' ) ),
			'' !== $time_label || ( $shippable && (bool) $this->settings->get( 'time_enabled' ) ),
		);
	}

	/**
	 * Builds the delivery line from its parts.
	 *
	 * @param string $date       Date in Y-m-d, or empty for "not specified".
	 * @param string $time_label Time slot label, or empty for "not specified".
	 * @param bool   $show_date  Whether to include the date part.
	 * @param bool   $show_time  Whether to include the time part.
	 * @param bool   $for_admin  Whether the line is for the shop (always with year and weekday).
	 * @return array{label:string,value:string}|null
	 */
	public function format_parts( $date, $time_label, $show_date, $show_time, $for_admin = false ) {
		if ( ! $show_date && ! $show_time ) {
			return null;
		}

		$date_text = '' === $date ? $this->settings->get_unspecified_label( 'date' ) : ( $for_admin ? $this->format_admin( $date ) : $this->format( $date ) );
		$time_text = '' !== $time_label ? $time_label : $this->settings->get_unspecified_label( 'time' );

		if ( $show_date && $show_time ) {
			return array(
				'label' => __( 'Preferred delivery date and time', 'japan-delivery-scheduler' ),
				'value' => $date_text . ' ' . $time_text,
			);
		}
		if ( $show_date ) {
			return array(
				'label' => __( 'Preferred delivery date', 'japan-delivery-scheduler' ),
				'value' => $date_text,
			);
		}
		return array(
			'label' => __( 'Preferred delivery time', 'japan-delivery-scheduler' ),
			'value' => $time_text,
		);
	}

	/**
	 * Parses a Y-m-d string as midnight in the site time zone.
	 *
	 * @param string $ymd Date in Y-m-d.
	 * @return DateTimeImmutable|null
	 */
	private function to_date( $ymd ) {
		if ( ! JPDS_Settings::is_valid_date( $ymd ) ) {
			return null;
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, $this->timezone );
		return $date ? $date : null;
	}
}
