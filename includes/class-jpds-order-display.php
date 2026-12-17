<?php
/**
 * Customer-facing delivery date/time display.
 *
 * @package JapanDeliveryScheduler
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shows the preferred delivery date/time on the thank-you page, My account → View
 * order (label/value list) and in every email that includes the order details (one line).
 *
 * On the block order confirmation page the rows are moved into WooCommerce's
 * "Additional information" list, where checkout additional fields (e.g. Japanized
 * for WooCommerce) appear: see place_in_additional_fields().
 */
class JPDS_Order_Display {

	const SECTION_START = '<!--jpds-delivery-section-->';
	const SECTION_END   = '<!--/jpds-delivery-section-->';
	const ROWS_START    = '<!--jpds-delivery-rows-->';
	const ROWS_END      = '<!--/jpds-delivery-rows-->';
	const SLOT_ROWS     = '<!--jpds-delivery-slot-rows-->';
	const SLOT_SECTION  = '<!--jpds-delivery-slot-section-->';

	/**
	 * Date formatter (builds the delivery line).
	 *
	 * @var JPDS_Date_Formatter
	 */
	private $formatter;

	/**
	 * Orders already printed in this request (guards against duplicate hooks).
	 *
	 * @var array<int, bool>
	 */
	private $printed = array();

