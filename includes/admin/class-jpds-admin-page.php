<?php
/**
 * Settings page: shipping holiday calendar, closed-day switches, holiday CSV import, delivery settings.
 *
 * @package JapanDeliveryScheduler
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers and renders the settings page and saves its form.
 *
 * The calendar, summary and time slot list are drawn by assets/admin/admin.js from
 * the data passed in window.jpdsAdmin; everything is saved with one form POST.
 */
class JPDS_Admin_Page {

	const SLUG       = 'jpds-settings';
	const ACTION     = 'jpds_save_settings';
	const CSV_ACTION = 'jpds_parse_holiday_csv';

	/**
	 * Largest accepted holiday CSV, in bytes.
	 */
	const CSV_MAX_BYTES = 1048576;

	/**
	 * Cabinet Office page that links to syukujitsu.csv.
	 */
	const HOLIDAY_SOURCE_URL = 'https://www8.cao.go.jp/chosei/shukujitsu/gaiyou.html';

	/**
	 * Settings store.
	 *
	 * @var JPDS_Settings
	 */
	private $settings;

	/**
	 * Warning collector.
	 *
	 * @var JPDS_Admin_Notices
	 */
	private $notices;

	/**
	 * Hook suffix returned by add_submenu_page().
	 *
	 * @var string
	 */
	private $hook_suffix = '';

