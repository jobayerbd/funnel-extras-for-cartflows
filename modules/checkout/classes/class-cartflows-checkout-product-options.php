<?php
/**
 * Checkout product options: let the buyer purchase all products, pick one, or pick several.
 *
 * @package CartFlows
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Product options on the checkout page.
 *
 * Settings used (checkout step meta):
 * - wcf-enable-product-options : yes|no
 * - wcf-product-options        : force-all|single-selection|multiple-selection
 * - wcf-product-options-data   : [ unique_id => [ add_to_cart => yes|no ] ] default selection
 * - wcf-product-opt-title      : section title
 * - wcf-your-products-position : before-customer|after-customer|before-order
 * - wcf-product-options-quantity : yes|no  buyer can change the quantity with + / - buttons
 */
class Cartflows_Checkout_Product_Options {

	/**
	 * Member Variable
	 *
	 * @var object instance
	 */
	private static $instance;

	/**
	 * Current section position.
	 *
	 * @var string
	 */
	private $position = 'after-customer';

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

		// CartFlows Pro ships its own product options; let it take over when it is active.
		if ( self::is_pro_handling() ) {
			return;
		}

		/* Apply the default selection before the cart is configured on page load. */
		add_filter( 'cartflows_selected_checkout_products', array( $this, 'apply_default_selection' ), 10, 2 );

		add_action( 'cartflows_checkout_form_before', array( $this, 'register_section_position' ) );

		add_action( 'cartflows_checkout_scripts', array( $this, 'enqueue_scripts' ) );

		add_action( 'wp_ajax_wcf_product_option_select', array( $this, 'ajax_select_product' ) );
		add_action( 'wp_ajax_nopriv_wcf_product_option_select', array( $this, 'ajax_select_product' ) );

