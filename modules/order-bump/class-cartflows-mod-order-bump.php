<?php
/**
 * Order bumps for checkout steps.
 *
 * Bumps are stored in the checkout step meta "wcf-order-bumps" using the same keys as CartFlows Pro
 * (id, status, title, product, quantity, discount_type, discount_value, position, checkbox_label,
 * title_text, hl_text, desc_text, enable_show_image), so they keep working if Pro is installed later.
 *
 * @package CartFlows
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Order bumps.
 */
class Cartflows_Mod_Order_Bump {

	/**
	 * Step meta key holding the bumps.
	 */
	const META_KEY = 'wcf-order-bumps';

	/**
	 * Order item meta key marking a bump item (value: bump id).
	 */
	const ITEM_META = '_wcf_order_bump_id';

	/**
	 * Cart item data key.
	 */
	const CART_KEY = 'wcf_mod_ob';

	/**
	 * Checkout positions => WooCommerce hook and priority.
	 *
	 * @var array
	 */
	private $positions = array(
		'before-checkout' => array( 'woocommerce_checkout_before_customer_details', 12 ),
		'after-customer'  => array( 'woocommerce_checkout_after_customer_details', 10 ),
		'after-order'     => array( 'woocommerce_checkout_order_review', 15 ),
		'after-payment'   => array( 'woocommerce_review_order_before_submit', 10 ),
	);

	/**
	 * Checkout id whose bumps are rendered in this request.
	 *
	 * @var int
	 */
	private $checkout_id = 0;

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

		// CartFlows Pro (plus / pro plan) ships its own order bumps.
		if ( self::is_pro_handling() ) {
			return;
		}

		add_filter( 'cartflows_checkout_meta_options', array( $this, 'register_meta' ) );

		// Admin.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_editor_script' ), 999 );
		add_action( 'wp_ajax_cartflows_mod_save_order_bumps', array( $this, 'ajax_save_bumps' ) );
		add_filter( 'cartflows_admin_flows_step_data', array( $this, 'add_bumps_to_step_data' ) );

		// Checkout page.
		add_action( 'cartflows_checkout_form_before', array( $this, 'register_render_hooks' ) );
		add_action( 'cartflows_woo_checkout_update_order_review_init', array( $this, 'register_render_hooks_ajax' ) );
		add_action( 'cartflows_checkout_scripts', array( $this, 'enqueue_frontend' ) );
		add_action( 'wp_ajax_wcf_mod_order_bump', array( $this, 'ajax_toggle_bump' ) );
		add_action( 'wp_ajax_nopriv_wcf_mod_order_bump', array( $this, 'ajax_toggle_bump' ) );

