<?php
/**
 * Shared high-speed Category Tree & Count Service.
 *
 * Replaces hundreds of per-node COUNT(DISTINCT) SQL queries and N+1 get_term()
 * path walks with 2 lightweight grouped queries cached in a transient, computing
 * all direct & recursive published/draft product counts and full paths in O(N) RAM.
 *
 * Copyright (C) 2026 Marc Geppert (Webdesign Geppert)
 *
 * @package WdgCategoryManagerSuite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WDG_CMS_Tree_Service {

	/**
	 * In-memory request cache.
	 *
	 * @var array<string,mixed>|null
	 */
	private static $data = null;
	private static $descriptions_loaded = false;
	private static $revision = 0;
	private static $cache_writable = true;
	private static $suspend_depth = 0;
	private static $dirty = false;
	private static $thumb_dirty = false;

	/** Clear process-local data without invalidating another site's cache. */
	public static function reset_request_cache() {
		self::$data = null;
		self::$descriptions_loaded = false;
		++self::$revision;
	}

	/**
	 * Suspend persistent cache invalidation writes during a batch loop.
	 * Must be paired with resume_invalidation() inside a try/finally block.
	 */
	public static function suspend_invalidation() {
		++self::$suspend_depth;
	}

	/**
	 * Resume persistent cache invalidation, flushing once when the outermost batch finishes.
	 *
	 * @param bool $force_invalidate Force invalidation even if no hook fired during the batch.
	 */
	public static function resume_invalidation( $force_invalidate = false ) {
		if ( self::$suspend_depth > 0 ) {
			--self::$suspend_depth;
		}
		if ( 0 === self::$suspend_depth ) {
			if ( self::$thumb_dirty ) {
				self::$thumb_dirty = false;
				delete_transient( WDG_CMS_THUMB_CACHE_KEY );
			}
			if ( self::$dirty || $force_invalidate ) {
				self::$dirty = false;
				self::invalidate();
			}
		}
	}

	/** Taxonomy assignments can change independently of saving the product. */
	public static function on_relationship_change( $object_id, $terms, $taxonomy ) {
		if ( 'product_cat' === $taxonomy ) {
			self::invalidate();
		}
	}

	public static function on_terms_set( $object_id, $terms, $term_taxonomy_ids, $taxonomy ) {
		self::on_relationship_change( $object_id, $term_taxonomy_ids, $taxonomy );
	}

	public static function on_status_change( $new_status, $old_status, $post ) {
		if ( $new_status !== $old_status && 'product' === $post->post_type ) {
			self::invalidate();
		}
	}

	public static function on_deleted_post( $post_id, $post ) {
		if ( $post && 'product' === $post->post_type ) {
			self::invalidate();
		}
	}

	private static function generation() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", WDG_CMS_TREE_CACHE_KEY . '_generation' ) );
		if ( ! empty( $wpdb->last_error ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException( __( 'Category cache version could not be read.', 'wdg-category-manager-suite' ) );
		}
		return null === $value ? '0' : (string) $value;
	}

	private static function assert_rows( $rows ) {
		global $wpdb;
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException( __( 'Category data could not be read.', 'wdg-category-manager-suite' ) );
		}
	}

	/**
	 * Register automatic cache invalidation hooks.
	 */
	public static function init() {
		add_action( 'created_product_cat', array( __CLASS__, 'invalidate' ), 10, 0 );
		add_action( 'edited_product_cat', array( __CLASS__, 'invalidate' ), 10, 0 );
		add_action( 'delete_product_cat', array( __CLASS__, 'on_delete_product_cat' ), 10, 0 );
		add_action( 'save_post_product', array( __CLASS__, 'invalidate' ), 20, 0 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete_post' ), 20, 1 );
		add_action( 'deleted_post', array( __CLASS__, 'on_deleted_post' ), 20, 2 );
		add_action( 'set_object_terms', array( __CLASS__, 'on_terms_set' ), 20, 4 );
		add_action( 'deleted_term_relationships', array( __CLASS__, 'on_relationship_change' ), 20, 3 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_status_change' ), 20, 3 );
		add_action( 'switch_blog', array( __CLASS__, 'reset_request_cache' ), 10, 0 );
	}

	/**
	 * Invalidate tree and thumbnail caches when a product category is deleted.
	 */
	public static function on_delete_product_cat() {
		if ( self::$suspend_depth > 0 ) {
			self::$thumb_dirty = true;
		} else {
			delete_transient( WDG_CMS_THUMB_CACHE_KEY );
		}
		self::invalidate();
	}

	/**
	 * Invalidate only when a product post is deleted.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_delete_post( $post_id ) {
		if ( 'product' === get_post_type( $post_id ) ) {
			self::invalidate();
		}
	}

	/**
	 * Clear request and transient tree caches.
	 */
	public static function invalidate() {
		self::reset_request_cache();
		if ( self::$suspend_depth > 0 ) {
			self::$dirty = true;
			return;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$changed = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no') ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + 1",
				WDG_CMS_TREE_CACHE_KEY . '_generation'
			)
		);
		if ( false === $changed ) {
			self::$cache_writable = false;
		}
		delete_transient( WDG_CMS_TREE_CACHE_KEY . '_compact_v2' );
		delete_transient( WDG_CMS_TREE_CACHE_KEY );
	}

	/**
	 * Load or build the complete tree + product counts map in 2 fast SQL queries.
	 *
	 * @param bool $include_descriptions Whether to also load category descriptions.
	 * @return array<string,mixed>
	 */
	public static function get_data( $include_descriptions = false ) {
		if ( null === self::$data ) {
			for ( $attempt = 0; $attempt < 2; ++$attempt ) {
				$revision   = self::$revision;
				$generation = self::generation();
				$cached     = self::$cache_writable ? get_transient( WDG_CMS_TREE_CACHE_KEY . '_compact_v2' ) : false;
				if ( is_array( $cached ) && isset( $cached['_generation'], $cached['terms'], $cached['children'], $cached['direct_pub'], $cached['direct_draft'], $cached['rec_pub'], $cached['rec_draft'], $cached['desc_count'] ) && $cached['_generation'] === $generation ) {
					$data = $cached;
				} else {
					$data                = self::build_compact_data();
					$data['_generation'] = $generation;
				}
				if ( $revision !== self::$revision || $generation !== self::generation() ) {
					continue;
				}
				if ( $cached !== $data && self::$cache_writable ) {
					set_transient( WDG_CMS_TREE_CACHE_KEY . '_compact_v2', $data, 5 * MINUTE_IN_SECONDS );
				}
				// Check again after publication hooks: a newer invalidation makes this payload unusable.
				if ( $revision !== self::$revision || $generation !== self::generation() ) {
					continue;
				}
				self::$data = $data;
				break;
			}
			if ( null === self::$data ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
				throw new RuntimeException( __( 'Categories changed while loading. Please retry.', 'wdg-category-manager-suite' ) );
			}
		}
		if ( $include_descriptions && ! self::$descriptions_loaded ) {
			global $wpdb;
			$revision = self::$revision;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT term_id, description FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", 'product_cat' ) );
			self::assert_rows( $rows );
			if ( $revision !== self::$revision ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
				throw new RuntimeException( __( 'Categories changed while loading descriptions. Please retry.', 'wdg-category-manager-suite' ) );
			}
			foreach ( self::$data['terms'] as &$term ) {
				$term['description'] = '';
			}
			unset( $term );
			foreach ( $rows as $row ) {
				$id = (int) $row->term_id;
				if ( isset( self::$data['terms'][ $id ] ) ) {
					self::$data['terms'][ $id ]['description'] = (string) $row->description;
				}
			}
			self::$descriptions_loaded = true;
		}
		return self::$data;
	}

	/** Compact shared data never contains category descriptions or privacy badges. */
	private static function build_compact_data() {
		global $wpdb;

		// Query 1: Fetch all product_cat terms in one shot.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cached in transient below.
		$term_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.term_id, t.name, t.slug, tt.parent, tt.term_taxonomy_id
				 FROM {$wpdb->terms} t
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
				 WHERE tt.taxonomy = %s",
				'product_cat'
			)
		);

		self::assert_rows( $term_rows );
		$terms    = array();
		$children = array();
		foreach ( (array) $term_rows as $row ) {
			$id                    = (int) $row->term_id;
			$parent                = (int) $row->parent;
			$terms[ $id ]          = array(
				'id'     => $id,
				'tt_id'  => (int) $row->term_taxonomy_id,
				'name'   => html_entity_decode( wp_strip_all_tags( (string) $row->name ), ENT_QUOTES, 'UTF-8' ),
				'slug'   => (string) $row->slug,
				'parent' => $parent,
			);
			$children[ $parent ][] = $id;
		}

		// Sort each sibling list alphabetically once.
		foreach ( $children as $pid => $kids ) {
			usort(
				$kids,
				static function ( $a, $b ) use ( $terms ) {
					return strcasecmp( $terms[ $a ]['name'] ?? '', $terms[ $b ]['name'] ?? '' );
				}
			);
			$children[ $pid ] = $kids;
		}

		// Query 2: Compute direct published & draft/pending/private counts for ALL categories in ONE grouped query!
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cached in transient below.
		$count_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tt.term_id,
				        SUM(CASE WHEN p.post_status = 'publish' THEN 1 ELSE 0 END) AS pub_cnt,
				        SUM(CASE WHEN p.post_status IN ('draft','pending','private') THEN 1 ELSE 0 END) AS draft_cnt
				 FROM {$wpdb->term_relationships} tr
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id AND tt.taxonomy = %s
				 INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_type = 'product'
				 WHERE p.post_status IN ('publish','draft','pending','private')
				 GROUP BY tt.term_id",
				'product_cat'
			)
		);

		self::assert_rows( $count_rows );
		$direct_pub   = array();
		$direct_draft = array();
		foreach ( (array) $count_rows as $cr ) {
			$tid                  = (int) $cr->term_id;
			$direct_pub[ $tid ]   = (int) $cr->pub_cnt;
			$direct_draft[ $tid ] = (int) $cr->draft_cnt;
		}

		// Aggregate recursive counts & descendant counts bottom-up via iterative post-order traversal.
		$rec_pub    = array();
		$rec_draft  = array();
		$desc_count = array();
		$visited    = array();

		$compute = static function ( $root_id ) use ( &$terms, &$children, &$direct_pub, &$direct_draft, &$rec_pub, &$rec_draft, &$desc_count, &$visited ) {
			$stack = array( array( $root_id, false ) );
			while ( ! empty( $stack ) ) {
				list( $id, $expanded ) = array_pop( $stack );
				if ( $expanded ) {
					$rp = $direct_pub[ $id ] ?? 0;
					$rd = $direct_draft[ $id ] ?? 0;
					$dc = 0;
					foreach ( $children[ $id ] ?? array() as $cid ) {
						$rp += $rec_pub[ $cid ] ?? 0;
						$rd += $rec_draft[ $cid ] ?? 0;
						$dc += 1 + ( $desc_count[ $cid ] ?? 0 );
					}
					$rec_pub[ $id ]    = $rp;
					$rec_draft[ $id ]  = $rd;
					$desc_count[ $id ] = $dc;
				} elseif ( ! isset( $visited[ $id ] ) ) {
					$visited[ $id ] = true;
					$stack[]        = array( $id, true );
					foreach ( $children[ $id ] ?? array() as $cid ) {
						if ( ! isset( $visited[ $cid ] ) ) {
							$stack[] = array( $cid, false );
						}
					}
				}
			}
		};

		foreach ( array_keys( $terms ) as $tid ) {
			if ( ! isset( $visited[ $tid ] ) ) {
				$compute( $tid );
			}
		}

		return array(
			'terms'        => $terms,
			'children'     => $children,
			'direct_pub'   => $direct_pub,
			'direct_draft' => $direct_draft,
			'rec_pub'      => $rec_pub,
			'rec_draft'    => $rec_draft,
			'desc_count'   => $desc_count,
		);
	}

	/**
	 * Return array of ancestor + self names for a term in O(depth) RAM.
	 *
	 * @param int $term_id Term ID.
	 * @return string[]
	 */
	public static function get_path_names( $term_id ) {
		$data  = self::get_data( false );
		$id    = absint( $term_id );
		$parts = array();
		$seen  = array();
		$depth = 0;

		while ( $id > 0 && isset( $data['terms'][ $id ] ) && ! isset( $seen[ $id ] ) && $depth < 64 ) {
			$seen[ $id ] = true;
			array_unshift( $parts, $data['terms'][ $id ]['name'] );
			$id = (int) $data['terms'][ $id ]['parent'];
			++$depth;
		}
		return $parts;
	}

	/**
	 * Return readable "Parent › Child" path label in O(depth) RAM.
	 *
	 * @param int $term_id Term ID.
	 * @return string
	 */
	public static function get_path_label( $term_id ) {
		return implode( ' › ', self::get_path_names( $term_id ) );
	}

	/**
	 * Return all descendant term IDs of $term_id in O(subtree) RAM.
	 *
	 * @param int  $term_id      Root term ID.
	 * @param bool $include_self Include $term_id itself.
	 * @return int[]
	 */
	public static function get_descendants( $term_id, $include_self = false ) {
		$term_id = absint( $term_id );
		$data    = self::get_data( false );
		$visited = array( $term_id => true );
		$queue   = array( $term_id );
		$out     = $include_self ? array( $term_id ) : array();

		for ( $i = 0; $i < count( $queue ); $i++ ) {
			$cur = $queue[ $i ];
			foreach ( $data['children'][ $cur ] ?? array() as $cid ) {
				if ( ! isset( $visited[ $cid ] ) ) {
					$visited[ $cid ] = true;
					$queue[]         = $cid;
					$out[]           = $cid;
				}
			}
		}
		return $out;
	}

	/**
	 * Return counts payload for one category.
	 *
	 * @param int $term_id Term ID.
	 * @return array{direct_pub:int,direct_draft:int,rec_pub:int,rec_draft:int,child_count:int,is_leaf:bool}
	 */
	public static function get_counts( $term_id ) {
		$id   = absint( $term_id );
		$data = self::get_data( false );
		return array(
			'direct_pub'   => (int) ( $data['direct_pub'][ $id ] ?? 0 ),
			'direct_draft' => (int) ( $data['direct_draft'][ $id ] ?? 0 ),
			'rec_pub'      => (int) ( $data['rec_pub'][ $id ] ?? 0 ),
			'rec_draft'    => (int) ( $data['rec_draft'][ $id ] ?? 0 ),
			'child_count'  => (int) ( $data['desc_count'][ $id ] ?? 0 ),
			'is_leaf'      => empty( $data['children'][ $id ] ),
		);
	}

	/**
	 * Server-side full-path category search (returns up to $limit hits, optionally excluding a subtree).
	 *
	 * @param string $query      Search string (matches name, path, or #ID).
	 * @param int    $limit      Max results.
	 * @param int    $exclude_id Optional category ID (+ descendants) to exclude.
	 * @return array<int,array{id:int,name:string,path:string,pub:int,draft:int}>
	 */
	public static function search( $query, $limit = 40, $exclude_id = 0 ) {
		$data    = self::get_data( false );
		$query   = trim( (string) $query );
		$limit   = max( 1, min( 200, (int) $limit ) );
		$blocked = $exclude_id > 0 ? array_fill_keys( self::get_descendants( $exclude_id, true ), true ) : array();

		$exact_id = 0;
		if ( preg_match( '/^#?(\d+)$/', $query, $m ) ) {
			$exact_id = (int) $m[1];
		}

		$hits = array();

		// Empty query: walk pre-sorted tree in alphabetical DFS order so results are already sorted.
		if ( '' === $query && 0 === $exact_id ) {
			$stack   = array_reverse( $data['children'][0] ?? array() );
			$visited = array();
			while ( ! empty( $stack ) && count( $hits ) < $limit ) {
				$tid = (int) array_pop( $stack );
				if ( isset( $visited[ $tid ] ) || ! isset( $data['terms'][ $tid ] ) ) {
					continue;
				}
				$visited[ $tid ] = true;
				if ( ! isset( $blocked[ $tid ] ) ) {
					$t      = $data['terms'][ $tid ];
					$hits[] = array(
						'id'    => $tid,
						'name'  => $t['name'],
						'path'  => self::get_path_label( $tid ),
						'pub'   => (int) ( $data['rec_pub'][ $tid ] ?? 0 ),
						'draft' => (int) ( $data['rec_draft'][ $tid ] ?? 0 ),
					);
				}
				$kids = $data['children'][ $tid ] ?? array();
				if ( ! empty( $kids ) ) {
					foreach ( array_reverse( $kids ) as $cid ) {
						if ( ! isset( $visited[ $cid ] ) ) {
							$stack[] = $cid;
						}
					}
				}
			}
			return $hits;
		}

		$candidates = $exact_id > 0 ? ( isset( $data['terms'][ $exact_id ] ) ? array( $exact_id => $data['terms'][ $exact_id ] ) : array() ) : $data['terms'];
		$use_mb     = function_exists( 'mb_stripos' );
		$path_cache = array();
		$path_for   = static function ( $tid ) use ( &$path_cache, &$data ) {
			if ( isset( $path_cache[ $tid ] ) ) {
				return $path_cache[ $tid ];
			}
			$chain = array();
			$cur   = $tid;
			$seen  = array();
			while ( $cur > 0 && isset( $data['terms'][ $cur ] ) && ! isset( $seen[ $cur ] ) && count( $chain ) < 64 ) {
				if ( isset( $path_cache[ $cur ] ) ) {
					array_unshift( $chain, $path_cache[ $cur ] );
					break;
				}
				$seen[ $cur ] = true;
				array_unshift( $chain, $data['terms'][ $cur ]['name'] );
				$cur = (int) $data['terms'][ $cur ]['parent'];
			}
			$path_cache[ $tid ] = implode( ' › ', $chain );
			return $path_cache[ $tid ];
		};

		$query_lower = $use_mb ? mb_strtolower( $query, 'UTF-8' ) : strtolower( $query );
		foreach ( $candidates as $tid => $t ) {
			if ( isset( $blocked[ $tid ] ) ) {
				continue;
			}
			if ( $exact_id > 0 ) {
				if ( $tid !== $exact_id ) {
					continue;
				}
				$rank = 0;
				$path = $path_for( $tid );
			} else {
				$path = $path_for( $tid );
				$pos  = $use_mb ? mb_stripos( $path, $query, 0, 'UTF-8' ) : stripos( $path, $query );
				if ( false === $pos ) {
					continue;
				}
				$name_lower = $use_mb ? mb_strtolower( $t['name'], 'UTF-8' ) : strtolower( $t['name'] );
				if ( $name_lower === $query_lower ) {
					$rank = 0;
				} elseif ( 0 === strpos( $name_lower, $query_lower ) ) {
					$rank = 1;
				} elseif ( false !== strpos( $name_lower, $query_lower ) ) {
					$rank = 2;
				} else {
					$rank = 3;
				}
			}
			$hits[] = array(
				'id'    => $tid,
				'name'  => $t['name'],
				'path'  => $path,
				'pub'   => (int) ( $data['rec_pub'][ $tid ] ?? 0 ),
				'draft' => (int) ( $data['rec_draft'][ $tid ] ?? 0 ),
				'_rank' => $rank,
			);
		}

		usort(
			$hits,
			static function ( $a, $b ) {
				return ( $a['_rank'] <=> $b['_rank'] ) ?: strcasecmp( $a['path'], $b['path'] );
			}
		);
		$hits = array_slice( $hits, 0, $limit );
		foreach ( $hits as &$hit ) {
			unset( $hit['_rank'] );
		}
		unset( $hit );
		return $hits;
	}
}
