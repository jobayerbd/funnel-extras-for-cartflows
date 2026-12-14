<?php
/**
 * Upsell / downsell offer steps.
 *
 * Offers are shown after checkout for orders paid with an offline method (cash on delivery, bank transfer,
 * cheque) or free orders. Accepting an offer adds its product to the main order. Orders paid online skip the
 * offers and go straight to the thank you step, because charging them again needs gateway specific code.
 *
 * Meta keys follow CartFlows Pro (wcf-offer-product, wcf-offer-quantity, wcf-offer-discount,
 * wcf-offer-discount-value, wcf-offer-flat-shipping-value, wcf-yes-next-step, wcf-no-next-step, ...) so
 * steps keep working if Pro is installed later.
 *
 * @package CartFlows
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Offer steps.
 */
class Cartflows_Mod_Offer {

	/**
	 * Order item meta: step id the item was accepted on.
	 */
	const ITEM_STEP = '_wcf_offer_step_id';

	/**
	 * Order item meta: upsell|downsell.
	 */
	const ITEM_TYPE = '_wcf_offer_type';

	/**
	 * Offline payment methods that can take an offer without a new payment.
	 *
	 * @var string[]
	 */
	private $offline_methods = array( 'cod', 'bacs', 'cheque' );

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

		// CartFlows Pro (plus / pro plan) ships its own offers.
		if ( self::is_pro_handling() ) {
			return;
		}

		foreach ( array( 'upsell', 'downsell' ) as $type ) {
			add_filter( "cartflows_admin_{$type}_step_default_meta_fields", array( $this, 'meta_fields' ), 10, 2 );
			add_filter( "cartflows_admin_{$type}_step_meta_fields", array( $this, 'prepare_editor_options' ), 10, 2 );
			add_filter( "cartflows_admin_{$type}_step_meta_settings", array( $this, 'editor_settings' ), 10, 2 );
		}

		add_filter( 'cartflows_admin_save_meta_field_values', array( $this, 'sanitize_meta' ), 10, 4 );
		add_filter( 'cartflows_admin_flows_step_data', array( $this, 'add_offer_step_data' ) );
		add_action( 'cartflows_after_create_step', array( $this, 'default_step_content' ), 10, 2 );

		// Frontend.
		add_filter( 'cartflows_checkout_next_step_id', array( $this, 'checkout_next_step' ), 10, 3 );
		add_action( 'template_redirect', array( $this, 'maybe_skip_offer_page' ), 5 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend' ) );
		add_action( 'init', array( $this, 'register_shortcodes' ) );

		add_action( 'wp_ajax_wcf_mod_offer_action', array( $this, 'ajax_offer_action' ) );
		add_action( 'wp_ajax_nopriv_wcf_mod_offer_action', array( $this, 'ajax_offer_action' ) );

		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hide_item_meta' ) );
		add_action( 'woocommerce_after_order_itemmeta', array( $this, 'admin_item_badge' ), 10, 2 );
	}

	/**
	 * Whether CartFlows Pro provides offers.
	 *
	 * @return bool
	 */
	public static function is_pro_handling() {
		return _is_cartflows_pro() && function_exists( 'is_wcf_pro_plan' ) && is_wcf_pro_plan() && 'Activated' === _is_cartflows_pro_license_activated();
	}

	/**
	 * Is the step an offer step.
	 *
	 * @param int $step_id step id.
	 * @return string upsell|downsell|''
	 */
	public static function offer_type( $step_id ) {
		$type = get_post_meta( $step_id, 'wcf-step-type', true );
		return in_array( $type, array( 'upsell', 'downsell' ), true ) ? $type : '';
	}

	/*
	================================== Meta & editor =================================
	*/

	/**
	 * Offer step meta fields.
	 *
	 * @param array $fields fields.
	 * @param int   $step_id step id.
	 * @return array
	 */
	public function meta_fields( $fields, $step_id ) {

		$text = 'FILTER_SANITIZE_STRING';

		return array_merge(
			is_array( $fields ) ? $fields : array(),
			array(
				'wcf-offer-product'             => array(
					'default'  => array(),
					'sanitize' => 'FILTER_CARTFLOWS_MOD_OFFER_PRODUCT',
				),
				'wcf-offer-quantity'            => array(
					'default'  => 1,
					'sanitize' => 'FILTER_SANITIZE_NUMBER_INT',
				),
				'wcf-offer-discount'            => array(
					'default'  => '',
					'sanitize' => $text,
				),
				'wcf-offer-discount-value'      => array(
					'default'  => '',
					'sanitize' => $text,
				),
				'wcf-offer-flat-shipping-value' => array(
					'default'  => '',
					'sanitize' => $text,
				),
				'wcf-yes-next-step'             => array(
					'default'  => '0',
					'sanitize' => $text,
				),
				'wcf-no-next-step'              => array(
					'default'  => '0',
					'sanitize' => $text,
				),
				'wcf-skip-offer'                => array(
					'default'  => 'no',
					'sanitize' => $text,
				),
				'wcf-disable-step'              => array(
					'default'  => 'no',
					'sanitize' => $text,
				),
				'wcf-step-note'                 => array(
					'default'  => '',
					'sanitize' => $text,
				),
				'wcf-offer-order-process-text'  => array(
					'default'  => __( 'Processing order…', 'cartflows' ),
					'sanitize' => $text,
				),
				'wcf-offer-order-success-text'  => array(
					'default'  => __( 'Product added successfully. Redirecting…', 'cartflows' ),
					'sanitize' => $text,
				),
				'wcf-offer-order-failure-text'  => array(
					'default'  => __( 'Oops! Unable to process the offer. Redirecting…', 'cartflows' ),
					'sanitize' => $text,
				),
				'wcf-offer-order-success-note'  => array(
					/* translators: %s: product name */
					'default'  => __( 'Offer accepted: %s added to the order.', 'cartflows' ),
					'sanitize' => $text,
				),
			)
		);
	}

