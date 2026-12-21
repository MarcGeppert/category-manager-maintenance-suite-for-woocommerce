<?php
/**
 * Uninstall routine for Category Manager & Maintenance Suite for WooCommerce.
 *
 * Copyright (C) 2026 Marc Geppert (Webdesign Geppert)
 *
 * @package WdgCategoryManagerSuite
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Stop future dispatch before removing its state. Keep a suspension marker if a worker is active.
update_option( 'wdg_cms_queue_suspended', true, false );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'wdg_cms_category_delete_worker', array(), 'wdg-category-delete' );
}
wp_clear_scheduled_hook( 'wdg_cms_category_delete_worker' );

global $wpdb;
$lock = 'wdg_cms_dq_' . md5( DB_NAME . ':' . $wpdb->prefix );
if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
	wp_die( 'A category deletion is still running. Wait for it to finish, then uninstall again.' );
}
// Catch any callback the finishing worker scheduled before observing suspension.
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'wdg_cms_category_delete_worker', array(), 'wdg-category-delete' );
}
wp_clear_scheduled_hook( 'wdg_cms_category_delete_worker' );
delete_option( 'wdg_cms_settings' );
delete_transient( 'wdg_cms_tree_stats_v1' );
delete_transient( 'wdg_cms_tree_stats_v1_compact_v2' );
delete_option( 'wdg_cms_tree_stats_v1_generation' );
delete_transient( 'wdg_cms_thumb_map_v1' );

foreach ( array( 'resave', 'collapse', 'empty', 'slugs', 'nonleaf', 'permalinks', 'product_permalinks' ) as $task ) {
	delete_option( 'wdg_cms_mt_state_' . $task );
	delete_option( 'wdg_cms_mt_lastrun_' . $task );
}

global $wpdb;
$table = $wpdb->prefix . 'wdg_cms_delete_queue';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
delete_option( 'wdg_cms_queue_suspended' );
// Clear DB-backed previews; external-cache-only review records expire within one hour.
$review_names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_wdg_cms_review_' ) . '%' ) );
foreach ( $review_names as $name ) {
	delete_transient( substr( $name, strlen( '_transient_' ) ) );
}
$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
