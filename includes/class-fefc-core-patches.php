<?php
/**
 * Small PHP-side changes to CartFlows, done through its hooks instead of editing its files.
 *
 * @package FunnelExtrasForCartFlows
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core patches.
 */
class FEFC_Core_Patches {

	/**
	 * Instance.
	 *
	 * @var FEFC_Core_Patches
	 */
	private static $instance;

	/**
	 * Post swapped in while the place order text is computed.
	 *
	 * @var WP_Post|null|false false when nothing was swapped.
	 */
	private $swapped_post = false;

	/**
	 * Get instance.
	 *
	 * @return FEFC_Core_Patches
	 */
	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {

		// Product options: meta keys, how they are saved, and the settings shown in the step editor.
		add_filter( 'cartflows_checkout_meta_options', array( $this, 'product_options_meta' ) );
		add_filter( 'cartflows_admin_save_meta_field_values', array( $this, 'save_product_options_data' ), 10, 4 );
		add_filter( 'cartflows_admin_checkout_meta_fields', array( $this, 'product_options_settings' ), 20, 3 );

		// Field editor: "Multiple Checkbox" fields get an Options box like select fields.
		add_filter( 'cartflows_admin_checkout_step_meta_fields', array( $this, 'multicheckbox_options_box' ), 20, 2 );
		add_filter( 'cartflows_admin_checkout_step_data', array( $this, 'multicheckbox_options_box_api' ), 20, 2 );

		// Choice fields store the option text (not 0, 1, 2) so orders show what the buyer picked.
		add_filter( 'sanitize_post_meta_wcf_field_order_billing', array( $this, 'options_as_text' ) );
		add_filter( 'sanitize_post_meta_wcf_field_order_shipping', array( $this, 'options_as_text' ) );

		// Place order button text during the order-review AJAX refresh.
		add_filter( 'woocommerce_order_button_text', array( $this, 'before_button_text' ), 98 );
		add_filter( 'woocommerce_order_button_text', array( $this, 'after_button_text' ), 100 );

		// Dashboard overview: add funnel insights (views, offer revenue, top funnels).
		add_action( 'wp_ajax_cartflows_get_all_flows_stats', array( $this, 'catch_flows_stats' ), 1 );
	}

	/**
	 * Default product options meta.
	 *
	 * @param array $fields checkout meta fields.
	 * @return array
	 */
	public function product_options_meta( $fields ) {

		$defaults = array(
			'wcf-enable-product-options'   => array(
				'default'  => 'no',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			),
			'wcf-product-options'          => array(
				'default'  => 'force-all',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			),
			'wcf-product-options-data'     => array(
				'default'  => array(),
				'sanitize' => 'FILTER_CARTFLOWS_CHECKOUT_PRODUCT_OPTIONS',
			),
			'wcf-product-opt-title'        => array(
				'default'  => __( 'Your Products', 'funnel-extras-for-cartflows' ),
				'sanitize' => 'FILTER_SANITIZE_STRING',
			),
			'wcf-your-products-position'   => array(
				'default'  => 'after-customer',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			),
			'wcf-product-options-quantity' => array(
				'default'  => 'no',
				'sanitize' => 'FILTER_SANITIZE_STRING',
			),
		);

		foreach ( $defaults as $key => $field ) {
			if ( ! isset( $fields[ $key ] ) ) {
				$fields[ $key ] = $field;
			}
		}

		return $fields;
	}

