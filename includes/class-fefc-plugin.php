<?php
/**
 * Boots the add-on once CartFlows has loaded.
 *
 * @package FunnelExtrasForCartFlows
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main plugin class.
 */
class FEFC_Plugin {

	/**
	 * Instance.
	 *
	 * @var FEFC_Plugin
	 */
	private static $instance;

	/**
	 * Why the add-on is not running ('' when it runs).
	 *
	 * @var string
	 */
	private $problem = '';

	/**
	 * Modules that were skipped because a class with the same name already exists.
	 *
	 * @var string[]
	 */
	private $skipped_modules = array();

	/**
	 * Get instance.
	 *
	 * @return FEFC_Plugin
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
		// CartFlows fires cartflows_init at the end of plugins_loaded (priority 99), after its own files are loaded.
		add_action( 'cartflows_init', array( $this, 'boot' ) );
		add_action( 'plugins_loaded', array( $this, 'check_cartflows' ), 100 );
		add_action( 'admin_notices', array( $this, 'admin_notice' ) );
		add_action( 'admin_menu', array( $this, 'add_status_page' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( FEFC_FILE ), array( $this, 'action_links' ) );
		register_deactivation_hook( FEFC_FILE, array( 'FEFC_Bundle_Patcher', 'clear_cache' ) );
	}

	/**
	 * Readable text for $problem (translated late, after init).
	 *
	 * @return string
	 */
	private function problem_text() {
		if ( 'missing' === $this->problem ) {
			return __( 'Funnel Extras for CartFlows needs the free CartFlows plugin (and WooCommerce) to be installed and active.', 'funnel-extras-for-cartflows' );
		}
		if ( 'modded' === $this->problem ) {
			return __( 'Funnel Extras for CartFlows is not running: a customized CartFlows build that already contains these features is active. Install the official CartFlows from WordPress.org instead, then this add-on takes over.', 'funnel-extras-for-cartflows' );
		}
		return '';
	}

	/**
	 * Is CartFlows Pro installed with an active license (then Pro handles these features).
	 *
	 * @return bool
	 */
	public static function pro_is_active() {
		return function_exists( '_is_cartflows_pro' ) && _is_cartflows_pro()
			&& function_exists( '_is_cartflows_pro_license_activated' ) && 'Activated' === _is_cartflows_pro_license_activated();
	}

	/**
	 * Report a missing CartFlows.
	 */
	public function check_cartflows() {
		if ( ! did_action( 'cartflows_init' ) && ! $this->problem ) {
			$this->problem = 'missing';
		}
	}

	/**
	 * Load modules and patches.
	 */
	public function boot() {

		// The old all-in-one customized CartFlows build already contains these modules.
		if ( class_exists( 'Cartflows_Mod_Tweaks', false ) || class_exists( 'Cartflows_Mod_Order_Bump', false ) ) {
			$this->problem = 'modded';
			return;
		}

		$woo = class_exists( 'WooCommerce', false );

		$modules = array(
			'Cartflows_Mod_Tweaks' => 'modules/mod-tweaks/class-cartflows-mod-tweaks.php',
		);

		if ( $woo ) {
			$modules += array(
				'Cartflows_Checkout_Product_Options' => 'modules/checkout/classes/class-cartflows-checkout-product-options.php',
				'Cartflows_Checkout_Custom_Fields'   => 'modules/checkout/classes/class-cartflows-checkout-custom-fields.php',
				'Cartflows_Funnel_Insights'          => 'modules/funnel-insights/class-cartflows-funnel-insights.php',
				'Cartflows_Mod_Order_Bump'           => 'modules/order-bump/class-cartflows-mod-order-bump.php',
				'Cartflows_Mod_Offer'                => 'modules/offer/class-cartflows-mod-offer.php',
			);
		}

		foreach ( $modules as $class => $file ) {
			// Never redeclare a class: a future CartFlows version could ship one with the same name.
			if ( class_exists( $class, false ) ) {
				$this->skipped_modules[] = $class;
				continue;
			}
			require_once FEFC_DIR . $file;
		}

		require_once FEFC_DIR . 'includes/class-fefc-core-patches.php';
		FEFC_Core_Patches::instance();

		if ( is_admin() && ! self::pro_is_active() ) {
			( new FEFC_Bundle_Patcher() )->init();
		}
	}

