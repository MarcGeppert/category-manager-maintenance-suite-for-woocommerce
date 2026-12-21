<?php
/**
 * Module 3: Resumable Batch Category Maintenance Tools with Dry-Run Preview.
 *
 * Category maintenance utilities with configurable Scope Root:
 * - resave:   Recount & re-fire term hooks after SQL/CSV imports
 * - collapse: Flatten single-child chains (A -> B -> C becomes A -> C when B has 0 products)
 * - empty:    Multi-pass prune of empty categories (protects default product_cat)
 * - slugs:    Transliterate UTF-8/percent-encoded umlauts & accents into clean ASCII slugs
 * - permalinks / product_permalinks: Review category and product slug repairs
 *
 * Copyright (C) 2026 Marc Geppert (Webdesign Geppert)
 *
 * @package WdgCategoryManagerSuite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WDG_CMS_Maintenance {

	const OPT_PREFIX  = 'wdg_cms_mt_';
	const TIME_BUDGET = 8.0;

	/**
	 * Supported maintenance task keys.
	 *
	 * @var string[]
	 */
	private static $tasks = array( 'resave', 'collapse', 'empty', 'slugs', 'permalinks', 'product_permalinks' );

	/**
	 * Register Maintenance AJAX endpoints.
	 */
	public static function init() {
		add_action( 'wp_ajax_wdg_cms_mt_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_wdg_cms_mt_preview', array( __CLASS__, 'ajax_preview' ) );
		add_action( 'wp_ajax_wdg_cms_mt_start', array( __CLASS__, 'ajax_start' ) );
		add_action( 'wp_ajax_wdg_cms_mt_step', array( __CLASS__, 'ajax_step' ) );
		add_action( 'wp_ajax_wdg_cms_mt_reset', array( __CLASS__, 'ajax_reset' ) );
	}

	/**
	 * Lazily clean up retired nonleaf options once when opening the suite workspace.
	 */
	public static function cleanup_retired_options() {
		if ( get_option( 'wdg_cms_nonleaf_retired_v120', false ) ) {
			return;
		}
		delete_option( self::state_key( 'nonleaf' ) );
		delete_option( self::lastrun_key( 'nonleaf' ) );
		update_option( 'wdg_cms_nonleaf_retired_v120', 1, true );
	}

	/**
	 * Verify AJAX nonce and capability.
	 */
	private static function guard() {
		check_ajax_referer( 'wdg_cms_nonce', 'nonce' );
		if ( ! wdg_cms_user_can_manage() ) {
			wp_send_json_error( array( 'msg' => __( 'Insufficient permissions.', 'category-manager-maintenance-suite-for-woocommerce' ) ), 403 );
		}
	}

	/**
	 * Safely load tree data without leaking uncaught exceptions as HTTP 500.
	 *
	 * @param bool $include_descriptions Whether to load category descriptions.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function tree_data( $include_descriptions = false ) {
		try {
			return WDG_CMS_Tree_Service::get_data( $include_descriptions );
		} catch ( Throwable $error ) {
			return new WP_Error( 'tree', __( 'Category data could not be loaded. Please try again.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
	}

	/**
	 * Return task definitions for UI rendering.
	 *
	 * @return array<string,array{title:string,desc:string}>
	 */
	public static function get_definitions() {
		return array(
			'resave'             => array(
				'title' => __( 'Refresh Display & Term Hooks', 'category-manager-maintenance-suite-for-woocommerce' ),
				'desc'  => __( 'Recounts products, clears term caches, and re-fires edited_term hooks so categories or assignments imported via SQL appear cleanly on the storefront.', 'category-manager-maintenance-suite-for-woocommerce' ),
			),
			'collapse'           => array(
				'title' => __( 'Collapse Single-Child Chains', 'category-manager-maintenance-suite-for-woocommerce' ),
				'desc'  => __( 'When category B has exactly one child category and zero directly assigned products, promotes its child to B’s parent and deletes B (A → B → C becomes A → C). Runs multiple passes automatically.', 'category-manager-maintenance-suite-for-woocommerce' ),
			),
			'empty'              => array(
				'title' => __( 'Delete Empty Categories', 'category-manager-maintenance-suite-for-woocommerce' ),
				'desc'  => __( 'Deletes categories with zero child categories and zero products across multiple passes until no empty branches remain. Always protects your default WooCommerce category.', 'category-manager-maintenance-suite-for-woocommerce' ),
			),
			'slugs'              => array(
				'title' => __( 'Normalize Slugs (Umlauts & Accents)', 'category-manager-maintenance-suite-for-woocommerce' ),
				'desc'  => __( 'Properly decodes UTF-8 slugs and transliterates German umlauts (ä→ae, ö→oe, ü→ue, ß→ss) and accented characters into clean ASCII slugs while preserving uniqueness.', 'category-manager-maintenance-suite-for-woocommerce' ),
			),
			'permalinks'         => array(
				'title' => __( 'Check & Repair Category Permalinks', 'category-manager-maintenance-suite-for-woocommerce' ),
				'desc'  => __( 'Preview malformed or duplicate category slugs. Healthy unique slugs stay unchanged. Repairs require confirmation; hierarchy and route problems are reported for review.', 'category-manager-maintenance-suite-for-woocommerce' ),
			),
			'product_permalinks' => array(
				'title' => __( 'Check & Repair Product Permalinks', 'category-manager-maintenance-suite-for-woocommerce' ),
				'desc'  => __( 'Preview malformed or duplicate slugs for published, private, or scheduled products in the selected category scope. Draft and pending slugs stay unchanged. Product status and content are preserved.', 'category-manager-maintenance-suite-for-woocommerce' ),
			),
		);
	}

	/**
	 * State option key helpers.
	 *
	 * @param string $task Task key.
	 * @return string
	 */
	private static function state_key( $task ) {
		return self::OPT_PREFIX . 'state_' . $task;
	}

	/**
	 * Last-run option key helper.
	 *
	 * @param string $task Task key.
	 * @return string
	 */
	private static function lastrun_key( $task ) {
		return self::OPT_PREFIX . 'lastrun_' . $task;
	}

	/**
	 * Resolve candidate category IDs for a scope root (0 = all categories).
	 *
	 * @param int $scope_root Root category ID or 0 for global scope.
	 * @return int[]|WP_Error
	 */
	private static function scope_ids( $scope_root ) {
		$scope_root = absint( $scope_root );
		if ( $scope_root > 0 ) {
			$root = get_term( $scope_root, 'product_cat' );
			if ( ! $root || is_wp_error( $root ) ) {
				return new WP_Error( 'scope', __( 'The selected scope no longer exists. Select a valid category.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
		}
		$data = self::tree_data( false );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( $scope_root > 0 && isset( $data['terms'][ $scope_root ] ) ) {
			return WDG_CMS_Tree_Service::get_descendants( $scope_root, true );
		}
		if ( $scope_root > 0 ) {
			return new WP_Error( 'scope', __( 'The selected scope no longer exists. Select a valid category.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		$ids = array_keys( $data['terms'] );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	/**
	 * Sort category IDs bottom-up (deepest descendants first, then ascending term ID)
	 * so empty trees clear in a single pass.
	 *
	 * @param int[]            $ids   Category IDs.
	 * @param array<int,mixed> $terms Tree terms map.
	 * @return int[]
	 */
	private static function sort_bottom_up( $ids, $terms ) {
		$depths = array();
		foreach ( $ids as $tid ) {
			$depth = 0;
			$cur   = (int) $tid;
			$seen  = array();
			while ( $cur > 0 && isset( $terms[ $cur ] ) && ! isset( $seen[ $cur ] ) && $depth < 64 ) {
				$seen[ $cur ] = true;
				$cur          = (int) $terms[ $cur ]['parent'];
				++$depth;
			}
			$depths[ $tid ] = $depth;
		}
		usort(
			$ids,
			static function ( $a, $b ) use ( $depths ) {
				return ( $depths[ $b ] <=> $depths[ $a ] ) ?: ( $a <=> $b );
			}
		);
		return $ids;
	}

	/**
	 * Fetch set of product_cat term IDs that have at least one direct object relationship in the DB
	 * (matching do_empty()'s db_object_count() across all post statuses), propagated recursively bottom-up.
	 *
	 * @param array<string,mixed> $data Compact tree data.
	 * @return array<int,bool>|WP_Error Map of term_id => true when term or any descendant has >= 1 object relationship.
	 */
	private static function terms_with_any_objects_recursive( $data ) {
		global $wpdb;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Scoped dry-run preview consistency query.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT tt.term_id
				 FROM {$wpdb->term_relationships} tr
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id AND tt.taxonomy = %s",
				'product_cat'
			)
		);
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return new WP_Error( 'read', __( 'Product assignments could not be read.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		$has_obj = array();
		foreach ( $rows as $tid ) {
			$cur   = (int) $tid;
			$depth = 0;
			while ( $cur > 0 && isset( $data['terms'][ $cur ] ) && ! isset( $has_obj[ $cur ] ) && $depth < 64 ) {
				$has_obj[ $cur ] = true;
				$cur             = (int) $data['terms'][ $cur ]['parent'];
				++$depth;
			}
		}
		return $has_obj;
	}

	/**
	 * Fetch set of product_cat term IDs that have at least one direct product (any status)
	 * so collapse preview matches do_collapse()'s direct_product_count().
	 *
	 * @return array<int,bool>|WP_Error
	 */
	private static function terms_with_any_direct_products() {
		global $wpdb;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Scoped dry-run preview consistency query.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT tt.term_id
				 FROM {$wpdb->term_relationships} tr
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id AND tt.taxonomy = %s
				 INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_type = 'product'",
				'product_cat'
			)
		);
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return new WP_Error( 'read', __( 'Product assignments could not be read.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		return array_fill_keys( array_map( 'intval', $rows ), true );
	}

	/**
	 * Transliterate a WordPress term slug (handling percent-encoded UTF-8 slugs safely).
	 *
	 * @param string $raw_slug Stored term slug (may contain %c3%a4 etc.).
	 * @return string Clean ASCII slug.
	 */
	public static function transliterate_slug( $raw_slug ) {
		// Decode URL-encoded UTF-8 slugs first so %c3%a4 becomes ä before transliteration!
		$decoded = rawurldecode( (string) $raw_slug );
		$german  = array(
			'ä' => 'ae',
			'ö' => 'oe',
			'ü' => 'ue',
			'ß' => 'ss',
			'Ä' => 'ae',
			'Ö' => 'oe',
			'Ü' => 'ue',
		);
		$s       = strtr( $decoded, $german );
		$s       = remove_accents( $s );
		$s       = strtolower( $s );
		$s       = (string) preg_replace( '/[^a-z0-9\-]+/', '-', $s );
		$s       = (string) preg_replace( '/-+/', '-', $s );
		return trim( $s, '-' );
	}

	/**
	 * Dry-run preview: scan the chosen scope without modifying anything and return exact affected count + samples.
	 */
	public static function ajax_preview() {
		self::guard();
		if ( ! self::valid_scope_input() ) {
			WDG_CMS_Operation::respond( new WP_Error( 'scope', __( 'Invalid scope. Select a category or explicitly choose all categories.', 'category-manager-maintenance-suite-for-woocommerce' ) ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$task = isset( $_POST['task'] ) ? sanitize_key( wp_unslash( $_POST['task'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$scope_root = isset( $_POST['scope_root'] ) ? absint( wp_unslash( $_POST['scope_root'] ) ) : 0;

		if ( ! in_array( $task, self::$tasks, true ) ) {
			wp_send_json_error( array( 'msg' => __( 'Unknown maintenance task.', 'category-manager-maintenance-suite-for-woocommerce' ) ) );
		}

		if ( in_array( $task, array( 'permalinks', 'product_permalinks' ), true ) ) {
			require_once __DIR__ . '/class-permalink-repair.php';
			WDG_CMS_Operation::respond( WDG_CMS_Permalink_Repair::preview( $scope_root, 'product_permalinks' === $task ? 'product' : 'category' ) );
		}

		$data = self::tree_data( false );
		if ( is_wp_error( $data ) ) {
			WDG_CMS_Operation::respond( $data );
		}
		$ids = self::scope_ids( $scope_root );
		if ( is_wp_error( $ids ) ) {
			WDG_CMS_Operation::respond( $ids );
		}

		$has_any_obj  = array();
		$has_any_prod = array();
		if ( 'empty' === $task ) {
			$has_any_obj = self::terms_with_any_objects_recursive( $data );
			if ( is_wp_error( $has_any_obj ) ) {
				WDG_CMS_Operation::respond( $has_any_obj );
			}
			// Mark default category and its ancestors as protected so preview matches execution.
			$default_id = (int) get_option( 'default_product_cat' );
			if ( $default_id > 0 && isset( $data['terms'][ $default_id ] ) ) {
				$cur   = $default_id;
				$depth = 0;
				while ( $cur > 0 && isset( $data['terms'][ $cur ] ) && $depth < 64 ) {
					$has_any_obj[ $cur ] = true;
					$cur                 = (int) $data['terms'][ $cur ]['parent'];
					++$depth;
				}
			}
		} elseif ( 'collapse' === $task ) {
			$has_any_prod = self::terms_with_any_direct_products();
			if ( is_wp_error( $has_any_prod ) ) {
				WDG_CMS_Operation::respond( $has_any_prod );
			}
		}

		$affected = 0;
		$samples  = array();

		foreach ( $ids as $tid ) {
			$t = $data['terms'][ $tid ] ?? null;
			if ( ! $t ) {
				continue;
			}
			$kids = $data['children'][ $tid ] ?? array();

			if ( 'resave' === $task ) {
				++$affected;
				if ( count( $samples ) < 25 ) {
					$samples[] = WDG_CMS_Tree_Service::get_path_label( $tid ) . ' (#' . $tid . ')';
				}
			} elseif ( 'collapse' === $task ) {
				if ( $tid === $scope_root || wdg_cms_is_default_category( $tid ) ) {
					continue;
				}
				if ( 1 === count( $kids ) && ! isset( $has_any_prod[ $tid ] ) ) {
					++$affected;
					if ( count( $samples ) < 25 ) {
						$samples[] = WDG_CMS_Tree_Service::get_path_label( $tid ) . ' (#' . $tid . ')';
					}
				}
			} elseif ( 'empty' === $task ) {
				if ( wdg_cms_is_default_category( $tid ) ) {
					continue;
				}
				if ( ! isset( $has_any_obj[ $tid ] ) ) {
					++$affected;
					if ( count( $samples ) < 25 ) {
						$samples[] = WDG_CMS_Tree_Service::get_path_label( $tid ) . ' (#' . $tid . ')';
					}
				}
			} elseif ( 'slugs' === $task ) {
				$clean = self::transliterate_slug( $t['slug'] );
				if ( '' !== $clean && $clean !== $t['slug'] ) {
					++$affected;
					if ( count( $samples ) < 25 ) {
						$samples[] = $t['name'] . ' (#' . $tid . '): ' . rawurldecode( $t['slug'] ) . ' → ' . $clean;
					}
				}
			}
		}

		wp_send_json_success(
			array(
				'task'        => $task,
				'scope_total' => count( $ids ),
				'affected'    => $affected,
				'samples'     => $samples,
			)
		);
	}

	/**
	 * Build and persist initial resumable queue for a task.
	 */
	public static function ajax_start() {
		self::mutate( 'start' );
	}

	public static function ajax_step() {
		self::mutate( 'step' );
	}

	private static function valid_scope_input() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by self::guard().
		if ( ! isset( $_POST['scope_root'] ) ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw value is type-checked and sanitized immediately below; the caller verifies the maintenance nonce and capability.
		$raw = wp_unslash( $_POST['scope_root'] );
		return is_scalar( $raw ) && 1 === preg_match( '/^(0|[1-9][0-9]*)$/D', sanitize_text_field( (string) $raw ) );
	}

	/** Persist lightweight identity from the accepted tree, not a future live scope. */
	private static function identity( $term ) {
		$term = (array) $term;
		return array(
			'parent'    => (int) $term['parent'],
			'signature' => hash(
				'sha256',
				serialize(
					array(
						(int) ( $term['tt_id'] ?? $term['term_taxonomy_id'] ?? 0 ),
						html_entity_decode( wp_strip_all_tags( (string) $term['name'] ), ENT_QUOTES, 'UTF-8' ),
						(string) $term['slug'],
						(string) ( $term['description'] ?? '' ),
					)
				)
			),
		);
	}

	/** A queued item and its ancestors must still match the accepted category tree. */
	private static function validate_candidate( $id, $state ) {
		global $wpdb;
		$scope = (int) $state['scope_root'];
		$seen  = array();
		while ( $id > 0 ) {
			if ( isset( $seen[ $id ] ) || ! isset( $state['identities'][ $id ] ) ) {
				return new WP_Error( 'changed', __( 'The maintenance scope changed. Stop and start a fresh job after reviewing the categories.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
			$seen[ $id ]      = true;
			$wpdb->last_error = '';
			$term             = get_term( $id, 'product_cat' );
			if ( $wpdb->last_error || ! $term || is_wp_error( $term ) || self::identity( $term ) !== $state['identities'][ $id ] ) {
				return new WP_Error( 'changed', __( 'The maintenance scope changed. Stop and start a fresh job after reviewing the categories.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
			if ( $scope > 0 && $id === $scope ) {
				return true;
			}
			$id = (int) $term->parent;
		}
		return 0 === $scope ? true : new WP_Error( 'scope', __( 'The selected scope no longer exists. Select a valid category.', 'category-manager-maintenance-suite-for-woocommerce' ) );
	}

	/** All task mutations share a DB connection lock; a stale browser cannot address a new job. */
	private static function mutate( $action ) {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$task = isset( $_POST['task'] ) ? sanitize_key( wp_unslash( $_POST['task'] ) ) : '';
		if ( ! in_array( $task, self::$tasks, true ) ) {
			WDG_CMS_Operation::respond( new WP_Error( 'task', __( 'Unknown maintenance task.', 'category-manager-maintenance-suite-for-woocommerce' ) ) );
		}
		$lock = WDG_CMS_Operation::lock( 'catalogue' );
		if ( is_wp_error( $lock ) ) {
			WDG_CMS_Operation::respond( $lock );
		}
		try {
			if ( in_array( $task, array( 'permalinks', 'product_permalinks' ), true ) ) {
				require_once __DIR__ . '/class-permalink-repair.php';
				$result = WDG_CMS_Permalink_Repair::mutate( $action, 'product_permalinks' === $task ? 'product' : 'category' );
			} else {
				$result = self::mutate_locked( $action, $task );
			}
		} finally {
			WDG_CMS_Operation::unlock( $lock );
		}
		WDG_CMS_Operation::respond( $result );
	}

	private static function mutate_locked( $action, $task ) {
		$state = get_option( self::state_key( $task ), null );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in mutate() via self::guard().
		$generation = isset( $_POST['job'] ) ? sanitize_text_field( wp_unslash( $_POST['job'] ) ) : '';
		if ( ! is_array( $state ) && '' !== $generation ) {
			return new WP_Error( 'stale', __( 'This job was reset. Refresh its status before continuing.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		if ( is_array( $state ) && $generation !== ( $state['job'] ?? '' ) ) {
			return new WP_Error( 'stale', __( 'The maintenance job changed. Refresh its status before continuing.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		if ( 'reset' === $action ) {
			delete_option( self::state_key( $task ) );
			if ( null !== get_option( self::state_key( $task ), null ) ) {
				return new WP_Error( 'storage', __( 'Reset could not be saved.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
			return array( 'reset' => $task );
		}
		if ( 'start' === $action ) {
			if ( ! self::valid_scope_input() ) {
				return new WP_Error( 'scope', __( 'Invalid scope. Select a category or explicitly choose all categories.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in mutate() via self::guard().
			$scope = isset( $_POST['scope_root'] ) ? absint( wp_unslash( $_POST['scope_root'] ) ) : 0;
			WDG_CMS_Tree_Service::invalidate();
			$ids = self::scope_ids( $scope );
			if ( is_wp_error( $ids ) ) {
				return $ids;
			}
			$data = self::tree_data( true );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			if ( 'empty' === $task ) {
				$ids = self::sort_bottom_up( $ids, $data['terms'] );
			}
			$identities = array();
			foreach ( $ids as $id ) {
				$identities[ $id ] = self::identity( $data['terms'][ $id ] );
			}
			$state = array(
				'task'         => $task,
				'job'          => wp_generate_uuid4(),
				'scope_root'   => $scope,
				'accepted_ids' => $ids,
				'identities'   => $identities,
				'queue'        => $ids,
				'total'        => count( $ids ),
				'processed'    => 0,
				'changed'      => 0,
				'status'       => 'running',
				'started'      => current_time( 'mysql' ),
				'_dirty'       => false,
				'errors'       => array(),
			);
		} else {
			if ( ! is_array( $state ) || empty( $state['job'] ) || ! isset( $state['accepted_ids'], $state['identities'] ) ) {
				return new WP_Error( 'job', __( 'No compatible job found. Reset and start the task again.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
			if ( 'running' !== $state['status'] ) {
				return self::public_state( $state );
			}
			$start  = microtime( true );
			$method = 'do_' . $task;
			$before_changed = (int) $state['changed'];
			WDG_CMS_Tree_Service::suspend_invalidation();
			try {
				while ( $state['queue'] && microtime( true ) - $start < self::TIME_BUDGET ) {
					$id    = (int) array_shift( $state['queue'] );
					$valid = self::validate_candidate( $id, $state );
					if ( is_wp_error( $valid ) ) {
						$state['errors'][] = $valid->get_error_message();
					} else {
						self::$method( $id, $state );
					}
					++$state['processed'];
					if ( ! empty( $state['errors'] ) ) {
						$state['status'] = 'failed';
						break;
					}
				}
			} finally {
				WDG_CMS_Tree_Service::resume_invalidation( (int) $state['changed'] > $before_changed );
			}

			if ( ! $state['queue'] && 'running' === $state['status'] ) {
				if ( in_array( $task, array( 'collapse', 'empty' ), true ) && $state['_dirty'] ) {
					WDG_CMS_Tree_Service::invalidate();
					$current = self::scope_ids( $state['scope_root'] );
					// A removed scope means no work, never global scope. New descendants are excluded.
					$next_queue = is_wp_error( $current ) ? array() : array_values( array_intersect( $state['accepted_ids'], $current ) );
					if ( 'empty' === $task && ! empty( $next_queue ) ) {
						$tree = self::tree_data( false );
						if ( ! is_wp_error( $tree ) ) {
							$next_queue = self::sort_bottom_up( $next_queue, $tree['terms'] );
						}
					}
					$state['queue']  = $next_queue;
					$state['total']  = $state['processed'] + count( $state['queue'] );
					$state['_dirty'] = false;
				}
				if ( ! $state['queue'] ) {
					$state['status']   = 'done';
					$state['finished'] = current_time( 'mysql' );
				}
			}
		}

		update_option( self::state_key( $task ), $state, false );
		if ( get_option( self::state_key( $task ), null ) !== $state ) {
			return new WP_Error( 'storage', __( 'Progress could not be saved. Stop and review the job.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		if ( 'done' === $state['status'] ) {
			update_option( self::lastrun_key( $task ), current_time( 'mysql' ), false );
		}
		return self::public_state( $state );
	}

	/**
	 * Return status of supported maintenance tasks.
	 */
	public static function ajax_status() {
		self::guard();
		self::cleanup_retired_options();
		$out = array();
		foreach ( self::$tasks as $t ) {
			$s         = get_option( self::state_key( $t ), null );
			$out[ $t ] = array(
				'lastrun' => (string) get_option( self::lastrun_key( $t ), '' ),
				'state'   => is_array( $s ) ? self::public_state( $s ) : null,
			);
		}
		wp_send_json_success( $out );
	}

	/**
	 * Reset persisted progress for one maintenance task.
	 */
	public static function ajax_reset() {
		self::mutate( 'reset' );
	}

	/**
	 * Strip internal queue array before returning status to browser.
	 *
	 * @param array<string,mixed> $s Full task state.
	 * @return array<string,mixed>
	 */
	private static function public_state( $s ) {
		return array(
			'task'       => $s['task'],
			'job'        => (string) ( $s['job'] ?? '' ),
			'errors'     => (array) ( $s['errors'] ?? array() ),
			'scope_root' => (int) ( $s['scope_root'] ?? 0 ),
			'status'     => $s['status'],
			'total'      => (int) $s['total'],
			'processed'  => (int) $s['processed'],
			'remaining'  => count( (array) ( $s['queue'] ?? array() ) ),
			'changed'    => (int) $s['changed'],
			'started'    => (string) ( $s['started'] ?? '' ),
			'finished'   => (string) ( $s['finished'] ?? '' ),
		);
	}

	/**
	 * Task 1: Recount + clear cache + fire edited_term hooks.
	 *
	 * @param int                 $id    Term ID.
	 * @param array<string,mixed> $state Task state (by reference).
	 */
	private static function do_resave( $id, &$state ) {
		$t = get_term( $id, 'product_cat' );
		if ( ! $t || is_wp_error( $t ) ) {
			return;
		}
		global $wpdb;
		$wpdb->last_error = '';
		wp_update_term_count_now( array( (int) $t->term_taxonomy_id ), 'product_cat' );
		if ( $wpdb->last_error ) {
			$state['errors'][] = __( 'Category recount failed.', 'category-manager-maintenance-suite-for-woocommerce' );
			return;
		}
		clean_term_cache( array( $id ), 'product_cat' );
		do_action( 'edited_term', $id, $t->term_taxonomy_id, 'product_cat' );
		do_action( 'edited_product_cat', $id, $t->term_taxonomy_id );
		++$state['changed'];
	}

	/**
	 * Task 2: Collapse single-child intermediate category with 0 direct products.
	 *
	 * @param int                 $id    Term ID.
	 * @param array<string,mixed> $state Task state (by reference).
	 */
	private static function do_collapse( $id, &$state ) {
		$scope_root = (int) ( $state['scope_root'] ?? 0 );
		if ( ( $scope_root > 0 && $id === $scope_root ) || wdg_cms_is_default_category( $id ) ) {
			return;
		}
		$term = get_term( $id, 'product_cat' );
		if ( ! $term || is_wp_error( $term ) ) {
			return;
		}
		$children = WDG_CMS_Operation::child_ids( $id );
		if ( is_wp_error( $children ) ) {
			$state['errors'][] = $children->get_error_message();
			return;
		}
		$children = array_map( 'intval', $children );
		if ( array_diff( $children, $state['accepted_ids'] ) ) {
			return;
		}
		$products = self::direct_product_count( $id );
		if ( PHP_INT_MAX === $products ) {
			$state['errors'][] = __( 'Product assignments could not be read.', 'category-manager-maintenance-suite-for-woocommerce' );
			return;
		}
		if ( 1 !== count( $children ) || $products > 0 ) {
			return;
		}
		$valid = self::validate_candidate( $children[0], $state );
		if ( is_wp_error( $valid ) ) {
			$state['errors'][] = $valid->get_error_message();
			return;
		}

		$r = wp_update_term( $children[0], 'product_cat', array( 'parent' => (int) $term->parent ) );
		wp_cache_delete( $children[0], 'terms' );
		$child = get_term( $children[0], 'product_cat' );
		if ( is_wp_error( $r ) || ! $r || ! $child || is_wp_error( $child ) || (int) $child->parent !== (int) $term->parent ) {
			$state['errors'][] = __( 'Child move could not be verified; source preserved.', 'category-manager-maintenance-suite-for-woocommerce' );
			return;
		}
		// Refresh the full child identity (including slug in case WP auto-deduplicated it on promotion).
		$state['identities'][ $children[0] ] = self::identity( $child );
		++$state['changed']; // The child move is already a real change, even if deletion fails.
		$state['_dirty'] = true;
		$child_count     = self::db_child_cat_count( $id );
		$object_count    = self::db_object_count( $id );
		if ( $child_count > 0 || $object_count > 0 ) {
			$state['errors'][] = __( 'The child was moved, but the source could not be safely deleted. Review the partial change.', 'category-manager-maintenance-suite-for-woocommerce' );
			return;
		}
		if ( ! self::delete_verified( $id ) ) {
			$state['errors'][] = __( 'The child was moved, but the source could not be safely deleted. Review the partial change.', 'category-manager-maintenance-suite-for-woocommerce' );
		}
	}

	/**
	 * Task 3: Multi-pass prune empty categories (protects default category).
	 *
	 * @param int                 $id    Term ID.
	 * @param array<string,mixed> $state Task state (by reference).
	 */
	private static function do_empty( $id, &$state ) {
		if ( wdg_cms_is_default_category( $id ) ) {
			return;
		}
		$children = self::db_child_cat_count( $id );
		$objects  = self::db_object_count( $id );
		if ( PHP_INT_MAX === $children || PHP_INT_MAX === $objects ) {
			$state['errors'][] = __( 'Category assignments or children could not be read.', 'category-manager-maintenance-suite-for-woocommerce' );
			return;
		}
		if ( $children > 0 || $objects > 0 ) {
			return;
		}
		$t = get_term( $id, 'product_cat' );
		if ( ! $t || is_wp_error( $t ) ) {
			return;
		}
		if ( self::delete_verified( $id ) ) {
			++$state['changed'];
			$state['_dirty'] = true;
		} else {
			$state['errors'][] = __( 'Source deletion could not be verified.', 'category-manager-maintenance-suite-for-woocommerce' );
		}
	}

	private static function delete_verified( $id ) {
		global $wpdb;
		$wpdb->last_error = '';
		$result           = wp_delete_term( $id, 'product_cat' );
		if ( true !== $result || $wpdb->last_error ) {
			return false;
		}
		wp_cache_delete( $id, 'terms' );
		$term = get_term( $id, 'product_cat' );
		return ! $wpdb->last_error && ! $term;
	}

	/**
	 * Task 4: Normalize UTF-8 / percent-encoded slugs to clean ASCII slugs.
	 *
	 * @param int                 $id    Term ID.
	 * @param array<string,mixed> $state Task state (by reference).
	 */
	private static function do_slugs( $id, &$state ) {
		$t = get_term( $id, 'product_cat' );
		if ( ! $t || is_wp_error( $t ) ) {
			return;
		}
		$clean = self::transliterate_slug( $t->slug );
		if ( '' === $clean || $clean === $t->slug ) {
			return;
		}
		$unique = wp_unique_term_slug( $clean, $t );
		$res    = wp_update_term( $id, 'product_cat', array( 'slug' => $unique ) );
		wp_cache_delete( $id, 'terms' );
		$actual = get_term( $id, 'product_cat' );
		if ( ! is_wp_error( $res ) && $res && $actual && ! is_wp_error( $actual ) && $actual->slug === $unique ) {
			++$state['changed'];
			$state['identities'][ $id ] = self::identity( $actual );
		} else {
			$state['errors'][] = __( 'Category changes could not be verified.', 'category-manager-maintenance-suite-for-woocommerce' );
		}
	}

	/**
	 * Live DB lookup helpers for destructive double-checks.
	 *
	 * @param int $id Term ID.
	 * @return int
	 */
	private static function get_ttid( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s",
				$id,
				'product_cat'
			)
		);
		return null === $result || ! empty( $wpdb->last_error ) ? -1 : (int) $result;
	}

	/**
	 * Live DB direct child category count.
	 *
	 * @param int $id Term ID.
	 * @return int
	 */
	private static function db_child_cat_count( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s AND parent = %d",
				'product_cat',
				$id
			)
		);
		return null === $result || ! empty( $wpdb->last_error ) ? PHP_INT_MAX : (int) $result;
	}

	/**
	 * Live DB object relationship count for a term.
	 *
	 * @param int $id Term ID.
	 * @return int
	 */
	private static function db_object_count( $id ) {
		global $wpdb;
		$ttid = self::get_ttid( $id );
		if ( $ttid <= 0 ) {
			return PHP_INT_MAX;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = %d",
				$ttid
			)
		);
		return null === $result || ! empty( $wpdb->last_error ) ? PHP_INT_MAX : (int) $result;
	}

	/**
	 * Live DB direct product count for a term.
	 *
	 * @param int $id Term ID.
	 * @return int
	 */
	private static function direct_product_count( $id ) {
		global $wpdb;
		$ttid = self::get_ttid( $id );
		if ( $ttid <= 0 ) {
			return PHP_INT_MAX;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->term_relationships} tr
				 INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_type = 'product'
				 WHERE tr.term_taxonomy_id = %d",
				$ttid
			)
		);
		return null === $result || ! empty( $wpdb->last_error ) ? PHP_INT_MAX : (int) $result;
	}
}
