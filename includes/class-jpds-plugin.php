<?php
/**
 * Plugin bootstrap.
 *
 * @package JapanDeliveryScheduler
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin's components together once WooCommerce is available.
 */
final class JPDS_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var JPDS_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Settings store.
	 *
	 * @var JPDS_Settings
	 */
	private $settings;

	/**
	 * Lazily created core services.
	 *
	 * @var array<string, object>
	 */
	private $services = array();

	/**
	 * Returns the plugin instance, creating it on first call.
	 *
	 * @return JPDS_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Sets up hooks.
	 */
	private function __construct() {
		$this->settings = new JPDS_Settings();

		add_filter( 'lang_dir_for_domain', array( $this, 'bundled_lang_dir' ), 10, 3 );

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'woocommerce_missing_notice' ) );
			return;
		}

		$this->maybe_upgrade();

		if ( is_admin() ) {
			new JPDS_Admin_Page( $this->settings, new JPDS_Admin_Notices( $this->settings ) );
			new JPDS_Order_Admin( $this->settings, $this->formatter(), $this->time_slots() );
		}
		new JPDS_Classic_Checkout( $this->checkout_field() );
		new JPDS_Blocks_Checkout( $this->checkout_field() );
		new JPDS_Order_Display( $this->formatter() );
	}

	/**
	 * Returns the checkout logic shared by both checkouts.
	 *
	 * @return JPDS_Checkout_Field
	 */
	public function checkout_field() {
		if ( ! isset( $this->services['checkout_field'] ) ) {
			$this->services['checkout_field'] = new JPDS_Checkout_Field( $this->settings, $this->calculator(), $this->formatter(), $this->time_slots() );
		}
		return $this->services['checkout_field'];
	}

	/**
	 * Returns the settings store.
	 *
	 * @return JPDS_Settings
	 */
	public function settings() {
		return $this->settings;
	}

	/**
	 * Returns the holiday source.
	 *
	 * @return JPDS_Holiday_Provider
	 */
	public function holidays() {
		if ( ! isset( $this->services['holidays'] ) ) {
			$this->services['holidays'] = new JPDS_Holiday_Provider( $this->settings );
		}
		return $this->services['holidays'];
	}

	/**
	 * Returns the shipping holiday rules.
	 *
	 * @return JPDS_Schedule
	 */
	public function schedule() {
		if ( ! isset( $this->services['schedule'] ) ) {
			$this->services['schedule'] = new JPDS_Schedule( $this->settings, $this->holidays() );
		}
		return $this->services['schedule'];
	}

	/**
	 * Returns the date formatter.
	 *
	 * @return JPDS_Date_Formatter
	 */
	public function formatter() {
		if ( ! isset( $this->services['formatter'] ) ) {
			$this->services['formatter'] = new JPDS_Date_Formatter( $this->settings, wp_timezone() );
		}
		return $this->services['formatter'];
	}

	/**
	 * Returns the delivery date calculator.
	 *
	 * @return JPDS_Calculator
	 */
	public function calculator() {
		if ( ! isset( $this->services['calculator'] ) ) {
			$this->services['calculator'] = new JPDS_Calculator( $this->settings, $this->schedule(), $this->formatter(), wp_timezone() );
		}
		return $this->services['calculator'];
	}

	/**
	 * Returns the time slot service.
	 *
	 * @return JPDS_Time_Slots
	 */
	public function time_slots() {
		if ( ! isset( $this->services['time_slots'] ) ) {
			$this->services['time_slots'] = new JPDS_Time_Slots( $this->settings );
		}
		return $this->services['time_slots'];
	}

	/**
	 * Points just-in-time translation loading at the bundled languages/ folder when
	 * WordPress found no language pack, so the bundled Japanese files work before a
	 * translate.wordpress.org pack exists. A language pack always wins.
	 *
	 * @param string|false $path   Languages directory found by WordPress, or false.
	 * @param string       $domain Text domain.
	 * @param string       $locale Locale.
	 * @return string|false
	 */
	public function bundled_lang_dir( $path, $domain, $locale ) {
		if ( $path || 'japan-delivery-scheduler' !== $domain ) {
			return $path;
		}
		$dir = JPDS_PATH . 'languages/';
		return is_readable( $dir . $domain . '-' . $locale . '.mo' ) ? $dir : $path;
	}

	/**
	 * Shown when WooCommerce is not active (Requires Plugins covers WP 6.5+ installs,
	 * this covers WooCommerce being deactivated afterwards by other means).
	 */
	public function woocommerce_missing_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>';
		esc_html_e( 'Japan Delivery Scheduler for WooCommerce requires WooCommerce to be installed and active.', 'japan-delivery-scheduler' );
		echo '</p></div>';
	}

	/**
	 * Activation: records the data version. Settings are not written here so that
	 * their defaults stay translatable until the merchant first saves them.
	 */
	public static function activate() {
		add_option( JPDS_Settings::OPTION_VERSION, JPDS_VERSION );
	}

	/**
	 * Runs data migrations when the stored version is older than the code.
	 */
	private function maybe_upgrade() {
		$stored = get_option( JPDS_Settings::OPTION_VERSION, '' );
		if ( JPDS_VERSION === $stored ) {
			return;
		}
		// No migrations yet; future versions add them here, keyed on $stored.
		update_option( JPDS_Settings::OPTION_VERSION, JPDS_VERSION );
	}
}
