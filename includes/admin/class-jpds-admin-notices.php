<?php
/**
 * Warnings shown on the settings page.
 *
 * @package JapanDeliveryScheduler
 */

defined( 'ABSPATH' ) || exit;

/**
 * Collects configuration warnings: site time zone and overlap with Japanized for WooCommerce.
 */
class JPDS_Admin_Notices {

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
	 * Warning messages for the current configuration.
	 *
	 * @return string[] Plain-text messages.
	 */
	public function get_warnings() {
		$warnings = array();

		// The plugin works in any time zone; only a store based in Japan is expected to use Japan time.
		if ( $this->is_store_in_japan() && ! $this->is_japan_time() ) {
			$warnings[] = sprintf(
				/* translators: %s: the site's current time zone, e.g. UTC+0. */
				__( 'Your store address is in Japan, but the site time zone is %s, not Asia/Tokyo. The order cut-off time and delivery dates are calculated in the site time zone. Change it to Tokyo under Settings → General.', 'japan-delivery-scheduler' ),
				wp_timezone_string()
			);
		}

		// Read-only detection of Japanized for WooCommerce; nothing is written there.
		if ( class_exists( 'JP4WC' ) ) {
			if ( $this->settings->get( 'enabled' ) && get_option( 'wc4jp-delivery-date' ) ) {
				$warnings[] = __( 'Japanized for WooCommerce also has delivery date selection turned on, so checkout shows two delivery date fields. Turn off its delivery date setting.', 'japan-delivery-scheduler' );
			}
			if ( $this->settings->get( 'time_enabled' ) && get_option( 'wc4jp-delivery-time-zone' ) ) {
				$warnings[] = __( 'Japanized for WooCommerce also has delivery time selection turned on, so checkout shows two delivery time fields. Turn off its delivery time setting.', 'japan-delivery-scheduler' );
			}
		}

		return $warnings;
	}

	/**
	 * Whether the WooCommerce store address is in Japan.
	 *
	 * @return bool
	 */
	private function is_store_in_japan() {
		$country = function_exists( 'WC' ) && WC()->countries
			? WC()->countries->get_base_country()
			: strtok( (string) get_option( 'woocommerce_default_country', '' ), ':' );
		return 'JP' === $country;
	}

	/**
	 * Whether the site time zone is Japan time (Asia/Tokyo or a fixed +09:00 offset).
	 *
	 * @return bool
	 */
	private function is_japan_time() {
		$name = wp_timezone_string();
		return in_array( $name, array( 'Asia/Tokyo', 'Japan', '+09:00' ), true );
	}
}
