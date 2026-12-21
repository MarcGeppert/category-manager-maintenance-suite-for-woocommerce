<?php
/**
 * Plugin Name:       Category Manager & Maintenance Suite for WooCommerce
 * Plugin URI:        https://github.com/MarcGeppert/wdg-category-manager-suite
 * Description:       All-in-one WooCommerce catalog management workspace: fast Category Tree Explorer, Thumbnail Audit & Bulk Swap, Resumable Batch Maintenance with Dry-Run Preview, and Async Action Scheduler Delete Queue.
 * Version:           1.2.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Webdesign Geppert
 * Author URI:        https://webdesign-geppert.de/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wdg-category-manager-suite
 * Domain Path:       /languages
 *
 * Copyright (C) 2026 Marc Geppert (Webdesign Geppert)
 *
 * @package WdgCategoryManagerSuite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WDG_CMS_VERSION', '1.2.1' );
define( 'WDG_CMS_FILE', __FILE__ );
define( 'WDG_CMS_DIR', plugin_dir_path( __FILE__ ) );
define( 'WDG_CMS_URL', plugin_dir_url( __FILE__ ) );
define( 'WDG_CMS_OPTION_KEY', 'wdg_cms_settings' );
define( 'WDG_CMS_TREE_CACHE_KEY', 'wdg_cms_tree_stats_v1' );
define( 'WDG_CMS_THUMB_CACHE_KEY', 'wdg_cms_thumb_map_v1' );

// Declare WooCommerce High-Performance Order Storage (HPOS) compatibility.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

require_once WDG_CMS_DIR . 'includes/class-operation.php';
require_once WDG_CMS_DIR . 'includes/class-tree-service.php';
require_once WDG_CMS_DIR . 'includes/class-explorer.php';
require_once WDG_CMS_DIR . 'includes/class-thumbnails.php';
require_once WDG_CMS_DIR . 'includes/class-maintenance.php';
require_once WDG_CMS_DIR . 'includes/class-delete-queue.php';
require_once WDG_CMS_DIR . 'includes/class-admin.php';

/**
 * Return merged suite settings.
 *
 * @return array{enable_delete_queue:bool,delete_queue_css_fallback:bool}
 */
function wdg_cms_get_settings() {
	$saved = get_option( WDG_CMS_OPTION_KEY, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return array(
		'enable_delete_queue'       => array_key_exists( 'enable_delete_queue', $saved ) ? (bool) $saved['enable_delete_queue'] : true,
		'delete_queue_css_fallback' => array_key_exists( 'delete_queue_css_fallback', $saved ) ? (bool) $saved['delete_queue_css_fallback'] : true,
	);
}

/**
 * Check whether current user can manage WooCommerce catalog tools.
 *
 * @return bool
 */
function wdg_cms_user_can_manage() {
	return current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
}

/**
 * Check whether a term ID is WooCommerce's protected default product category.
 *
 * @param int $term_id Term ID.
 * @return bool
 */
function wdg_cms_is_default_category( $term_id ) {
	$id  = absint( $term_id );
	$tax = get_taxonomy( 'product_cat' );
	return $id > 0 && (
		$id === (int) get_option( 'default_product_cat' )
		|| ( $tax && ! empty( $tax->default_term ) && $id === (int) get_option( 'default_term_product_cat' ) )
	);
}

register_activation_hook( __FILE__, array( 'WDG_CMS_Delete_Queue', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WDG_CMS_Delete_Queue', 'deactivate' ) );

add_action(
	'init',
	static function () {
		// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Register bundled translations on init for ZIP/GitHub installs; no remote translation dependency.
		load_plugin_textdomain(
			'wdg-category-manager-suite',
			false,
			dirname( plugin_basename( __FILE__ ) ) . '/languages'
		);
	},
	0
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					if ( ! current_user_can( 'activate_plugins' ) ) {
						return;
					}
					echo '<div class="notice notice-warning"><p>';
					echo esc_html__( 'Category Manager & Maintenance Suite for WooCommerce requires WooCommerce to be installed and active.', 'wdg-category-manager-suite' );
					echo '</p></div>';
				}
			);
			return;
		}

		WDG_CMS_Tree_Service::init();
		WDG_CMS_Delete_Queue::init();
		WDG_CMS_Thumbnails::init();

		if ( is_admin() ) {
			WDG_CMS_Explorer::init();
			WDG_CMS_Maintenance::init();
			WDG_CMS_Admin::init();
		}
	}
);
