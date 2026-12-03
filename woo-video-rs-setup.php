<?php
/**
 * Plugin Name:       Woo Video RS Setup
 * Plugin URI:        https://github.com/dataforge/woo-video-rs-setup
 * Description:       Sets up a video show in one step: creates an item per format (Digital, DVD, Blu-ray…) in RepairShopr and a draft WooCommerce product with a matching variation for each, already linked for Woo RS Product Sync.
 * Version:           0.2.1
 * Author:            Dataforge
 * Author URI:        https://dataforge.us
 * License:           GPL-2.0-or-later
 * Text Domain:       woo-video-rs-setup
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Update URI:        https://github.com/dataforge/woo-video-rs-setup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WVRS_VERSION', '0.2.1' );
define( 'WVRS_FILE', __FILE__ );
define( 'WVRS_DIR', plugin_dir_path( __FILE__ ) );

require_once WVRS_DIR . 'includes/class-wvrs-encryption.php';
require_once WVRS_DIR . 'includes/class-wvrs-settings.php';
require_once WVRS_DIR . 'includes/class-wvrs-rs-client.php';
require_once WVRS_DIR . 'includes/class-wvrs-creator.php';
require_once WVRS_DIR . 'includes/class-wvrs-admin.php';
require_once WVRS_DIR . 'includes/class-wvrs-updater.php';

WVRS_Updater::init();
WVRS_Creator::init();

add_action(
	'plugins_loaded',
	static function () {
		if ( is_admin() ) {
			WVRS_Admin::init();
		}
	}
);