	/**
	 * Sanitize the per-product option data (keyed by checkout product unique_id).
	 *
	 * @param mixed  $value    value.
	 * @param int    $post_id  step id.
	 * @param string $key      meta key.
	 * @param string $sanitize sanitize type.
	 * @return mixed
	 */
	public function save_product_options_data( $value, $post_id, $key, $sanitize ) {

		if ( 'FILTER_CARTFLOWS_CHECKOUT_PRODUCT_OPTIONS' !== $sanitize ) {
			return $value;
		}

		$value = array();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- CartFlows checked the nonce before saving meta.
		if ( isset( $_POST[ $key ] ) && is_array( $_POST[ $key ] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			foreach ( wc_clean( wp_unslash( $_POST[ $key ] ) ) as $unique_id => $data ) {
				$value[ preg_replace( '/[^A-Za-z0-9_-]/', '', $unique_id ) ] = is_array( $data ) ? array_map( 'sanitize_text_field', $data ) : array();
			}
		}

		return $value;
	}

	/**
	 * Replace the "Upgrade to Pro" product options panel with the real settings.
	 *
	 * @param array $settings settings.
	 * @param int   $step_id  step id.
	 * @param array $options  options.
	 * @return array
	 */
	public function product_options_settings( $settings, $step_id, $options ) {

		if ( FEFC_Plugin::pro_is_active() || ! class_exists( 'Cartflows_Checkout_Product_Options', false ) ) {
			return $settings;
		}

		if ( isset( $settings['settings']['product-options'] ) ) {
			$settings['settings']['product-options']['fields'] = self::product_options_fields();
		} elseif ( isset( $settings['product-options'] ) ) {
			$settings['product-options']['fields'] = self::product_options_fields();
		}

		return $settings;
	}

	/**
	 * Product options settings fields.
	 *
	 * @return array
	 */
	public static function product_options_fields() {

		$enabled = array(
			'fields' => array(
				array(
					'name'     => 'wcf-enable-product-options',
					'operator' => '===',
					'value'    => 'yes',
				),
			),
		);

		return array(
			'wcf-enable-product-options'    => array(
				'type'         => 'toggle',
				'label'        => __( 'Enable Product Options', 'funnel-extras-for-cartflows' ),
				'name'         => 'wcf-enable-product-options',
				'is_fullwidth' => true,
			),
			'wcf-product-options'           => array(
				'type'       => 'radio',
				'label'      => __( 'Enable Conditions', 'funnel-extras-for-cartflows' ),
				'name'       => 'wcf-product-options',
				'options'    => array(
					array(
						'value' => 'force-all',
						'label' => __( 'Restrict user to purchase all products', 'funnel-extras-for-cartflows' ),
					),
					array(
						'value' => 'single-selection',
						'label' => __( 'Let user select one product from all options', 'funnel-extras-for-cartflows' ),
					),
					array(
						'value' => 'multiple-selection',
						'label' => __( 'Let user select multiple products from all options', 'funnel-extras-for-cartflows' ),
					),
				),
				'conditions' => $enabled,
			),
			'wcf-product-options-seperator' => array(
				'type'       => 'separator',
				'conditions' => $enabled,
			),
			'wcf-product-opt-title'         => array(
				'type'       => 'text',
				'label'      => __( 'Section Title', 'funnel-extras-for-cartflows' ),
				'name'       => 'wcf-product-opt-title',
				'conditions' => $enabled,
			),
			'wcf-your-products-position'    => array(
				'type'       => 'select',
				'label'      => __( 'Section Position', 'funnel-extras-for-cartflows' ),
				'name'       => 'wcf-your-products-position',
				'options'    => array(
					array(
						'value' => 'before-customer',
						'label' => __( 'Before Checkout Section', 'funnel-extras-for-cartflows' ),
					),
					array(
						'value' => 'after-customer',
						'label' => __( 'After Customer Details', 'funnel-extras-for-cartflows' ),
					),
					array(
						'value' => 'before-order',
						'label' => __( 'Before Order Review', 'funnel-extras-for-cartflows' ),
					),
				),
				'conditions' => $enabled,
			),
			'wcf-product-options-quantity'  => array(
				'type'         => 'toggle',
				'label'        => __( 'Allow Quantity Change', 'funnel-extras-for-cartflows' ),
				'name'         => 'wcf-product-options-quantity',
				'desc'         => __( 'Show + / - buttons so the buyer can change the quantity of each product.', 'funnel-extras-for-cartflows' ),
				'is_fullwidth' => true,
				'conditions'   => $enabled,
			),
			'product-option-doc'            => array(
				'type'       => 'doc',
				'conditions' => $enabled,
				'content'    => __( 'Use the "Default" column in the Products section to choose which products are pre-selected when the checkout page loads.', 'funnel-extras-for-cartflows' ),
			),
		);
	}

	/**
	 * Give "Multiple Checkbox" fields the same Options box as select / radio fields (step meta options).
	 *
	 * @param array $options step options.
	 * @param int   $step_id step id.
	 * @return array
	 */
	public function multicheckbox_options_box( $options, $step_id ) {
		foreach ( array( 'wcf_field_order_billing', 'wcf_field_order_shipping' ) as $group ) {
			if ( isset( $options[ $group ] ) && is_array( $options[ $group ] ) ) {
				$options[ $group ] = self::add_options_box( $options[ $group ] );
			}
		}
		return $options;
	}

	/**
	 * Same for the field lists the field editor reads (step API data).
	 *
	 * @param array $api_data step data.
	 * @param int   $step_id  step id.
	 * @return array
	 */
	public function multicheckbox_options_box_api( $api_data, $step_id ) {
		foreach ( array( 'billing_fields', 'shipping_fields' ) as $group ) {
			if ( isset( $api_data[ $group ]['fields'] ) && is_array( $api_data[ $group ]['fields'] ) ) {
				$api_data[ $group ]['fields'] = self::add_options_box( $api_data[ $group ]['fields'] );
			}
			if ( isset( $api_data['custom_fields'][ $group ]['fields'] ) && is_array( $api_data['custom_fields'][ $group ]['fields'] ) ) {
				$api_data['custom_fields'][ $group ]['fields'] = self::add_options_box( $api_data['custom_fields'][ $group ]['fields'] );
			}
		}
		return $api_data;
	}

	/**
	 * Add the Options text box to every multicheckbox field of a field list.
	 *
	 * @param array $fields fields (list or keyed by field id), each with type and field_options.
	 * @return array
	 */
	public static function add_options_box( $fields ) {

		foreach ( $fields as $key => $field ) {

			if ( ! is_array( $field ) || ! isset( $field['type'] ) || 'multicheckbox' !== $field['type'] || isset( $field['field_options']['select-options'] ) ) {
				continue;
			}

			// The input name is the field's own prefix, e.g. wcf_field_order_billing[billing_size][options].
			$label_name = isset( $field['field_options']['field-label']['name'] ) ? $field['field_options']['field-label']['name'] : '';
			if ( ! $label_name || '[label]' !== substr( $label_name, -7 ) ) {
				continue;
			}

			$value = isset( $field['options'] ) ? $field['options'] : '';
			if ( is_array( $value ) ) {
				$value = implode( '|', $value );
			}

			$fields[ $key ]['field_options']['select-options'] = array(
				'type'  => 'text',
				'label' => __( 'Options', 'funnel-extras-for-cartflows' ),
				'name'  => substr( $label_name, 0, -7 ) . '[options]',
				'value' => $value,
			);
		}

		return $fields;
	}

	/**
	 * Store choice field options as "text => text" instead of "0 => text".
	 *
	 * @param mixed $fields saved field list.
	 * @return mixed
	 */
	public function options_as_text( $fields ) {

		if ( ! is_array( $fields ) ) {
			return $fields;
		}

		foreach ( $fields as $key => $field ) {
			if ( empty( $field['options'] ) || ! is_array( $field['options'] ) ) {
				continue;
			}
			$values = array_values( $field['options'] );
			// Only lists CartFlows numbered 0..n; leave anything else as it is.
			if ( array_keys( $field['options'] ) === array_keys( $values ) ) {
				$fields[ $key ]['options'] = array_combine( $values, $values );
			}
		}

		return $fields;
	}

	/**
	 * During the order-review AJAX refresh get_the_ID() can be a product, not the checkout step,
	 * so CartFlows reads the button text from the wrong post. Point the global post at the step
	 * that posted the form while CartFlows computes the text (priority 99), then restore it.
	 *
	 * @param string $text button text.
	 * @return string
	 */
	public function before_button_text( $text ) {

		$this->swapped_post = false;

		if ( ! wp_doing_ajax() || ! class_exists( 'Cartflows_Woo_Hooks', false ) || ! isset( Cartflows_Woo_Hooks::$ajax_data['_wcf_checkout_id'] ) ) {
			return $text;
		}

		$checkout_id = intval( Cartflows_Woo_Hooks::$ajax_data['_wcf_checkout_id'] );

		if ( $checkout_id && get_the_ID() !== $checkout_id && 'cartflows_step' === get_post_type( $checkout_id ) ) {
			global $post;
			$this->swapped_post = $post;
			$post               = get_post( $checkout_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		return $text;
	}

	/**
	 * Restore the global post.
	 *
	 * @param string $text button text.
	 * @return string
	 */
	public function after_button_text( $text ) {

		if ( false !== $this->swapped_post ) {
			global $post;
			$post               = $this->swapped_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$this->swapped_post = false;
		}

		return $text;
	}

	/**
	 * CartFlows answers the dashboard stats request with wp_send_json_success() and has no filter,
	 * so catch its output and add the funnel insights before it is sent.
	 */
	public function catch_flows_stats() {

		if ( ! class_exists( 'Cartflows_Funnel_Insights', false ) || FEFC_Plugin::pro_is_active() ) {
			return;
		}

		ob_start();

		add_filter(
			'wp_die_ajax_handler',
			function () {
				return array( $this, 'send_flows_stats' );
			},
			99
		);
	}

	/**
	 * wp_die handler for the stats request: merge and send.
	 *
	 * @param string $message message.
	 * @param string $title   title.
	 * @param array  $args    args.
	 */
	public function send_flows_stats( $message = '', $title = '', $args = array() ) {

		$output = ob_get_clean();
		$data   = json_decode( (string) $output, true );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- CartFlows verified the request.
		if ( is_array( $data ) && ! empty( $data['success'] ) && isset( $data['data']['flow_stats'] ) && is_array( $data['data']['flow_stats'] ) ) {

			$insights = Cartflows_Funnel_Insights::get_instance();
			$from     = isset( $_POST['date_from'] ) ? sanitize_text_field( wp_unslash( $_POST['date_from'] ) ) : '';
			$to       = isset( $_POST['date_to'] ) ? sanitize_text_field( wp_unslash( $_POST['date_to'] ) ) : '';
			$stats    = $data['data']['flow_stats'];

			if ( ! isset( $stats['top_performing_funnels'] ) ) {
				$stats['top_performing_funnels'] = $insights->get_top_performing_funnels( $from, $to );
			}

			$data['data']['flow_stats'] = array_merge( $stats, $insights->get_dashboard_overview( $from, $to ) );
			$output                     = wp_json_encode( $data );
		}
		// phpcs:enable

		echo $output; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON response.

		_ajax_wp_die_handler( $message, $title, $args );
	}
}