	/**
	 * Constructor.
	 *
	 * @param JPDS_Date_Formatter $formatter Date formatter.
	 */
	public function __construct( JPDS_Date_Formatter $formatter ) {
		$this->formatter = $formatter;

		// Classic templates: thank-you page and My account → View order.
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'order_details' ) );
		// Block themes: the Order Confirmation "Additional information" block fires
		// woocommerce_thankyou with the details table removed.
		add_action( 'woocommerce_thankyou', array( $this, 'thankyou' ), 20 );
		add_filter( 'render_block', array( $this, 'place_in_additional_fields' ), 20, 2 );
		add_action( 'woocommerce_email_order_meta', array( $this, 'email' ), 20, 3 );
	}

	/**
	 * Moves the delivery rows printed by thankyou() into the "Additional information"
	 * section of the block order confirmation page.
	 *
	 * The section's wrapper block gets a slot: inside its list when it has fields,
	 * or in its place when it rendered nothing. The first block whose output contains
	 * both our printed section and a slot (their common parent, whatever their order
	 * in the template) moves the content into the slot. Without the wrapper block the
	 * section stays where woocommerce_thankyou printed it. The rows only ever come
	 * from woocommerce_thankyou, which WooCommerce fires only for viewers allowed to
	 * see the order.
	 *
	 * @param string $content Rendered block content.
	 * @param array  $block   Parsed block.
	 * @return string
	 */
	public function place_in_additional_fields( $content, $block ) {
		if ( ! is_string( $content ) ) {
			return $content;
		}

		if ( 'woocommerce/order-confirmation-additional-fields-wrapper' === ( $block['blockName'] ?? '' ) ) {
			$pos = strrpos( $content, '</dl>' );
			if ( false !== $pos ) {
				return substr_replace( $content, self::SLOT_ROWS, $pos, 0 );
			}
			return $content . self::SLOT_SECTION;
		}

		if ( false === strpos( $content, self::SECTION_START ) ) {
			return $content;
		}
		$has_rows_slot    = false !== strpos( $content, self::SLOT_ROWS );
		$has_section_slot = false !== strpos( $content, self::SLOT_SECTION );
		if ( ! $has_rows_slot && ! $has_section_slot ) {
			return $content;
		}

		$start   = strpos( $content, self::SECTION_START );
		$end     = strpos( $content, self::SECTION_END, $start );
		$section = substr( $content, $start, $end + strlen( self::SECTION_END ) - $start );
		$content = str_replace( $section, '', $content );

		if ( $has_rows_slot ) {
			$rows_start = strpos( $section, self::ROWS_START ) + strlen( self::ROWS_START );
			$rows       = substr( $section, $rows_start, strpos( $section, self::ROWS_END ) - $rows_start );
			return str_replace( array( self::SLOT_ROWS, self::SLOT_SECTION ), array( $rows, '' ), $content );
		}
		return str_replace( self::SLOT_SECTION, $section, $content );
	}

	/**
	 * After the order details table.
	 *
	 * @param WC_Order $order Order.
	 */
	public function order_details( $order ) {
		if ( $order instanceof WC_Order ) {
			$this->print_html( $order );
		}
	}

	/**
	 * On the thank-you page, only when the order details table is not printed
	 * (Order Confirmation blocks); otherwise order_details() handles it.
	 *
	 * @param int $order_id Order id.
	 */
	public function thankyou( $order_id ) {
		if ( has_action( 'woocommerce_thankyou', 'woocommerce_order_details_table' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( $order instanceof WC_Order ) {
			$this->print_html( $order );
		}
	}

	/**
	 * In emails, HTML or plain text.
	 *
	 * @param WC_Order $order         Order.
	 * @param bool     $sent_to_admin Whether the email goes to the admin.
	 * @param bool     $plain_text    Whether the email is plain text.
	 */
	public function email( $order, $sent_to_admin = false, $plain_text = false ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$line = $this->formatter->format_order( $order, (bool) $sent_to_admin );
		if ( null === $line ) {
			return;
		}
		if ( $plain_text ) {
			echo "\n" . esc_html( $this->join( $line ) ) . "\n";
			return;
		}
		echo '<p class="jpds-delivery">' . wp_kses_post( $this->join_html( $line ) ) . '</p>';
	}

	/**
	 * Prints the delivery date/time once per order and request, as a bordered
	 * label/value list styled like WooCommerce's "Additional information" fields on
	 * the order confirmation page.
	 *
	 * @param WC_Order $order Order.
	 */
	private function print_html( WC_Order $order ) {
		if ( isset( $this->printed[ $order->get_id() ] ) ) {
			return;
		}
		$rows = $this->formatter->order_rows( $order );
		if ( empty( $rows ) ) {
			return;
		}
		$this->printed[ $order->get_id() ] = true;
		$this->enqueue_style();

		// HTML comments mark the section and its rows for place_in_additional_fields().
		echo self::SECTION_START . '<section class="woocommerce-jpds-delivery alignwide">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Constant HTML comment.
		echo '<h2 class="woocommerce-jpds-delivery__title wp-block-heading">' . esc_html__( 'Delivery details', 'japan-delivery-scheduler' ) . '</h2>';
		echo '<dl class="woocommerce-jpds-delivery__list">' . self::ROWS_START; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Constant HTML comment.
		foreach ( $rows as $row ) {
			echo '<dt>' . esc_html( $row['label'] ) . '</dt><dd>' . esc_html( $row['value'] ) . '</dd>';
		}
		echo self::ROWS_END . '</dl></section>' . self::SECTION_END; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Constant HTML comments.
	}

	/**
	 * Styles for the list (mirrors .wc-block-components-additional-fields-list on the
	 * order confirmation page, so it also looks right when that block is not on the page).
	 */
	private function enqueue_style() {
		if ( wp_style_is( 'jpds-order-display', 'enqueued' ) ) {
			return;
		}
		wp_register_style( 'jpds-order-display', false, array(), JPDS_VERSION );
		wp_enqueue_style( 'jpds-order-display' );
		$sep = 'var(--wc-separator-color,color-mix(in srgb,currentColor 20%,transparent))';
		wp_add_inline_style(
			'jpds-order-display',
			'.woocommerce-jpds-delivery{margin-block:48px 0}'
			. '.woocommerce-jpds-delivery__title{margin-block:0 16px;font-size:24px}'
			. '.woocommerce-jpds-delivery__list{border:1px solid ' . $sep . ';border-radius:4px;display:grid;grid-template-columns:1fr max-content;margin:0;padding:0}'
			. '.woocommerce-jpds-delivery__list dt,.woocommerce-jpds-delivery__list dd{box-sizing:border-box;margin:0;padding:16px;border-bottom:1px solid ' . $sep . '}'
			. '.woocommerce-jpds-delivery__list dt:last-of-type,.woocommerce-jpds-delivery__list dd:last-of-type{border-bottom:0}'
			. '.woocommerce-jpds-delivery__list dt{font-style:normal;font-weight:700}'
			. '.woocommerce-jpds-delivery__list dd{text-align:right}'
			. '@media screen and (max-width:768px){.woocommerce-jpds-delivery__list{display:block}'
			. '.woocommerce-jpds-delivery__list dt{border-bottom:0;padding-bottom:0}'
			. '.woocommerce-jpds-delivery__list dd{text-align:left;padding-top:0;border-bottom:1px solid ' . $sep . '}'
			. '.woocommerce-jpds-delivery__list dd:last-of-type{border-bottom:0}}'
		);
	}

	/**
	 * "Label: value" as plain text.
	 *
	 * @param array{label:string,value:string} $line Delivery line.
	 * @return string
	 */
	private function join( array $line ) {
		/* translators: 1: label such as "Preferred delivery date", 2: value. Japanese uses a full-width colon: %1$s：%2$s */
		return sprintf( __( '%1$s: %2$s', 'japan-delivery-scheduler' ), $line['label'], $line['value'] );
	}

	/**
	 * "Label: value" with the label in bold, escaped.
	 *
	 * @param array{label:string,value:string} $line Delivery line.
	 * @return string
	 */
	private function join_html( array $line ) {
		/* translators: 1: label such as "Preferred delivery date", 2: value. Japanese uses a full-width colon: %1$s：%2$s */
		return sprintf( __( '%1$s: %2$s', 'japan-delivery-scheduler' ), '<strong>' . esc_html( $line['label'] ) . '</strong>', esc_html( $line['value'] ) );
	}
}
