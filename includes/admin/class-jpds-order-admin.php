<?php
/**
 * Order screen: edit box and orders list column.
 *
 * @package JapanDeliveryScheduler
 */

defined( 'ABSPATH' ) || exit;

/**
 * Lets the merchant change the preferred delivery date/time of an order (with an
 * order note) and shows them in the orders list. Works with HPOS and posts storage.
 */
class JPDS_Order_Admin {

	const FIELD_DATE = 'jpds_order_delivery_date';
	const FIELD_TIME = 'jpds_order_delivery_time';
	const COLUMN     = 'jpds_delivery';

	/**
	 * Settings store.
	 *
	 * @var JPDS_Settings
	 */
	private $settings;

	/**
	 * Date formatter.
	 *
	 * @var JPDS_Date_Formatter
	 */
	private $formatter;

	/**
	 * Time slot service.
	 *
	 * @var JPDS_Time_Slots
	 */
	private $time_slots;

	/**
	 * Constructor.
	 *
	 * @param JPDS_Settings       $settings   Settings store.
	 * @param JPDS_Date_Formatter $formatter  Date formatter.
	 * @param JPDS_Time_Slots     $time_slots Time slot service.
	 */
	public function __construct( JPDS_Settings $settings, JPDS_Date_Formatter $formatter, JPDS_Time_Slots $time_slots ) {
		$this->settings   = $settings;
		$this->formatter  = $formatter;
		$this->time_slots = $time_slots;

		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		// After WooCommerce's own order data save (priority 40).
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save' ), 50 );

		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_column' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_column_hpos' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_column_posts' ), 10, 2 );
	}

