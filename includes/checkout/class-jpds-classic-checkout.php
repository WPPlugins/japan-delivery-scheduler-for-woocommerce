<?php
/**
 * Classic (shortcode) checkout integration.
 *
 * @package JapanDeliveryScheduler
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prints the delivery fields before the order notes, refreshes them through the
 * update_order_review fragments, validates them and saves them on the order.
 */
class JPDS_Classic_Checkout {

	const CONTAINER_ID = 'jpds-delivery-fields';

	/**
	 * Shared checkout logic.
	 *
	 * @var JPDS_Checkout_Field
	 */
	private $field;

	/**
	 * Constructor.
	 *
	 * @param JPDS_Checkout_Field $field Shared checkout logic.
	 */
	public function __construct( JPDS_Checkout_Field $field ) {
		$this->field = $field;

		add_action( 'woocommerce_before_order_notes', array( $this, 'render' ) );
		add_filter( 'woocommerce_update_order_review_fragments', array( $this, 'fragments' ) );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save' ) );
	}

	/**
	 * Prints the fields on the checkout page and loads the refresh script.
	 */
	public function render() {
		wp_enqueue_script(
			'jpds-classic-checkout',
			JPDS_URL . 'assets/classic/checkout.js',
			array( 'jquery', 'wc-checkout' ),
			JPDS_VERSION,
			true
		);
		wp_enqueue_style( 'jpds-classic-checkout', JPDS_URL . 'assets/classic/checkout.css', array(), JPDS_VERSION );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts in render_html().
		echo $this->render_html( '', '' );
	}

	/**
	 * Re-renders the fields on every update_order_review, keeping the customer's choice
	 * when it is still offered.
	 *
	 * @param array $fragments Fragments keyed by selector.
	 * @return array
	 */
	public function fragments( $fragments ) {
		$posted = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the update-order-review nonce; the values are only re-selected after validation.
		if ( isset( $_POST['post_data'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- As above; parsed values are sanitized below.
			wp_parse_str( wp_unslash( $_POST['post_data'] ), $posted );
		}
		$date = isset( $posted['jpds_delivery_date'] ) ? sanitize_text_field( (string) $posted['jpds_delivery_date'] ) : '';
		$time = isset( $posted['jpds_delivery_time'] ) ? sanitize_text_field( (string) $posted['jpds_delivery_time'] ) : '';

		$fragments[ '#' . self::CONTAINER_ID ] = $this->render_html( $date, $time );
		return $fragments;
	}

	/**
	 * Rejects an order whose delivery date or time is no longer valid.
	 *
	 * @param array    $data   Posted checkout data.
	 * @param WP_Error $errors Checkout errors.
	 */
	public function validate( $data, $errors ) {
		list( $date, $time ) = $this->posted_values();
		foreach ( $this->field->validate( $date, $time, $this->field->now() ) as $error ) {
			$errors->add( $error->get_error_code(), $error->get_error_message() );
		}
	}

	/**
	 * Stores the delivery date and time on the new order.
	 *
	 * @param WC_Order $order Order being created.
	 */
	public function save( $order ) {
		list( $date, $time ) = $this->posted_values();
		$this->field->save_to_order( $order, $date, $time, $this->field->now() );
	}

	/**
	 * Builds the fields' HTML.
	 *
	 * @param string $selected_date Date to pre-select, if still offered.
	 * @param string $selected_time Time slot to pre-select, if still offered.
	 * @return string
	 */
	public function render_html( $selected_date, $selected_time ) {
		$now    = $this->field->now();
		$labels = $this->field->labels();
		$html   = '';

		if ( $this->field->show_date( $now ) ) {
			$options = $this->field->date_options( $now );
			$notice  = '';
			if ( '' !== $selected_date && ! isset( $options[ $selected_date ] ) ) {
				$notice        = $this->field->changed_notice( $now );
				$selected_date = '';
			}
			$html .= $this->select_html( 'jpds_delivery_date', $labels['dateLabel'], $options, $selected_date, $labels['dateRequired'], $labels['dateUnspecified'], $labels['choose'], $notice );
		}

		if ( $this->field->show_time() ) {
			$options = $this->field->time_options();
			if ( ! isset( $options[ $selected_time ] ) ) {
				$selected_time = '';
			}
			$html .= $this->select_html( 'jpds_delivery_time', $labels['timeLabel'], $options, $selected_time, $labels['timeRequired'], $labels['timeUnspecified'], $labels['choose'], '' );
		}

		return sprintf(
			'<div id="%1$s" class="jpds-delivery-fields" data-expires-in="%2$d">%3$s</div>',
			esc_attr( self::CONTAINER_ID ),
			(int) $this->field->expires_in( $now ),
			$html
		);
	}

	/**
	 * One labelled select in WooCommerce's form-row markup.
	 *
	 * @param string $name        Field name and id.
	 * @param string $label       Visible label.
	 * @param array  $options     value => label.
	 * @param string $selected    Selected value.
	 * @param bool   $required    Whether a choice is required.
	 * @param string $unspecified Label of the "not specified" option.
	 * @param string $choose      Placeholder label when required.
	 * @param string $notice      Message shown under the field.
	 * @return string
	 */
	private function select_html( $name, $label, array $options, $selected, $required, $unspecified, $choose, $notice ) {
		$html  = '<p class="form-row form-row-wide' . ( $required ? ' validate-required' : '' ) . '" id="' . esc_attr( $name ) . '_field">';
		$html .= '<label for="' . esc_attr( $name ) . '">' . esc_html( $label );
		if ( $required ) {
			$html .= '&nbsp;<abbr class="required" title="' . esc_attr__( 'required', 'japan-delivery-scheduler' ) . '">*</abbr>';
		}
		$html .= '</label><span class="woocommerce-input-wrapper">';
		$html .= '<select name="' . esc_attr( $name ) . '" id="' . esc_attr( $name ) . '" class="select"' . ( $required ? ' aria-required="true"' : '' ) . '>';
		$html .= '<option value="">' . esc_html( $required ? $choose : $unspecified ) . '</option>';
		foreach ( $options as $value => $text ) {
			$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $value, $selected, false ) . '>' . esc_html( $text ) . '</option>';
		}
		$html .= '</select></span>';
		if ( '' !== $notice ) {
			$html .= '<span class="jpds-delivery-notice" role="alert">' . esc_html( $notice ) . '</span>';
		}
		return $html . '</p>';
	}

	/**
	 * Submitted date and time slot.
	 *
	 * @return array{0:string,1:string}
	 */
	private function posted_values() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce before these hooks run.
		$date = isset( $_POST['jpds_delivery_date'] ) ? sanitize_text_field( wp_unslash( $_POST['jpds_delivery_date'] ) ) : '';
		$time = isset( $_POST['jpds_delivery_time'] ) ? sanitize_text_field( wp_unslash( $_POST['jpds_delivery_time'] ) ) : '';
		// phpcs:enable
		return array( $date, $time );
	}
}
