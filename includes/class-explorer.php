<?php
/**
 * Module 1: Fast Category Tree Explorer AJAX Controller.
 *
 * Uses WDG_CMS_Tree_Service (2 grouped queries, transient-cached) instead of
 * hundreds of per-node COUNT(DISTINCT) SQL queries, and uses native wp_delete_term()
 * safely in chunked leaves-first batches without desyncing WooCommerce lookup tables.
 *
 * Copyright (C) 2026 Marc Geppert (Webdesign Geppert)
 *
 * @package WdgCategoryManagerSuite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WDG_CMS_Explorer {

	/**
	 * Register Explorer AJAX actions.
	 */
	public static function init() {
		$actions = array(
			'tree'        => 'ajax_tree',
			'node'        => 'ajax_node',
			'search'      => 'ajax_search',
			'products'    => 'ajax_products',
			'prod_thumb'  => 'ajax_prod_thumb',
			'prod_unlink' => 'ajax_prod_unlink',
			'prod_move'   => 'ajax_prod_move',
			'delete'      => 'ajax_delete',
			'merge'       => 'ajax_merge',
			'move'        => 'ajax_move',
			'create'      => 'ajax_create',
			'rename'      => 'ajax_rename',
			'recount'     => 'ajax_recount',
		);
		foreach ( $actions as $key => $method ) {
			add_action( 'wp_ajax_wdg_cms_exp_' . $key, array( __CLASS__, $method ) );
		}
	}

	/**
	 * Verify AJAX nonce and manage_woocommerce capability.
	 */
	private static function guard() {
		check_ajax_referer( 'wdg_cms_nonce', 'nonce' );
		if ( ! wdg_cms_user_can_manage() ) {
			wp_send_json_error( array( 'msg' => __( 'Insufficient permissions.', 'wdg-category-manager-suite' ) ), 403 );
		}
	}

	/** Never turn a failed tree read into a successful empty explorer. */
	private static function tree_data() {
		try {
			return WDG_CMS_Tree_Service::get_data( false );
		} catch ( Throwable $error ) {
			wp_send_json_error( array( 'msg' => __( 'Category data could not be loaded. Please try again.', 'wdg-category-manager-suite' ) ), 503 );
		}
	}

	/**
	 * Return top-level root categories for the left tree pane.
	 */
	public static function ajax_tree() {
		self::guard();
		$data  = self::tree_data();
		$roots = $data['children'][0] ?? array();
		$out   = array();

		foreach ( $roots as $tid ) {
			$t      = $data['terms'][ $tid ] ?? null;
			$counts = WDG_CMS_Tree_Service::get_counts( $tid );
			if ( ! $t ) {
				continue;
			}
			$out[] = array(
				'id'           => $tid,
				'name'         => $t['name'],
				'pub'          => $counts['rec_pub'],
				'draft'        => $counts['rec_draft'],
				'has_children' => ! $counts['is_leaf'],
				'is_leaf'      => $counts['is_leaf'],
				'badge'        => (string) apply_filters( 'wdg_cms_category_badge', '', $tid ),
			);
		}
		wp_send_json_success( $out );
	}

	/**
	 * Return node details + direct children in O(children) RAM.
	 */
	public static function ajax_node() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$tid  = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$data = self::tree_data();
		$t    = $data['terms'][ $tid ] ?? null;
		if ( ! $t ) {
			wp_send_json_error( array( 'msg' => __( 'Category not found.', 'wdg-category-manager-suite' ) ), 404 );
		}

		$kids = array();
		foreach ( $data['children'][ $tid ] ?? array() as $cid ) {
			$ct = $data['terms'][ $cid ] ?? null;
			if ( ! $ct ) {
				continue;
			}
			$cc     = WDG_CMS_Tree_Service::get_counts( $cid );
			$kids[] = array(
				'id'           => $cid,
				'name'         => $ct['name'],
				'slug'         => $ct['slug'],
				'path'         => WDG_CMS_Tree_Service::get_path_label( $cid ),
				'pub'          => $cc['rec_pub'],
				'draft'        => $cc['rec_draft'],
				'has_children' => ! $cc['is_leaf'],
				'is_leaf'      => $cc['is_leaf'],
				'badge'        => (string) apply_filters( 'wdg_cms_category_badge', '', $cid ),
			);
		}

		$counts = WDG_CMS_Tree_Service::get_counts( $tid );
		$link   = get_term_link( $tid, 'product_cat' );

		wp_send_json_success(
			array(
				'id'          => $tid,
				'name'        => $t['name'],
				'slug'        => $t['slug'],
				'parent'      => (int) $t['parent'],
				'path'        => WDG_CMS_Tree_Service::get_path_names( $tid ),
				'link'        => is_wp_error( $link ) ? '' : (string) $link,
				'counts'      => $counts,
				'child_count' => $counts['child_count'],
				'is_leaf'     => $counts['is_leaf'],
				'is_default'  => wdg_cms_is_default_category( $tid ),
				'badge'       => (string) apply_filters( 'wdg_cms_category_badge', '', $tid ),
				'children'    => $kids,
			)
		);
	}

	/**
	 * Server-side full-path category search (used by tree jump search and modal category pickers).
	 */
	public static function ajax_search() {
		self::guard();
		self::tree_data();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$q = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$exclude = isset( $_POST['exclude'] ) ? absint( wp_unslash( $_POST['exclude'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$limit = isset( $_POST['limit'] ) ? max( 1, min( 100, absint( wp_unslash( $_POST['limit'] ) ) ) ) : 40;
		wp_send_json_success( WDG_CMS_Tree_Service::search( $q, $limit, $exclude ) );
	}

	/**
	 * Paginated products directly assigned to a category.
	 */
	public static function ajax_products() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$per = isset( $_POST['per'] ) ? max( 1, min( 100, absint( wp_unslash( $_POST['per'] ) ) ) ) : 20;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$page = isset( $_POST['page'] ) ? max( 1, absint( wp_unslash( $_POST['page'] ) ) ) : 1;

		if ( $id <= 0 ) {
			wp_send_json_error( array( 'msg' => __( 'Category not found.', 'wdg-category-manager-suite' ) ), 404 );
		}

		$q = new WP_Query(
			array(
				'post_type'      => 'product',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
				'posts_per_page' => $per,
				'paged'          => $page,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'tax_query'      => array(
					array(
						'taxonomy'         => 'product_cat',
						'field'            => 'term_id',
						'terms'            => $id,
						'include_children' => false,
					),
				),
				'no_found_rows'  => false,
				'fields'         => 'ids',
			)
		);

		// IDs-only queries skip normal post/meta cache priming. Prime this bounded page once.
		if ( $q->posts && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_map( 'intval', $q->posts ), false, true );
		}
		$items = array();
		foreach ( $q->posts as $pid ) {
			$items[] = array(
				'id'     => (int) $pid,
				'title'  => get_the_title( $pid ),
				'status' => (string) get_post_status( $pid ),
				'sku'    => (string) get_post_meta( $pid, '_sku', true ),
				'edit'   => (string) get_edit_post_link( $pid, '' ),
			);
		}

		wp_send_json_success(
			array(
				'items' => $items,
				'total' => (int) $q->found_posts,
				'pages' => max( 1, (int) $q->max_num_pages ),
				'page'  => $page,
				'per'   => $per,
			)
		);
	}

	/**
	 * Lazy product thumbnail URL for hover preview.
	 */
	public static function ajax_prod_thumb() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$pid = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		if ( $pid <= 0 || 'product' !== get_post_type( $pid ) ) {
			wp_send_json_error();
		}
		$img = get_the_post_thumbnail_url( $pid, 'thumbnail' );
		if ( ! $img ) {
			$gallery = (string) get_post_meta( $pid, '_product_image_gallery', true );
			if ( '' !== $gallery ) {
				$first = absint( explode( ',', $gallery )[0] );
				if ( $first > 0 ) {
					$img = wp_get_attachment_image_url( $first, 'thumbnail' );
				}
			}
		}
		wp_send_json_success( array( 'url' => $img ? (string) $img : '' ) );
	}

	/**
	 * Unlink selected products from the current category (products themselves are never deleted).
	 */
	public static function ajax_prod_unlink() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$from = isset( $_POST['from'] ) ? absint( wp_unslash( $_POST['from'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; mapped through absint below.
		$raw_prods = isset( $_POST['products'] ) ? (array) wp_unslash( $_POST['products'] ) : array();
		$products  = array_values( array_filter( array_map( 'absint', $raw_prods ) ) );

		if ( $from <= 0 || empty( $products ) ) {
			wp_send_json_error( array( 'msg' => __( 'Category or products are missing.', 'wdg-category-manager-suite' ) ) );
		}
		$from_term = get_term( $from, 'product_cat' );
		if ( ! $from_term || is_wp_error( $from_term ) ) {
			wp_send_json_error( array( 'msg' => __( 'Category not found.', 'wdg-category-manager-suite' ) ) );
		}

		$done     = 0;
		$orphaned = 0;
		WDG_CMS_Tree_Service::suspend_invalidation();
		try {
			foreach ( $products as $pid ) {
				if ( 'product' !== get_post_type( $pid ) ) {
					continue;
				}
				$r = wp_remove_object_terms( $pid, array( $from ), 'product_cat' );
				if ( true === $r ) {
					++$done;
					$left = wp_get_object_terms( $pid, 'product_cat', array( 'fields' => 'ids' ) );
					if ( ! is_wp_error( $left ) && empty( $left ) ) {
						++$orphaned;
					}
				}
			}
			wp_update_term_count_now( array( (int) $from_term->term_taxonomy_id ), 'product_cat' );
		} finally {
			WDG_CMS_Tree_Service::resume_invalidation( true );
		}

		wp_send_json_success(
			array(
				'unlinked' => $done,
				'orphaned' => $orphaned,
			)
		);
	}

	/**
	 * Move (replace) or additionally assign selected products to a target category.
	 */
	public static function ajax_prod_move() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$from = isset( $_POST['from'] ) ? absint( wp_unslash( $_POST['from'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$target = isset( $_POST['target'] ) ? absint( wp_unslash( $_POST['target'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$mode = ( isset( $_POST['mode'] ) && 'replace' === sanitize_key( wp_unslash( $_POST['mode'] ) ) ) ? 'replace' : 'add';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; mapped through absint below.
		$raw_prods = isset( $_POST['products'] ) ? (array) wp_unslash( $_POST['products'] ) : array();
		$products  = array_values( array_filter( array_map( 'absint', $raw_prods ) ) );

		if ( $target <= 0 || empty( $products ) ) {
			wp_send_json_error( array( 'msg' => __( 'Target category or products are missing.', 'wdg-category-manager-suite' ) ) );
		}
		$target_term = get_term( $target, 'product_cat' );
		if ( ! $target_term || is_wp_error( $target_term ) ) {
			wp_send_json_error( array( 'msg' => __( 'Target category not found.', 'wdg-category-manager-suite' ) ) );
		}

		$done   = 0;
		$errors = array();
		WDG_CMS_Tree_Service::suspend_invalidation();
		try {
			foreach ( $products as $pid ) {
				if ( 'product' !== get_post_type( $pid ) ) {
					$errors[] = '#' . $pid . ': ' . __( 'Product not found.', 'wdg-category-manager-suite' );
					continue;
				}
				$result = WDG_CMS_Operation::transfer( $pid, $target, 'replace' === $mode ? $from : 0 );
				if ( is_wp_error( $result ) ) {
					$errors[] = '#' . $pid . ': ' . $result->get_error_message();
					continue;
				}
				++$done;
			}
			$recount_ttids = array( (int) $target_term->term_taxonomy_id );
			if ( $from > 0 ) {
				$from_term = get_term( $from, 'product_cat' );
				if ( $from_term && ! is_wp_error( $from_term ) ) {
					$recount_ttids[] = (int) $from_term->term_taxonomy_id;
				}
			}
			wp_update_term_count_now( array_values( array_unique( $recount_ttids ) ), 'product_cat' );
		} finally {
			WDG_CMS_Tree_Service::resume_invalidation( true );
		}

		wp_send_json_success(
			array(
				'moved'  => $done,
				'errors' => $errors,
				'mode'   => $mode,
			)
		);
	}

	/**
	 * Count or fetch product IDs whose ENTIRE product_cat assignment lies inside $term_ids.
	 *
	 * @param int[] $term_ids    Term IDs slated for deletion.
	 * @param bool  $return_ids  True to return product IDs; false to return integer count.
	 * @return int|int[]|WP_Error
	 */
	private static function find_orphaned_products( $term_ids, $return_ids = false ) {
		global $wpdb;
		$term_ids = array_values( array_unique( array_filter( array_map( 'absint', $term_ids ) ) ) );
		if ( empty( $term_ids ) ) {
			return $return_ids ? array() : 0;
		}
		$marks  = implode( ',', array_fill( 0, count( $term_ids ), '%d' ) );
		$params = array_merge( array( 'product_cat', 'product_cat' ), $term_ids, $term_ids );

		// Restrict grouping via indexed semi-join to only objects assigned to at least one candidate term.
		$inner = "SELECT tr.object_id
		          FROM {$wpdb->term_relationships} tr
		          INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id AND tt.taxonomy = %s
		          INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_type = 'product'
		          WHERE tr.object_id IN (
		              SELECT tr2.object_id
		              FROM {$wpdb->term_relationships} tr2
		              INNER JOIN {$wpdb->term_taxonomy} tt2 ON tr2.term_taxonomy_id = tt2.term_taxonomy_id AND tt2.taxonomy = %s
		              WHERE tt2.term_id IN ({$marks})
		          )
		          GROUP BY tr.object_id
		          HAVING SUM(CASE WHEN tt.term_id NOT IN ({$marks}) THEN 1 ELSE 0 END) = 0";

		if ( $return_ids ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$result = $wpdb->get_col( $wpdb->prepare( $inner, $params ) );
			return ! empty( $wpdb->last_error ) || ! is_array( $result ) ? new WP_Error( 'read', __( 'Product assignments could not be read.', 'wdg-category-manager-suite' ) ) : array_map( 'intval', $result );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- SQL structure uses internal identifiers and generated placeholders only; all data values are supplied to prepare().
		$result = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM ({$inner}) x", $params ) );
		return ! empty( $wpdb->last_error ) || null === $result ? new WP_Error( 'read', __( 'Product assignments could not be read.', 'wdg-category-manager-suite' ) ) : (int) $result;
	}

	/**
	 * Sort term IDs leaves-first (deepest descendants first, then ascending term ID).
	 *
	 * @param int[]              $ids   Term IDs.
	 * @param array<int,mixed>   $terms Tree service terms map.
	 * @return int[]
	 */
	private static function sort_leaves_first( $ids, $terms ) {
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
	 * Preview or execute chunked leaves-first multi-delete using native wp_delete_term().
	 */
	public static function ajax_delete() {
		self::guard();
		$lock = WDG_CMS_Operation::lock( 'catalogue' );
		if ( is_wp_error( $lock ) ) {
			WDG_CMS_Operation::respond( $lock );
		}
		try {
			$result = self::delete_batch();
		} finally {
			WDG_CMS_Operation::unlock( $lock );
		}
		WDG_CMS_Operation::respond( $result );
	}

	private static function delete_batch() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in ajax_delete() via self::guard().
		$confirm = isset( $_POST['confirm'] ) ? absint( wp_unslash( $_POST['confirm'] ) ) : 0;
		if ( 1 !== $confirm ) {
			WDG_CMS_Tree_Service::invalidate();
			try {
				$tree = WDG_CMS_Tree_Service::get_data( false );
			} catch ( Throwable $error ) {
				return new WP_Error( 'tree', __( 'Category data could not be loaded. Please try again.', 'wdg-category-manager-suite' ) );
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified in ajax_delete(); mapped through absint below.
			$raw_ids = isset( $_POST['ids'] ) ? (array) wp_unslash( $_POST['ids'] ) : array();
			$roots   = array_values( array_unique( array_filter( array_map( 'absint', $raw_ids ) ) ) );
			if ( ! $roots ) {
				return new WP_Error( 'empty', __( 'Nothing selected.', 'wdg-category-manager-suite' ) );
			}
			$all  = array();
			$rows = array();
			foreach ( $roots as $id ) {
				$term = get_term( $id, 'product_cat' );
				if ( ! $term || is_wp_error( $term ) ) {
					return new WP_Error( 'scope', __( 'A selected category is missing. Please refresh.', 'wdg-category-manager-suite' ) );
				}
				$set    = WDG_CMS_Tree_Service::get_descendants( $id, true );
				$all    = array_merge( $all, $set );
				$rows[] = array(
					'id'      => $id,
					'name'    => $term->name,
					'path'    => WDG_CMS_Tree_Service::get_path_label( $id ),
					'subcats' => max( 0, count( $set ) - 1 ),
				);
			}
			$all      = self::sort_leaves_first( array_values( array_unique( array_map( 'intval', $all ) ) ), $tree['terms'] );
			$versions = array();
			foreach ( $all as $id ) {
				$version = WDG_CMS_Operation::term_version( $id );
				if ( is_wp_error( $version ) ) {
					return $version;
				}
				$versions[ $id ] = $version;
			}
			$orphans = self::find_orphaned_products( $all );
			if ( is_wp_error( $orphans ) ) {
				return $orphans;
			}
			$token = WDG_CMS_Operation::create_review(
				'delete',
				array(
					'ids'       => $all,
					'versions'  => $versions,
					'completed' => array(),
					'blocked'   => array(),
					'reassign'  => null,
				)
			);
			if ( is_wp_error( $token ) ) {
				return $token;
			}
			return array(
				'preview'           => true,
				'token'             => $token,
				'rows'              => $rows,
				'categories'        => count( $all ),
				'products_orphaned' => $orphans,
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in ajax_delete() via self::guard().
		$token  = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		$review = WDG_CMS_Operation::review( 'delete', $token );
		if ( is_wp_error( $review ) ) {
			return $review;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in ajax_delete() via self::guard().
		$reassign = isset( $_POST['reassign'] ) ? absint( wp_unslash( $_POST['reassign'] ) ) : 0;
		if ( null !== $review['reassign'] && $review['reassign'] !== $reassign ) {
			return new WP_Error( 'target', __( 'The reassignment target changed. Please preview again.', 'wdg-category-manager-suite' ) );
		}
		if ( $reassign > 0 ) {
			$target = get_term( $reassign, 'product_cat' );
			if ( ! $target || is_wp_error( $target ) || in_array( $reassign, $review['ids'], true ) ) {
				return new WP_Error( 'target', __( 'Choose a valid reassignment category outside the accepted deletion set.', 'wdg-category-manager-suite' ) );
			}
		}

		$review['reassign'] = $reassign;
		$scope              = array_values( array_diff( $review['ids'], $review['completed'], array_keys( $review['blocked'] ) ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in ajax_delete() via self::guard().
		$batch       = isset( $_POST['batch'] ) ? max( 1, min( 50, absint( wp_unslash( $_POST['batch'] ) ) ) ) : 15;
		$started     = microtime( true );
		$time_budget = 9.0;
		$reassigned  = 0;
		$deleted     = 0;
		$attempted   = 0;
		$budget_hit  = false;

		WDG_CMS_Tree_Service::suspend_invalidation();
		try {
			// Time-budgeted orphan rescue before deleting any categories.
			if ( $reassign > 0 && $scope ) {
				$orphans = self::find_orphaned_products( $scope, true );
				if ( is_wp_error( $orphans ) ) {
					return $orphans;
				}
				foreach ( $orphans as $pid ) {
					$result = WDG_CMS_Operation::transfer( $pid, $reassign );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					++$reassigned;
					if ( ( microtime( true ) - $started ) > $time_budget ) {
						$budget_hit = true;
						break;
					}
				}
			}

			// Validate and delete only the current batch's terms (leaves-first order).
			if ( ! $budget_hit ) {
				foreach ( $scope as $id ) {
					if ( isset( $review['blocked'][ $id ] ) ) {
						continue;
					}
					// Exclude WooCommerce's protected default category from stale-object false failures.
					if ( wdg_cms_is_default_category( $id ) ) {
						$review['blocked'][ $id ] = __( 'Default product category cannot be deleted.', 'wdg-category-manager-suite' );
						continue;
					}
					$current = WDG_CMS_Operation::term_version( $id );
					if ( is_wp_error( $current ) ) {
						WDG_CMS_Operation::save_review( 'delete', $token, $review );
						return $current;
					}
					$expected             = $review['versions'][ $id ];
					$expected['children'] = array_values( array_diff( $expected['children'], $review['completed'] ) );
					if ( $current !== $expected ) {
						WDG_CMS_Operation::save_review( 'delete', $token, $review );
						return new WP_Error( 'stale', __( 'Categories, children or assignments changed after preview. Please preview again.', 'wdg-category-manager-suite' ) );
					}
					// Never delete a parent that still has a live child (e.g. a blocked descendant).
					if ( ! empty( $current['children'] ) ) {
						continue;
					}
					++$attempted;
					$result = wp_delete_term( $id, 'product_cat' );
					wp_cache_delete( $id, 'terms' );
					if ( true === $result && ! get_term( $id, 'product_cat' ) ) {
						$review['completed'][] = $id;
						++$deleted;
					} else {
						$review['blocked'][ $id ] = is_wp_error( $result ) ? $result->get_error_message() : __( 'Deletion could not be verified.', 'wdg-category-manager-suite' );
					}
					if ( $attempted >= $batch || ( microtime( true ) - $started ) > $time_budget ) {
						break;
					}
				}
			}
		} finally {
			WDG_CMS_Tree_Service::resume_invalidation( $deleted > 0 || $reassigned > 0 );
		}

		// Save checkpoint once per batch.
		if ( ! WDG_CMS_Operation::save_review( 'delete', $token, $review ) ) {
			return new WP_Error( 'storage', __( 'Progress could not be saved. Stop and create a fresh preview.', 'wdg-category-manager-suite' ) );
		}

		$remaining = count( $review['ids'] ) - count( $review['completed'] );
		$pending   = array_diff( $review['ids'], $review['completed'], array_keys( $review['blocked'] ) );
		$errors    = array();
		foreach ( $review['blocked'] as $id => $message ) {
			$errors[] = '#' . $id . ': ' . $message;
		}
		return array(
			'preview'    => false,
			'token'      => $token,
			'deleted'    => $deleted,
			'remaining'  => $remaining,
			'reassigned' => $reassigned,
			'errors'     => $errors,
			'done'       => 0 === $remaining,
			'stopped'    => ! $budget_hit && ( empty( $pending ) || ( 0 === $attempted && 0 === $deleted && 0 === $reassigned ) ),
			'progress'   => $attempted + $reassigned,
		);
	}

	/**
	 * Preview or execute chunked merge of source categories into one target survivor.
	 */
	public static function ajax_merge() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; mapped through absint below.
		$raw_sources = isset( $_POST['sources'] ) ? (array) wp_unslash( $_POST['sources'] ) : array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$target = isset( $_POST['target'] ) ? absint( wp_unslash( $_POST['target'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$confirm = isset( $_POST['confirm'] ) ? absint( wp_unslash( $_POST['confirm'] ) ) : 0;
		$sources = array_values( array_diff( array_filter( array_map( 'absint', $raw_sources ) ), array( $target ) ) );

		if ( empty( $sources ) || $target <= 0 ) {
			wp_send_json_error( array( 'msg' => __( 'Source or target category is missing.', 'wdg-category-manager-suite' ) ) );
		}
		$target_term = get_term( $target, 'product_cat' );
		if ( ! $target_term || is_wp_error( $target_term ) ) {
			wp_send_json_error( array( 'msg' => __( 'Target category is invalid.', 'wdg-category-manager-suite' ) ) );
		}

		if ( 1 !== $confirm ) {
			self::tree_data();
			$move_total = 0;
			$rows       = array();
			foreach ( $sources as $s ) {
				$prod = WDG_CMS_Operation::objects_in_term( $s );
				if ( is_wp_error( $prod ) ) {
					WDG_CMS_Operation::respond( $prod );
				}
				$prod        = (array) $prod;
				$move_total += count( $prod );
				$st          = get_term( $s, 'product_cat' );
				$rows[]      = array(
					'id'       => $s,
					'name'     => ( $st && ! is_wp_error( $st ) ) ? $st->name : ( '#' . $s ),
					'path'     => WDG_CMS_Tree_Service::get_path_label( $s ),
					'move'     => count( $prod ),
					'children' => count( WDG_CMS_Tree_Service::get_descendants( $s, false ) ),
				);
			}
			wp_send_json_success(
				array(
					'preview'     => true,
					'rows'        => $rows,
					'target_name' => $target_term->name,
					'target_path' => WDG_CMS_Tree_Service::get_path_label( $target ),
					'move_total'  => $move_total,
				)
			);
		}

		$lock = WDG_CMS_Operation::lock( 'catalogue' );
		if ( is_wp_error( $lock ) ) {
			WDG_CMS_Operation::respond( $lock );
		}

		// Time-budgeted chunked merge pass so large merges never hit PHP timeout.
		$t_start    = microtime( true );
		$t_budget   = 9.0;
		$moved      = 0;
		$deleted    = 0;
		$remaining  = 0;
		$errors     = array();
		$incomplete = array();

		WDG_CMS_Tree_Service::suspend_invalidation();
		try {
			foreach ( $sources as $s ) {
				$source_term = get_term( $s, 'product_cat' );
				if ( is_wp_error( $source_term ) ) {
					$errors[]         = $source_term->get_error_message();
					$incomplete[ $s ] = true;
					continue;
				}
				if ( ! $source_term ) {
					continue;
				}
				$prod = WDG_CMS_Operation::objects_in_term( $s );
				if ( is_wp_error( $prod ) ) {
					$errors[]         = $prod->get_error_message();
					$incomplete[ $s ] = true;
					continue;
				}
				if ( ! empty( $prod ) ) {
					foreach ( array_slice( (array) $prod, 0, 200 ) as $pid ) {
						$transfer = WDG_CMS_Operation::transfer( (int) $pid, $target, $s );
						if ( is_wp_error( $transfer ) ) {
							$errors[]         = '#' . $pid . ': ' . $transfer->get_error_message();
							$incomplete[ $s ] = true;
							continue;
						}
						++$moved;
						if ( ( microtime( true ) - $t_start ) > $t_budget ) {
							break 2;
						}
					}
					// Re-check if more products remain on $s before deleting.
					$left = WDG_CMS_Operation::objects_in_term( $s );
					if ( is_wp_error( $left ) ) {
						$errors[]         = $left->get_error_message();
						$incomplete[ $s ] = true;
						continue;
					}
					if ( ! empty( $left ) || isset( $incomplete[ $s ] ) ) {
						++$remaining;
						continue;
					}
				}

				// Reparent direct children to target (guard against cycle if target is inside $s).
				$target_ancestors = get_ancestors( $target, 'product_cat', 'taxonomy' );
				$direct_children  = WDG_CMS_Operation::child_ids( $s );
				if ( is_wp_error( $direct_children ) ) {
					$errors[]         = $direct_children->get_error_message();
					$incomplete[ $s ] = true;
					continue;
				}
				foreach ( $direct_children as $cid ) {
					$cid = (int) $cid;
					if ( $cid === $target || in_array( $cid, $target_ancestors, true ) ) {
						continue;
					}
					$updated = wp_update_term( $cid, 'product_cat', array( 'parent' => $target ) );
					wp_cache_delete( $cid, 'terms' );
					$check = get_term( $cid, 'product_cat' );
					if ( is_wp_error( $updated ) || ! $updated || ! $check || is_wp_error( $check ) || (int) $check->parent !== $target ) {
						$errors[]         = '#' . $cid . ': ' . __( 'Child move failed; source preserved.', 'wdg-category-manager-suite' );
						$incomplete[ $s ] = true;
					}
				}
				if ( isset( $incomplete[ $s ] ) ) {
					continue;
				}
				$left = WDG_CMS_Operation::objects_in_term( $s );
				if ( is_wp_error( $left ) || ! empty( $left ) ) {
					$errors[]         = __( 'Source assignments changed or could not be verified.', 'wdg-category-manager-suite' );
					$incomplete[ $s ] = true;
					continue;
				}
				if ( ! wdg_cms_is_default_category( $s ) ) {
					$result = wp_delete_term( $s, 'product_cat' );
					wp_cache_delete( $s, 'terms' );
					if ( true === $result && ! get_term( $s, 'product_cat' ) ) {
						++$deleted;
					} else {
						$errors[]         = is_wp_error( $result ) ? $result->get_error_message() : __( 'Source deletion could not be verified.', 'wdg-category-manager-suite' );
						$incomplete[ $s ] = true;
					}
				}
			}

			// Count remaining source categories still existing.
			$remaining = 0;
			foreach ( $sources as $s ) {
				wp_cache_delete( $s, 'terms' );
				$term = get_term( $s, 'product_cat' );
				if ( is_wp_error( $term ) || isset( $incomplete[ $s ] ) ) {
					++$remaining;
					continue;
				}
				if ( ! $term ) {
					continue;
				}
				$left = WDG_CMS_Operation::objects_in_term( $s );
				if ( is_wp_error( $left ) || ! empty( $left ) || ! wdg_cms_is_default_category( $s ) ) {
					++$remaining;
				}
			}

			wp_update_term_count_now( array( (int) $target_term->term_taxonomy_id ), 'product_cat' );
		} finally {
			WDG_CMS_Tree_Service::resume_invalidation( true );
			WDG_CMS_Operation::unlock( $lock );
		}

		wp_send_json_success(
			array(
				'preview'   => false,
				'moved'     => $moved,
				'errors'    => $errors,
				'deleted'   => $deleted,
				'remaining' => $remaining,
				'done'      => 0 === $remaining,
			)
		);
	}

	/**
	 * Move one category under a new parent (0 = top level), preventing cycles with an uncached DB walk.
	 */
	public static function ajax_move() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$new_parent = isset( $_POST['parent'] ) ? absint( wp_unslash( $_POST['parent'] ) ) : 0;

		wp_cache_delete( $id, 'terms' );
		$term = get_term( $id, 'product_cat' );
		if ( ! $term || is_wp_error( $term ) ) {
			wp_send_json_error( array( 'msg' => __( 'Category not found.', 'wdg-category-manager-suite' ) ) );
		}
		if ( $new_parent === $id ) {
			wp_send_json_error( array( 'msg' => __( 'A category cannot be its own parent.', 'wdg-category-manager-suite' ) ) );
		}
		if ( $new_parent > 0 ) {
			wp_cache_delete( $new_parent, 'terms' );
			$parent_term = get_term( $new_parent, 'product_cat' );
			if ( ! $parent_term || is_wp_error( $parent_term ) ) {
				wp_send_json_error( array( 'msg' => __( 'Target parent category is invalid.', 'wdg-category-manager-suite' ) ) );
			}
			// Walk uncached ancestors of $new_parent up to root to detect cycles without relying on stale cache.
			$cur   = (int) $parent_term->parent;
			$seen  = array( $new_parent => true );
			$depth = 0;
			while ( $cur > 0 && ! isset( $seen[ $cur ] ) && $depth < 100 ) {
				if ( $cur === $id ) {
					wp_send_json_error( array( 'msg' => __( 'Target lies beneath this category and would create a cycle.', 'wdg-category-manager-suite' ) ) );
				}
				$seen[ $cur ] = true;
				wp_cache_delete( $cur, 'terms' );
				$anc = get_term( $cur, 'product_cat' );
				if ( ! $anc || is_wp_error( $anc ) ) {
					break;
				}
				$cur = (int) $anc->parent;
				++$depth;
			}
			if ( term_is_ancestor_of( $id, $new_parent, 'product_cat' ) ) {
				wp_send_json_error( array( 'msg' => __( 'Target lies beneath this category and would create a cycle.', 'wdg-category-manager-suite' ) ) );
			}
		}

		$res = wp_update_term( $id, 'product_cat', array( 'parent' => $new_parent ) );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'msg' => $res->get_error_message() ) );
		}
		WDG_CMS_Tree_Service::invalidate();
		wp_send_json_success(
			array(
				'moved'  => $id,
				'parent' => $new_parent,
			)
		);
	}

	/**
	 * Create a new subcategory under $parent.
	 */
	public static function ajax_create() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$parent = isset( $_POST['parent'] ) ? absint( wp_unslash( $_POST['parent'] ) ) : 0;
		if ( '' === $name ) {
			wp_send_json_error( array( 'msg' => __( 'Please enter a category name.', 'wdg-category-manager-suite' ) ) );
		}
		$res = wp_insert_term( $name, 'product_cat', array( 'parent' => $parent ) );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'msg' => $res->get_error_message() ) );
		}
		WDG_CMS_Tree_Service::invalidate();
		wp_send_json_success( array( 'id' => (int) $res['term_id'] ) );
	}

	/**
	 * Inline rename & slug edit for a category.
	 */
	public static function ajax_rename() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$slug = isset( $_POST['slug'] ) ? sanitize_title( wp_unslash( $_POST['slug'] ) ) : '';

		if ( $id <= 0 || '' === $name ) {
			wp_send_json_error( array( 'msg' => __( 'Category ID or name is missing.', 'wdg-category-manager-suite' ) ) );
		}
		$args = array( 'name' => $name );
		if ( '' !== $slug ) {
			$args['slug'] = $slug;
		}
		$res = wp_update_term( $id, 'product_cat', $args );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'msg' => $res->get_error_message() ) );
		}
		WDG_CMS_Tree_Service::invalidate();
		wp_send_json_success( array( 'id' => $id ) );
	}

	/**
	 * Safe scoped recount & plugin cache refresh (never deletes unrelated plugin transients).
	 */
	public static function ajax_recount() {
		self::guard();
		WDG_CMS_Tree_Service::invalidate();
		if ( function_exists( 'wc_recount_all_terms' ) ) {
			wc_recount_all_terms();
		}
		if ( function_exists( 'wp_cache_set_terms_last_changed' ) ) {
			wp_cache_set_terms_last_changed();
		}
		flush_rewrite_rules( false );
		wp_send_json_success(
			array(
				'msg' => __( 'Category counts, rewrite rules, and suite cache refreshed.', 'wdg-category-manager-suite' ),
			)
		);
	}
}