	/**
	 * Admin notices: missing CartFlows, conflicts, admin patches that no longer match.
	 */
	public function admin_notice() {

		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		if ( $this->problem ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $this->problem_text() ) );
			return;
		}

		$report = get_option( FEFC_Bundle_Patcher::REPORT_OPTION, array() );
		$failed = 0;
		foreach ( (array) $report as $bundle ) {
			$failed += isset( $bundle['failed'] ) ? count( $bundle['failed'] ) : 0;
		}

		if ( $failed || $this->skipped_modules ) {
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'Funnel Extras for CartFlows: some parts did not load with this CartFlows version. The rest keeps working.', 'funnel-extras-for-cartflows' ),
				esc_url( admin_url( 'tools.php?page=fefc-status' ) ),
				esc_html__( 'See details', 'funnel-extras-for-cartflows' )
			);
		}
	}

	/**
	 * Settings link on the plugins screen.
	 *
	 * @param array $links links.
	 * @return array
	 */
	public function action_links( $links ) {
		$links[] = '<a href="' . esc_url( admin_url( 'tools.php?page=fefc-status' ) ) . '">' . esc_html__( 'Status', 'funnel-extras-for-cartflows' ) . '</a>';
		return $links;
	}

	/**
	 * Tools > Funnel Extras.
	 */
	public function add_status_page() {
		add_management_page(
			__( 'Funnel Extras for CartFlows', 'funnel-extras-for-cartflows' ),
			__( 'Funnel Extras', 'funnel-extras-for-cartflows' ),
			'manage_options',
			'fefc-status',
			array( $this, 'render_status_page' )
		);
	}

	/**
	 * Status page: versions, which admin patches applied, cache rebuild.
	 */
	public function render_status_page() {

		if ( isset( $_POST['fefc_rebuild'] ) && check_admin_referer( 'fefc_rebuild' ) ) {
			FEFC_Bundle_Patcher::clear_cache();
			$patcher = new FEFC_Bundle_Patcher();
			foreach ( array_keys( FEFC_Bundle_Patcher::BUNDLES ) as $key ) {
				$patcher->get_patched_url( $key );
			}
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Rebuilt.', 'funnel-extras-for-cartflows' ) . '</p></div>';
		}

		if ( isset( $_POST['fefc_save_options'] ) && check_admin_referer( 'fefc_options' ) ) {
			update_option( 'fefc_upgrade_popup', empty( $_POST['fefc_upgrade_popup'] ) ? 'no' : 'yes' );
			update_option( 'fefc_upgrade_popup_message', isset( $_POST['fefc_upgrade_popup_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['fefc_upgrade_popup_message'] ) ) : '' );
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Saved.', 'funnel-extras-for-cartflows' ) . '</p></div>';
		}

		$report = get_option( FEFC_Bundle_Patcher::REPORT_OPTION, array() );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Funnel Extras for CartFlows', 'funnel-extras-for-cartflows' ); ?></h1>

			<?php if ( $this->problem ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $this->problem_text() ); ?></p></div>
			<?php endif; ?>

			<table class="widefat striped" style="max-width:720px">
				<tbody>
					<tr><td><?php esc_html_e( 'Add-on version', 'funnel-extras-for-cartflows' ); ?></td><td><?php echo esc_html( FEFC_VER ); ?></td></tr>
					<tr><td><?php esc_html_e( 'CartFlows version', 'funnel-extras-for-cartflows' ); ?></td><td><?php echo esc_html( defined( 'CARTFLOWS_VER' ) ? CARTFLOWS_VER : '-' ); ?> (<?php echo esc_html( sprintf( /* translators: %s version */ __( 'tested up to %s', 'funnel-extras-for-cartflows' ), FEFC_TESTED_CARTFLOWS ) ); ?>)</td></tr>
					<tr><td><?php esc_html_e( 'CartFlows Pro active', 'funnel-extras-for-cartflows' ); ?></td><td><?php echo self::pro_is_active() ? esc_html__( 'Yes: admin patches are off, Pro handles these screens.', 'funnel-extras-for-cartflows' ) : esc_html__( 'No', 'funnel-extras-for-cartflows' ); ?></td></tr>
					<?php if ( $this->skipped_modules ) : ?>
						<tr><td><?php esc_html_e( 'Modules not loaded (name already taken)', 'funnel-extras-for-cartflows' ); ?></td><td><?php echo esc_html( implode( ', ', $this->skipped_modules ) ); ?></td></tr>
					<?php endif; ?>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Admin screen patches', 'funnel-extras-for-cartflows' ); ?></h2>
			<?php if ( ! $report ) : ?>
				<p><?php esc_html_e( 'Not built yet. Open CartFlows > Funnels once, or press Rebuild.', 'funnel-extras-for-cartflows' ); ?></p>
			<?php else : ?>
				<table class="widefat striped" style="max-width:720px">
					<thead><tr><th><?php esc_html_e( 'Bundle', 'funnel-extras-for-cartflows' ); ?></th><th><?php esc_html_e( 'Built for CartFlows', 'funnel-extras-for-cartflows' ); ?></th><th><?php esc_html_e( 'Applied', 'funnel-extras-for-cartflows' ); ?></th><th><?php esc_html_e( 'Skipped', 'funnel-extras-for-cartflows' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $report as $key => $row ) : ?>
						<tr>
							<td><?php echo esc_html( $key ); ?></td>
							<td><?php echo esc_html( $row['cartflows'] ); ?></td>
							<td><?php echo esc_html( count( $row['applied'] ) . ' / ' . $row['total'] ); ?></td>
							<td>
								<?php
								if ( empty( $row['failed'] ) ) {
									echo '&mdash;';
								} else {
									foreach ( $row['failed'] as $id => $reason ) {
										echo '<code>' . esc_html( $id ) . '</code> ' . esc_html( $reason ) . '<br>';
									}
								}
								?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<form method="post" style="margin-top:16px">
				<?php wp_nonce_field( 'fefc_rebuild' ); ?>
				<button class="button" name="fefc_rebuild" value="1"><?php esc_html_e( 'Rebuild', 'funnel-extras-for-cartflows' ); ?></button>
			</form>

			<h2><?php esc_html_e( 'Options', 'funnel-extras-for-cartflows' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( 'fefc_options' ); ?>
				<p><label><input type="checkbox" name="fefc_upgrade_popup" value="1" <?php checked( 'yes', get_option( 'fefc_upgrade_popup', 'no' ) ); ?>> <?php esc_html_e( 'Show a notice instead of the pricing page when someone clicks an "Upgrade to Pro" button in CartFlows (for client sites).', 'funnel-extras-for-cartflows' ); ?></label></p>
				<p><label for="fefc_upgrade_popup_message"><?php esc_html_e( 'Notice text (leave empty for the default):', 'funnel-extras-for-cartflows' ); ?></label><br>
				<textarea id="fefc_upgrade_popup_message" name="fefc_upgrade_popup_message" rows="2" class="large-text" style="max-width:720px"><?php echo esc_textarea( get_option( 'fefc_upgrade_popup_message', '' ) ); ?></textarea></p>
				<button class="button button-primary" name="fefc_save_options" value="1"><?php esc_html_e( 'Save', 'funnel-extras-for-cartflows' ); ?></button>
			</form>
		</div>
		<?php
	}
}
