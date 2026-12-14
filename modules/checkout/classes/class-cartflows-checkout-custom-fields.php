<?php
/**
 * Checkout custom fields: add / delete custom billing & shipping fields from the Field Editor.
 *
 * @package CartFlows
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Custom checkout fields.
 *
 * Fields are stored the same way CartFlows Pro stores them, so the existing field editor,
 * frontend field handling and Pro (if installed later) keep working with them:
 * - wcf_fields_{billing|shipping}      : base field list (WooCommerce field args).
 * - wcf_field_order_{billing|shipping} : ordered/edited list saved by the field editor.
 */
class Cartflows_Checkout_Custom_Fields {

	/**
	 * Member Variable
	 *
	 * @var object instance
	 */
	private static $instance;

	/**
	 *  Initiator
	 */
	public static function get_instance() {
		if ( ! isset( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	public function __construct() {

		// CartFlows Pro ships its own custom field handling; let it take over when it is active.
		if ( _is_cartflows_pro() && 'Activated' === _is_cartflows_pro_license_activated() ) {
			return;
		}

		add_action( 'wp_ajax_cartflows_add_checkout_custom_field', array( $this, 'ajax_add_field' ) );
		add_action( 'wp_ajax_cartflows_delete_checkout_custom_field', array( $this, 'ajax_delete_field' ) );

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_editor_script' ), 999 );

		add_filter( 'woocommerce_form_field_hidden', array( $this, 'render_hidden_field' ), 10, 4 );
		add_filter( 'woocommerce_form_field_multicheckbox', array( $this, 'render_multicheckbox_field' ), 10, 4 );

		// Store the checked values as "a, b".
		add_filter( 'woocommerce_process_checkout_multicheckbox_field', array( $this, 'join_multiple_values' ) );

		add_action( 'cartflows_checkout_scripts', array( $this, 'add_frontend_styles' ) );

		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'display_billing_order_meta' ) );
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( $this, 'display_shipping_order_meta' ) );
		add_filter( 'woocommerce_email_order_meta_fields', array( $this, 'email_order_meta_fields' ), 10, 3 );
	}

	/**
	 * Load the field editor actions (add / remove) for the step editor.
	 */
	public function enqueue_editor_script() {

		if ( ! wp_script_is( 'wcf-editor-app', 'enqueued' ) ) {
			return;
		}

		$file = 'assets/js/custom-field-actions.js';

		// Loaded in the header so the filter is registered before the editor app renders.
		wp_enqueue_script(
			'wcf-custom-field-actions',
			FEFC_URL . 'modules/checkout/' . $file,
			array( 'wp-hooks', 'wp-i18n' ),
			CARTFLOWS_VER . '.' . filemtime( FEFC_DIR . 'modules/checkout/' . $file ),
			false
		);

		wp_localize_script(
			'wcf-custom-field-actions',
			'wcf_custom_fields',
			array(
				'ajax_url'     => admin_url( 'admin-ajax.php' ),
				'add_nonce'    => wp_create_nonce( 'cartflows_add_checkout_custom_field' ),
				'delete_nonce' => wp_create_nonce( 'cartflows_delete_checkout_custom_field' ),
			)
		);
	}