		add_action( 'wp_ajax_wcf_product_option_quantity', array( $this, 'ajax_change_quantity' ) );
		add_action( 'wp_ajax_nopriv_wcf_product_option_quantity', array( $this, 'ajax_change_quantity' ) );
	}

	/**
	 * Can the buyer change quantities on this checkout.
	 *
	 * @param int $checkout_id checkout id.
	 * @return bool
	 */
	public function is_quantity_enabled( $checkout_id ) {
		return 'yes' === wcf()->options->get_checkout_meta_value( $checkout_id, 'wcf-product-options-quantity' );
	}

	/**
	 * Highest quantity the buyer may pick for a product.
	 *
	 * @param WC_Product $_product product.
	 * @return int
	 */
	public function get_max_quantity( $_product ) {

		if ( $_product->is_sold_individually() ) {
			return 1;
		}

		$max = $_product->get_max_purchase_quantity();

		if ( $_product->is_type( 'variable' ) ) {
			$variation_id = $this->get_default_variation_id( $_product );
			$variation    = $variation_id ? wc_get_product( $variation_id ) : false;
			$max          = $variation ? $variation->get_max_purchase_quantity() : $max;
		}

		$max = intval( apply_filters( 'cartflows_product_options_max_quantity', $max > 0 ? $max : 99, $_product ) );

		return max( 1, min( $max, 99 ) );
	}

	/**
	 * Price html of a product option row.
	 *
	 * @param array $prices   regular / sale unit prices.
	 * @param int   $quantity quantity.
	 * @return string
	 */
	public function get_price_html( $prices, $quantity ) {

		if ( '' !== $prices['sale'] ) {
			return '<del>' . wc_price( $prices['regular'] * $quantity ) . '</del><ins>' . wc_price( $prices['sale'] * $quantity ) . '</ins>';
		}

		return wc_price( $prices['regular'] * $quantity );
	}

	/**
	 * Quantity and price of every product option row, using the cart quantity for selected products.
	 *
	 * @param int $checkout_id checkout id.
	 * @return array unique_id => [ qty, price_html ]
	 */
	public function get_rows_state( $checkout_id ) {

		$rows     = array();
		$selected = $this->get_cart_selection( $checkout_id );
		$cart     = WC()->cart->get_cart();

		foreach ( $this->get_option_products( $checkout_id ) as $unique_id => $data ) {

			$_product = wc_get_product( $data['product'] );
			$quantity = ! empty( $data['quantity'] ) ? absint( $data['quantity'] ) : 1;

			if ( isset( $selected[ $unique_id ], $cart[ $selected[ $unique_id ] ] ) ) {
				$quantity = absint( $cart[ $selected[ $unique_id ] ]['quantity'] );
			}

			$rows[ $unique_id ] = array(
				'qty'        => $quantity,
				'price_html' => $this->get_price_html( $this->get_display_prices( $_product, $data ), $quantity ),
			);
		}

		return $rows;
	}

	/**
	 * Whether CartFlows Pro (licensed) is handling product options.
	 *
	 * @return bool
	 */
	public static function is_pro_handling() {
		return _is_cartflows_pro() && 'Activated' === _is_cartflows_pro_license_activated();
	}

	/**
	 * Is product options enabled for the checkout.
	 *
	 * @param int $checkout_id checkout id.
	 * @return bool
	 */
	public function is_enabled( $checkout_id ) {
		return $checkout_id && 'yes' === wcf()->options->get_checkout_meta_value( $checkout_id, 'wcf-enable-product-options' );
	}

	/**
	 * Get the selection type.
	 *
	 * @param int $checkout_id checkout id.
	 * @return string force-all|single-selection|multiple-selection
	 */
	public function get_selection_type( $checkout_id ) {

		$type = wcf()->options->get_checkout_meta_value( $checkout_id, 'wcf-product-options' );

		return in_array( $type, array( 'force-all', 'single-selection', 'multiple-selection' ), true ) ? $type : 'force-all';
	}

	/**
	 * Merge the saved default selection (add_to_cart) into the checkout products.
	 *
	 * @param array $products    checkout products.
	 * @param int   $checkout_id checkout id.
	 * @return array
	 */
	public function apply_default_selection( $products, $checkout_id ) {

		if ( ! is_array( $products ) || empty( $products ) || ! $this->is_enabled( $checkout_id ) ) {
			return $products;
		}

		$type          = $this->get_selection_type( $checkout_id );
		$products_data = wcf()->options->get_checkout_meta_value( $checkout_id, 'wcf-product-options-data' );
		$products_data = is_array( $products_data ) ? $products_data : array();
		$has_selected  = false;

		foreach ( $products as $key => $data ) {

			$unique_id = isset( $data['unique_id'] ) ? $data['unique_id'] : '';
			$saved     = isset( $products_data[ $unique_id ]['add_to_cart'] ) ? $products_data[ $unique_id ]['add_to_cart'] : '';

			if ( 'force-all' === $type ) {
				$add_to_cart = 'yes';
			} elseif ( 'single-selection' === $type ) {
				// Only one product can be the default.
				$add_to_cart = ( 'yes' === $saved && ! $has_selected ) ? 'yes' : 'no';
			} else {
				$add_to_cart = 'no' === $saved ? 'no' : 'yes';
			}

			if ( 'yes' === $add_to_cart ) {
				$has_selected = true;
			}

			$products[ $key ]['add_to_cart'] = $add_to_cart;
		}

		// Always start with at least one product in the cart.
		if ( ! $has_selected ) {
			reset( $products );
			$products[ key( $products ) ]['add_to_cart'] = 'yes';
		}

		return $products;
	}

	/**
	 * Hook the section into the configured position.
	 *
	 * @param int $checkout_id checkout id.
	 */
	public function register_section_position( $checkout_id ) {

		if ( ! $this->is_enabled( $checkout_id ) ) {
			return;
		}

		$position = wcf()->options->get_checkout_meta_value( $checkout_id, 'wcf-your-products-position' );

		switch ( $position ) {
			case 'before-customer':
				add_action( 'woocommerce_checkout_before_customer_details', array( $this, 'render_section' ), 11 );
				break;

			case 'before-order':
				add_action( 'cartflows_woocommerce_checkout_before_order_heading', array( $this, 'render_section' ) );
				break;

			default:
				$position = 'after-customer';
				add_action( 'woocommerce_checkout_after_customer_details', array( $this, 'render_section' ) );
				break;
		}

		$this->position = $position;
	}

	/**
	 * Get the checkout products that can be shown in the section.
	 *
	 * @param int $checkout_id checkout id.
	 * @return array
	 */
	public function get_option_products( $checkout_id ) {

		$products = wcf()->utils->get_selected_checkout_products( $checkout_id );
		$items    = array();

		if ( ! is_array( $products ) ) {
			return $items;
		}

		foreach ( $products as $data ) {

			if ( empty( $data['product'] ) || empty( $data['unique_id'] ) ) {
				continue;
			}

			$_product = wc_get_product( $data['product'] );

			if ( ! $_product || $_product->is_type( array( 'grouped', 'external' ) ) ) {
				continue;
			}

			$items[ $data['unique_id'] ] = $data;
		}

		return $items;
	}

	/**
	 * Unique ids of the checkout products currently in the cart.
	 *
	 * @param int $checkout_id checkout id.
	 * @return array unique_id => cart_item_key
	 */
	public function get_cart_selection( $checkout_id ) {

		$selected = array();

		foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {

			if ( isset( $cart_item['wcf_product_data']['unique_id'] ) && intval( $cart_item['wcf_product_data']['wcf_checkout_id'] ) === intval( $checkout_id ) ) {
				$selected[ $cart_item['wcf_product_data']['unique_id'] ] = $cart_item_key;
			}
		}

		return $selected;
	}

	/**
	 * Render the product options section.
	 */
	public function render_section() {

		global $post;

		$checkout_id = _is_wcf_checkout_type() ? $post->ID : 0;

		if ( ! $this->is_enabled( $checkout_id ) || ! WC()->cart ) {
			return;
		}

		$products = $this->get_option_products( $checkout_id );

		if ( empty( $products ) ) {
			return;
		}

		$type     = $this->get_selection_type( $checkout_id );
		$selected = $this->get_cart_selection( $checkout_id );
		$title    = wcf()->options->get_checkout_meta_value( $checkout_id, 'wcf-product-opt-title' );

		$input_type = 'single-selection' === $type ? 'radio' : 'checkbox';
		$qty_on     = $this->is_quantity_enabled( $checkout_id );
		$rows       = $this->get_rows_state( $checkout_id );
		?>
		<div class="wcf-product-option-wrap wcf-po-wrap wcf-product-option-<?php echo esc_attr( $this->position ); ?><?php echo $qty_on ? ' wcf-po-has-qty' : ''; ?>" data-checkout-id="<?php echo esc_attr( $checkout_id ); ?>" data-type="<?php echo esc_attr( $type ); ?>">
			<?php if ( ! empty( $title ) ) : ?>
				<h3 id="your_products_heading"><?php echo esc_html( $title ); ?></h3>
			<?php endif; ?>
			<div class="wcf-po-list">
				<?php
				foreach ( $products as $unique_id => $data ) {

					$_product = wc_get_product( $data['product'] );
					$quantity = $rows[ $unique_id ]['qty'];
					$checked  = 'force-all' === $type || isset( $selected[ $unique_id ] );
					$input_id = 'wcf-po-' . $unique_id;
					$max_qty  = $qty_on ? $this->get_max_quantity( $_product ) : 1;
					?>
					<label class="wcf-po-item<?php echo $checked ? ' wcf-po-selected' : ''; ?>" for="<?php echo esc_attr( $input_id ); ?>" data-unique-id="<?php echo esc_attr( $unique_id ); ?>">
						<input
							type="<?php echo esc_attr( $input_type ); ?>"
							id="<?php echo esc_attr( $input_id ); ?>"
							class="wcf-po-input"
							name="wcf_po_selection<?php echo 'checkbox' === $input_type ? '[]' : ''; ?>"
							value="<?php echo esc_attr( $unique_id ); ?>"
							<?php checked( $checked ); ?>
							<?php disabled( 'force-all' === $type ); ?>
						/>
						<span class="wcf-po-image"><?php echo wp_kses_post( $_product->get_image( 'thumbnail' ) ); ?></span>
						<span class="wcf-po-details">
							<span class="wcf-po-title">
								<?php echo esc_html( $_product->get_name() ); ?>
								<?php if ( ! $qty_on && $quantity > 1 ) : ?>
									<span class="wcf-po-qty">&times; <?php echo esc_html( $quantity ); ?></span>
								<?php endif; ?>
							</span>
							<?php if ( $qty_on ) : ?>
								<span class="wcf-po-stepper" data-max="<?php echo esc_attr( $max_qty ); ?>">
									<button type="button" class="wcf-po-qty-btn wcf-po-minus" aria-label="<?php esc_attr_e( 'Decrease quantity', 'cartflows' ); ?>" <?php disabled( $quantity <= 1 ); ?>>&minus;</button>
									<input type="number" class="wcf-po-qty-input" value="<?php echo esc_attr( $quantity ); ?>" min="1" max="<?php echo esc_attr( $max_qty ); ?>" step="1" inputmode="numeric" aria-label="<?php esc_attr_e( 'Quantity', 'cartflows' ); ?>" />
									<button type="button" class="wcf-po-qty-btn wcf-po-plus" aria-label="<?php esc_attr_e( 'Increase quantity', 'cartflows' ); ?>" <?php disabled( $quantity >= $max_qty ); ?>>+</button>
								</span>
							<?php endif; ?>
						</span>
						<span class="wcf-po-price"><?php echo wp_kses_post( $rows[ $unique_id ]['price_html'] ); ?></span>
					</label>
					<?php
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Prices to display for a checkout product (after the step discount).
	 *
	 * @param WC_Product $_product product.
	 * @param array      $data     checkout product data.
	 * @return array regular, sale ('' when no discount).
	 */
	public function get_display_prices( $_product, $data ) {

		$price_product = $_product;

		if ( $_product->is_type( 'variable' ) ) {
			$variation_id  = $this->get_default_variation_id( $_product );
			$price_product = $variation_id ? wc_get_product( $variation_id ) : $_product;
		}

		$regular = floatval( wc_get_price_to_display( $price_product ) );
		$sale    = Cartflows_Checkout_Markup::get_instance()->calculate_discount(
			'',
			isset( $data['discount_type'] ) ? $data['discount_type'] : '',
			isset( $data['discount_value'] ) ? $data['discount_value'] : '',
			$regular
		);

		return array(
			'regular' => $regular,
			'sale'    => ( '' !== $sale && $sale >= 0 ) ? floatval( $sale ) : '',
		);
	}

	/**
	 * Default variation of a variable product: matching default attributes, else first in-stock one.
	 *
	 * @param WC_Product $_product variable product.
	 * @return int
	 */
	public function get_default_variation_id( $_product ) {

		$default_attributes = $_product->get_default_attributes();

		foreach ( $_product->get_children() as $variation_id ) {

			$variation = wc_get_product( $variation_id );

			if ( ! $variation || 'publish' !== $variation->get_status() ) {
				continue;
			}

			if ( ! empty( $default_attributes ) ) {
				if ( $default_attributes == $variation->get_attributes() ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
					return $variation_id;
				}
			} elseif ( $variation->is_in_stock() ) {
				return $variation_id;
			}
		}

		return 0;
	}

	/**
	 * Add a checkout product to the cart the same way the checkout configures it on page load.
	 *
	 * @param int   $checkout_id checkout id.
	 * @param array $data        checkout product data.
	 * @param int   $quantity    quantity; 0 uses the quantity set on the checkout product.
	 * @return string|false cart item key.
	 */
	public function add_product_to_cart( $checkout_id, $data, $quantity = 0 ) {

		$_product = wc_get_product( $data['product'] );

		if ( ! $_product ) {
			return false;
		}

		$product_id = $_product->get_id();

		if ( $_product->is_type( 'variable' ) ) {
			$product_id = $this->get_default_variation_id( $_product );
			$_product   = $product_id ? wc_get_product( $product_id ) : false;

			if ( ! $_product ) {
				return false;
			}
		}

		if ( $quantity < 1 ) {
			$quantity = ! empty( $data['quantity'] ) ? absint( $data['quantity'] ) : 1;
		}
		$custom_price =Cartflows_Checkout_Markup::get_instance()->calculate_discount(
			'',
			isset( $data['discount_type'] ) ? $data['discount_type'] : '',
			isset( $data['discount_value'] ) ? $data['discount_value'] : '',
			$_product->get_price()
		);

		$cart_item_data = array(
			'wcf_product_data' => array(
				'unique_id'       => $data['unique_id'],
				'wcf_checkout_id' => $checkout_id,
				'wcf_flow_id'     => wcf()->utils->get_flow_id_from_step_id( $checkout_id ),
			),
		);

		if ( '' !== $custom_price && $custom_price >= 0 ) {
			$cart_item_data['custom_price'] = $custom_price;
		}

		return WC()->cart->add_to_cart( $product_id, $quantity, 0, array(), $cart_item_data );
	}

	/**
	 * AJAX: select / unselect a product option.
	 */
	public function ajax_select_product() {

		check_ajax_referer( 'wcf_product_option_select', 'security' );

		wc_maybe_define_constant( 'WOOCOMMERCE_CHECKOUT', true );

		$checkout_id = isset( $_POST['checkout_id'] ) ? absint( $_POST['checkout_id'] ) : 0;
		$unique_id   = isset( $_POST['unique_id'] ) ? sanitize_text_field( wp_unslash( $_POST['unique_id'] ) ) : '';
		$checked     = isset( $_POST['checked'] ) && 'yes' === $_POST['checked'];

		// With quantity change on, add the product with the quantity the buyer already picked.
		$add_qty = 0;
		if ( $this->is_quantity_enabled( $checkout_id ) && ! empty( $_POST['quantity'] ) ) {
			$add_qty = absint( $_POST['quantity'] );
		}

		if ( ! $this->is_enabled( $checkout_id ) || 'cartflows_step' !== get_post_type( $checkout_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid checkout.', 'cartflows' ) ) );
		}

		$type     = $this->get_selection_type( $checkout_id );
		$products = $this->get_option_products( $checkout_id );

		if ( 'force-all' === $type || ! isset( $products[ $unique_id ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid product.', 'cartflows' ) ) );
		}

		$selected = $this->get_cart_selection( $checkout_id );

		if ( 'single-selection' === $type ) {

			if ( ! isset( $selected[ $unique_id ] ) ) {
				foreach ( $selected as $cart_item_key ) {
					WC()->cart->remove_cart_item( $cart_item_key );
				}
				$this->add_product_to_cart( $checkout_id, $products[ $unique_id ], $add_qty );
			}
		} elseif ( $checked ) {

			if ( ! isset( $selected[ $unique_id ] ) ) {
				$this->add_product_to_cart( $checkout_id, $products[ $unique_id ], $add_qty );
			}
		} elseif ( isset( $selected[ $unique_id ] ) ) {

			// Keep at least one product in the cart.
			if ( count( $selected ) <= 1 ) {
				wp_send_json_error(
					array(
						'message'  => __( 'Please select at least one product.', 'cartflows' ),
						'selected' => array_keys( $selected ),
					)
				);
			}

			WC()->cart->remove_cart_item( $selected[ $unique_id ] );
		}

		WC()->cart->calculate_totals();

		// Keep the stored cart of this checkout in sync (used when several checkouts are open).
		Cartflows_Checkout_Markup::get_instance()->set_active_checkout_cookie_data( $checkout_id );

		wp_send_json_success(
			array(
				'selected' => array_keys( $this->get_cart_selection( $checkout_id ) ),
				'rows'     => $this->get_rows_state( $checkout_id ),
			)
		);
	}

	/**
	 * AJAX: change the quantity of a product option.
	 * An unselected product is added to the cart with that quantity (radio: it replaces the current one).
	 */
	public function ajax_change_quantity() {

		check_ajax_referer( 'wcf_product_option_select', 'security' );

		wc_maybe_define_constant( 'WOOCOMMERCE_CHECKOUT', true );

		$checkout_id = isset( $_POST['checkout_id'] ) ? absint( $_POST['checkout_id'] ) : 0;
		$unique_id   = isset( $_POST['unique_id'] ) ? sanitize_text_field( wp_unslash( $_POST['unique_id'] ) ) : '';
		$quantity    = isset( $_POST['quantity'] ) ? absint( $_POST['quantity'] ) : 0;

		if ( ! $this->is_enabled( $checkout_id ) || ! $this->is_quantity_enabled( $checkout_id ) || 'cartflows_step' !== get_post_type( $checkout_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid checkout.', 'cartflows' ) ) );
		}

		$products = $this->get_option_products( $checkout_id );

		if ( ! isset( $products[ $unique_id ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid product.', 'cartflows' ) ) );
		}

		$_product = wc_get_product( $products[ $unique_id ]['product'] );
		$quantity = max( 1, min( $quantity, $this->get_max_quantity( $_product ) ) );
		$type     = $this->get_selection_type( $checkout_id );
		$selected = $this->get_cart_selection( $checkout_id );

		if ( isset( $selected[ $unique_id ] ) ) {

			WC()->cart->set_quantity( $selected[ $unique_id ], $quantity, false );

		} else {

			if ( 'single-selection' === $type ) {
				foreach ( $selected as $cart_item_key ) {
					WC()->cart->remove_cart_item( $cart_item_key );
				}
			}

			$this->add_product_to_cart( $checkout_id, $products[ $unique_id ], $quantity );
		}

		WC()->cart->calculate_totals();

		Cartflows_Checkout_Markup::get_instance()->set_active_checkout_cookie_data( $checkout_id );

		wp_send_json_success(
			array(
				'selected' => array_keys( $this->get_cart_selection( $checkout_id ) ),
				'rows'     => $this->get_rows_state( $checkout_id ),
			)
		);
	}

	/**
	 * Enqueue frontend assets.
	 */
	public function enqueue_scripts() {

		global $post;

		if ( ! $post || ! $this->is_enabled( $post->ID ) ) {
			return;
		}

		wp_enqueue_style( 'wcf-product-options', FEFC_URL . 'modules/checkout/' . 'assets/css/product-options.css', array(), CARTFLOWS_VER . '.' . filemtime( FEFC_DIR . 'modules/checkout/' . 'assets/css/product-options.css' ) );

		wp_enqueue_script( 'wcf-product-options', FEFC_URL . 'modules/checkout/' . 'assets/js/product-options.js', array( 'jquery' ), CARTFLOWS_VER . '.' . filemtime( FEFC_DIR . 'modules/checkout/' . 'assets/js/product-options.js' ), true );

		wp_localize_script(
			'wcf-product-options',
			'wcf_product_options',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'wcf_product_option_select' ),
			)
		);
	}
}

Cartflows_Checkout_Product_Options::get_instance();
