<?php
/**
 * Optional: answer CartFlows "Upgrade to Pro" buttons with a short notice instead of the pricing page.
 * Off by default; turn it on in Tools > Funnel Extras (useful on client sites).
 *
 * @package FunnelExtrasForCartFlows
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin tweaks.
 */
class Cartflows_Mod_Tweaks {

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
		if ( 'yes' === get_option( 'fefc_upgrade_popup', 'no' ) ) {
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_upgrade_popup' ) );
		}
	}

	/**
	 * "Upgrade to Pro" buttons open a "no upgrade needed" popup instead of the pricing page.
	 *
	 * Loaded on every admin screen because the "Get CartFlows Pro" link lives in the admin menu.
	 */
	public function enqueue_upgrade_popup() {

		if ( ! current_user_can( 'cartflows_manage_flows_steps' ) ) {
			return;
		}

		$dir = FEFC_DIR . 'modules/mod-tweaks/assets/';
		$url = FEFC_URL . 'modules/mod-tweaks/assets/';

		wp_enqueue_style( 'wcf-mod-upgrade-popup', $url . 'upgrade-popup.css', array(), CARTFLOWS_VER . '.' . filemtime( $dir . 'upgrade-popup.css' ) );
		wp_enqueue_script( 'wcf-mod-upgrade-popup', $url . 'upgrade-popup.js', array(), CARTFLOWS_VER . '.' . filemtime( $dir . 'upgrade-popup.js' ), true );

		wp_localize_script(
			'wcf-mod-upgrade-popup',
			'wcf_mod_upgrade_popup',
			array(
				'title'   => __( 'Already included', 'funnel-extras-for-cartflows' ),
				'message' => get_option( 'fefc_upgrade_popup_message', '' ) ? get_option( 'fefc_upgrade_popup_message' ) : __( 'This site already has the funnel features it uses (order bumps, offers, product options, analytics). Ask your site admin before buying an upgrade.', 'funnel-extras-for-cartflows' ),
				'button'  => __( 'Got it', 'funnel-extras-for-cartflows' ),
				'close'   => __( 'Close', 'funnel-extras-for-cartflows' ),
			)
		);
	}
}

Cartflows_Mod_Tweaks::get_instance();