	/**
	 * Validate the common AJAX request data.
	 *
	 * @param string $nonce_action nonce action.
	 * @return int checkout step id.
	 */
	private function verify_request( $nonce_action ) {

		if ( ! current_user_can( 'cartflows_manage_flows_steps' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this action.', 'cartflows' ) ) );
		}

		if ( ! check_ajax_referer( $nonce_action, 'security', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Nonce validation failed', 'cartflows' ) ) );
		}

		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;

		if ( ! $post_id || CARTFLOWS_STEP_POST_TYPE !== get_post_type( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid step.', 'cartflows' ) ) );
		}

		return $post_id;
	}

	/**
	 * Updated field lists in the same shape the step editor loads them.
	 *
	 * @param int $post_id step id.
	 * @return array
	 */
	private function get_editor_fields( $post_id ) {

		$field_data = Cartflows_Checkout_Meta_Data::get_instance()->custom_fields_data( $post_id );

		return array(
			'billing_fields'  => $field_data['billing_fields'],
			'shipping_fields' => $field_data['shipping_fields'],
		);
	}

	/**
	 * Convert "a|b|c" to an options array keyed by the option text.
	 *
	 * @param string $options options string.
	 * @return array
	 */
	private function parse_options( $options ) {

		$options = array_filter( array_map( 'trim', explode( '|', $options ) ), 'strlen' );

		return empty( $options ) ? array() : array_combine( $options, $options );
	}

	/**
	 * AJAX: add a custom field.
	 */
	public function ajax_add_field() {

		$post_id = $this->verify_request( 'cartflows_add_checkout_custom_field' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in verify_request().
		$post = wp_unslash( $_POST );

		$add_to = isset( $post['add_to'] ) && 'shipping' === $post['add_to'] ? 'shipping' : 'billing';
		$type   = isset( $post['type'] ) ? sanitize_key( $post['type'] ) : 'text';
		$label  = isset( $post['label'] ) ? sanitize_text_field( $post['label'] ) : '';
		$key    = isset( $post['key'] ) ? sanitize_key( str_replace( ' ', '_', $post['key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$allowed_types = array( 'text', 'textarea', 'number', 'datetime', 'checkbox', 'radio', 'select', 'multicheckbox', 'hidden', 'file' );

		if ( ! in_array( $type, $allowed_types, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid field type.', 'cartflows' ) ) );
		}

		if ( '' === $label ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a field label.', 'cartflows' ) ) );
		}

		if ( '' === $key ) {
			$key = sanitize_key( str_replace( ' ', '_', $label ) );
		}

		// Field ids are stored without the billing_/shipping_ prefix in the form.
		$key  = preg_replace( '/^(billing|shipping)_/', '', $key );
		$name = $add_to . '_' . $key;

		$fields = Cartflows_Helper::get_checkout_fields( $add_to, $post_id );

		if ( isset( $fields[ $name ] ) ) {
			wp_send_json_error( array( 'message' => __( 'A field with this Field ID already exists.', 'cartflows' ) ) );
		}

		$text = function ( $field ) use ( $post ) {
			return isset( $post[ $field ] ) ? sanitize_text_field( $post[ $field ] ) : '';
		};

		$is_yes = function ( $field ) use ( $post ) {
			return isset( $post[ $field ] ) && wc_string_to_bool( $post[ $field ] );
		};

		$width = absint( $text( 'width' ) );

		$field_data = array(
			'type'          => $type,
			'label'         => $label,
			'placeholder'   => $text( 'placeholder' ),
			'class'         => array( 'form-row-wide' ),
			'label_class'   => array(),
			'show_in_email' => $is_yes( 'show_in_email' ),
			'required'      => $is_yes( 'required' ),
			'optimized'     => $is_yes( 'optimized' ),
			'custom'        => true,
			'enabled'       => true,
			'default'       => $text( 'default' ),
			'options'       => '',
			'width'         => in_array( $width, array( 33, 50, 100 ), true ) ? $width : 100,
			'name'          => $name,
			'key'           => $name,
		);

		switch ( $type ) {
			case 'select':
			case 'radio':
			case 'multicheckbox':
				$field_data['options'] = $this->parse_options( $text( 'options' ) );

				if ( empty( $field_data['options'] ) ) {
					wp_send_json_error( array( 'message' => __( 'Please add at least one option.', 'cartflows' ) ) );
				}
				break;

			case 'number':
				$field_data['custom_attributes'] = array_filter(
					array(
						'min' => $text( 'min' ),
						'max' => $text( 'max' ),
					),
					'strlen'
				);
				break;

			case 'datetime':
				$date_input = $text( 'date_input' );

				$field_data['type']              = in_array( $date_input, array( 'date', 'time', 'datetime-local' ), true ) ? $date_input : 'datetime-local';
				$field_data['default']           = '';
				$field_data['custom_attributes'] = array_filter(
					array(
						'min' => $text( 'min_date' ),
						'max' => $text( 'max_date' ),
					),
					'strlen'
				);
				break;

			case 'checkbox':
				$field_data['default'] = '1' === $field_data['default'] ? 1 : 0;
				break;

			case 'file':
				$field_data['file_size']           = $text( 'file_size' );
				$field_data['accepted_file_types'] = $text( 'accepted_file_types' );
				$field_data['placeholder']         = '';
				$field_data['default']             = '';
				break;
		}

		$fields[ $name ] = $field_data;
		update_post_meta( $post_id, 'wcf_fields_' . $add_to, $fields );

		// The frontend and editor read the ordered list when it exists, so append the field there too.
		$ordered = get_post_meta( $post_id, 'wcf_field_order_' . $add_to, true );

		if ( is_array( $ordered ) && ! empty( $ordered ) ) {
			$last_priority = 0;

			foreach ( $ordered as $ordered_field ) {
				$last_priority = max( $last_priority, isset( $ordered_field['priority'] ) ? intval( $ordered_field['priority'] ) : 0 );
			}

			$ordered[ $name ]             = $field_data;
			$ordered[ $name ]['priority'] = $last_priority + 10;

			update_post_meta( $post_id, 'wcf_field_order_' . $add_to, $ordered );
		}

		wp_send_json_success(
			array_merge(
				array(
					'message' => __( 'Custom field added.', 'cartflows' ),
					'add_to'  => $add_to,
				),
				$this->get_editor_fields( $post_id )
			)
		);
	}

	/**
	 * AJAX: delete a custom field.
	 */
	public function ajax_delete_field() {

		$post_id = $this->verify_request( 'cartflows_delete_checkout_custom_field' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in verify_request().
		$type = isset( $_POST['type'] ) && 'shipping' === $_POST['type'] ? 'shipping' : 'billing';
		$key  = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$deleted = false;

		foreach ( array( 'wcf_fields_', 'wcf_field_order_' ) as $meta_prefix ) {

			$fields = get_post_meta( $post_id, $meta_prefix . $type, true );

			// Only custom fields can be deleted; core fields are disabled instead.
			if ( is_array( $fields ) && isset( $fields[ $key ] ) && ! empty( $fields[ $key ]['custom'] ) ) {
				unset( $fields[ $key ] );
				update_post_meta( $post_id, $meta_prefix . $type, $fields );
				$deleted = true;
			}
		}

		if ( ! $deleted ) {
			wp_send_json_error( array( 'message' => __( 'Only custom fields can be deleted.', 'cartflows' ) ) );
		}

		wp_send_json_success(
			array_merge(
				array( 'message' => __( 'Custom field deleted.', 'cartflows' ) ),
				$this->get_editor_fields( $post_id )
			)
		);
	}

	/**
	 * Render a hidden checkout field (WooCommerce has no "hidden" field type).
	 *
	 * @param string $field field html.
	 * @param string $key   field key.
	 * @param array  $args  field args.
	 * @param string $value field value.
	 * @return string
	 */
	public function render_hidden_field( $field, $key, $args, $value ) {

		$value = '' === $value || null === $value ? ( isset( $args['default'] ) ? $args['default'] : '' ) : $value;

		return '<input type="hidden" id="' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '" class="input-hidden" />';
	}

	/**
	 * Selected values of a multi-value field: the posted/saved value, else the default.
	 *
	 * @param mixed $value saved value ("a, b") or array.
	 * @param array $args  field args.
	 * @return array
	 */
	private function get_selected_values( $value, $args ) {

		if ( is_array( $value ) ) {
			return array_map( 'strval', $value );
		}

		if ( null === $value || '' === $value ) {
			// Defaults may be written as "a|b" or "a, b".
			$value = isset( $args['default'] ) ? str_replace( '|', ',', (string) $args['default'] ) : '';
		}

		return array_filter( array_map( 'trim', explode( ',', (string) $value ) ), 'strlen' );
	}

	/**
	 * Wrap field markup the same way woocommerce_form_field() does for its own types.
	 *
	 * @param string $key   field key.
	 * @param array  $args  field args.
	 * @param string $input input markup.
	 * @param string $for   id the label points to ('' for groups).
	 * @return string
	 */
	private function wrap_field( $key, $args, $input, $for ) {

		$classes = isset( $args['class'] ) ? (array) $args['class'] : array();

		if ( ! empty( $args['required'] ) ) {
			$classes[]          = 'validate-required';
			$required_indicator = '&nbsp;<span class="required" aria-hidden="true">*</span>';
		} else {
			$required_indicator = '&nbsp;<span class="optional">(' . esc_html__( 'optional', 'woocommerce' ) . ')</span>';
		}

		$label = '';

		if ( ! empty( $args['label'] ) ) {
			$label_class = isset( $args['label_class'] ) ? implode( ' ', (array) $args['label_class'] ) : '';
			$label       = '<label' . ( $for ? ' for="' . esc_attr( $for ) . '"' : '' ) . ' class="' . esc_attr( $label_class ) . '">' . wp_kses_post( $args['label'] ) . $required_indicator . '</label>';
		}

		$description = ! empty( $args['description'] ) ? '<span class="description" id="' . esc_attr( $key ) . '-description" aria-hidden="true">' . wp_kses_post( $args['description'] ) . '</span>' : '';

		return sprintf(
			'<p class="form-row %1$s" id="%2$s" data-priority="%3$s">%4$s<span class="woocommerce-input-wrapper">%5$s</span>%6$s</p>',
			esc_attr( implode( ' ', array_unique( $classes ) ) ),
			esc_attr( $key . '_field' ),
			esc_attr( isset( $args['priority'] ) ? $args['priority'] : '' ),
			$label,
			$input,
			$description
		);
	}

	/**
	 * Render a group of checkboxes (several choices).
	 *
	 * @param string $field field html.
	 * @param string $key   field key.
	 * @param array  $args  field args.
	 * @param mixed  $value field value.
	 * @return string
	 */
	public function render_multicheckbox_field( $field, $key, $args, $value ) {

		$options  = ! empty( $args['options'] ) && is_array( $args['options'] ) ? $args['options'] : array();
		$selected = $this->get_selected_values( $value, $args );
		$input    = '';
		$index    = 0;

		foreach ( $options as $option_value => $option_text ) {
			$option_id = $key . '_' . $index++;

			$input .= '<label class="checkbox wcf-multicheckbox-option" for="' . esc_attr( $option_id ) . '">';
			$input .= '<input type="checkbox" class="input-checkbox" name="' . esc_attr( $key ) . '[]" id="' . esc_attr( $option_id ) . '" value="' . esc_attr( $option_value ) . '"' . checked( in_array( (string) $option_value, $selected, true ), true, false ) . ' /> ';
			$input .= esc_html( $option_text ) . '</label>';
		}

		$args['class']   = isset( $args['class'] ) ? (array) $args['class'] : array();
		$args['class'][] = 'wcf-multicheckbox-field';

		return $this->wrap_field( $key, $args, $input, '' );
	}

	/**
	 * Layout for the multi-value field types on the checkout page.
	 */
	public function add_frontend_styles() {

		$css = '
			.wcf-multicheckbox-field .woocommerce-input-wrapper { display: flex; flex-direction: column; gap: 8px; margin-top: 6px; }
			.wcf-multicheckbox-field label.wcf-multicheckbox-option { display: flex; align-items: center; gap: 6px; margin: 0; font-weight: 400; cursor: pointer; }
		';

		wp_add_inline_style( 'wcf-checkout-template', $css );
	}

	/**
	 * Store a multi-value checkout field as "a, b".
	 *
	 * @param mixed $value posted value.
	 * @return string
	 */
	public function join_multiple_values( $value ) {
		return is_array( $value ) ? implode( ', ', array_filter( wc_clean( $value ), 'strlen' ) ) : $value;
	}

	/**
	 * Custom fields of a checkout step for one address type.
	 *
	 * @param int    $checkout_id checkout step id.
	 * @param string $type        billing|shipping.
	 * @return array field key => field data.
	 */
	private function get_custom_fields( $checkout_id, $type ) {

		if ( ! $checkout_id || 'yes' !== get_post_meta( $checkout_id, 'wcf-custom-checkout-fields', true ) ) {
			return array();
		}

		$fields = get_post_meta( $checkout_id, 'wcf_field_order_' . $type, true );

		if ( empty( $fields ) ) {
			$fields = get_post_meta( $checkout_id, 'wcf_fields_' . $type, true );
		}

		if ( ! is_array( $fields ) ) {
			return array();
		}

		return array_filter(
			$fields,
			function ( $data ) {
				return ! empty( $data['custom'] );
			}
		);
	}

	/**
	 * Printable value of a custom field saved on the order.
	 *
	 * @param WC_Order $order order.
	 * @param string   $key   field key.
	 * @param array    $data  field data.
	 * @return string
	 */
	private function get_order_field_value( $order, $key, $data ) {

		$value = $order->get_meta( '_' . $key );

		// File uploads are stored without the leading underscore.
		if ( '' === $value ) {
			$value = $order->get_meta( $key );
		}

		if ( isset( $data['type'] ) && 'checkbox' === $data['type'] ) {
			return '' === $value ? '' : ( wc_string_to_bool( $value ) ? __( 'Yes', 'cartflows' ) : __( 'No', 'cartflows' ) );
		}

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Show custom field values in the admin order screen.
	 *
	 * @param WC_Order $order order.
	 * @param string   $type  billing|shipping.
	 */
	private function display_order_meta( $order, $type ) {

		foreach ( $this->get_custom_fields( $order->get_meta( '_wcf_checkout_id' ), $type ) as $key => $data ) {

			$value = $this->get_order_field_value( $order, $key, $data );

			if ( '' === $value ) {
				continue;
			}

			if ( isset( $data['type'] ) && 'file' === $data['type'] ) {
				$value = '<a href="' . esc_url( $value ) . '" target="_blank">' . esc_html( wp_basename( $value ) ) . '</a>';
			} else {
				$value = esc_html( $value );
			}

			echo '<p><strong>' . esc_html( $data['label'] ) . ':</strong> ' . $value . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
	}

	/**
	 * Billing custom fields on the admin order screen.
	 *
	 * @param WC_Order $order order.
	 */
	public function display_billing_order_meta( $order ) {
		$this->display_order_meta( $order, 'billing' );
	}

	/**
	 * Shipping custom fields on the admin order screen.
	 *
	 * @param WC_Order $order order.
	 */
	public function display_shipping_order_meta( $order ) {
		$this->display_order_meta( $order, 'shipping' );
	}

	/**
	 * Add custom fields marked "Show in Email" to order emails.
	 *
	 * @param array    $fields        email meta fields.
	 * @param bool     $sent_to_admin sent to admin.
	 * @param WC_Order $order         order.
	 * @return array
	 */
	public function email_order_meta_fields( $fields, $sent_to_admin, $order ) {

		if ( ! $order instanceof WC_Order ) {
			return $fields;
		}

		$checkout_id = $order->get_meta( '_wcf_checkout_id' );

		foreach ( array( 'billing', 'shipping' ) as $type ) {
			foreach ( $this->get_custom_fields( $checkout_id, $type ) as $key => $data ) {

				if ( empty( $data['show_in_email'] ) || ! wc_string_to_bool( $data['show_in_email'] ) ) {
					continue;
				}

				$value = $this->get_order_field_value( $order, $key, $data );

				if ( '' !== $value ) {
					$fields[ $key ] = array(
						'label' => $data['label'],
						'value' => $value,
					);
				}
			}
		}

		return $fields;
	}
}

Cartflows_Checkout_Custom_Fields::get_instance();
