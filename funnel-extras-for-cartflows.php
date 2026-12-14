<?php
/**
 * Plugin Name:       Funnel Extras for CartFlows
 * Plugin URI:        https://github.com/jobayer-rahman/funnel-extras-for-cartflows
 * Description:       Adds order bumps, upsell/downsell offers, checkout product options (with quantity +/-), custom checkout fields and funnel analytics on top of the free CartFlows plugin, without replacing it. CartFlows keeps updating normally.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  cartflows, woocommerce
 * Author:            Jobayer Rahman
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       funnel-extras-for-cartflows
 *
 * This is an independent add-on. It is not made, endorsed or supported by CartFlows / Brainstorm Force.
 *
 * @package FunnelExtrasForCartFlows
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FEFC_VER', '1.0.0' );
define( 'FEFC_FILE', __FILE__ );
define( 'FEFC_DIR', plugin_dir_path( __FILE__ ) );
define( 'FEFC_URL', plugin_dir_url( __FILE__ ) );

/**
 * CartFlows versions the admin patches were written and tested against.
 * Newer versions still get patched: every patch looks for stable code, and any
 * patch that no longer matches is skipped and reported on Tools > Funnel Extras.
 */
define( 'FEFC_TESTED_CARTFLOWS', '3.2.0' );

require_once FEFC_DIR . 'includes/class-fefc-bundle-patcher.php';
require_once FEFC_DIR . 'includes/class-fefc-plugin.php';

FEFC_Plugin::instance();
