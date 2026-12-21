<?php
/**
 * Module 4: Async Safe Category Delete Queue (WooCommerce Action Scheduler).
 *
 * Intercepts single product_cat deletions (plus optional "Queue for Safe Delete" bulk action),
 * hides queued categories immediately from the storefront, purges supported page caches safely,
 * and processes native wp_delete_term() serially via Action Scheduler with a MySQL advisory lock.
 *
 * Copyright (C) 2026 Marc Geppert (Webdesign Geppert)
 *
 * @package WdgCategoryManagerSuite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WDG_CMS_Delete_Queue {

	const HOOK            = 'wdg_cms_category_delete_worker';
	const GROUP           = 'wdg-category-delete';
	const ACTIVE_FLAG_OPT = 'wdg_cms_queue_has_active';

	/**
	 * Runtime guards & per-request hidden cache.
	 *
	 * @var bool
	 */
	private static $working = false;

	/**
	 * Active running job for shutdown recovery.
	 *
	 * @var array<string,mixed>|null
	 */
	private static $active = null;

	/**
	 * Reserved memory buffer for OOM shutdown handler.
	 *
	 * @var string
	 */
	private static $reserve = '';

	/**
	 * Per-request cache of hidden (pending/running/failed) jobs keyed by term_id.
	 *
	 * @var array<int,array<string,mixed>>|null
	 */
	private static $hidden = null;

	/**
	 * Register Action Scheduler worker, delete interceptors, and storefront hiding hooks.
	 */
	public static function init() {
		add_action( 'add_option_wdg_cms_settings', array( __CLASS__, 'settings_added' ), 10, 2 );
		add_action( 'update_option_wdg_cms_settings', array( __CLASS__, 'settings_changed' ), 10, 2 );
		add_action( self::HOOK, array( __CLASS__, 'worker' ) );
		add_action( 'admin_post_wdg_cms_dq_control', array( __CLASS__, 'control' ) );

		$settings = wdg_cms_get_settings();
		if ( empty( $settings['enable_delete_queue'] ) ) {
			return;
		}

		add_action( 'load-edit-tags.php', array( __CLASS__, 'intercept' ), -100 );
		add_action( 'wp_ajax_delete-tag', array( __CLASS__, 'intercept_ajax' ), -100 );
		add_filter( 'product_cat_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_filter( 'bulk_actions-edit-product_cat', array( __CLASS__, 'register_bulk_action' ) );
		add_filter( 'handle_bulk_actions-edit-product_cat', array( __CLASS__, 'handle_bulk_action' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );

		// Storefront hiding for pending/running/failed jobs.
		add_filter( 'terms_clauses', array( __CLASS__, 'filter_clauses' ), 20, 3 );
		add_filter( 'get_the_terms', array( __CLASS__, 'filter_product_terms' ), 20, 3 );
		add_filter( 'wp_nav_menu_objects', array( __CLASS__, 'filter_menu_items' ), 20 );
		add_filter( 'woocommerce_get_breadcrumb', array( __CLASS__, 'filter_breadcrumbs' ), 20 );
		add_action( 'template_redirect', array( __CLASS__, 'block_archive' ), 0 );

		if ( ! empty( $settings['delete_queue_css_fallback'] ) ) {
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_pending_link_css' ), 99 );
		}
	}

	/**
	 * Return localized display label for a queue job status.
	 *
	 * @param string $status Internal status key.
	 * @return string
	 */
	public static function status_label( $status ) {
		$labels = array(
			'pending'   => __( 'Pending', 'wdg-category-manager-suite' ),
			'running'   => __( 'Running', 'wdg-category-manager-suite' ),
			'done'      => __( 'Done', 'wdg-category-manager-suite' ),
			'failed'    => __( 'Failed', 'wdg-category-manager-suite' ),
			'cancelled' => __( 'Cancelled', 'wdg-category-manager-suite' ),
		);
		return $labels[ $status ] ?? (string) $status;
	}

	/** Cancel future callbacks and preserve pending records as cancelled for review. */
	public static function deactivate() {
		update_option( 'wdg_cms_queue_suspended', true, false );
		self::unschedule();
		foreach ( self::jobs( array( 'pending' ) ) as $job ) {
			$cancelled            = $job;
			$cancelled['status']  = 'cancelled';
			$cancelled['updated'] = time();
			$cancelled['error']   = __( 'Queue disabled; create a new job after review to continue.', 'wdg-category-manager-suite' );
			self::change( $job, $cancelled );
		}
		self::sync_active_flag();
		self::invalidate();
	}

	public static function unschedule() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
		}
		wp_clear_scheduled_hook( self::HOOK );
	}

	public static function settings_added( $option, $value ) {
		self::settings_changed( array(), $value );
	}

	public static function settings_changed( $old, $new ) {
		if ( ! is_array( $new ) || empty( $new['enable_delete_queue'] ) ) {
			self::deactivate();
		} else {
			delete_option( 'wdg_cms_queue_suspended' );
		}
	}

	private static function enabled() {
		// A long-running worker must observe a concurrent disable even with a request-local option cache.
		wp_cache_delete( 'wdg_cms_queue_suspended', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$settings = wdg_cms_get_settings();
		return ! empty( $settings['enable_delete_queue'] ) && ! get_option( 'wdg_cms_queue_suspended', false );
	}

	/**
	 * Return queue table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'wdg_cms_delete_queue';
	}

	/**
	 * Create/upgrade queue DB table on plugin activation.
	 */
	public static function activate() {
		delete_option( 'wdg_cms_queue_suspended' );
		self::install();
		self::sync_active_flag();
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				term_id bigint(20) unsigned NOT NULL,
				state varchar(16) NOT NULL,
				created bigint(20) unsigned NOT NULL,
				data longtext NOT NULL,
				PRIMARY KEY  (term_id),
				KEY state_created (state,created)
			) {$charset};"
		);
	}

	/**
	 * Ensure table exists if plugin was copied without activation hook.
	 */
	public static function ensure_table() {
		static $checked = false;
		if ( $checked ) {
			return;
		}
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) {
			self::install();
		}
		$checked = true;
	}

	/**
	 * Maintain lightweight autoloaded flag so storefront requests execute 0 SQL queries when queue is empty.
	 *
	 * @param bool|null $has_active Optional explicit value; when null, checks DB once via indexed query.
	 */
	private static function sync_active_flag( $has_active = null ) {
		if ( null === $has_active ) {
			self::ensure_table();
			global $wpdb;
			$t = self::table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
			$found      = $wpdb->get_var( "SELECT 1 FROM {$t} WHERE state IN ('pending','running','failed') LIMIT 1" );
			$has_active = ( null !== $found );
		}
		update_option( self::ACTIVE_FLAG_OPT, $has_active ? '1' : '0', true );
	}

	/**
	 * Check whether any pending or running jobs remain in the queue table.
	 *
	 * @return bool
	 */
	private static function has_pending_or_running_jobs() {
		self::ensure_table();
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
		return null !== $wpdb->get_var( "SELECT 1 FROM {$t} WHERE state IN ('pending','running') LIMIT 1" );
	}

	/**
	 * Load one job row by term ID.
	 *
	 * @param int $id Term ID.
	 * @return array<string,mixed>|null
	 */
	public static function load( $id ) {
		self::ensure_table();
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$t} WHERE term_id = %d", absint( $id ) ) );
		$job = ( null === $raw ) ? null : maybe_unserialize( $raw );
		return is_array( $job ) ? $job : null;
	}

	/**
	 * Compare-and-swap update to prevent concurrent overwrites.
	 *
	 * @param array<string,mixed> $old Expected previous job state.
	 * @param array<string,mixed> $new Updated job state.
	 * @return bool
	 */
	public static function change( $old, $new ) {
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
		$ok = 1 === $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- SQL structure uses internal identifiers and generated placeholders only; all data values are supplied to prepare().
				"UPDATE {$t} SET state = %s, created = %d, data = %s WHERE term_id = %d AND BINARY data = BINARY %s",
				$new['status'],
				(int) $new['created'],
				maybe_serialize( $new ),
				(int) $old['id'],
				maybe_serialize( $old )
			)
		);
		if ( $ok ) {
			self::$hidden = null;
			if ( in_array( $new['status'], array( 'pending', 'running', 'failed' ), true ) ) {
				self::sync_active_flag( true );
			} else {
				self::sync_active_flag();
			}
		}
		return $ok;
	}

	/**
	 * Fetch jobs filtered by optional state list.
	 *
	 * @param string[]|null $states Optional state whitelist.
	 * @return array<int,array<string,mixed>>
	 */
	public static function jobs( $states = null ) {
		self::ensure_table();
		global $wpdb;
		$t = self::table();

		if ( is_array( $states ) && ! empty( $states ) ) {
			$marks = implode( ',', array_fill( 0, count( $states ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
			$rows = $wpdb->get_col( $wpdb->prepare( "SELECT data FROM {$t} WHERE state IN ({$marks}) ORDER BY created DESC", $states ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
			$rows = $wpdb->get_col( "SELECT data FROM {$t} ORDER BY created DESC LIMIT 200" );
		}

		$jobs = array();
		foreach ( (array) $rows as $raw ) {
			$j = maybe_unserialize( $raw );
			if ( is_array( $j ) && isset( $j['id'], $j['status'] ) ) {
				$jobs[] = $j;
			}
		}
		return $jobs;
	}

	/**
	 * Permission check for queue management & deletion.
	 *
	 * @param int $term_id Optional term ID.
	 * @return bool
	 */
	public static function is_allowed( $term_id = 0 ) {
		return wdg_cms_user_can_manage() && ( 0 === (int) $term_id || current_user_can( 'delete_term', (int) $term_id ) );
	}

	/**
	 * Schedule one serial background worker run via Action Scheduler.
	 *
	 * @param int $delay Delay in seconds.
	 * @return bool
	 */
	public static function schedule( $delay = 5 ) {
		if ( ! self::enabled() ) {
			return false;
		}
		if ( ! function_exists( 'as_schedule_single_action' ) || ! did_action( 'action_scheduler_init' ) ) {
			return false;
		}
		try {
			return (bool) as_schedule_single_action( time() + (int) $delay, self::HOOK, array(), self::GROUP, false, 200 );
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/**
	 * Enqueue a single product_cat term for safe asynchronous deletion.
	 *
	 * @param int  $id                 Term ID.
	 * @param bool $defer_side_effects True during bulk enqueue so schedule() and purge_cache() run once after the loop.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function enqueue( $id, $defer_side_effects = false ) {
		if ( ! self::enabled() ) {
			return new WP_Error( 'disabled', __( 'The deletion queue is disabled.', 'wdg-category-manager-suite' ) );
		}
		$id = absint( $id );
		if ( ! self::is_allowed( $id ) ) {
			return new WP_Error( 'permission', __( 'Insufficient permissions.', 'wdg-category-manager-suite' ) );
		}
		if ( wdg_cms_is_default_category( $id ) ) {
			return new WP_Error( 'default', __( 'The default product category cannot be deleted.', 'wdg-category-manager-suite' ) );
		}
		$term = get_term( $id, 'product_cat' );
		if ( ! $term || is_wp_error( $term ) ) {
			return new WP_Error( 'missing', __( 'Product category not found.', 'wdg-category-manager-suite' ) );
		}

		$old = self::load( $id );
		if ( $old && in_array( $old['status'], array( 'pending', 'running' ), true ) ) {
			return $old;
		}
		if ( $old && ! in_array( $old['status'], array( 'cancelled', 'done' ), true ) ) {
			return new WP_Error( 'review', __( 'A deletion job already exists for this category. Please review the Delete Queue.', 'wdg-category-manager-suite' ) );
		}
		$version = WDG_CMS_Operation::term_version( $id );
		if ( is_wp_error( $version ) ) {
			return $version;
		}
		if ( $defer_side_effects ) {
			if ( ! function_exists( 'as_schedule_single_action' ) || ! did_action( 'action_scheduler_init' ) ) {
				return new WP_Error( 'scheduler', __( 'Could not schedule background job. Please ensure WooCommerce Action Scheduler is active.', 'wdg-category-manager-suite' ) );
			}
		} elseif ( ! self::schedule() ) {
			return new WP_Error( 'scheduler', __( 'Could not schedule background job. Please ensure WooCommerce Action Scheduler is active.', 'wdg-category-manager-suite' ) );
		}

		$url = get_term_link( $term );
		$now = time();
		$job = array(
			'id'       => $id,
			'tt_id'    => (int) $term->term_taxonomy_id,
			'name'     => (string) $term->name,
			'slug'     => (string) $term->slug,
			'version'  => $version,
			'url'      => is_wp_error( $url ) ? '' : (string) $url,
			'status'   => 'pending',
			'created'  => $now,
			'updated'  => $now,
			'user'     => get_current_user_id(),
			'attempts' => 0,
			'error'    => '',
			'cache'    => $defer_side_effects ? 'deferred' : 'pending',
		);

		global $wpdb;
		if ( $old ) {
			$saved = self::change( $old, $job );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$saved = (bool) $wpdb->insert(
				self::table(),
				array(
					'term_id' => $id,
					'state'   => 'pending',
					'created' => $now,
					'data'    => maybe_serialize( $job ),
				),
				array( '%d', '%s', '%d', '%s' )
			);
			if ( $saved ) {
				self::sync_active_flag( true );
			}
		}
		if ( ! $saved ) {
			$existing = self::load( $id );
			return $existing ?: new WP_Error( 'storage', __( 'Could not save queue job.', 'wdg-category-manager-suite' ) );
		}

		self::invalidate();
		if ( $defer_side_effects ) {
			return $job;
		}
		$t0 = microtime( true );
		self::purge_cache();
		$updated                  = $job;
		$updated['cache']         = 'purged';
		$updated['cache_seconds'] = round( microtime( true ) - $t0, 3 );
		self::change( $job, $updated );
		return $updated;
	}

	/**
	 * Invalidate local hidden cache and term query version.
	 */
	public static function invalidate() {
		self::$hidden = null;
		WDG_CMS_Tree_Service::invalidate();
		if ( function_exists( 'wp_cache_set_terms_last_changed' ) ) {
			wp_cache_set_terms_last_changed();
		}
	}

	/**
	 * Intercept classic single-delete GET/POST requests on edit-tags.php.
	 */
	public static function intercept() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified immediately below via check_admin_referer.
		$taxonomy = isset( $_REQUEST['taxonomy'] ) ? sanitize_key( wp_unslash( $_REQUEST['taxonomy'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified immediately below via check_admin_referer.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified immediately below via check_admin_referer.
		$id = isset( $_REQUEST['tag_ID'] ) ? absint( wp_unslash( $_REQUEST['tag_ID'] ) ) : 0;

		if ( 'product_cat' !== $taxonomy || 'delete' !== $action || $id <= 0 ) {
			return;
		}
		check_admin_referer( 'delete-tag_' . $id );
		$r = self::enqueue( $id );
		if ( is_wp_error( $r ) ) {
			wp_die( esc_html( $r->get_error_message() ) );
		}
		wp_safe_redirect( admin_url( 'tools.php?page=wdg-category-suite&tab=queue&queued=1' ) );
		exit;
	}

	/**
	 * Intercept list-table AJAX single delete requests.
	 */
	public static function intercept_ajax() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified immediately below via check_ajax_referer.
		$taxonomy = isset( $_POST['taxonomy'] ) ? sanitize_key( wp_unslash( $_POST['taxonomy'] ) ) : '';
		if ( 'product_cat' !== $taxonomy ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified immediately below via check_ajax_referer.
		$id = isset( $_POST['tag_ID'] ) ? absint( wp_unslash( $_POST['tag_ID'] ) ) : 0;
		check_ajax_referer( 'delete-tag_' . $id );
		$r = self::enqueue( $id );
		if ( is_wp_error( $r ) ) {
			wp_die( esc_html( $r->get_error_message() ) );
		}
		wp_die( '1' );
	}

	/**
	 * Register "Queue for Safe Delete" bulk action on Products -> Categories.
	 *
	 * @param array<string,string> $actions Existing bulk actions.
	 * @return array<string,string>
	 */
	public static function register_bulk_action( $actions ) {
		if ( self::is_allowed() ) {
			$actions['wdg_cms_queue_delete'] = __( 'Queue for Safe Delete', 'wdg-category-manager-suite' );
		}
		return $actions;
	}

	/**
	 * Handle "Queue for Safe Delete" bulk action (defers schedule, cache purge, and tree invalidation until once after the loop).
	 *
	 * @param string $redirect_to Redirect URL.
	 * @param string $doaction    Action key.
	 * @param int[]  $term_ids    Selected term IDs.
	 * @return string
	 */
	public static function handle_bulk_action( $redirect_to, $doaction, $term_ids ) {
		if ( 'wdg_cms_queue_delete' !== $doaction || ! self::is_allowed() ) {
			return $redirect_to;
		}
		$queued = 0;
		WDG_CMS_Tree_Service::suspend_invalidation();
		try {
			foreach ( array_map( 'absint', (array) $term_ids ) as $tid ) {
				if ( $tid > 0 && ! is_wp_error( self::enqueue( $tid, true ) ) ) {
					++$queued;
				}
			}
		} finally {
			WDG_CMS_Tree_Service::resume_invalidation( $queued > 0 );
		}
		if ( $queued > 0 ) {
			self::schedule();
			self::purge_cache();
		}
		return admin_url( 'tools.php?page=wdg-category-suite&tab=queue&queued=' . $queued );
	}

	/**
	 * Return deterministic MySQL advisory lock name for this database prefix.
	 *
	 * @return string
	 */
	private static function lock_name() {
		global $wpdb;
		return 'wdg_cms_dq_' . md5( DB_NAME . ':' . $wpdb->prefix );
	}

	/**
	 * Mark an active running job as failed with diagnostic error message.
	 *
	 * @param array<string,mixed> $job     Job array.
	 * @param string              $message Failure reason.
	 */
	private static function fail( $job, $message ) {
		$fresh = self::load( (int) $job['id'] );
		if ( ! $fresh || 'running' !== $fresh['status'] ) {
			return;
		}
		$new            = $fresh;
		$new['status']  = 'failed';
		$new['updated'] = time();
		$new['error']   = substr( wp_strip_all_tags( $message ), 0, 1000 );
		self::change( $fresh, $new );
	}

	/**
	 * Action Scheduler serial worker: processes exactly one queued deletion per run.
	 */
	public static function worker() {
		if ( ! self::enabled() ) {
			self::unschedule();
			return;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name() ) ) ) {
			self::schedule( 90 );
			return;
		}
		$catalogue_lock = WDG_CMS_Operation::lock( 'catalogue' );
		if ( is_wp_error( $catalogue_lock ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
			self::schedule( 90 );
			return;
		}

		self::$working = true;
		self::$reserve = str_repeat( 'x', 262144 );
		$deleted_ok    = false;

		try {
			$jobs         = array_reverse( self::jobs( array( 'pending', 'running' ) ) );
			$chosen       = null;
			$more_pending = 0;

			foreach ( $jobs as $j ) {
				if ( 'running' === $j['status'] ) {
					self::fail( $j, __( 'Previous worker was interrupted. Partial changes are possible; please review before retrying.', 'wdg-category-manager-suite' ) );
				} elseif ( 'pending' === $j['status'] ) {
					if ( ! $chosen ) {
						$chosen = $j;
					} else {
						++$more_pending;
					}
				}
			}
			if ( ! $chosen ) {
				return;
			}

			$running            = $chosen;
			$running['status']  = 'running';
			$running['updated'] = time();
			++$running['attempts'];
			if ( ! self::change( $chosen, $running ) ) {
				return;
			}

			self::$active = $running;
			register_shutdown_function( array( __CLASS__, 'shutdown' ) );
			// Only schedule the 120s crash watchdog upfront when more pending jobs remain in the queue.
			if ( $more_pending > 0 ) {
				self::schedule( 120 );
			}

			$term = get_term( (int) $running['id'], 'product_cat' );
			if ( ! $term || is_wp_error( $term ) ) {
				self::fail( $running, __( 'Category is already missing. Please verify whether dependent hooks completed.', 'wdg-category-manager-suite' ) );
				return;
			}
			$current_version = WDG_CMS_Operation::term_version( (int) $running['id'] );
			if ( is_wp_error( $current_version ) || ! isset( $running['version'] ) || $current_version !== $running['version'] ) {
				self::fail( $running, __( 'Category changed after queueing; automatic deletion aborted for safety.', 'wdg-category-manager-suite' ) );
				return;
			}
			if ( wdg_cms_is_default_category( (int) $running['id'] ) ) {
				self::fail( $running, __( 'Category is now the default product category and cannot be deleted.', 'wdg-category-manager-suite' ) );
				return;
			}

			if ( ! self::enabled() ) {
				self::fail( $running, __( 'Queue disabled before deletion.', 'wdg-category-manager-suite' ) );
				return;
			}

			WDG_CMS_Tree_Service::suspend_invalidation();
			try {
				$wpdb->last_error = '';
				$result           = wp_delete_term( (int) $running['id'], 'product_cat' );
			} finally {
				WDG_CMS_Tree_Service::resume_invalidation( true );
			}

			if ( true !== $result || $wpdb->last_error ) {
				self::fail( $running, is_wp_error( $result ) ? $result->get_error_message() : __( 'WordPress did not confirm deletion.', 'wdg-category-manager-suite' ) );
				return;
			}
			// WordPress can return true even when its taxonomy-row DELETE failed.
			// Bypass an earlier term cache entry and require a successful absence read.
			wp_cache_delete( (int) $running['id'], 'terms' );
			$wpdb->last_error = '';
			$remaining        = get_term( (int) $running['id'], 'product_cat' );
			if ( $wpdb->last_error || is_wp_error( $remaining ) || $remaining ) {
				self::fail( $running, __( 'Source deletion could not be verified.', 'wdg-category-manager-suite' ) );
				return;
			}

			$fresh = self::load( (int) $running['id'] );
			if ( $fresh ) {
				$done            = $fresh;
				$done['status']  = 'done';
				$done['updated'] = time();
				self::change( $fresh, $done );
			}
			$deleted_ok = true;
			self::invalidate();
			self::purge_cache();
		} catch ( Throwable $e ) {
			if ( self::$active ) {
				self::fail( self::$active, $e->getMessage() );
			}
		} finally {
			// Schedule next run only when pending/running jobs still remain; avoid idle 120s wakeups.
			if ( self::enabled() && self::has_pending_or_running_jobs() ) {
				self::unschedule();
				self::schedule( $deleted_ok ? 5 : 120 );
			} else {
				self::unschedule();
			}
			WDG_CMS_Operation::unlock( $catalogue_lock );
			self::$active  = null;
			self::$working = false;
			self::$reserve = '';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
		}
	}

	/**
	 * Fatal error / timeout shutdown handler.
	 */
	public static function shutdown() {
		if ( ! self::$active ) {
			return;
		}
		self::$reserve = '';
		$error         = error_get_last();
		$msg           = __( 'Deletion process interrupted', 'wdg-category-manager-suite' ) . ( $error ? ': ' . $error['message'] : '.' );
		self::fail( self::$active, $msg );
	}

	/**
	 * Safe multi-cache invalidation adapter (never fails if a cache plugin isn't active).
	 */
	public static function purge_cache() {
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		if ( has_action( 'litespeed_purge_all' ) ) {
			do_action( 'litespeed_purge_all' );
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
		}
		if ( function_exists( 'wpfc_clear_all_cache' ) ) {
			wpfc_clear_all_cache();
		}
		do_action( 'wdg_cms_delete_queue_purge_cache' );
	}

	/**
	 * Return in-memory map of term_id => job for all pending/running/failed jobs (0 SQL queries when queue is empty).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function hidden() {
		if ( null !== self::$hidden ) {
			return self::$hidden;
		}
		$flag = get_option( self::ACTIVE_FLAG_OPT, null );
		if ( '0' === $flag ) {
			self::$hidden = array();
			return self::$hidden;
		}
		self::$hidden = array();
		foreach ( self::jobs( array( 'pending', 'running', 'failed' ) ) as $j ) {
			self::$hidden[ (int) $j['id'] ] = $j;
		}
		if ( null === $flag ) {
			update_option( self::ACTIVE_FLAG_OPT, empty( self::$hidden ) ? '0' : '1', true );
		}
		return self::$hidden;
	}

	/**
	 * True only on storefront requests outside worker/admin/CLI/Cron.
	 *
	 * @return bool
	 */
	private static function is_front() {
		return ! self::$working
			&& ! is_admin()
			&& ! ( defined( 'WP_CLI' ) && WP_CLI )
			&& ! ( defined( 'DOING_CRON' ) && DOING_CRON );
	}

	/**
	 * Hide queued categories from storefront term queries.
	 *
	 * @param array<string,string> $clauses    SQL clauses.
	 * @param string[]             $taxonomies Taxonomies.
	 * @param array<string,mixed>  $args       Query args.
	 * @return array<string,string>
	 */
	public static function filter_clauses( $clauses, $taxonomies, $args ) {
		if ( ! self::is_front() || ! in_array( 'product_cat', (array) $taxonomies, true ) ) {
			return $clauses;
		}
		$ids = array_keys( self::hidden() );
		if ( ! empty( $ids ) ) {
			$clauses['where'] .= " AND (tt.taxonomy <> 'product_cat' OR t.term_id NOT IN (" . implode( ',', array_map( 'intval', $ids ) ) . '))';
		}
		return $clauses;
	}

	/**
	 * Hide queued categories from product term lists.
	 *
	 * @param array<int,WP_Term>|WP_Error|false $terms    Terms.
	 * @param int                               $post_id  Post ID.
	 * @param string                            $taxonomy Taxonomy.
	 * @return array<int,WP_Term>|WP_Error|false
	 */
	public static function filter_product_terms( $terms, $post_id, $taxonomy ) {
		if ( ! self::is_front() || 'product_cat' !== $taxonomy || ! is_array( $terms ) ) {
			return $terms;
		}
		$hidden = self::hidden();
		if ( empty( $hidden ) ) {
			return $terms;
		}
		return array_values(
			array_filter(
				$terms,
				static function ( $t ) use ( $hidden ) {
					return ! isset( $hidden[ (int) $t->term_id ] );
				}
			)
		);
	}

	/**
	 * Compare two URLs ignoring trailing slash and HTML entities.
	 *
	 * @param string $url    Candidate URL.
	 * @param string $target Target URL.
	 * @return bool
	 */
	private static function same_url( $url, $target ) {
		return rtrim( html_entity_decode( (string) $url, ENT_QUOTES, 'UTF-8' ), '/' ) === rtrim( (string) $target, '/' );
	}

	/**
	 * Remove queued categories from WordPress navigation menus (reparenting child menu items cleanly).
	 *
	 * @param array<int,object> $items Menu items.
	 * @return array<int,object>
	 */
	public static function filter_menu_items( $items ) {
		if ( ! self::is_front() || ! is_array( $items ) ) {
			return $items;
		}
		$hidden = self::hidden();
		if ( empty( $hidden ) ) {
			return $items;
		}

		$remove = array();
		foreach ( $items as $item ) {
			$hide = ( 'product_cat' === $item->object && isset( $hidden[ (int) $item->object_id ] ) );
			if ( ! $hide ) {
				foreach ( $hidden as $j ) {
					if ( ! empty( $j['url'] ) && self::same_url( $item->url, $j['url'] ) ) {
						$hide = true;
						break;
					}
				}
			}
			if ( $hide ) {
				$remove[ (int) $item->ID ] = (int) $item->menu_item_parent;
			}
		}

		if ( empty( $remove ) ) {
			return $items;
		}

		$out = array();
		foreach ( $items as $item ) {
			if ( isset( $remove[ (int) $item->ID ] ) ) {
				continue;
			}
			$copy   = clone $item;
			$seen   = array();
			$parent = (int) $copy->menu_item_parent;
			while ( isset( $remove[ $parent ] ) && ! isset( $seen[ $parent ] ) ) {
				$seen[ $parent ] = true;
				$parent          = $remove[ $parent ];
			}
			$copy->menu_item_parent = $parent;
			$out[]                  = $copy;
		}
		return $out;
	}

	/**
	 * Strip queued categories from WooCommerce breadcrumbs.
	 *
	 * @param array<int,array<int,string>> $crumbs Breadcrumbs.
	 * @return array<int,array<int,string>>
	 */
	public static function filter_breadcrumbs( $crumbs ) {
		if ( ! self::is_front() || ! is_array( $crumbs ) ) {
			return $crumbs;
		}
		$hidden = self::hidden();
		if ( empty( $hidden ) ) {
			return $crumbs;
		}
		foreach ( $crumbs as $i => $crumb ) {
			foreach ( $hidden as $j ) {
				if ( ! empty( $j['url'] ) && self::same_url( $crumb[1] ?? '', $j['url'] ) ) {
					unset( $crumbs[ $i ] );
					break;
				}
			}
		}
		return array_values( $crumbs );
	}

	/**
	 * Return HTTP 404 on direct storefront visits to queued categories.
	 */
	public static function block_archive() {
		if ( ! self::is_front() || ! is_tax( 'product_cat' ) ) {
			return;
		}
		$term = get_queried_object();
		if ( $term instanceof WP_Term && isset( self::hidden()[ (int) $term->term_id ] ) ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
			remove_action( 'template_redirect', 'redirect_canonical' );
		}
	}

	/**
	 * Enqueue pending-link hide CSS cleanly via wp_add_inline_style().
	 */
	public static function enqueue_pending_link_css() {
		if ( ! self::is_front() ) {
			return;
		}
		$selectors = array();
		foreach ( self::hidden() as $j ) {
			if ( empty( $j['url'] ) ) {
				continue;
			}
			$url = rtrim( esc_url_raw( (string) $j['url'] ), '/' );
			foreach ( array( $url, $url . '/' ) as $u ) {
				$escaped     = addcslashes( $u, "\\\"\n\r\f" );
				$selectors[] = 'a[href="' . $escaped . '"]';
			}
		}
		if ( ! empty( $selectors ) ) {
			wp_register_style( 'wdg-cms-pending-links', false, array(), WDG_CMS_VERSION );
			wp_enqueue_style( 'wdg-cms-pending-links' );
			wp_add_inline_style( 'wdg-cms-pending-links', implode( ',', $selectors ) . '{display:none!important}' );
		}
	}

	/**
	 * Replace row delete link with queue status badge using O(1) in-memory map (zero N+1 SQL!).
	 *
	 * @param array<string,string> $actions Row actions.
	 * @param WP_Term              $term    Term object.
	 * @return array<string,string>
	 */
	public static function row_actions( $actions, $term ) {
		$hidden = self::hidden();
		$j      = $hidden[ (int) $term->term_id ] ?? null;
		if ( $j ) {
			unset( $actions['delete'] );
			$url                      = admin_url( 'tools.php?page=wdg-category-suite&tab=queue' );
			$actions['wdg_cms_queue'] = '<a href="' . esc_url( $url ) . '">' . esc_html(
				sprintf(
					/* translators: %s: queue status */
					__( 'Delete Queue: %s', 'wdg-category-manager-suite' ),
					self::status_label( (string) $j['status'] )
				)
			) . '</a>';
		}
		return $actions;
	}

	/**
	 * Show banner on Products -> Categories when categories are waiting in the delete queue.
	 */
	public static function admin_notice() {
		if ( ! self::is_allowed() || ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'product_cat' !== $screen->taxonomy ) {
			return;
		}
		$jobs = self::hidden();
		if ( empty( $jobs ) ) {
			return;
		}
		$url = admin_url( 'tools.php?page=wdg-category-suite&tab=queue' );
		echo '<div class="notice notice-warning"><p>';
		echo esc_html(
			sprintf(
				/* translators: %d: number of queued categories */
				_n(
					'%d category is queued for background deletion and hidden from the storefront.',
					'%d categories are queued for background deletion and hidden from the storefront.',
					count( $jobs ),
					'wdg-category-manager-suite'
				),
				count( $jobs )
			)
		);
		echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Open Delete Queue', 'wdg-category-manager-suite' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * Handle queue control POST actions (wake, cancel, retry, clear_done).
	 */
	public static function control() {
		if ( ! self::is_allowed() ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'wdg-category-manager-suite' ), 403 );
		}
		check_admin_referer( 'wdg_cms_dq_control' );

		$id  = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$op  = isset( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
		$old = $id > 0 ? self::load( $id ) : null;

		if ( 'wake' === $op ) {
			if ( ! self::schedule() ) {
				wp_die( esc_html__( 'Scheduling failed. Please verify WooCommerce Action Scheduler.', 'wdg-category-manager-suite' ) );
			}
		} elseif ( 'clear_done' === $op ) {
			global $wpdb;
			$t = self::table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
			$wpdb->query( "DELETE FROM {$t} WHERE state IN ('done','cancelled')" );
		} elseif ( $old ) {
			$new = $old;
			if ( 'cancel' === $op && ( 'failed' === $old['status'] || ( 'pending' === $old['status'] && 0 === (int) $old['attempts'] ) ) ) {
				$new['status'] = 'cancelled';
			} elseif ( 'retry' === $op && 'failed' === $old['status'] && self::is_allowed( $id ) ) {
				if ( wdg_cms_is_default_category( $id ) ) {
					wp_die( esc_html__( 'The default product category cannot be deleted.', 'wdg-category-manager-suite' ) );
				}
				$term    = get_term( $id, 'product_cat' );
				$version = WDG_CMS_Operation::term_version( $id );
				if ( ! $term || is_wp_error( $term ) || is_wp_error( $version ) ) {
					wp_die( esc_html__( 'Category identity could not be verified or category was already removed.', 'wdg-category-manager-suite' ) );
				}
				if ( ! self::schedule() ) {
					wp_die( esc_html__( 'Scheduling failed. Please verify WooCommerce Action Scheduler.', 'wdg-category-manager-suite' ) );
				}
				// Re-snapshot the current category state after explicit administrator review so changed-category failures can be retried cleanly.
				if ( ! isset( $old['version'] ) || $version !== $old['version'] ) {
					$url                  = get_term_link( $term );
					$new['version']       = $version;
					$new['name']          = (string) $term->name;
					$new['slug']          = (string) $term->slug;
					$new['url']           = is_wp_error( $url ) ? (string) ( $old['url'] ?? '' ) : (string) $url;
					$new['review_note']   = __( 'Category state re-verified by administrator before retry.', 'wdg-category-manager-suite' );
					$new['resnapshotted'] = time();
				}
				$new['status'] = 'pending';
				$new['error']  = '';
			} else {
				wp_die( esc_html__( 'This job cannot be modified in its current state.', 'wdg-category-manager-suite' ) );
			}
			$new['updated'] = time();
			if ( ! self::change( $old, $new ) ) {
				wp_die( esc_html__( 'Job changed concurrently. Please reload and try again.', 'wdg-category-manager-suite' ) );
			}
			self::invalidate();
			if ( 'cancel' === $op ) {
				self::purge_cache();
			}
		}

		wp_safe_redirect( admin_url( 'tools.php?page=wdg-category-suite&tab=queue' ) );
		exit;
	}
}