	/**
	 * Adds the edit box to the order screen (HPOS and posts).
	 *
	 * WooCommerce registers Order actions, Order attribution and Customer history as
	 * side/high before firing add_meta_boxes, so a side/high box added here lands
	 * right after Customer history (unless the merchant has rearranged the boxes).
	 */
	public function add_meta_box() {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box( 'jpds-delivery', __( 'Delivery Schedule', 'japan-delivery-scheduler' ), array( $this, 'render_meta_box' ), $screen, 'side', 'high' );
		}
	}

	/**
	 * Small style and Clear-button script for the edit box, on order screens only.
	 */
	public function enqueue() {
		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$order_ids = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$order_ids[] = wc_get_page_screen_id( 'shop-order' );
		}
		if ( ! $screen || ! in_array( $screen->id, $order_ids, true ) ) {
			return;
		}

		wp_register_style( 'jpds-order-admin', false, array(), JPDS_VERSION );
		wp_enqueue_style( 'jpds-order-admin' );
		wp_add_inline_style(
			'jpds-order-admin',
			'.jpds-order-box{display:grid;gap:4px}'
			. '.jpds-order-box__label{font-weight:600}'
			. '.jpds-order-box__label:not(:first-child){margin-top:6px}'
			. '.jpds-order-box__row{display:flex;gap:6px;align-items:center}'
			. '.jpds-order-box__row input[type=date]{flex:1 1 auto;min-width:0}'
			. '.jpds-order-box select{width:100%;max-width:none}'
		);

		wp_register_script( 'jpds-order-admin', false, array(), JPDS_VERSION, true );
		wp_enqueue_script( 'jpds-order-admin' );
		wp_add_inline_script(
			'jpds-order-admin',
			'document.addEventListener("click",function(e){var b=e.target.closest(".jpds-order-box__clear");if(b){var i=document.getElementById(b.dataset.target);if(i){i.value="";}}});'
		);
	}

	/**
	 * Renders the edit box.
	 *
	 * @param WP_Post|WC_Order $post_or_order Post (posts storage) or order (HPOS).
	 */
	public function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : $post_or_order;
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$date       = (string) $order->get_meta( JPDS_Checkout_Field::META_DATE );
		$time_id    = (string) $order->get_meta( JPDS_Checkout_Field::META_TIME );
		$time_label = (string) $order->get_meta( JPDS_Checkout_Field::META_TIME_LABEL );
		$slots      = $this->slot_choices( $time_id, $time_label );
		$show_time  = $this->time_slots->is_enabled() || '' !== $time_id;
		?>
		<div class="jpds-order-box">
			<label for="<?php echo esc_attr( self::FIELD_DATE ); ?>" class="jpds-order-box__label"><?php esc_html_e( 'Date', 'japan-delivery-scheduler' ); ?></label>
			<div class="jpds-order-box__row">
				<input type="date" id="<?php echo esc_attr( self::FIELD_DATE ); ?>" name="<?php echo esc_attr( self::FIELD_DATE ); ?>" value="<?php echo esc_attr( $date ); ?>">
				<button type="button" class="button jpds-order-box__clear" data-target="<?php echo esc_attr( self::FIELD_DATE ); ?>"><?php esc_html_e( 'Clear', 'japan-delivery-scheduler' ); ?></button>
			</div>
			<?php if ( $show_time ) : ?>
				<label for="<?php echo esc_attr( self::FIELD_TIME ); ?>" class="jpds-order-box__label"><?php esc_html_e( 'Time', 'japan-delivery-scheduler' ); ?></label>
				<select id="<?php echo esc_attr( self::FIELD_TIME ); ?>" name="<?php echo esc_attr( self::FIELD_TIME ); ?>">
					<option value=""><?php echo esc_html( $this->settings->get_unspecified_label( 'time' ) ); ?></option>
					<?php foreach ( $slots as $id => $label ) : ?>
						<option value="<?php echo esc_attr( (string) $id ); ?>" <?php selected( (string) $id, $time_id ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			<?php endif; ?>
			<input type="hidden" name="jpds_order_delivery_present" value="1">
		</div>
		<?php
	}

	/**
	 * Saves the edit box and records changes as an order note.
	 *
	 * WooCommerce has verified its woocommerce_meta_nonce before firing this hook.
	 *
	 * @param int $order_id Order id.
	 */
	public function save( $order_id ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified by WooCommerce (woocommerce_meta_nonce) before this hook.
		if ( empty( $_POST['jpds_order_delivery_present'] ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$new_date = isset( $_POST[ self::FIELD_DATE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD_DATE ] ) ) : '';
		$has_time = isset( $_POST[ self::FIELD_TIME ] );
		$new_time = $has_time ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD_TIME ] ) ) : '';
		// phpcs:enable

		$old_date       = (string) $order->get_meta( JPDS_Checkout_Field::META_DATE );
		$old_time       = (string) $order->get_meta( JPDS_Checkout_Field::META_TIME );
		$old_time_label = (string) $order->get_meta( JPDS_Checkout_Field::META_TIME_LABEL );
		$notes          = array();

		if ( '' !== $new_date && ! JPDS_Settings::is_valid_date( $new_date ) ) {
			$new_date = $old_date;
		}
		if ( $new_date !== $old_date ) {
			if ( '' === $new_date ) {
				$order->delete_meta_data( JPDS_Checkout_Field::META_DATE );
			} else {
				$order->update_meta_data( JPDS_Checkout_Field::META_DATE, $new_date );
			}
			$notes[] = sprintf(
				/* translators: 1: previous date, 2: new date. */
				__( 'Preferred delivery date changed from %1$s to %2$s.', 'japan-delivery-scheduler' ),
				$this->date_text( $old_date ),
				$this->date_text( $new_date )
			);
		}

		if ( $has_time && $new_time !== $old_time ) {
			$slots     = $this->slot_choices( $old_time, $old_time_label );
			$new_label = '';
			if ( '' === $new_time ) {
				$order->delete_meta_data( JPDS_Checkout_Field::META_TIME );
				$order->delete_meta_data( JPDS_Checkout_Field::META_TIME_LABEL );
			} elseif ( isset( $slots[ $new_time ] ) ) {
				$new_label = (string) $this->time_slots->get_label( $new_time );
				$order->update_meta_data( JPDS_Checkout_Field::META_TIME, $new_time );
				$order->update_meta_data( JPDS_Checkout_Field::META_TIME_LABEL, $new_label );
			} else {
				$new_time = $old_time;
			}
			if ( $new_time !== $old_time ) {
				$notes[] = sprintf(
					/* translators: 1: previous time slot, 2: new time slot. */
					__( 'Preferred delivery time changed from %1$s to %2$s.', 'japan-delivery-scheduler' ),
					'' !== $old_time ? $old_time_label : $this->settings->get_unspecified_label( 'time' ),
					'' !== $new_time ? $new_label : $this->settings->get_unspecified_label( 'time' )
				);
			}
		}

		if ( ! empty( $notes ) ) {
			$order->save();
			$order->add_order_note( implode( "\n", $notes ), 0, true );
		}
	}

	/**
	 * Adds the column after the status column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_column( $columns ) {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$out[ self::COLUMN ] = __( 'Preferred delivery', 'japan-delivery-scheduler' );
			}
		}
		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out[ self::COLUMN ] = __( 'Preferred delivery', 'japan-delivery-scheduler' );
		}
		return $out;
	}

	/**
	 * Column cell, HPOS list.
	 *
	 * @param string   $column Column id.
	 * @param WC_Order $order  Order.
	 */
	public function render_column_hpos( $column, $order ) {
		if ( self::COLUMN === $column && $order instanceof WC_Order ) {
			$this->render_cell( $order );
		}
	}

	/**
	 * Column cell, posts list.
	 *
	 * @param string $column  Column id.
	 * @param int    $post_id Order id.
	 */
	public function render_column_posts( $column, $post_id ) {
		if ( self::COLUMN !== $column ) {
			return;
		}
		$order = wc_get_order( $post_id );
		if ( $order instanceof WC_Order ) {
			$this->render_cell( $order );
		}
	}

	/**
	 * Two lines: date, then time slot; a dash when neither is set.
	 *
	 * @param WC_Order $order Order.
	 */
	private function render_cell( WC_Order $order ) {
		$date  = (string) $order->get_meta( JPDS_Checkout_Field::META_DATE );
		$label = (string) $order->get_meta( JPDS_Checkout_Field::META_TIME_LABEL );
		if ( '' === $date && '' === $label ) {
			echo '&ndash;';
			return;
		}
		if ( '' !== $date ) {
			echo esc_html( $this->formatter->format_admin( $date ) );
		}
		if ( '' !== $label ) {
			echo ( '' !== $date ? '<br>' : '' ) . esc_html( $label );
		}
	}

	/**
	 * Current slots plus the order's own slot if it has since been removed from settings.
	 *
	 * @param string $current_id    Slot id stored on the order.
	 * @param string $current_label Slot label stored on the order.
	 * @return array<string, string> id => label.
	 */
	private function slot_choices( $current_id, $current_label ) {
		$choices = array();
		foreach ( $this->time_slots->get_slots() as $slot ) {
			$choices[ (string) $slot['id'] ] = (string) $slot['label'];
		}
		if ( '' !== $current_id && ! isset( $choices[ $current_id ] ) ) {
			/* translators: %s: time slot label stored on the order. */
			$choices[ $current_id ] = sprintf( __( '%s (removed)', 'japan-delivery-scheduler' ), $current_label );
		}
		return $choices;
	}

	/**
	 * Formatted date or the "not specified" label.
	 *
	 * @param string $date Date in Y-m-d or empty.
	 * @return string
	 */
	private function date_text( $date ) {
		return '' !== $date ? $this->formatter->format_admin( $date ) : $this->settings->get_unspecified_label( 'date' );
	}
}