	/**
	 * Sanitizers used by the offer fields.
	 *
	 * @param mixed  $value    meta value.
	 * @param int    $post_id  step id.
	 * @param string $key      meta key.
	 * @param string $sanitize sanitize type.
	 * @return mixed
	 */
	public function sanitize_meta( $value, $post_id, $key, $sanitize ) {

		if ( 'FILTER_CARTFLOWS_MOD_OFFER_PRODUCT' !== $sanitize ) {
			return $value;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by MetaOps::save_meta_fields().
		$raw = isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$ids = array_values( array_filter( array_map( 'absint', (array) $raw ) ) );

		return empty( $ids ) ? array() : array( (string) $ids[0] );
	}

	/**
	 * Offer product id of a step.
	 *
	 * @param int $step_id step id.
	 * @return int
	 */
	public function get_offer_product_id( $step_id ) {
		$product = get_post_meta( $step_id, 'wcf-offer-product', true );
		$product = is_array( $product ) ? reset( $product ) : $product;
		return absint( $product );
	}

	/**
	 * The editor's product panel expects the product as { value, label, img_url, original_price }.
	 *
	 * @param array $options step options.
	 * @param int   $step_id step id.
	 * @return array
	 */
	public function prepare_editor_options( $options, $step_id ) {

		// "0" is the "Default (next step in the funnel)" option of the redirect selects.
		foreach ( array( 'wcf-yes-next-step', 'wcf-no-next-step' ) as $key ) {
			if ( empty( $options[ $key ] ) ) {
				$options[ $key ] = '0';
			}
		}

		$product = wc_get_product( $this->get_offer_product_id( $step_id ) );

		$options['wcf-offer-product'] = $product ? array(
			'value'          => (string) $product->get_id(),
			'label'          => html_entity_decode( wp_strip_all_tags( $product->get_formatted_name() ), ENT_QUOTES, 'UTF-8' ),
			'img_url'        => wp_get_attachment_image_url( $product->get_image_id(), 'thumbnail' ),
			'original_price' => $product->get_price(),
		) : array();

		return $options;
	}

	/**
	 * Steps the visitor can be sent to from an offer: later steps of the same funnel.
	 *
	 * @param int $step_id step id.
	 * @return array options for a select field.
	 */
	private function get_next_step_options( $step_id ) {

		$flow_id = absint( get_post_meta( $step_id, 'wcf-flow-id', true ) );
		$steps   = get_post_meta( $flow_id, 'wcf-steps', true );
		$labels  = array(
			'upsell'   => __( 'Upsell', 'cartflows' ),
			'downsell' => __( 'Downsell', 'cartflows' ),
			'thankyou' => __( 'Thank You', 'cartflows' ),
			'optin'    => __( 'Optin', 'cartflows' ),
		);

		$options = array(
			array(
				'value' => '0',
				'label' => __( 'Default (next step in the funnel)', 'cartflows' ),
			),
		);

		foreach ( is_array( $steps ) ? $steps : array() as $step ) {
			if ( intval( $step['id'] ) !== intval( $step_id ) && isset( $labels[ $step['type'] ] ) ) {
				$options[] = array(
					'value' => (string) $step['id'],
					'label' => $labels[ $step['type'] ] . ': ' . html_entity_decode( get_the_title( $step['id'] ), ENT_QUOTES, 'UTF-8' ),
				);
			}
		}

		return $options;
	}

	/**
	 * Editor tabs and fields of offer steps.
	 *
	 * @param array $settings settings.
	 * @param int   $step_id  step id.
	 * @return array
	 */
	public function editor_settings( $settings, $step_id ) {

		$type    = self::offer_type( $step_id );
		$prefix  = 'downsell' === $type ? 'wcf-down-offer' : 'wcf-up-offer';
		$options = $this->get_options( $step_id );

		$next_steps = $this->get_next_step_options( $step_id );

		$tabs = array(
			'products' => array(
				'title'    => __( 'Products', 'cartflows' ),
				'id'       => 'products',
				'class'    => '',
				'icon'     => 'dashicons-format-aside',
				'priority' => 20,
			),
			'settings' => array(
				'title'    => __( 'Settings', 'cartflows' ),
				'id'       => 'settings',
				'class'    => '',
				'icon'     => 'dashicons-format-aside',
				'priority' => 70,
			),
		);

		$page_settings = array(
			'settings' => array(
				'product' => array(
					'title'    => __( 'Product', 'cartflows' ),
					'priority' => 20,
					'fields'   => array(
						'skip-offer-settings' => array(
							'type'         => 'toggle',
							'name'         => 'wcf-skip-offer',
							'label'        => __( 'Skip Offer', 'cartflows' ),
							'desc'         => __( 'Skip this offer if the order already contains the offered product.', 'cartflows' ),
							'is_fullwidth' => true,
						),
					),
				),
			),
		);

		$readonly = function ( $label, $value ) {
			return array(
				'type'          => 'text',
				'label'         => $label,
				'value'         => $value,
				'readonly'      => true,
				'display_align' => 'vertical',
			);
		};

		$sections = array(
			'shortcodes'              => array(
				'title'    => __( 'Shortcodes', 'cartflows' ),
				'slug'     => 'shortcodes',
				'priority' => 10,
				'fields'   => array(
					'offer-accept-link' => $readonly( __( 'Accept Offer Link', 'cartflows' ), wcf()->utils->get_linking_url( array( 'class' => $prefix . '-yes' ) ) ),
					'offer-reject-link' => $readonly( __( 'Decline Offer Link', 'cartflows' ), wcf()->utils->get_linking_url( array( 'class' => $prefix . '-no' ) ) ),
					'offer-buttons'     => $readonly( __( 'Accept / Decline Buttons', 'cartflows' ), '[cartflows_offer_link_yes] [cartflows_offer_link_no]' ),
					'product-title'     => $readonly( __( 'Product Title', 'cartflows' ), '[cartflows_offer_product_title]' ),
					'product-price'     => $readonly( __( 'Product Price', 'cartflows' ), '[cartflows_offer_product_price]' ),
					'product-image'     => $readonly( __( 'Product Image', 'cartflows' ), '[cartflows_offer_product_image]' ),
					'product-desc'      => $readonly( __( 'Product Description', 'cartflows' ), '[cartflows_offer_product_desc]' ),
					'product-short'     => $readonly( __( 'Product Short Description', 'cartflows' ), '[cartflows_offer_product_short_desc]' ),
				),
			),
			'conditional-redirection' => array(
				'title'    => __( 'Conditional Redirection', 'cartflows' ),
				'slug'     => 'conditional_redirection',
				'priority' => 20,
				'fields'   => array(
					'offer-yes-next-step' => array(
						'type'          => 'select',
						'label'         => __( 'Offer - Yes Next Step', 'cartflows' ),
						'name'          => 'wcf-yes-next-step',
						'value'         => $options['wcf-yes-next-step'],
						'options'       => $next_steps,
						'display_align' => 'vertical',
						'tooltip'       => __( 'Where to send the buyer after accepting. By default the following downsell is skipped.', 'cartflows' ),
					),
					'offer-no-next-step'  => array(
						'type'          => 'select',
						'label'         => __( 'Offer - No Next Step', 'cartflows' ),
						'name'          => 'wcf-no-next-step',
						'value'         => $options['wcf-no-next-step'],
						'options'       => $next_steps,
						'display_align' => 'vertical',
						'tooltip'       => __( 'Where to send the buyer after declining. By default the next step (for example a downsell).', 'cartflows' ),
					),
				),
			),
			'offer-texts'             => array(
				'title'    => __( 'Offer Messages', 'cartflows' ),
				'slug'     => 'offer_texts',
				'priority' => 30,
				'fields'   => array(
					'offer-process-text' => array(
						'type'          => 'text',
						'label'         => __( 'Offer Processing', 'cartflows' ),
						'name'          => 'wcf-offer-order-process-text',
						'value'         => $options['wcf-offer-order-process-text'],
						'display_align' => 'vertical',
					),
					'offer-success-text' => array(
						'type'          => 'text',
						'label'         => __( 'Offer Success', 'cartflows' ),
						'name'          => 'wcf-offer-order-success-text',
						'value'         => $options['wcf-offer-order-success-text'],
						'display_align' => 'vertical',
					),
					'offer-failure-text' => array(
						'type'          => 'text',
						'label'         => __( 'Offer Failure', 'cartflows' ),
						'name'          => 'wcf-offer-order-failure-text',
						'value'         => $options['wcf-offer-order-failure-text'],
						'display_align' => 'vertical',
					),
					'offer-success-note' => array(
						'type'          => 'text',
						'label'         => __( 'Order Note', 'cartflows' ),
						'name'          => 'wcf-offer-order-success-note',
						'value'         => $options['wcf-offer-order-success-note'],
						'display_align' => 'vertical',
						'tooltip'       => __( 'Added to the order when the offer is accepted. %s is replaced with the product name.', 'cartflows' ),
					),
				),
			),
			'general'                 => array(
				'title'    => __( 'General', 'cartflows' ),
				'slug'     => 'general',
				'priority' => 40,
				'fields'   => array(
					'slug'                    => array(
						'type'          => 'text',
						'name'          => 'step_post_name',
						'label'         => __( 'Step Slug', 'cartflows' ),
						'value'         => get_post_field( 'post_name', $step_id ),
						'display_align' => 'vertical',
					),
					'wcf-disable-step-toggle' => array(
						'type'         => 'toggle',
						'label'        => __( 'Disable Step', 'cartflows' ),
						'name'         => 'wcf-disable-step',
						'value'        => $options['wcf-disable-step'],
						'is_fullwidth' => true,
					),
					'step-note'               => array(
						'type'          => 'textarea',
						'name'          => 'wcf-step-note',
						'label'         => __( 'Step Note', 'cartflows' ),
						'value'         => $options['wcf-step-note'],
						'display_align' => 'vertical',
					),
				),
			),
		);

		return array(
			'tabs'          => $tabs,
			'page_settings' => $page_settings,
			'settings'      => array( 'settings' => $sections ),
		);
	}

	/**
	 * Accept / decline destinations for the funnel view ("Offer Accepted" / "Offer Rejected" badges and canvas).
	 *
	 * @param array $steps steps.
	 * @return array
	 */
	public function add_offer_step_data( $steps ) {

		foreach ( $steps as $index => $step ) {

			if ( ! isset( $step['type'] ) || ! in_array( $step['type'], array( 'upsell', 'downsell' ), true ) ) {
				continue;
			}

			$step_id = intval( $step['id'] );
			$yes     = $this->resolve_next_step( $step_id, 'yes' );
			$no      = $this->resolve_next_step( $step_id, 'no' );

			$steps[ $index ]['offer_yes_step_id']   = $yes;
			$steps[ $index ]['offer_no_step_id']    = $no;
			$steps[ $index ]['offer_yes_next_step'] = $yes ? html_entity_decode( get_the_title( $yes ), ENT_QUOTES, 'UTF-8' ) : __( 'Thank You page', 'cartflows' );
			$steps[ $index ]['offer_no_next_step']  = $no ? html_entity_decode( get_the_title( $no ), ENT_QUOTES, 'UTF-8' ) : __( 'Thank You page', 'cartflows' );
		}

		return $steps;
	}

	/**
	 * Starting content for a new, empty offer step.
	 *
	 * @param int    $step_id   step id.
	 * @param string $step_type step type.
	 */
	public function default_step_content( $step_id, $step_type ) {

		if ( ! in_array( $step_type, array( 'upsell', 'downsell' ), true ) || '' !== trim( get_post_field( 'post_content', $step_id ) ) ) {
			return;
		}

		$heading = 'downsell' === $step_type ? __( 'Wait! Here is a special deal just for you', 'cartflows' ) : __( 'Wait! Your order is not complete yet', 'cartflows' );

		$content = '<!-- wp:heading {"textAlign":"center"} --><h2 class="wp-block-heading has-text-align-center">' . esc_html( $heading ) . '</h2><!-- /wp:heading -->'
			. "\n" . '<!-- wp:shortcode -->[cartflows_offer_product_image]<!-- /wp:shortcode -->'
			. "\n" . '<!-- wp:shortcode -->[cartflows_offer_product_title]<!-- /wp:shortcode -->'
			. "\n" . '<!-- wp:shortcode -->[cartflows_offer_product_price]<!-- /wp:shortcode -->'
			. "\n" . '<!-- wp:shortcode -->[cartflows_offer_product_short_desc]<!-- /wp:shortcode -->'
			. "\n" . '<!-- wp:shortcode -->[cartflows_offer_link_yes] [cartflows_offer_link_no]<!-- /wp:shortcode -->';

		wp_update_post(
			array(
				'ID'           => $step_id,
				'post_content' => $content,
			)
		);
	}

	/**
	 * Offer step options with defaults.
	 *
	 * @param int $step_id step id.
	 * @return array
	 */
	public function get_options( $step_id ) {

		$options = array();

		foreach ( $this->meta_fields( array(), $step_id ) as $key => $field ) {
			$stored          = get_post_meta( $step_id, $key, true );
			$options[ $key ] = ( '' === $stored || false === $stored ) ? $field['default'] : $stored;
		}

		return $options;
	}

	/**
	 * One offer step option.
	 *
	 * @param int    $step_id step id.
	 * @param string $key     meta key.
	 * @return mixed
	 */
	public function get_option( $step_id, $key ) {
		$options = $this->get_options( $step_id );
		return isset( $options[ $key ] ) ? $options[ $key ] : '';
	}

	/*
	================================== Flow routing ==================================
	*/

	/**
	 * Steps of the funnel a step belongs to.
	 *
	 * @param int $step_id step id.
	 * @return array
	 */
	private function get_flow_steps( $step_id ) {
		$flow_id = absint( get_post_meta( $step_id, 'wcf-flow-id', true ) );
		$steps   = get_post_meta( $flow_id, 'wcf-steps', true );
		return is_array( $steps ) ? array_values( $steps ) : array();
	}

	/**
	 * Is a step usable (exists and not disabled).
	 *
	 * @param int $step_id step id.
	 * @return bool
	 */
	private function is_step_active( $step_id ) {
		return $step_id && 'publish' === get_post_status( $step_id ) && 'yes' !== get_post_meta( $step_id, 'wcf-disable-step', true );
	}

	/**
	 * Where an offer sends the buyer.
	 *
	 * Defaults: accept skips the downsells right after the step; decline goes to the next step.
	 *
	 * @param int    $step_id offer step id.
	 * @param string $action  yes|no.
	 * @return int step id, 0 when nothing follows.
	 */
	public function resolve_next_step( $step_id, $action ) {

		$chosen = absint( get_post_meta( $step_id, 'yes' === $action ? 'wcf-yes-next-step' : 'wcf-no-next-step', true ) );

		if ( $chosen && $this->is_step_active( $chosen ) ) {
			return $chosen;
		}

		$steps = $this->get_flow_steps( $step_id );
		$found = false;

		foreach ( $steps as $step ) {

			if ( ! $found ) {
				$found = intval( $step['id'] ) === intval( $step_id );
				continue;
			}

			if ( 'yes' === $action && 'downsell' === $step['type'] ) {
				continue;
			}

			if ( $this->is_step_active( intval( $step['id'] ) ) ) {
				return intval( $step['id'] );
			}
		}

		return 0;
	}

	/**
	 * Can the order take offers.
	 *
	 * @param WC_Order $order order.
	 * @return bool
	 */
	public function order_can_take_offers( $order ) {

		if ( ! $order instanceof WC_Order || $order->has_status( array( 'cancelled', 'refunded', 'failed' ) ) ) {
			return false;
		}

		$offline = $order->get_total() <= 0 || in_array( $order->get_payment_method(), $this->offline_methods, true );

		return (bool) apply_filters( 'cartflows_mod_order_can_take_offers', $offline, $order );
	}

	/**
	 * Should the order see this offer step.
	 *
	 * @param int      $step_id step id.
	 * @param WC_Order $order   order.
	 * @return bool
	 */
	private function should_show_offer( $step_id, $order ) {

		$product = wc_get_product( $this->get_offer_product_id( $step_id ) );

		if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return false;
		}

		if ( $order->get_meta( '_wcf_offer_status_' . $step_id ) ) {
			return false;
		}

		if ( 'yes' === get_post_meta( $step_id, 'wcf-skip-offer', true ) ) {
			foreach ( $order->get_items() as $item ) {
				if ( in_array( $product->get_id(), array( $item->get_product_id(), $item->get_variation_id() ), true ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Walk from a step until an offer that should be shown (or a non-offer step) is found.
	 *
	 * @param int      $step_id step id to start with.
	 * @param WC_Order $order   order.
	 * @return int
	 */
	private function first_showable_step( $step_id, $order ) {

		$guard = 0;

		while ( $step_id && self::offer_type( $step_id ) && ! $this->should_show_offer( $step_id, $order ) && $guard++ < 20 ) {
			// An answered offer continues the way it was answered; an unavailable one counts as declined.
			$answer  = $order->get_meta( '_wcf_offer_status_' . $step_id );
			$step_id = $this->resolve_next_step( $step_id, 'accepted' === $answer ? 'yes' : 'no' );
		}

		return $step_id;
	}

	/**
	 * After checkout: go to the first offer instead of the thank you step.
	 *
	 * @param int      $next_step_id thank you step id.
	 * @param WC_Order $order        order.
	 * @param int      $checkout_id  checkout step id.
	 * @return int
	 */
	public function checkout_next_step( $next_step_id, $order, $checkout_id ) {

		if ( ! $this->order_can_take_offers( $order ) ) {
			return $next_step_id;
		}

		$steps = $this->get_flow_steps( $checkout_id );
		$found = false;

		foreach ( $steps as $step ) {

			if ( ! $found ) {
				$found = intval( $step['id'] ) === intval( $checkout_id );
				continue;
			}

			if ( 'thankyou' === $step['type'] ) {
				break;
			}

			if ( in_array( $step['type'], array( 'upsell', 'downsell' ), true ) && $this->is_step_active( intval( $step['id'] ) ) ) {
				$offer = $this->first_showable_step( intval( $step['id'] ), $order );
				return $offer ? $offer : $next_step_id;
			}
		}

		return $next_step_id;
	}

	/**
	 * Order from the wcf-order / wcf-key query args.
	 *
	 * @return WC_Order|null
	 */
	private function get_request_order() {

		// phpcs:disable WordPress.Security.NonceVerification -- the order key is the access check.
		$order_id  = isset( $_REQUEST['wcf-order'] ) ? absint( $_REQUEST['wcf-order'] ) : 0;
		$order_key = isset( $_REQUEST['wcf-key'] ) ? wc_clean( wp_unslash( $_REQUEST['wcf-key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification

		$order = $order_id ? wc_get_order( $order_id ) : null;

		return ( $order && $order_key && hash_equals( $order->get_order_key(), $order_key ) ) ? $order : null;
	}

	/**
	 * URL of a step for the order (thank you page of the funnel when $step_id is 0).
	 *
	 * @param int      $step_id step id.
	 * @param WC_Order $order   order.
	 * @return string
	 */
	private function step_url( $step_id, $order ) {

		if ( ! $step_id ) {
			$step_id = wcf()->flow->get_thankyou_page_id( $order );
		}

		$url = $step_id ? get_permalink( $step_id ) : $order->get_checkout_order_received_url();

		return add_query_arg(
			array(
				'wcf-key'   => $order->get_order_key(),
				'wcf-order' => $order->get_id(),
			),
			$url
		);
	}

	/**
	 * Skip an offer page that does not apply (already answered, product unavailable, online payment).
	 */
	public function maybe_skip_offer_page() {

		if ( ! is_singular( CARTFLOWS_STEP_POST_TYPE ) ) {
			return;
		}

		$step_id = get_queried_object_id();

		if ( ! self::offer_type( $step_id ) ) {
			return;
		}

		$order = $this->get_request_order();

		// Without an order the page is shown as a preview.
		if ( ! $order ) {
			return;
		}

		if ( ! $this->order_can_take_offers( $order ) ) {
			wp_safe_redirect( $this->step_url( 0, $order ) );
			exit;
		}

		$target = $this->first_showable_step( $step_id, $order );

		if ( $target !== $step_id ) {
			wp_safe_redirect( $this->step_url( $target, $order ) );
			exit;
		}
	}

	/*
	==================================== Offer page ===================================
	*/

	/**
	 * Price of the offer product after the step discount.
	 *
	 * @param int        $step_id step id.
	 * @param WC_Product $product product.
	 * @return array regular, price (unit prices).
	 */
	public function get_offer_prices( $step_id, $product ) {

		$regular = floatval( $product->get_price() );
		$custom  = Cartflows_Checkout_Markup::get_instance()->calculate_discount(
			'',
			get_post_meta( $step_id, 'wcf-offer-discount', true ),
			get_post_meta( $step_id, 'wcf-offer-discount-value', true ),
			$regular
		);

		return array(
			'regular' => $regular,
			'price'   => ( '' !== $custom && $custom >= 0 ) ? max( 0, floatval( $custom ) ) : $regular,
		);
	}

	/**
	 * Offer product of the current step (default variation for variable products).
	 *
	 * @param int $step_id step id.
	 * @return WC_Product|null
	 */
	private function get_offer_product( $step_id ) {

		$product = wc_get_product( $this->get_offer_product_id( $step_id ) );

		if ( $product && $product->is_type( 'variable' ) ) {
			$variation_id = Cartflows_Checkout_Product_Options::get_instance()->get_default_variation_id( $product );
			$product      = $variation_id ? wc_get_product( $variation_id ) : null;
		}

		return $product ? $product : null;
	}

	/**
	 * Register the offer shortcodes (same names as CartFlows Pro).
	 */
	public function register_shortcodes() {

		$shortcodes = array(
			'cartflows_offer_link_yes'           => 'shortcode_link_yes',
			'cartflows_offer_link_no'            => 'shortcode_link_no',
			'cartflows_offer_product_title'      => 'shortcode_title',
			'cartflows_offer_product_price'      => 'shortcode_price',
			'cartflows_offer_product_image'      => 'shortcode_image',
			'cartflows_offer_product_desc'       => 'shortcode_desc',
			'cartflows_offer_product_short_desc' => 'shortcode_short_desc',
		);

		foreach ( $shortcodes as $tag => $method ) {
			if ( ! shortcode_exists( $tag ) ) {
				add_shortcode( $tag, array( $this, $method ) );
			}
		}
	}

	/**
	 * Current offer step id inside shortcodes.
	 *
	 * @param array $atts shortcode attributes.
	 * @return int
	 */
	private function shortcode_step_id( $atts ) {
		$id = ! empty( $atts['id'] ) ? absint( $atts['id'] ) : get_the_ID();
		return self::offer_type( $id ) ? $id : 0;
	}

	/**
	 * [cartflows_offer_link_yes].
	 *
	 * @param array $atts attributes.
	 * @return string
	 */
	public function shortcode_link_yes( $atts ) {

		$atts    = shortcode_atts( array( 'id' => 0 ), $atts );
		$step_id = $this->shortcode_step_id( $atts );

		if ( ! $step_id ) {
			return '';
		}

		$prefix = 'downsell' === self::offer_type( $step_id ) ? 'wcf-down-offer' : 'wcf-up-offer';

		return '<a href="' . esc_url( wcf()->utils->get_linking_url( array( 'class' => $prefix . '-yes' ) ) ) . '" class="wcf-mod-offer-btn wcf-mod-offer-btn--yes">' . esc_html__( 'Yes, add it to my order', 'cartflows' ) . '</a>';
	}

	/**
	 * [cartflows_offer_link_no].
	 *
	 * @param array $atts attributes.
	 * @return string
	 */
	public function shortcode_link_no( $atts ) {

		$atts    = shortcode_atts( array( 'id' => 0 ), $atts );
		$step_id = $this->shortcode_step_id( $atts );

		if ( ! $step_id ) {
			return '';
		}

		$prefix = 'downsell' === self::offer_type( $step_id ) ? 'wcf-down-offer' : 'wcf-up-offer';

		return '<a href="' . esc_url( wcf()->utils->get_linking_url( array( 'class' => $prefix . '-no' ) ) ) . '" class="wcf-mod-offer-btn wcf-mod-offer-btn--no">' . esc_html__( 'No thanks, I don\'t want this offer', 'cartflows' ) . '</a>';
	}

	/**
	 * [cartflows_offer_product_title].
	 *
	 * @param array $atts attributes.
	 * @return string
	 */
	public function shortcode_title( $atts ) {
		$step_id = $this->shortcode_step_id( (array) $atts );
		$product = $step_id ? $this->get_offer_product( $step_id ) : null;
		return $product ? '<h3 class="wcf-mod-offer-title">' . esc_html( $product->get_name() ) . '</h3>' : '';
	}

	/**
	 * [cartflows_offer_product_price].
	 *
	 * @param array $atts attributes.
	 * @return string
	 */
	public function shortcode_price( $atts ) {

		$step_id = $this->shortcode_step_id( (array) $atts );
		$product = $step_id ? $this->get_offer_product( $step_id ) : null;

		if ( ! $product ) {
			return '';
		}

		$quantity = max( 1, absint( get_post_meta( $step_id, 'wcf-offer-quantity', true ) ) );
		$prices   = $this->get_offer_prices( $step_id, $product );
		$html     = '';

		if ( $prices['price'] < $prices['regular'] ) {
			$html .= '<del>' . wc_price( $prices['regular'] * $quantity ) . '</del> ';
		}

		$html .= '<ins>' . wc_price( $prices['price'] * $quantity ) . '</ins>';

		if ( $quantity > 1 ) {
			/* translators: %d: quantity */
			$html .= ' <span class="wcf-mod-offer-qty">' . esc_html( sprintf( __( 'for %d items', 'cartflows' ), $quantity ) ) . '</span>';
		}

		return '<div class="wcf-mod-offer-price">' . wp_kses_post( $html ) . '</div>';
	}

	/**
	 * [cartflows_offer_product_image].
	 *
	 * @param array $atts attributes.
	 * @return string
	 */
	public function shortcode_image( $atts ) {
		$step_id = $this->shortcode_step_id( (array) $atts );
		$product = $step_id ? $this->get_offer_product( $step_id ) : null;
		return $product && $product->get_image_id() ? '<div class="wcf-mod-offer-image">' . wp_kses_post( $product->get_image( 'woocommerce_single' ) ) . '</div>' : '';
	}

	/**
	 * [cartflows_offer_product_desc].
	 *
	 * @param array $atts attributes.
	 * @return string
	 */
	public function shortcode_desc( $atts ) {
		$step_id = $this->shortcode_step_id( (array) $atts );
		$product = $step_id ? $this->get_offer_product( $step_id ) : null;

		if ( $product && $product->is_type( 'variation' ) ) {
			$product = wc_get_product( $product->get_parent_id() );
		}

		return $product ? '<div class="wcf-mod-offer-desc">' . wp_kses_post( wpautop( $product->get_description() ) ) . '</div>' : '';
	}

	/**
	 * [cartflows_offer_product_short_desc].
	 *
	 * @param array $atts attributes.
	 * @return string
	 */
	public function shortcode_short_desc( $atts ) {
		$step_id = $this->shortcode_step_id( (array) $atts );
		$product = $step_id ? $this->get_offer_product( $step_id ) : null;

		if ( $product && $product->is_type( 'variation' ) ) {
			$product = wc_get_product( $product->get_parent_id() );
		}

		return $product ? '<div class="wcf-mod-offer-short-desc">' . wp_kses_post( wpautop( $product->get_short_description() ) ) . '</div>' : '';
	}

	/**
	 * Frontend assets on offer steps.
	 */
	public function enqueue_frontend() {

		if ( ! is_singular( CARTFLOWS_STEP_POST_TYPE ) ) {
			return;
		}

		$step_id = get_queried_object_id();

		if ( ! self::offer_type( $step_id ) ) {
			return;
		}

		$dir   = FEFC_DIR . 'modules/offer/assets/';
		$url   = FEFC_URL . 'modules/offer/assets/';
		$order = $this->get_request_order();

		wp_enqueue_style( 'wcf-mod-offer', $url . 'offer.css', array(), CARTFLOWS_VER . '.' . filemtime( $dir . 'offer.css' ) );
		wp_enqueue_script( 'wcf-mod-offer', $url . 'offer.js', array(), CARTFLOWS_VER . '.' . filemtime( $dir . 'offer.js' ), true );

		wp_localize_script(
			'wcf-mod-offer',
			'wcf_mod_offer',
			array(
				'ajax_url'     => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( 'wcf_mod_offer_action' ),
				'step_id'      => $step_id,
				'order_id'     => $order ? $order->get_id() : 0,
				'order_key'    => $order ? $order->get_order_key() : '',
				'process_text' => $this->get_option( $step_id, 'wcf-offer-order-process-text' ),
				'success_text' => $this->get_option( $step_id, 'wcf-offer-order-success-text' ),
				'failure_text' => $this->get_option( $step_id, 'wcf-offer-order-failure-text' ),
				'preview_text' => __( 'This is a preview. Offers can be accepted after an order is placed through the funnel.', 'cartflows' ),
			)
		);
	}

	/**
	 * AJAX: accept or decline the offer.
	 */
	public function ajax_offer_action() {

		check_ajax_referer( 'wcf_mod_offer_action', 'security' );

		$step_id = isset( $_POST['step_id'] ) ? absint( $_POST['step_id'] ) : 0;
		$action  = isset( $_POST['offer_action'] ) && 'yes' === $_POST['offer_action'] ? 'yes' : 'no';
		$type    = self::offer_type( $step_id );
		$order   = $this->get_request_order();

		if ( ! $type || ! $order ) {
			wp_send_json_error( array( 'message' => __( 'This offer link is not valid.', 'cartflows' ) ) );
		}

		$status_key = '_wcf_offer_status_' . $step_id;

		// Already answered (double click / back button): just continue.
		if ( $order->get_meta( $status_key ) ) {
			$done = $order->get_meta( $status_key );
			wp_send_json_success( array( 'redirect' => $this->step_url( $this->first_showable_step( $this->resolve_next_step( $step_id, 'accepted' === $done ? 'yes' : 'no' ), $order ), $order ) ) );
		}

		if ( 'yes' === $action ) {

			if ( ! $this->order_can_take_offers( $order ) ) {
				wp_send_json_error(
					array(
						'message'  => __( 'This order can not take offers.', 'cartflows' ),
						'redirect' => $this->step_url( 0, $order ),
					)
				);
			}

			$added = $this->add_offer_to_order( $step_id, $order );

			if ( is_wp_error( $added ) ) {
				wp_send_json_error(
					array(
						'message'  => $added->get_error_message(),
						'redirect' => $this->step_url( $this->first_showable_step( $this->resolve_next_step( $step_id, 'no' ), $order ), $order ),
					)
				);
			}

			$order->update_meta_data( $status_key, 'accepted' );
		} else {
			$order->update_meta_data( $status_key, 'rejected' );
			/* translators: %s: step title */
			$order->add_order_note( sprintf( __( 'CartFlows: %s offer declined.', 'cartflows' ), get_the_title( $step_id ) ) );
		}

		$order->save();

		do_action( 'cartflows_mod_offer_' . ( 'yes' === $action ? 'accepted' : 'rejected' ), $order, $step_id, $type );

		$next = $this->first_showable_step( $this->resolve_next_step( $step_id, $action ), $order );

		wp_send_json_success( array( 'redirect' => $this->step_url( $next, $order ) ) );
	}

	/**
	 * Add the offer product to the main order.
	 *
	 * @param int      $step_id offer step id.
	 * @param WC_Order $order   order.
	 * @return true|WP_Error
	 */
	private function add_offer_to_order( $step_id, $order ) {

		$product = $this->get_offer_product( $step_id );

		if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return new WP_Error( 'wcf_offer_unavailable', __( 'Sorry, this product is no longer available.', 'cartflows' ) );
		}

		$quantity = max( 1, absint( get_post_meta( $step_id, 'wcf-offer-quantity', true ) ) );
		$prices   = $this->get_offer_prices( $step_id, $product );
		$total    = wc_get_price_excluding_tax( $product, array( 'price' => $prices['price'], 'qty' => $quantity ) );

		$item_id = $order->add_product(
			$product,
			$quantity,
			array(
				'subtotal' => $total,
				'total'    => $total,
			)
		);

		if ( ! $item_id ) {
			return new WP_Error( 'wcf_offer_failed', __( 'The offer could not be added to your order.', 'cartflows' ) );
		}

		$item = $order->get_item( $item_id );
		$item->update_meta_data( self::ITEM_STEP, $step_id );
		$item->update_meta_data( self::ITEM_TYPE, self::offer_type( $step_id ) );
		$item->save();

		// Optional flat shipping for the offer.
		$shipping = floatval( get_post_meta( $step_id, 'wcf-offer-flat-shipping-value', true ) );

		if ( $shipping > 0 ) {
			$ship = new WC_Order_Item_Shipping();
			$ship->set_method_title( __( 'Offer shipping', 'cartflows' ) );
			$ship->set_method_id( 'flat_rate' );
			$ship->set_total( $shipping );
			$order->add_item( $ship );
		}

		// Reduce stock for the new item when the order already had its stock reduced.
		if ( $order->get_data_store()->get_stock_reduced( $order->get_id() ) && $product->managing_stock() ) {
			$new_stock = wc_update_product_stock( $product, $quantity, 'decrease' );
			$item->add_meta_data( '_reduced_stock', $quantity, true );
			$item->save();
			unset( $new_stock );
		}

		$order->calculate_totals();

		$note = $this->get_option( $step_id, 'wcf-offer-order-success-note' );
		$order->add_order_note( sprintf( $note ? $note : __( 'Offer accepted: %s added to the order.', 'cartflows' ), $product->get_name() . ' × ' . $quantity ) );

		return true;
	}

	/*
	===================================== Admin bits ===================================
	*/

	/**
	 * Hide the offer markers from order item meta lists.
	 *
	 * @param array $keys hidden keys.
	 * @return array
	 */
	public function hide_item_meta( $keys ) {
		$keys[] = self::ITEM_STEP;
		$keys[] = self::ITEM_TYPE;
		return $keys;
	}

	/**
	 * "Upsell" / "Downsell" badge under offer items in the admin order screen.
	 *
	 * @param int           $item_id item id.
	 * @param WC_Order_Item $item    item.
	 */
	public function admin_item_badge( $item_id, $item ) {

		if ( ! is_a( $item, 'WC_Order_Item_Product' ) || ! $item->get_meta( self::ITEM_TYPE ) ) {
			return;
		}

		$label = 'downsell' === $item->get_meta( self::ITEM_TYPE ) ? __( 'Downsell offer', 'cartflows' ) : __( 'Upsell offer', 'cartflows' );

		echo '<div style="margin-top:4px"><span style="display:inline-block;padding:1px 8px;border-radius:10px;background:#ecfdf5;color:#047857;font-size:11px;font-weight:600">' . esc_html( $label ) . '</span></div>';
	}
}

Cartflows_Mod_Offer::get_instance();