		// Cart & order.
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'mark_order_item' ), 10, 3 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hide_item_meta' ) );
		add_action( 'woocommerce_after_order_itemmeta', array( $this, 'admin_item_badge' ), 10, 2 );
	}

	/**
	 * Whether CartFlows Pro provides order bumps.
	 *
	 * @return bool
	 */
	public static function is_pro_handling() {
		return _is_cartflows_pro() && function_exists( 'is_wcf_pro_plan' ) && is_wcf_pro_plan() && 'Activated' === _is_cartflows_pro_license_activated();
	}

	/**
	 * Register the meta so it is part of the step options.
	 *
	 * @param array $fields checkout meta fields.
	 * @return array
	 */
	public function register_meta( $fields ) {

		if ( ! isset( $fields[ self::META_KEY ] ) ) {
			$fields[ self::META_KEY ] = array(
				'default'  => array(),
				'sanitize' => 'FILTER_CARTFLOWS_MOD_ORDER_BUMPS', // Saved through ajax_save_bumps() only.
			);
		}

		return $fields;
	}

	/**
	 * Defaults of a bump.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'id'                => '',
			'status'            => 'yes',
			'title'             => '',
			'product'           => '',
			'quantity'          => 1,
			'discount_type'     => '',
			'discount_value'    => '',
			'position'          => 'after-customer',
			'checkbox_label'    => __( 'Yes, I will take it!', 'cartflows' ),
			'title_text'        => '',
			'hl_text'           => __( 'ONE TIME OFFER', 'cartflows' ),
			'desc_text'         => '',
			'enable_show_image' => 'yes',
		);
	}

	/**
	 * Sanitize one bump.
	 *
	 * @param array $bump raw bump.
	 * @return array|null
	 */
	public function sanitize_bump( $bump ) {

		if ( ! is_array( $bump ) ) {
			return null;
		}

		$bump = wp_parse_args( $bump, self::defaults() );

		$id = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $bump['id'] );

		if ( '' === $id ) {
			$id = strtolower( wp_generate_password( 8, false ) );
		}

		$discount_type = in_array( $bump['discount_type'], array( 'discount_percent', 'discount_price' ), true ) ? $bump['discount_type'] : '';

		return array(
			'id'                => $id,
			'status'            => wc_string_to_bool( $bump['status'] ) ? 'yes' : 'no',
			'title'             => sanitize_text_field( $bump['title'] ),
			'product'           => absint( is_array( $bump['product'] ) ? ( isset( $bump['product']['value'] ) ? $bump['product']['value'] : 0 ) : $bump['product'] ),
			'quantity'          => max( 1, absint( $bump['quantity'] ) ),
			'discount_type'     => $discount_type,
			'discount_value'    => '' === $discount_type ? '' : max( 0, floatval( $bump['discount_value'] ) ),
			'position'          => isset( $this->positions[ $bump['position'] ] ) ? $bump['position'] : 'after-customer',
			'checkbox_label'    => sanitize_text_field( $bump['checkbox_label'] ),
			'title_text'        => sanitize_text_field( $bump['title_text'] ),
			'hl_text'           => sanitize_text_field( $bump['hl_text'] ),
			'desc_text'         => wp_kses_post( $bump['desc_text'] ),
			'enable_show_image' => wc_string_to_bool( $bump['enable_show_image'] ) ? 'yes' : 'no',
		);
	}

	/**
	 * Bumps of a checkout step.
	 *
	 * @param int  $checkout_id checkout step id.
	 * @param bool $enabled_only only enabled bumps with a product.
	 * @return array
	 */
	public function get_bumps( $checkout_id, $enabled_only = false ) {

		$bumps = get_post_meta( $checkout_id, self::META_KEY, true );
		$bumps = is_array( $bumps ) ? array_values( array_filter( array_map( array( $this, 'sanitize_bump' ), $bumps ) ) ) : array();

		if ( $enabled_only ) {
			$bumps = array_values(
				array_filter(
					$bumps,
					function ( $bump ) {
						return 'yes' === $bump['status'] && $bump['product'];
					}
				)
			);
		}

		return $bumps;
	}

	/**
	 * Find a bump by id.
	 *
	 * @param int    $checkout_id checkout step id.
	 * @param string $ob_id       bump id.
	 * @return array|null
	 */
	public function get_bump( $checkout_id, $ob_id ) {

		foreach ( $this->get_bumps( $checkout_id ) as $bump ) {
			if ( $bump['id'] === $ob_id ) {
				return $bump;
			}
		}

		return null;
	}

	/*
	=================================== Admin ===================================
	*/

	/**
	 * Load the order bump editor for the step editor.
	 */
	public function enqueue_editor_script() {

		if ( ! wp_script_is( 'wcf-editor-app', 'enqueued' ) ) {
			return;
		}

		$file = 'assets/admin-order-bumps.js';
		$dir  = FEFC_DIR . 'modules/order-bump/';

		// Loaded in the header so the filters are registered before the editor app renders.
		wp_enqueue_script(
			'wcf-mod-order-bumps-admin',
			FEFC_URL . 'modules/order-bump/' . $file,
			array( 'wp-element', 'wp-hooks', 'wp-i18n' ),
			CARTFLOWS_VER . '.' . filemtime( $dir . $file ),
			false
		);

		wp_enqueue_style(
			'wcf-mod-order-bumps-admin',
			FEFC_URL . 'modules/order-bump/assets/admin-order-bumps.css',
			array(),
			CARTFLOWS_VER . '.' . filemtime( $dir . 'assets/admin-order-bumps.css' )
		);

		wp_localize_script(
			'wcf-mod-order-bumps-admin',
			'wcf_mod_order_bumps',
			array(
				'ajax_url'      => admin_url( 'admin-ajax.php' ),
				'save_nonce'    => wp_create_nonce( 'cartflows_mod_save_order_bumps' ),
				'search_nonce'  => wp_create_nonce( 'search-products' ),
				'currency'      => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
				'defaults'      => self::defaults(),
				'product_names' => $this->get_product_names_for_editor(),
			)
		);
	}

	/**
	 * Names of the products used by bumps of the step being edited (for the product field).
	 *
	 * @return array product id => name
	 */
	private function get_product_names_for_editor() {

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only.
		$step_id = isset( $_GET['step_id'] ) ? absint( $_GET['step_id'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only.
		$flow_id = isset( $_GET['flow_id'] ) ? absint( $_GET['flow_id'] ) : 0;

		$step_ids = $step_id ? array( $step_id ) : array();

		if ( $flow_id ) {
			$steps    = get_post_meta( $flow_id, 'wcf-steps', true );
			$step_ids = array_merge( $step_ids, is_array( $steps ) ? wp_list_pluck( $steps, 'id' ) : array() );
		}

		$names = array();

		foreach ( array_unique( array_map( 'intval', $step_ids ) ) as $id ) {
			foreach ( $this->get_bumps( $id ) as $bump ) {
				$product = $bump['product'] ? wc_get_product( $bump['product'] ) : null;

				if ( $product ) {
					$names[ $bump['product'] ] = html_entity_decode( wp_strip_all_tags( $product->get_formatted_name() ), ENT_QUOTES, 'UTF-8' );
				}
			}
		}

		return $names;
	}

	/**
	 * Add the bumps to checkout steps for the funnel editor list.
	 *
	 * @param array $steps steps.
	 * @return array
	 */
	public function add_bumps_to_step_data( $steps ) {

		foreach ( $steps as $index => $step ) {

			if ( isset( $step['type'] ) && 'checkout' === $step['type'] && ! empty( $step['id'] ) ) {

				$bumps = array();

				foreach ( $this->get_bumps( intval( $step['id'] ) ) as $bump ) {
					$product = $bump['product'] ? wc_get_product( $bump['product'] ) : null;

					$bump['product_name'] = $product ? html_entity_decode( wp_strip_all_tags( $product->get_name() ), ENT_QUOTES, 'UTF-8' ) : '';
					$bumps[]              = $bump;
				}

				$steps[ $index ]['order_bumps'] = $bumps;
			}
		}

		return $steps;
	}

	/**
	 * AJAX: save the bumps of a checkout step.
	 */
	public function ajax_save_bumps() {

		if ( ! current_user_can( 'cartflows_manage_flows_steps' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this action.', 'cartflows' ) ) );
		}

		if ( ! check_ajax_referer( 'cartflows_mod_save_order_bumps', 'security', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Nonce validation failed', 'cartflows' ) ) );
		}

		$step_id = isset( $_POST['step_id'] ) ? absint( $_POST['step_id'] ) : 0;

		if ( CARTFLOWS_STEP_POST_TYPE !== get_post_type( $step_id ) || 'checkout' !== get_post_meta( $step_id, 'wcf-step-type', true ) ) {
			wp_send_json_error( array( 'message' => __( 'Order bumps can only be added to checkout steps.', 'cartflows' ) ) );
		}

		// Sanitized per field in sanitize_bump().
		$raw   = isset( $_POST['bumps'] ) ? json_decode( wp_unslash( $_POST['bumps'] ), true ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$bumps = array();

		foreach ( is_array( $raw ) ? $raw : array() as $bump ) {
			$clean = $this->sanitize_bump( $bump );

			if ( $clean ) {
				$bumps[] = $clean;
			}
		}

		update_post_meta( $step_id, self::META_KEY, $bumps );

		wp_send_json_success(
			array(
				'message' => __( 'Order bumps saved.', 'cartflows' ),
				'bumps'   => $bumps,
			)
		);
	}

	/**
	 * Hide the bump marker from order item meta lists.
	 *
	 * @param array $keys hidden keys.
	 * @return array
	 */
	public function hide_item_meta( $keys ) {
		$keys[] = self::ITEM_META;
		return $keys;
	}

	/**
	 * Show an "Order bump" badge under bump items in the admin order screen.
	 *
	 * @param int           $item_id item id.
	 * @param WC_Order_Item $item    item.
	 */
	public function admin_item_badge( $item_id, $item ) {

		if ( is_a( $item, 'WC_Order_Item_Product' ) && $item->get_meta( self::ITEM_META ) ) {
			echo '<div style="margin-top:4px"><span style="display:inline-block;padding:1px 8px;border-radius:10px;background:#fef3ee;color:#c2410c;font-size:11px;font-weight:600">' . esc_html__( 'Order bump', 'cartflows' ) . '</span></div>';
		}
	}

	/*
	================================= Checkout ==================================
	*/

	/**
	 * Hook the bumps into their positions (page load).
	 *
	 * @param int $checkout_id checkout step id.
	 */
	public function register_render_hooks( $checkout_id ) {
		$this->add_position_hooks( intval( $checkout_id ) );
	}

	/**
	 * Hook the bumps again while WooCommerce refreshes the order review (ajax).
	 * Bumps inside the refreshed parts (order review / payment) are rendered again from the cart.
	 *
	 * @param array $post_data posted checkout data.
	 */
	public function register_render_hooks_ajax( $post_data ) {

		if ( isset( $post_data['_wcf_checkout_id'] ) ) {
			$this->add_position_hooks( intval( $post_data['_wcf_checkout_id'] ), array( 'after-payment' ) );
		}
	}

	/**
	 * Add the render callbacks for positions that have bumps.
	 *
	 * @param int        $checkout_id checkout step id.
	 * @param array|null $only        limit to these positions.
	 */
	private function add_position_hooks( $checkout_id, $only = null ) {

		if ( ! $checkout_id || $this->checkout_id ) {
			return;
		}

		$bumps = $this->get_bumps( $checkout_id, true );

		if ( empty( $bumps ) ) {
			return;
		}

		$this->checkout_id = $checkout_id;

		$used = array_unique( wp_list_pluck( $bumps, 'position' ) );

		foreach ( $this->positions as $position => $hook ) {
			if ( in_array( $position, $used, true ) && ( null === $only || in_array( $position, $only, true ) ) ) {
				add_action(
					$hook[0],
					function () use ( $position ) {
						$this->render_position( $position );
					},
					$hook[1]
				);
			}
		}
	}

	/**
	 * Bump ids currently in the cart.
	 *
	 * @param int $checkout_id checkout step id.
	 * @return array ob_id => cart item key
	 */
	private function get_bumps_in_cart( $checkout_id ) {

		$found = array();

		if ( ! WC()->cart ) {
			return $found;
		}

		foreach ( WC()->cart->get_cart() as $key => $item ) {
			if ( isset( $item[ self::CART_KEY ]['ob_id'] ) && intval( $item[ self::CART_KEY ]['checkout_id'] ) === intval( $checkout_id ) ) {
				$found[ $item[ self::CART_KEY ]['ob_id'] ] = $key;
			}
		}

		return $found;
	}

	/**
	 * Product actually added for a bump (variable products use their default variation).
	 *
	 * @param array $bump bump.
	 * @return WC_Product|null
	 */
	private function get_bump_product( $bump ) {

		$product = wc_get_product( $bump['product'] );

		if ( $product && $product->is_type( 'variable' ) ) {
			$variation_id = Cartflows_Checkout_Product_Options::get_instance()->get_default_variation_id( $product );
			$product      = $variation_id ? wc_get_product( $variation_id ) : null;
		}

		if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return null;
		}

		return $product;
	}

	/**
	 * Bump price after its discount ('' when there is no discount).
	 *
	 * @param array $bump  bump.
	 * @param float $price product price.
	 * @return float|string
	 */
	private function get_bump_price( $bump, $price ) {

		$custom = Cartflows_Checkout_Markup::get_instance()->calculate_discount( '', $bump['discount_type'], $bump['discount_value'], $price );

		return ( '' !== $custom && $custom >= 0 ) ? max( 0, floatval( $custom ) ) : '';
	}

	/**
	 * Print the bumps of a position.
	 *
	 * @param string $position position.
	 */
	public function render_position( $position ) {

		$checkout_id = $this->checkout_id;
		$in_cart     = $this->get_bumps_in_cart( $checkout_id );

		foreach ( $this->get_bumps( $checkout_id, true ) as $bump ) {

			if ( $bump['position'] !== $position ) {
				continue;
			}

			$product = $this->get_bump_product( $bump );

			if ( ! $product ) {
				continue;
			}

			$quantity = $bump['quantity'];
			$regular  = floatval( wc_get_price_to_display( $product ) );
			$sale     = $this->get_bump_price( $bump, $regular );
			$checked  = isset( $in_cart[ $bump['id'] ] );
			$title    = '' !== $bump['title_text'] ? $bump['title_text'] : $product->get_name();
			$input_id = 'wcf-mod-ob-' . $bump['id'];
			?>
			<div class="wcf-mod-ob wcf-mod-ob--<?php echo esc_attr( $position ); ?><?php echo $checked ? ' is-checked' : ''; ?>" data-ob-id="<?php echo esc_attr( $bump['id'] ); ?>" data-checkout-id="<?php echo esc_attr( $checkout_id ); ?>">
				<label class="wcf-mod-ob__head" for="<?php echo esc_attr( $input_id ); ?>">
					<input type="checkbox" id="<?php echo esc_attr( $input_id ); ?>" class="wcf-mod-ob__input" <?php checked( $checked ); ?> />
					<span class="wcf-mod-ob__checkbox" aria-hidden="true"></span>
					<span class="wcf-mod-ob__label"><?php echo esc_html( $bump['checkbox_label'] ); ?></span>
				</label>
				<div class="wcf-mod-ob__body">
					<?php if ( 'yes' === $bump['enable_show_image'] && $product->get_image_id() ) : ?>
						<div class="wcf-mod-ob__image"><?php echo wp_kses_post( $product->get_image( 'woocommerce_thumbnail' ) ); ?></div>
					<?php endif; ?>
					<div class="wcf-mod-ob__content">
						<?php if ( '' !== $bump['hl_text'] ) : ?>
							<div class="wcf-mod-ob__hl"><?php echo esc_html( $bump['hl_text'] ); ?></div>
						<?php endif; ?>
						<div class="wcf-mod-ob__title">
							<?php echo esc_html( $title ); ?>
							<?php if ( $quantity > 1 ) : ?>
								<span class="wcf-mod-ob__qty">&times; <?php echo esc_html( $quantity ); ?></span>
							<?php endif; ?>
						</div>
						<div class="wcf-mod-ob__price">
							<?php if ( '' !== $sale && $sale < $regular ) : ?>
								<del><?php echo wp_kses_post( wc_price( $regular * $quantity ) ); ?></del>
								<ins><?php echo wp_kses_post( wc_price( $sale * $quantity ) ); ?></ins>
							<?php else : ?>
								<ins><?php echo wp_kses_post( wc_price( ( '' !== $sale ? $sale : $regular ) * $quantity ) ); ?></ins>
							<?php endif; ?>
						</div>
						<?php if ( '' !== trim( wp_strip_all_tags( $bump['desc_text'] ) ) ) : ?>
							<div class="wcf-mod-ob__desc"><?php echo wp_kses_post( wpautop( $bump['desc_text'] ) ); ?></div>
						<?php endif; ?>
					</div>
				</div>
			</div>
			<?php
		}
	}

	/**
	 * Frontend assets.
	 */
	public function enqueue_frontend() {

		global $post;

		if ( ! $post || ! $this->get_bumps( $post->ID, true ) ) {
			return;
		}

		$dir = FEFC_DIR . 'modules/order-bump/assets/';
		$url = FEFC_URL . 'modules/order-bump/assets/';

		wp_enqueue_style( 'wcf-mod-order-bump', $url . 'order-bump.css', array(), CARTFLOWS_VER . '.' . filemtime( $dir . 'order-bump.css' ) );
		wp_enqueue_script( 'wcf-mod-order-bump', $url . 'order-bump.js', array( 'jquery' ), CARTFLOWS_VER . '.' . filemtime( $dir . 'order-bump.js' ), true );

		wp_localize_script(
			'wcf-mod-order-bump',
			'wcf_mod_order_bump',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'wcf_mod_order_bump' ),
			)
		);
	}

	/**
	 * AJAX: add / remove a bump product.
	 */
	public function ajax_toggle_bump() {

		check_ajax_referer( 'wcf_mod_order_bump', 'security' );

		wc_maybe_define_constant( 'WOOCOMMERCE_CHECKOUT', true );

		$checkout_id = isset( $_POST['checkout_id'] ) ? absint( $_POST['checkout_id'] ) : 0;
		$ob_id       = isset( $_POST['ob_id'] ) ? sanitize_text_field( wp_unslash( $_POST['ob_id'] ) ) : '';
		$checked     = isset( $_POST['checked'] ) && 'yes' === $_POST['checked'];

		$bump = $this->get_bump( $checkout_id, $ob_id );

		if ( ! $bump || 'yes' !== $bump['status'] ) {
			wp_send_json_error( array( 'message' => __( 'This offer is no longer available.', 'cartflows' ) ) );
		}

		$in_cart = $this->get_bumps_in_cart( $checkout_id );

		if ( $checked && ! isset( $in_cart[ $ob_id ] ) ) {

			$product = $this->get_bump_product( $bump );

			if ( ! $product ) {
				wp_send_json_error( array( 'message' => __( 'This product is currently unavailable.', 'cartflows' ) ) );
			}

			$cart_item_data = array(
				self::CART_KEY => array(
					'ob_id'       => $ob_id,
					'checkout_id' => $checkout_id,
				),
			);

			$custom_price = $this->get_bump_price( $bump, floatval( $product->get_price() ) );

			if ( '' !== $custom_price ) {
				$cart_item_data['custom_price'] = $custom_price;
			}

			if ( $product->is_type( 'variation' ) ) {
				WC()->cart->add_to_cart( $product->get_parent_id(), $bump['quantity'], $product->get_id(), $product->get_variation_attributes(), $cart_item_data );
			} else {
				WC()->cart->add_to_cart( $product->get_id(), $bump['quantity'], 0, array(), $cart_item_data );
			}
		} elseif ( ! $checked && isset( $in_cart[ $ob_id ] ) ) {
			WC()->cart->remove_cart_item( $in_cart[ $ob_id ] );
		}

		WC()->cart->calculate_totals();

		// Keep the stored cart of this checkout in sync (used when several checkouts are open).
		Cartflows_Checkout_Markup::get_instance()->set_active_checkout_cookie_data( $checkout_id );

		wp_send_json_success( array( 'checked' => isset( $this->get_bumps_in_cart( $checkout_id )[ $ob_id ] ) ) );
	}

	/**
	 * Mark bump items on the order.
	 *
	 * @param WC_Order_Item_Product $item          order item.
	 * @param string                $cart_item_key cart item key.
	 * @param array                 $values        cart item.
	 */
	public function mark_order_item( $item, $cart_item_key, $values ) {

		if ( ! empty( $values[ self::CART_KEY ]['ob_id'] ) ) {
			$item->add_meta_data( self::ITEM_META, sanitize_text_field( $values[ self::CART_KEY ]['ob_id'] ), true );
		}
	}
}

Cartflows_Mod_Order_Bump::get_instance();
