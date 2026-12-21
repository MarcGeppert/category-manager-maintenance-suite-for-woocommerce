<?php
/**
 * Module 2: Category Thumbnail Audit, Missing/Broken Image Finder & Bulk Swap.
 *
 * Uses prepared SQL, transient caching, and O(depth) paths via WDG_CMS_Tree_Service.
 * Supports both bulk replacing and bulk clearing category thumbnails safely.
 *
 * Copyright (C) 2026 Marc Geppert (Webdesign Geppert)
 *
 * @package WdgCategoryManagerSuite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WDG_CMS_Thumbnails {

	/**
	 * Register Thumbnail Audit AJAX endpoints.
	 */
	public static function init() {
		add_action( 'wp_ajax_wdg_cms_th_list', array( __CLASS__, 'ajax_list' ) );
		add_action( 'wp_ajax_wdg_cms_th_users', array( __CLASS__, 'ajax_users' ) );
		add_action( 'wp_ajax_wdg_cms_th_search', array( __CLASS__, 'ajax_search' ) );
		add_action( 'wp_ajax_wdg_cms_th_swap', array( __CLASS__, 'ajax_swap' ) );
		foreach ( array( 'added_term_meta', 'updated_term_meta', 'deleted_term_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_thumbnail_change' ), 10, 3 );
		}
	}

	public static function on_thumbnail_change( $meta_id, $term_id, $key ) {
		if ( 'thumbnail_id' === $key ) {
			delete_transient( WDG_CMS_THUMB_CACHE_KEY );
		}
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
	 * @return array<string,mixed>
	 */
	private static function tree_data() {
		try {
			return WDG_CMS_Tree_Service::get_data( false );
		} catch ( Throwable $error ) {
			wp_send_json_error( array( 'msg' => __( 'Category data could not be loaded. Please try again.', 'category-manager-maintenance-suite-for-woocommerce' ) ), 503 );
		}
	}

	/**
	 * Load or build cached map of attachment_id => term_ids using prepared SQL.
	 *
	 * @return array{by_img:array<int,int[]>,term_img:array<int,int>}
	 */
	private static function get_thumb_map() {
		$cached = get_transient( WDG_CMS_THUMB_CACHE_KEY );
		if ( is_array( $cached ) && isset( $cached['by_img'], $cached['term_img'] ) ) {
			return $cached;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cached in transient right below.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tm.term_id, tm.meta_value AS attach_id
				 FROM {$wpdb->termmeta} tm
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id AND tt.taxonomy = %s
				 WHERE tm.meta_key = %s AND tm.meta_value <> '' AND tm.meta_value <> '0'",
				'product_cat',
				'thumbnail_id'
			)
		);
		if ( $wpdb->last_error || ! is_array( $rows ) ) {
			wp_send_json_error( array( 'msg' => __( 'Category images could not be read. Please try again.', 'category-manager-maintenance-suite-for-woocommerce' ) ), 500 );
		}

		$by_img   = array();
		$term_img = array();
		foreach ( (array) $rows as $r ) {
			$aid = absint( $r->attach_id );
			$tid = absint( $r->term_id );
			if ( $aid > 0 && $tid > 0 ) {
				$by_img[ $aid ][] = $tid;
				$term_img[ $tid ] = $aid;
			}
		}

		$map = array(
			'by_img'   => $by_img,
			'term_img' => $term_img,
		);
		set_transient( WDG_CMS_THUMB_CACHE_KEY, $map, 5 * MINUTE_IN_SECONDS );
		return $map;
	}

	/**
	 * Audit all assigned category thumbnail IDs in a single SQL query (LEFT JOIN wp_posts + _wp_attached_file)
	 * to identify which assigned attachment IDs are valid images with present files (eliminating N+1 loops).
	 *
	 * @return array<int,bool> Map of valid attachment_id => true.
	 */
	private static function get_valid_thumb_ids() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Scoped single-query thumbnail audit.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT used.image_id, p.ID AS post_id, p.post_type, p.post_status, p.post_mime_type, pm.meta_value AS attached_file
				 FROM (
				     SELECT DISTINCT CAST(TRIM(tm.meta_value) AS UNSIGNED) AS image_id
				     FROM {$wpdb->termmeta} tm
				     INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id AND tt.taxonomy = %s
				     WHERE tm.meta_key = %s AND tm.meta_value <> '' AND tm.meta_value <> '0'
				 ) used
				 LEFT JOIN {$wpdb->posts} p ON p.ID = used.image_id
				 LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_wp_attached_file'
				 WHERE used.image_id > 0",
				'product_cat',
				'thumbnail_id'
			)
		);
		if ( $wpdb->last_error || ! is_array( $rows ) ) {
			wp_send_json_error( array( 'msg' => __( 'Category images could not be read. Please try again.', 'category-manager-maintenance-suite-for-woocommerce' ) ), 500 );
		}

		$upload_dir        = wp_get_upload_dir();
		$basedir           = isset( $upload_dir['basedir'] ) ? trailingslashit( (string) $upload_dir['basedir'] ) : '';
		$check_local_files = '' !== $basedir && is_dir( $basedir ) && ! has_filter( 'wp_get_attachment_url' );
		$valid             = array();

		foreach ( $rows as $row ) {
			if ( empty( $row->post_id ) || 'attachment' !== $row->post_type || 'trash' === $row->post_status ) {
				continue;
			}
			if ( 0 !== strpos( (string) $row->post_mime_type, 'image/' ) ) {
				continue;
			}
			$file = trim( (string) $row->attached_file );
			if ( '' === $file ) {
				continue;
			}
			if ( $check_local_files && ! preg_match( '#^https?://#i', $file ) ) {
				$local_path = path_is_absolute( $file ) ? $file : $basedir . ltrim( $file, '/\\' );
				if ( ! file_exists( $local_path ) ) {
					continue;
				}
			}
			$valid[ (int) $row->image_id ] = true;
		}
		return $valid;
	}

	/**
	 * Paginated grid of all thumbnails used across product categories (most-reused first).
	 */
	public static function ajax_list() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$per = isset( $_POST['per'] ) ? max( 1, min( 200, absint( wp_unslash( $_POST['per'] ) ) ) ) : 24;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$page = isset( $_POST['page'] ) ? max( 1, absint( wp_unslash( $_POST['page'] ) ) ) : 1;

		$map   = self::get_thumb_map();
		$items = array();
		foreach ( $map['by_img'] as $aid => $terms ) {
			$items[] = array(
				'attach_id' => $aid,
				'count'     => count( $terms ),
			);
		}
		usort(
			$items,
			static function ( $a, $b ) {
				return $b['count'] <=> $a['count'];
			}
		);

		$total = count( $items );
		$pages = max( 1, (int) ceil( $total / $per ) );
		$slice = array_slice( $items, ( $page - 1 ) * $per, $per );

		// Prime attachment post & postmeta caches for this page in one batch.
		$slice_ids = array_map(
			static function ( $it ) {
				return (int) $it['attach_id'];
			},
			$slice
		);
		if ( ! empty( $slice_ids ) && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $slice_ids, false, true );
		}

		$out = array();
		foreach ( $slice as $it ) {
			$aid   = (int) $it['attach_id'];
			$url   = wp_get_attachment_image_url( $aid, 'thumbnail' );
			$file  = (string) get_post_meta( $aid, '_wp_attached_file', true );
			$out[] = array(
				'attach_id' => $aid,
				'url'       => $url ? (string) $url : '',
				'broken'    => ! $url,
				'filename'  => '' !== $file ? wp_basename( $file ) : '',
				'count'     => (int) $it['count'],
			);
		}

		wp_send_json_success(
			array(
				'items' => $out,
				'total' => $total,
				'pages' => $pages,
				'page'  => $page,
				'per'   => $per,
			)
		);
	}

	/**
	 * List all categories currently using a specific attachment ID (zero N+1 path lookups).
	 */
	public static function ajax_users() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$aid   = isset( $_POST['attach_id'] ) ? absint( wp_unslash( $_POST['attach_id'] ) ) : 0;
		$map   = self::get_thumb_map();
		$data  = self::tree_data();
		$terms = $map['by_img'][ $aid ] ?? array();

		$out = array();
		foreach ( $terms as $tid ) {
			$out[] = array(
				'id'   => $tid,
				'name' => $data['terms'][ $tid ]['name'] ?? ( '#' . $tid ),
				'path' => WDG_CMS_Tree_Service::get_path_label( $tid ),
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strcasecmp( $a['path'], $b['path'] );
			}
		);

		wp_send_json_success(
			array(
				'url'   => (string) ( wp_get_attachment_image_url( $aid, 'medium' ) ?: '' ),
				'terms' => $out,
			)
		);
	}

	/**
	 * Find current category images by category name, partial path, filename or alt text.
	 */
	public static function ajax_search() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'all';
		if ( ! in_array( $mode, array( 'all', 'name', 'path', 'image', 'missing' ), true ) ) {
			wp_send_json_error( array( 'msg' => __( 'Invalid search mode.', 'category-manager-maintenance-suite-for-woocommerce' ) ), 400 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$q    = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';
		$map  = self::get_thumb_map();
		$data = self::tree_data();
		$out  = array();

		if ( 'missing' === $mode ) {
			$valid_ids = self::get_valid_thumb_ids();
			foreach ( $data['terms'] as $tid => $t ) {
				$aid = $map['term_img'][ $tid ] ?? 0;
				if ( 0 === $aid || ! isset( $valid_ids[ $aid ] ) ) {
					$out[] = array(
						'id'     => $tid,
						'name'   => $t['name'],
						'path'   => WDG_CMS_Tree_Service::get_path_label( $tid ),
						'img'    => '',
						'aid'    => $aid,
						'broken' => $aid > 0,
					);
					if ( count( $out ) > 500 ) {
						break;
					}
				}
			}
		} else {
			if ( '' === $q ) {
				wp_send_json_success( array( 'terms' => array() ) );
			}
			$image_ids   = in_array( $mode, array( 'all', 'image' ), true ) ? self::matching_images( $q ) : array();
			$path_query  = preg_replace( '~\s*[>/›]\s*~u', ' › ', $q );
			$match_name  = in_array( $mode, array( 'all', 'name' ), true );
			$match_path  = in_array( $mode, array( 'all', 'path' ), true );
			$match_image = in_array( $mode, array( 'all', 'image' ), true );

			$matched = array();
			foreach ( $data['terms'] as $tid => $t ) {
				$aid  = $map['term_img'][ $tid ] ?? 0;
				$hit  = false;
				$path = null;

				if ( $match_name && self::contains( $t['name'], $q ) ) {
					$hit = true;
				}
				if ( ! $hit && $match_image && isset( $image_ids[ $aid ] ) ) {
					$hit = true;
				}
				if ( ! $hit && $match_path ) {
					$path = WDG_CMS_Tree_Service::get_path_label( $tid );
					if ( self::contains( $path, $path_query ) ) {
						$hit = true;
					}
				}
				if ( ! $hit ) {
					continue;
				}
				if ( null === $path ) {
					$path = WDG_CMS_Tree_Service::get_path_label( $tid );
				}
				$matched[] = array(
					'id'   => $tid,
					'name' => $t['name'],
					'path' => $path,
					'aid'  => $aid,
				);
				if ( count( $matched ) > 500 ) {
					break;
				}
			}

			// Prime attachment caches once for all matched thumbnails.
			$matched_aids = array_values( array_unique( array_filter( array_column( $matched, 'aid' ) ) ) );
			if ( ! empty( $matched_aids ) && function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( array_map( 'intval', $matched_aids ), false, true );
			}
			$urls = array();
			foreach ( $matched as $m ) {
				$aid = (int) $m['aid'];
				if ( $aid > 0 && ! array_key_exists( $aid, $urls ) ) {
					$urls[ $aid ] = (string) ( wp_get_attachment_image_url( $aid, 'thumbnail' ) ?: '' );
				}
				$url   = $aid > 0 ? $urls[ $aid ] : '';
				$out[] = array(
					'id'     => $m['id'],
					'name'   => $m['name'],
					'path'   => $m['path'],
					'img'    => $url,
					'aid'    => $aid,
					'broken' => $aid > 0 && '' === $url,
				);
			}
		}

		usort(
			$out,
			static function ( $a, $b ) {
				return strcasecmp( $a['path'], $b['path'] );
			}
		);
		wp_send_json_success(
			array(
				'terms'     => array_slice( $out, 0, 500 ),
				'truncated' => count( $out ) > 500,
			)
		);
	}

	private static function contains( $text, $query ) {
		return false !== ( function_exists( 'mb_stripos' ) ? mb_stripos( $text, $query, 0, 'UTF-8' ) : stripos( $text, $query ) );
	}

	/** One prepared query, restricted to images currently assigned to product categories. */
	private static function matching_images( $query ) {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( $query ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Scoped search query on assigned thumbnails.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID FROM (
				     SELECT DISTINCT TRIM(tm.meta_value) AS image_id FROM {$wpdb->termmeta} tm
				     INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id AND tt.taxonomy = 'product_cat'
				     WHERE tm.meta_key = 'thumbnail_id' AND tm.meta_value <> '' AND tm.meta_value <> '0'
				 ) used
				 INNER JOIN {$wpdb->posts} p ON p.ID = CAST(used.image_id AS UNSIGNED) AND used.image_id = CAST(p.ID AS CHAR)
				 LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key IN ('_wp_attached_file','_wp_attachment_image_alt')
				 WHERE p.post_type = 'attachment' AND (p.post_title LIKE %s OR pm.meta_value LIKE %s)",
				$like,
				$like
			)
		);
		if ( $wpdb->last_error || ! is_array( $ids ) ) {
			wp_send_json_error( array( 'msg' => __( 'Image search failed. Please try again.', 'category-manager-maintenance-suite-for-woocommerce' ) ), 500 );
		}
		return array_fill_keys( array_map( 'intval', $ids ), true );
	}

	/**
	 * Preview or execute bulk thumbnail replacement (or removal when `remove` is set).
	 */
	public static function ajax_swap() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$new = isset( $_POST['new'] ) ? absint( wp_unslash( $_POST['new'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$remove = ! empty( $_POST['remove'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in self::guard().
		$confirm = isset( $_POST['confirm'] ) ? absint( wp_unslash( $_POST['confirm'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified above; mapped through absint below.
		$raw_t = isset( $_POST['terms'] ) ? (array) wp_unslash( $_POST['terms'] ) : array();
		$terms = array_values( array_unique( array_filter( array_map( 'absint', $raw_t ) ) ) );
		sort( $terms, SORT_NUMERIC );

		foreach ( $terms as $tid ) {
			$term = get_term( $tid, 'product_cat' );
			if ( ! $term || is_wp_error( $term ) ) {
				WDG_CMS_Operation::respond( new WP_Error( 'taxonomy', __( 'Only existing product categories can be changed.', 'category-manager-maintenance-suite-for-woocommerce' ) ) );
			}
		}

		if ( empty( $terms ) || ( ! $remove && $new <= 0 ) ) {
			wp_send_json_error( array( 'msg' => __( 'Image or target categories are missing.', 'category-manager-maintenance-suite-for-woocommerce' ) ) );
		}
		if ( ! $remove && ( ! wp_get_attachment_url( $new ) || ! wp_attachment_is_image( $new ) ) ) {
			wp_send_json_error(
				array(
					'msg' => sprintf(
						/* translators: %d: attachment ID */
						__( 'Selected image (ID %d) does not exist or is not a valid image.', 'category-manager-maintenance-suite-for-woocommerce' ),
						$new
					),
				)
			);
		}

		if ( 1 !== $confirm ) {
			$before = array();
			foreach ( $terms as $tid ) {
				$before[ $tid ] = get_term_meta( $tid, 'thumbnail_id', true );
			}
			$token = WDG_CMS_Operation::create_review(
				'thumb',
				array(
					'terms'     => $terms,
					'new'       => $new,
					'remove'    => $remove,
					'before'    => $before,
					'completed' => array(),
				)
			);
			if ( is_wp_error( $token ) ) {
				WDG_CMS_Operation::respond( $token );
			}
			wp_send_json_success(
				array(
					'preview' => true,
					'token'   => $token,
					'remove'  => $remove,
					'count'   => count( $terms ),
					'new_url' => $remove ? '' : (string) ( wp_get_attachment_image_url( $new, 'thumbnail' ) ?: '' ),
				)
			);
		}

		$lock = WDG_CMS_Operation::lock( 'catalogue' );
		if ( is_wp_error( $lock ) ) {
			WDG_CMS_Operation::respond( $lock );
		}
		try {
			$result = self::apply_review( $terms, $new, $remove );
		} finally {
			WDG_CMS_Operation::unlock( $lock );
		}
		WDG_CMS_Operation::respond( $result );
	}

	private static function apply_review( $terms, $new, $remove ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in ajax_swap() via self::guard().
		$token  = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		$review = WDG_CMS_Operation::review( 'thumb', $token );
		if ( is_wp_error( $review ) ) {
			return $review;
		}
		if ( $review['terms'] !== $terms || $review['new'] !== $new || $review['remove'] !== $remove ) {
			return new WP_Error( 'review', __( 'The thumbnail request changed. Please preview again.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		$pending = array_diff( $terms, $review['completed'] );
		foreach ( $pending as $tid ) {
			if ( get_term_meta( $tid, 'thumbnail_id', true ) !== $review['before'][ $tid ] ) {
				return new WP_Error( 'stale', __( 'A thumbnail changed after preview. Please preview again.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
		}

		$changed = 0;
		foreach ( $pending as $tid ) {
			$before  = $review['before'][ $tid ];
			$desired = $remove ? '' : (string) $new;
			if ( (string) $before !== $desired ) {
				if ( $remove ) {
					$result = delete_term_meta( $tid, 'thumbnail_id', $before );
				} elseif ( '' === $before ) {
					$result = add_term_meta( $tid, 'thumbnail_id', $new, true );
				} else {
					$result = update_term_meta( $tid, 'thumbnail_id', $new, $before );
				}
				if ( is_wp_error( $result ) || false === $result || (string) get_term_meta( $tid, 'thumbnail_id', true ) !== $desired ) {
					WDG_CMS_Operation::save_review( 'thumb', $token, $review );
					delete_transient( WDG_CMS_THUMB_CACHE_KEY );
					return new WP_Error( 'write', __( 'Thumbnail change failed or conflicted. Refresh before retrying.', 'category-manager-maintenance-suite-for-woocommerce' ) );
				}
				++$changed;
			}
			$review['completed'][] = $tid;
		}

		// Save checkpoint once per batch.
		if ( ! WDG_CMS_Operation::save_review( 'thumb', $token, $review ) ) {
			delete_transient( WDG_CMS_THUMB_CACHE_KEY );
			return new WP_Error( 'storage', __( 'Progress could not be saved. Refresh before retrying.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		delete_transient( WDG_CMS_THUMB_CACHE_KEY );
		return array(
			'preview' => false,
			'changed' => $changed,
		);
	}
}