	/**
	 * Constructor.
	 *
	 * @param JPDS_Settings      $settings Settings store.
	 * @param JPDS_Admin_Notices $notices  Warning collector.
	 */
	public function __construct( JPDS_Settings $settings, JPDS_Admin_Notices $notices ) {
		$this->settings = $settings;
		$this->notices  = $notices;

		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'save' ) );
		add_action( 'wp_ajax_' . self::CSV_ACTION, array( $this, 'ajax_parse_csv' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( JPDS_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Adds the page under WooCommerce.
	 */
	public function register_menu() {
		$this->hook_suffix = (string) add_submenu_page(
			'woocommerce',
			__( 'Shipping Holidays', 'japan-delivery-scheduler' ),
			__( 'Shipping Holidays', 'japan-delivery-scheduler' ),
			'manage_woocommerce',
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Adds a Settings link on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( $this->page_url() ) . '">' . esc_html__( 'Settings', 'japan-delivery-scheduler' ) . '</a>' );
		return $links;
	}

	/**
	 * Loads the page assets on this page only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue( $hook_suffix ) {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		wp_enqueue_style( 'jpds-admin', JPDS_URL . 'assets/admin/admin.css', array(), $this->asset_version( 'assets/admin/admin.css' ) );
		wp_enqueue_script( 'jpds-admin', JPDS_URL . 'assets/admin/admin.js', array( 'wp-i18n' ), $this->asset_version( 'assets/admin/admin.js' ), true );
		wp_set_script_translations( 'jpds-admin', 'japan-delivery-scheduler', JPDS_PATH . 'languages' );
		wp_add_inline_script( 'jpds-admin', 'window.jpdsAdmin = ' . wp_json_encode( $this->script_data() ) . ';', 'before' );
	}

	/**
	 * Data handed to admin.js.
	 *
	 * @return array
	 */
	private function script_data() {
		global $wp_locale;

		$today = new DateTimeImmutable( 'now', wp_timezone() );
		$start = $today->modify( 'first day of this month' )->modify( '-3 months' );
		$end   = $today->modify( 'first day of this month' )->modify( '+12 months' )->modify( 'last day of this month' );

		$weekday_abbrev = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$weekday_abbrev[] = $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $i ) );
		}
		$month_names = array();
		for ( $i = 1; $i <= 12; $i++ ) {
			$month_names[] = $wp_locale->get_month( $i );
		}

		$schedule = $this->settings->get_schedule();
		$imported = $this->settings->get_holidays_imported();

		return array(
			'today'            => $today->format( 'Y-m-d' ),
			'rangeStart'       => $start->format( 'Y-m-d' ),
			'rangeEnd'         => $end->format( 'Y-m-d' ),
			'schedule'         => array(
				'weekdays'       => array_values( array_map( 'intval', $schedule['weekdays'] ) ),
				'holidaysClosed' => (bool) $schedule['holidays_closed'],
				'added'          => array_values( $schedule['added'] ),
				'removed'        => array_values( $schedule['removed'] ),
			),
			'holidays'         => (object) $this->settings->get_holidays(),
			'holidaysImported' => null !== $imported ? wp_date( JPDS_Plugin::instance()->formatter()->admin_date_format(), $imported ) : '',
			'todayText'        => wp_date( JPDS_Plugin::instance()->formatter()->admin_date_format() ),
			'timeSlots'        => array_values( (array) $this->settings->get( 'time_slots' ) ),
			'dateFormat'       => JPDS_Plugin::instance()->formatter()->admin_date_format(),
			'weekdayAbbrev'    => $weekday_abbrev,
			'monthNames'       => $month_names,
			'listSeparator'    => wp_get_list_item_separator(),
			'ajaxUrl'          => admin_url( 'admin-ajax.php' ),
			'csvAction'        => self::CSV_ACTION,
			'csvNonce'         => wp_create_nonce( self::CSV_ACTION ),
			'csvMaxBytes'      => self::CSV_MAX_BYTES,
		);
	}

	/**
	 * AJAX: reads an uploaded holiday CSV and returns the holidays found.
	 *
	 * Nothing is stored; the page merges the result into its unsaved state and the
	 * merchant saves it with the rest of the form.
	 */
	public function ajax_parse_csv() {
		check_ajax_referer( self::CSV_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to change these settings.', 'japan-delivery-scheduler' ) ), 403 );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated field by field below; the file itself is only read.
		$file = isset( $_FILES['file'] ) && is_array( $_FILES['file'] ) ? $_FILES['file'] : null;
		if ( null === $file || ! isset( $file['error'], $file['tmp_name'], $file['name'], $file['size'] ) || UPLOAD_ERR_OK !== (int) $file['error'] ) {
			wp_send_json_error( array( 'message' => __( 'Choose a CSV file to upload.', 'japan-delivery-scheduler' ) ), 400 );
		}
		if ( (int) $file['size'] > self::CSV_MAX_BYTES ) {
			wp_send_json_error( array( 'message' => __( 'The file is too large (maximum 1 MB).', 'japan-delivery-scheduler' ) ), 400 );
		}
		$type = wp_check_filetype( sanitize_file_name( (string) $file['name'] ), array( 'csv' => 'text/csv' ) );
		if ( 'csv' !== $type['ext'] ) {
			wp_send_json_error( array( 'message' => __( 'Only .csv files can be imported.', 'japan-delivery-scheduler' ) ), 400 );
		}
		$tmp = (string) $file['tmp_name'];
		if ( ! is_uploaded_file( $tmp ) ) {
			wp_send_json_error( array( 'message' => __( 'The upload could not be read. Try again.', 'japan-delivery-scheduler' ) ), 400 );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading PHP's temporary upload file; it is not kept.
		$content = file_get_contents( $tmp );
		if ( false === $content ) {
			wp_send_json_error( array( 'message' => __( 'The upload could not be read. Try again.', 'japan-delivery-scheduler' ) ), 400 );
		}

		$today  = ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m-d' );
		$result = ( new JPDS_CSV_Parser() )->parse( $content, $today );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		wp_send_json_success(
			array(
				'holidays'    => (object) $result['holidays'],
				'skippedPast' => $result['skipped_past'],
				'errors'      => $result['errors'],
			)
		);
	}

	/**
	 * Renders the page: one panel with collapsible sections, laid out like the
	 * Japanized for WooCommerce settings screen.
	 */
	public function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$s            = $this->settings->all();
		$schedule     = $this->settings->get_schedule();
		$weekdays     = array_map( 'intval', $schedule['weekdays'] );
		$has_holidays = $this->has_upcoming_holidays();
		?>
		<div class="wrap jpds-admin">
			<hr class="wp-header-end">
			<?php $this->render_messages(); ?>

			<form id="jpds-form" class="jpds-shell" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<?php wp_nonce_field( self::ACTION ); ?>
				<input type="hidden" name="jpds_schedule_json" id="jpds-schedule-json" value="">
				<input type="hidden" name="jpds_holidays_json" id="jpds-holidays-json" value="">
				<input type="hidden" name="jpds_holidays_imported" id="jpds-holidays-imported" value="">
				<input type="hidden" name="jpds_time_slots_json" id="jpds-time-slots-json" value="">

				<h1 class="jpds-shell__title"><?php esc_html_e( 'Shipping Holidays', 'japan-delivery-scheduler' ); ?></h1>

				<?php $this->panel_start( 'date', __( 'Preferred delivery date', 'japan-delivery-scheduler' ) ); ?>
					<?php $this->switch_field( 'jpds[enabled]', 'jpds-enabled', $s['enabled'], __( 'Show a preferred delivery date field at checkout', 'japan-delivery-scheduler' ) ); ?>
					<?php $this->switch_field( 'jpds[required]', 'jpds-required', $s['required'], __( 'Customers must choose a delivery date', 'japan-delivery-scheduler' ) ); ?>

					<div class="jpds-field">
						<label class="jpds-field__label" for="jpds-cutoff"><?php esc_html_e( 'Order cut-off time', 'japan-delivery-scheduler' ); ?></label>
						<?php $this->help_tip( esc_html__( 'Orders placed before the cut-off time ship the same day; orders from the cut-off time on ship on the next shipping day. Orders placed on a shipping holiday also ship on the next shipping day.', 'japan-delivery-scheduler' ) ); ?>
						<input type="time" id="jpds-cutoff" name="jpds[cutoff_time]" value="<?php echo esc_attr( $s['cutoff_time'] ); ?>" step="60" required>
					</div>
					<div class="jpds-field">
						<label class="jpds-field__label" for="jpds-transit"><?php esc_html_e( 'Transit days', 'japan-delivery-scheduler' ); ?></label>
						<?php $this->help_tip( esc_html__( 'Sets the number of days needed from the ship date to the earliest delivery date.', 'japan-delivery-scheduler' ) ); ?>
						<input type="number" id="jpds-transit" name="jpds[transit_days]" value="<?php echo esc_attr( (string) $s['transit_days'] ); ?>" min="0" max="<?php echo esc_attr( (string) JPDS_Settings::MAX_TRANSIT_DAYS ); ?>" required>
					</div>
					<div class="jpds-field">
						<label class="jpds-field__label" for="jpds-selectable"><?php esc_html_e( 'Selectable days', 'japan-delivery-scheduler' ); ?></label>
						<?php $this->help_tip( esc_html__( 'Number of dates offered, starting at the earliest delivery date.', 'japan-delivery-scheduler' ) ); ?>
						<input type="number" id="jpds-selectable" name="jpds[selectable_days]" value="<?php echo esc_attr( (string) $s['selectable_days'] ); ?>" min="1" max="<?php echo esc_attr( (string) JPDS_Settings::MAX_SELECTABLE_DAYS ); ?>" required>
					</div>
					<div class="jpds-field">
						<label class="jpds-field__label" for="jpds-unspecified"><?php esc_html_e( 'Unspecified date description', 'japan-delivery-scheduler' ); ?></label>
						<input type="text" id="jpds-unspecified" name="jpds[unspecified_label]" value="<?php echo esc_attr( $s['unspecified_label'] ); ?>" placeholder="<?php esc_attr_e( 'Not specified', 'japan-delivery-scheduler' ); ?>" maxlength="<?php echo esc_attr( (string) JPDS_Settings::MAX_LABEL_LENGTH ); ?>">
					</div>
					<div class="jpds-field">
						<label class="jpds-field__label" for="jpds-date-format"><?php esc_html_e( 'Date format', 'japan-delivery-scheduler' ); ?></label>
						<?php
						$this->help_tip( esc_html__( 'Sets the date format of the preferred delivery date shown at checkout.', 'japan-delivery-scheduler' ) );
						?>
						<select id="jpds-date-format" name="jpds[date_format]">
							<?php foreach ( $this->date_format_choices() as $key => $example ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $s['date_format'], $key ); ?>><?php echo esc_html( $example ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				<?php $this->panel_end(); ?>

				<?php $this->panel_start( 'calendar', __( 'Shipping holiday calendar', 'japan-delivery-scheduler' ) ); ?>
					<p class="jpds-mode__hint"><?php esc_html_e( 'Click a date to make it a shipping holiday, or click a holiday to make it a shipping day.', 'japan-delivery-scheduler' ); ?></p>

					<div class="jpds-calendar-layout">
						<div id="jpds-calendar" class="jpds-calendar" aria-live="polite"></div>

						<aside class="jpds-side">
							<h3><?php esc_html_e( 'Display period', 'japan-delivery-scheduler' ); ?></h3>
							<p><?php esc_html_e( '3 months back to 1 year ahead', 'japan-delivery-scheduler' ); ?></p>

							<ul class="jpds-legend">
								<li><span class="jpds-swatch jpds-swatch--none"></span><?php esc_html_e( 'Shipping day', 'japan-delivery-scheduler' ); ?></li>
								<li><span class="jpds-swatch jpds-swatch--weekday"></span><?php esc_html_e( 'Shipping holiday (weekly)', 'japan-delivery-scheduler' ); ?></li>
								<li><span class="jpds-swatch jpds-swatch--added"></span><?php esc_html_e( 'Shipping holiday (individual)', 'japan-delivery-scheduler' ); ?></li>
								<li><span class="jpds-badge" aria-hidden="true"><?php echo esc_html_x( 'Hol', 'national holiday badge on the calendar', 'japan-delivery-scheduler' ); ?></span><?php esc_html_e( 'National holiday', 'japan-delivery-scheduler' ); ?></li>
							</ul>

							<h3 id="jpds-summary-title"><?php esc_html_e( 'Registered holidays', 'japan-delivery-scheduler' ); ?></h3>
							<div id="jpds-summary"></div>
						</aside>
					</div>
				<?php $this->panel_end(); ?>

				<?php $this->panel_start( 'weekdays', __( 'Bulk closed-day settings', 'japan-delivery-scheduler' ) ); ?>
					<div class="jpds-weekdays">
						<?php foreach ( $this->weekday_names() as $iso => $name ) : ?>
							<label class="jpds-toggle">
								<input type="checkbox" class="jpds-toggle__input" data-weekday="<?php echo esc_attr( (string) $iso ); ?>" <?php checked( in_array( $iso, $weekdays, true ) ); ?>>
								<span class="jpds-toggle__track" aria-hidden="true"></span>
								<span class="jpds-toggle__label"><?php echo esc_html( $name ); ?></span>
							</label>
						<?php endforeach; ?>
						<span class="jpds-weekdays__sep" aria-hidden="true"></span>
						<span class="jpds-holidays-item">
							<label class="jpds-toggle<?php echo $has_holidays ? '' : ' is-disabled'; ?>" id="jpds-holidays-toggle">
								<input type="checkbox" class="jpds-toggle__input" id="jpds-holidays-closed" <?php checked( $has_holidays && $schedule['holidays_closed'] ); ?> <?php disabled( ! $has_holidays ); ?>>
								<span class="jpds-toggle__track" aria-hidden="true"></span>
								<span class="jpds-toggle__label"><?php esc_html_e( 'National holidays', 'japan-delivery-scheduler' ); ?></span>
							</label>
							<?php
							// Shown only while there is no holiday data to act on.
							$this->help_tip( esc_html__( 'To use national holidays, import holiday data.', 'japan-delivery-scheduler' ), 'jpds-holidays-help', ! $has_holidays );
							?>
						</span>
					</div>
				<?php $this->panel_end(); ?>

				<?php $this->panel_start( 'csv', __( 'Import national holidays from CSV', 'japan-delivery-scheduler' ) ); ?>
					<p class="jpds-help-text">
						<?php
						printf(
							/* translators: %s: link to the Cabinet Office holiday page. */
							esc_html__( 'The official list is published by the Cabinet Office: %s', 'japan-delivery-scheduler' ),
							'<a href="' . esc_url( self::HOLIDAY_SOURCE_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Cabinet Office: National Holidays', 'japan-delivery-scheduler' ) . '</a>'
						);
						?>
					</p>
					<div class="jpds-csv">
						<input type="file" id="jpds-csv-file" accept=".csv,text/csv">
						<button type="button" class="button" id="jpds-csv-load"><?php esc_html_e( 'Load CSV', 'japan-delivery-scheduler' ); ?></button>
					</div>
					<div class="jpds-holiday-data">
						<p class="jpds-holiday-status" id="jpds-holiday-status"></p>
						<button type="button" class="button-link button-link-delete" id="jpds-holidays-clear"<?php disabled( ! $has_holidays ); ?>><?php esc_html_e( 'Delete holiday data', 'japan-delivery-scheduler' ); ?></button>
					</div>
					<div id="jpds-csv-preview" class="jpds-csv__preview" aria-live="polite" hidden></div>
				<?php $this->panel_end(); ?>

				<?php $this->panel_start( 'time', __( 'Preferred delivery time', 'japan-delivery-scheduler' ) ); ?>
					<?php $this->switch_field( 'jpds[time_enabled]', 'jpds-time-enabled', $s['time_enabled'], __( 'Show a preferred delivery time field at checkout', 'japan-delivery-scheduler' ) ); ?>
					<?php $this->switch_field( 'jpds[time_required]', 'jpds-time-required', $s['time_required'], __( 'Customers must choose a delivery time', 'japan-delivery-scheduler' ) ); ?>

					<div class="jpds-field">
						<label class="jpds-field__label" for="jpds-time-unspecified"><?php esc_html_e( 'Unspecified Time description', 'japan-delivery-scheduler' ); ?></label>
						<input type="text" id="jpds-time-unspecified" name="jpds[time_unspecified_label]" value="<?php echo esc_attr( $s['time_unspecified_label'] ); ?>" placeholder="<?php esc_attr_e( 'Not specified', 'japan-delivery-scheduler' ); ?>" maxlength="<?php echo esc_attr( (string) JPDS_Settings::MAX_LABEL_LENGTH ); ?>">
					</div>

					<div class="jpds-field jpds-field--wide">
						<span class="jpds-field__heading"><?php esc_html_e( 'Time slots', 'japan-delivery-scheduler' ); ?></span>
						<?php $this->help_tip( esc_html__( 'Shown to customers in this order. Edit them to match your carrier.', 'japan-delivery-scheduler' ) ); ?>
						<div id="jpds-time-slots" class="jpds-slots"></div>
						<button type="button" class="button jpds-slots__add" id="jpds-add-slot"><?php esc_html_e( 'Add time slot', 'japan-delivery-scheduler' ); ?></button>
					</div>
				<?php $this->panel_end(); ?>

				<div class="jpds-shell__actions">
					<button type="submit" name="submit" id="jpds-save" class="button button-primary"><?php esc_html_e( 'Save settings', 'japan-delivery-scheduler' ); ?></button>
				</div>
			</form>
		</div>
		<?php
	}

	/**
	 * Opens a collapsible section.
	 *
	 * @param string $id    Section id (used for the element ids).
	 * @param string $title Section title.
	 */
	private function panel_start( $id, $title ) {
		$body_id = 'jpds-panel-' . $id;
		echo '<section class="jpds-panel is-open">';
		echo '<h2 class="jpds-panel__header"><button type="button" class="jpds-panel__toggle" aria-expanded="true" aria-controls="' . esc_attr( $body_id ) . '">';
		echo '<span class="jpds-panel__title">' . esc_html( $title ) . '</span>';
		echo '<span class="jpds-panel__icon" aria-hidden="true"></span></button></h2>';
		echo '<div class="jpds-panel__body" id="' . esc_attr( $body_id ) . '">';
	}

	/**
	 * Closes a section opened by panel_start().
	 */
	private function panel_end() {
		echo '</div></section>';
	}

	/**
	 * A checkbox drawn as a switch, with its label on the right.
	 *
	 * @param string $name    Field name.
	 * @param string $id      Field id.
	 * @param bool   $checked Whether it is on.
	 * @param string $label   Label text.
	 */
	private function switch_field( $name, $id, $checked, $label ) {
		echo '<div class="jpds-field jpds-field--switch"><label class="jpds-toggle" for="' . esc_attr( $id ) . '">';
		echo '<input type="checkbox" class="jpds-toggle__input" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false ) . '>';
		echo '<span class="jpds-toggle__track" aria-hidden="true"></span>';
		echo '<span class="jpds-toggle__label">' . esc_html( $label ) . '</span>';
		echo '</label></div>';
	}

	/**
	 * Saves the form, then redirects back to the page.
	 */
	public function save() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'japan-delivery-scheduler' ), 403 );
		}
		check_admin_referer( self::ACTION );

		$today = ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m-d' );

		// Calendar data: past dates keep their stored state, the rest comes from the form.
		$submitted_schedule = $this->decode_json_field( 'jpds_schedule_json' );
		if ( null !== $submitted_schedule ) {
			$stored = $this->settings->get_schedule();
			$clean  = $this->settings->sanitize_schedule( $submitted_schedule );
			$this->settings->save_schedule(
				array(
					'weekdays'        => $clean['weekdays'],
					'holidays_closed' => $clean['holidays_closed'],
					'added'           => $this->merge_past( $stored['added'], $clean['added'], $today ),
					'removed'         => $this->merge_past( $stored['removed'], $clean['removed'], $today ),
				)
			);
		}

		$submitted_holidays = $this->decode_json_field( 'jpds_holidays_json' );
		if ( null !== $submitted_holidays ) {
			$stored = $this->settings->get_holidays();
			$clean  = $this->settings->sanitize_holidays( $submitted_holidays );
			$merged = array();
			foreach ( $stored as $date => $name ) {
				if ( $date < $today ) {
					$merged[ $date ] = $name;
				}
			}
			foreach ( $clean as $date => $name ) {
				if ( $date >= $today ) {
					$merged[ $date ] = $name;
				}
			}
			$this->settings->save_holidays( $merged );

			// A CSV import was applied on the page: record its date, even if the data did not change.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked above.
			if ( ! empty( $_POST['jpds_holidays_imported'] ) ) {
				$this->settings->mark_holidays_imported();
			}
		}

		// Settings. Unchecked checkboxes are absent from the POST, so default them to false.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value is sanitized in JPDS_Settings::sanitize_settings().
		$input = isset( $_POST['jpds'] ) && is_array( $_POST['jpds'] ) ? wp_unslash( $_POST['jpds'] ) : array();
		foreach ( array( 'enabled', 'required', 'time_enabled', 'time_required' ) as $checkbox ) {
			$input[ $checkbox ] = ! empty( $input[ $checkbox ] );
		}
		$slots = $this->decode_json_field( 'jpds_time_slots_json' );
		if ( null !== $slots ) {
			$input['time_slots'] = $slots;
		}

		$result = $this->settings->update( $input );

		/**
		 * Fires after the settings page has been saved.
		 *
		 * @since 1.0.0
		 */
		do_action( 'jpds_settings_saved' );

		$args = is_wp_error( $result ) ? array( 'jpds_error' => $result->get_error_code() ) : array( 'jpds_updated' => '1' );
		wp_safe_redirect( add_query_arg( $args, $this->page_url() ) );
		exit;
	}

	/**
	 * Prints the saved/error message and configuration warnings.
	 */
	private function render_messages() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only flags set by our own redirect.
		if ( isset( $_GET['jpds_updated'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'japan-delivery-scheduler' ) . '</p></div>';
		}
		if ( isset( $_GET['jpds_error'] ) && 'jpds_no_time_slots' === $_GET['jpds_error'] ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The settings were not saved: add at least one delivery time slot, or turn time slot selection off. The calendar was saved.', 'japan-delivery-scheduler' ) . '</p></div>';
		}
		// phpcs:enable

		foreach ( $this->notices->get_warnings() as $warning ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $warning ) . '</p></div>';
		}
	}

	/**
	 * Whether any holiday from today on is registered (the "National holidays" switch
	 * needs data to act on).
	 *
	 * @return bool
	 */
	private function has_upcoming_holidays() {
		$today = ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m-d' );
		foreach ( array_keys( $this->settings->get_holidays() ) as $date ) {
			if ( (string) $date >= $today ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Date format choices, each shown as January 1 of the current year (so the year
	 * and weekday follow the calendar), e.g. 1月1日（金）.
	 *
	 * @return array<string, string> Key => example.
	 */
	private function date_format_choices() {
		$formatter = JPDS_Plugin::instance()->formatter();
		$example   = wp_date( 'Y' ) . '-01-01';
		$choices   = array();
		foreach ( array_keys( JPDS_Settings::date_formats() ) as $key ) {
			$choices[ $key ] = $formatter->format_as( $key, $example );
		}
		return $choices;
	}

	/**
	 * Prints an (i) icon that shows $html in a tooltip on hover or keyboard focus.
	 *
	 * @param string $html    Escaped tooltip content; only <code> is kept.
	 * @param string $id      Optional element id, for scripts that show or hide the icon.
	 * @param bool   $visible Whether the icon shows initially.
	 */
	private function help_tip( $html, $id = '', $visible = true ) {
		$content = wp_kses( $html, array( 'code' => array() ) );
		echo '<span class="jpds-help' . ( $visible ? '' : ' is-hidden' ) . '"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . ' tabindex="0" aria-label="' . esc_attr( wp_strip_all_tags( $content ) ) . '">'
			. '<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>'
			. '<span class="jpds-help__tip" role="tooltip">' . $content . '</span>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Passed through wp_kses() above.
			. '</span>';
	}

	/**
	 * Keeps stored dates before $today and submitted dates from $today on.
	 *
	 * @param string[] $stored    Stored dates.
	 * @param string[] $submitted Sanitized submitted dates.
	 * @param string   $today     Today in Y-m-d.
	 * @return string[]
	 */
	private function merge_past( array $stored, array $submitted, $today ) {
		$past   = array_filter(
			$stored,
			function ( $date ) use ( $today ) {
				return $date < $today;
			}
		);
		$future = array_filter(
			$submitted,
			function ( $date ) use ( $today ) {
				return $date >= $today;
			}
		);
		return array_values( array_merge( $past, $future ) );
	}

	/**
	 * Decodes a JSON hidden field.
	 *
	 * @param string $name Field name.
	 * @return array|null Null when the field is missing or not a JSON object/array.
	 */
	private function decode_json_field( $name ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in save() before this is called.
		if ( ! isset( $_POST[ $name ] ) ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON is decoded here and every value is sanitized by JPDS_Settings.
		$decoded = json_decode( wp_unslash( $_POST[ $name ] ), true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Monday-first abbreviated weekday names keyed by ISO number (月, 火, … in Japanese).
	 *
	 * @return array<int, string>
	 */
	private function weekday_names() {
		global $wp_locale;
		$names = array();
		for ( $iso = 1; $iso <= 7; $iso++ ) {
			$names[ $iso ] = $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $iso % 7 ) );
		}
		return $names;
	}

	/**
	 * Settings page URL.
	 *
	 * @return string
	 */
	private function page_url() {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Cache-busting version: file modification time, falling back to the plugin version.
	 *
	 * @param string $relative Path relative to the plugin root.
	 * @return string
	 */
	private function asset_version( $relative ) {
		$mtime = filemtime( JPDS_PATH . $relative );
		return false !== $mtime ? JPDS_VERSION . '.' . $mtime : JPDS_VERSION;
	}
}
