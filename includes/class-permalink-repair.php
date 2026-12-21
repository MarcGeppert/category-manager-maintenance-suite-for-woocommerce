<?php
/**
 * Explicit, bounded review/apply operations for category and product slugs.
 *
 * Copyright (C) 2026 Marc Geppert (Webdesign Geppert)
 *
 * @package WdgCategoryManagerSuite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WDG_CMS_Permalink_Repair {

	const REVIEW_LIMIT = 100;
	const STEP_LIMIT   = 10;

	private static function task( $kind ) {
		return 'product' === $kind ? 'product_permalinks' : 'permalinks';
	}

	private static function key( $kind ) {
		return 'wdg_cms_mt_state_' . self::task( $kind );
	}

	private static function error( $message ) {
		return new WP_Error( 'permalink', $message );
	}

	private static function slug_key( $slug ) {
		return strtolower( rawurldecode( (string) $slug ) );
	}

	/**
	 * Preserve valid existing Unicode/percent-encoded slugs; reject malformed or double-encoded slugs.
	 *
	 * @param string $slug Stored slug.
	 * @return bool
	 */
	private static function valid_slug( $slug ) {
		$slug = (string) $slug;
		if ( '' === $slug || strlen( $slug ) > 200 ) {
			return false;
		}
		// Reject double-encoded percent sequences (e.g. %25c3%25a4).
		if ( preg_match( '/%25[0-9a-f]{2}/i', $slug ) ) {
			return false;
		}
		$decoded = rawurldecode( $slug );
		if ( in_array( $decoded, array( '.', '..' ), true ) ) {
			return false;
		}
		if ( ! preg_match( '//u', $decoded ) ) {
			return false;
		}
		// Reject encoded slugs whose decoded form still contains percent-encoded triplets.
		if ( preg_match( '/%[0-9a-f]{2}/i', $decoded ) ) {
			return false;
		}
		if ( preg_match( '/[\x00-\x20\x7f\/\\\\?#]/u', $decoded ) ) {
			return false;
		}
		return 1 === preg_match( '/^(?:[a-zA-Z0-9_-]|%[a-fA-F0-9]{2}|[\p{L}\p{N}\p{M}])+$/uD', $slug );
	}

	/**
	 * Cleanly truncate a slug (including percent-encoded UTF-8) to at most $max_len bytes on a character boundary.
	 *
	 * @param string $slug    Candidate slug.
	 * @param int    $max_len Maximum byte length.
	 * @return string
	 */
	private static function truncate_slug( $slug, $max_len = 160 ) {
		$slug = (string) $slug;
		if ( strlen( $slug ) <= $max_len ) {
			return $slug;
		}
		$decoded    = rawurldecode( $slug );
		$is_encoded = ( false !== strpos( $slug, '%' ) );
		$chars      = preg_split( '//u', $decoded, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) ) {
			return '';
		}
		$out = '';
		foreach ( $chars as $ch ) {
			$piece = ( $is_encoded && strlen( $ch ) > 1 ) ? strtolower( rawurlencode( $ch ) ) : $ch;
			if ( strlen( $out ) + strlen( $piece ) > $max_len ) {
				break;
			}
			$out .= $piece;
		}
		return rtrim( $out, '-_' );
	}

	/** Uncached catalogue identity reads. A database error must never mean an empty catalogue. */
	private static function snapshot( $kind ) {
		global $wpdb;
		$wpdb->last_error = '';
		if ( 'product' === $kind ) {
			$sql = $wpdb->prepare(
				"SELECT ID, post_title, post_name, post_status, post_type, post_parent, post_date, post_date_gmt, post_modified, post_modified_gmt
				 FROM {$wpdb->posts}
				 WHERE post_type = %s
				 ORDER BY ID",
				'product'
			);
		} else {
			$sql = $wpdb->prepare(
				"SELECT t.term_id, t.name, t.slug, tt.term_taxonomy_id, tt.parent
				 FROM {$wpdb->terms} t
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
				 WHERE tt.taxonomy = %s
				 ORDER BY t.term_id",
				'product_cat'
			);
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( $wpdb->last_error || ! is_array( $rows ) ) {
			return self::error( __( 'Permalink records could not be read. No repairs were started.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$id = (int) ( 'product' === $kind ? $row['ID'] : $row['term_id'] );
			if ( $id < 1 || isset( $out[ $id ] ) ) {
				return self::error( __( 'Duplicate or invalid database identities need manual review.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
			$out[ $id ] = self::record( $row, $kind );
		}
		return $out;
	}

	private static function record( $row, $kind ) {
		$row = (array) $row;
		if ( 'product' === $kind ) {
			return array(
				'id'           => (int) $row['ID'],
				'name'         => (string) $row['post_title'],
				'slug'         => (string) $row['post_name'],
				'status'       => (string) $row['post_status'],
				'type'         => (string) $row['post_type'],
				'parent'       => (int) $row['post_parent'],
				'date'         => (string) $row['post_date'],
				'date_gmt'     => (string) $row['post_date_gmt'],
				'modified'     => (string) $row['post_modified'],
				'modified_gmt' => (string) $row['post_modified_gmt'],
			);
		}
		return array(
			'id'     => (int) $row['term_id'],
			'name'   => (string) $row['name'],
			'slug'   => (string) $row['slug'],
			'parent' => (int) $row['parent'],
			'tt_id'  => (int) $row['term_taxonomy_id'],
		);
	}

	/**
	 * Build parent => children map once in O(N).
	 *
	 * @param array<int,array<string,mixed>> $categories Category snapshot map.
	 * @return array<int,int[]>
	 */
	private static function build_children_map( $categories ) {
		$children = array();
		foreach ( $categories as $id => $r ) {
			$children[ (int) $r['parent'] ][] = (int) $id;
		}
		return $children;
	}

	/**
	 * Build slug_key => [id => true] hash map once in O(N).
	 *
	 * @param array<int,array<string,mixed>> $records Record snapshot map.
	 * @return array<string,array<int,bool>>
	 */
	private static function build_slug_index( $records ) {
		$index = array();
		foreach ( $records as $id => $r ) {
			$key = self::slug_key( $r['slug'] );
			if ( '' !== $key ) {
				$index[ $key ][ (int) $id ] = true;
			}
		}
		return $index;
	}

	/** Guard cycles, missing parents and excessive depth before asking WordPress to build URLs. */
	private static function ancestors( $id, $categories ) {
		$out   = array();
		$first = $id;
		while ( $id ) {
			if ( $id < 0 || ! isset( $categories[ $id ] ) || isset( $out[ $id ] ) || count( $out ) >= 100 ) {
				return self::error( __( 'The category path is cyclic, missing a parent, or too deep. Review it manually.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
			if ( $id !== $first && ! self::valid_slug( $categories[ $id ]['slug'] ) ) {
				return self::error( __( 'An ancestor slug needs repair first. Create a new preview afterward.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
			$out[ $id ] = $categories[ $id ];
			$id         = (int) $categories[ $id ]['parent'];
		}
		return $out;
	}

	private static function category_scope( $scope, $categories, $children_map = null ) {
		if ( 0 === $scope ) {
			return array_keys( $categories );
		}
		if ( ! isset( $categories[ $scope ] ) ) {
			return self::error( __( 'The selected scope no longer exists. Select a valid category.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		$children = null !== $children_map ? $children_map : self::build_children_map( $categories );
		$queue    = array( $scope );
		$seen     = array();
		for ( $i = 0; $i < count( $queue ); ++$i ) {
			$id = $queue[ $i ];
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			foreach ( $children[ $id ] ?? array() as $child ) {
				if ( ! isset( $seen[ $child ] ) ) {
					$queue[] = $child;
				}
			}
		}
		return array_keys( $seen );
	}

	private static function scope( $kind, $root, $records, $categories, $children_map = null ) {
		$ids = self::category_scope( $root, $categories, $children_map );
		if ( is_wp_error( $ids ) || 'product' !== $kind ) {
			return $ids;
		}
		if ( 0 === $root ) {
			return array_keys( $records );
		}
		global $wpdb;
		$ttids            = array_map(
			static function ( $id ) use ( $categories ) {
				return $categories[ $id ]['tt_id'];
			},
			$ids
		);
		$wpdb->last_error = '';
		$marks            = implode( ',', array_fill( 0, count( $ttids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ({$marks})", $ttids ) );
		if ( $wpdb->last_error || ! is_array( $found ) ) {
			return self::error( __( 'Product assignments could not be read.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		$record_set = array_fill_keys( array_keys( $records ), true );
		$scoped     = array();
		foreach ( $found as $pid ) {
			$pid = (int) $pid;
			if ( isset( $record_set[ $pid ] ) ) {
				$scoped[] = $pid;
			}
		}
		return $scoped;
	}

	private static function context() {
		$taxonomy = get_taxonomy( 'product_cat' );
		global $wp_rewrite, $wpdb;
		if ( ! $taxonomy || ! $wp_rewrite ) {
			return self::error( __( 'Permalink routing is unavailable. Review the site settings manually.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		$options = array();
		foreach ( array( 'permalink_structure', 'woocommerce_permalinks', 'woocommerce_shop_page_id' ) as $key ) {
			$wpdb->last_error = '';
			$options[ $key ]  = get_option( $key );
			if ( $wpdb->last_error ) {
				return self::error( __( 'Permalink settings could not be read.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
		}
		return array(
			'home'               => home_url(),
			'options'            => $options,
			'rewrite'            => $taxonomy->rewrite,
			'feeds'              => (array) ( $wp_rewrite->feeds ?? array() ),
			'category_structure' => $wp_rewrite->get_extra_permastruct( 'product_cat' ),
		);
	}

	private static function routable( $record, $kind ) {
		return 'product' !== $kind || in_array( $record['status'], array( 'publish', 'private', 'future' ), true );
	}

	/**
	 * Status priority when choosing which duplicate product keeps the original slug:
	 * live published products always win over future/private products.
	 *
	 * @param string $status WordPress post status.
	 * @return int
	 */
	private static function status_priority( $status ) {
		$map = array(
			'publish' => 0,
			'future'  => 1,
			'private' => 2,
		);
		return $map[ $status ] ?? 3;
	}

	private static function groups( $records, $kind ) {
		$out = array();
		foreach ( $records as $id => $r ) {
			if ( self::routable( $r, $kind ) && '' !== $r['slug'] ) {
				$out[ self::slug_key( $r['slug'] ) ][] = $id;
			}
		}
		foreach ( $out as &$ids ) {
			if ( 'product' === $kind ) {
				usort(
					$ids,
					static function ( $a, $b ) use ( $records ) {
						$pa = self::status_priority( $records[ $a ]['status'] ?? '' );
						$pb = self::status_priority( $records[ $b ]['status'] ?? '' );
						return ( $pa <=> $pb ) ?: ( $a <=> $b );
					}
				);
			} else {
				sort( $ids, SORT_NUMERIC );
			}
		}
		unset( $ids );
		return $out;
	}

	private static function object( $id, $kind ) {
		global $wpdb;
		$wpdb->last_error = '';
		if ( 'product' === $kind ) {
			clean_post_cache( $id );
			$object = get_post( $id );
		} else {
			wp_cache_delete( $id, 'terms' );
			$object = get_term( $id, 'product_cat' );
		}
		return $wpdb->last_error || ! $object || is_wp_error( $object )
			? self::error( __( 'A permalink record changed or could not be read.', 'category-manager-maintenance-suite-for-woocommerce' ) )
			: $object;
	}

	private static function url( $object, $kind, $allow_broken = false ) {
		global $wpdb;
		$wpdb->last_error = '';
		$url              = 'product' === $kind ? get_permalink( $object ) : get_term_link( $object, 'product_cat' );
		if ( $wpdb->last_error || is_wp_error( $url ) || ! is_string( $url ) || '' === $url || ! in_array( wp_parse_url( $url, PHP_URL_SCHEME ), array( 'http', 'https' ), true ) || wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			return self::error( __( 'The permalink route cannot be verified. Review rewrite settings or permalink filters manually.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		if ( ! $allow_broken && ( wp_parse_url( $url, PHP_URL_FRAGMENT ) || preg_match( '/[\x00-\x20\x7f\\\\]|(?:^|\/)\.{1,2}(?:\/|$)/u', rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) ) ) {
			return self::error( __( 'The resulting URL has an invalid path. Review it manually.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		return $url;
	}

	private static function proposal( $r, $object, $kind, $occupied ) {
		$base = self::valid_slug( $r['slug'] ) ? $r['slug'] : sanitize_title( $r['name'] );
		if ( strlen( $base ) > 160 ) {
			$base = self::truncate_slug( $base, 160 );
		}
		if ( '' === $base || ! self::valid_slug( $base ) || strlen( $base ) > 160 ) {
			$base = 'product' === $kind ? 'product' : 'category';
		}
		$base .= '-' . $r['id'];
		global $wpdb;
		$wpdb->last_error = '';
		$slug             = 'product' === $kind
			? wp_unique_post_slug( $base, $r['id'], $r['status'], 'product', $r['parent'] )
			: wp_unique_term_slug( $base, $object );
		if ( $wpdb->last_error || ! is_string( $slug ) || ! self::valid_slug( $slug ) || isset( $occupied[ self::slug_key( $slug ) ] ) ) {
			return self::error( __( 'A unique replacement slug could not be verified.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		return $slug;
	}

	/** Core uses an ID URL for protected scheduled products; a slug repair need not change that URL yet. */
	private static function plain_product_url( $url, $object ) {
		if ( ! wp_force_plain_post_permalink( $object ) || rtrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ) !== rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' ) ) {
			return false;
		}
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return count( $query ) === 2 && isset( $query['post_type'], $query['p'] ) && 'product' === $query['post_type'] && (string) $object->ID === (string) $query['p'];
	}

	/** Read-only scan; only the expiring review record is persisted. */
	public static function preview( $root, $kind = 'category' ) {
		$context = self::context();
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		$categories = self::snapshot( 'category' );
		if ( is_wp_error( $categories ) ) {
			return $categories;
		}
		$children_map = self::build_children_map( $categories );
		$records      = 'product' === $kind ? self::snapshot( $kind ) : $categories;
		if ( is_wp_error( $records ) ) {
			return $records;
		}
		$ids = self::scope( $kind, $root, $records, $categories, $children_map );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		$groups              = self::groups( $records, $kind );
		$occupied            = $groups;
		$rows                = array();
		$diagnostics         = array();
		$expected            = array();
		$expected_categories = array();
		$eligible            = 0;
		$skipped             = 0;
		$diagnostic_count    = 0;
		$add_diagnostic      = static function ( $id, $message ) use ( &$diagnostics, &$diagnostic_count ) {
			++$diagnostic_count;
			if ( count( $diagnostics ) < 100 ) {
				$diagnostics[] = array(
					'id'      => $id,
					'message' => $message,
				);
			}
		};

		// Parents are considered first; descendant repairs require a later, fresh URL preview.
		$depths = array();
		if ( 'category' === $kind ) {
			foreach ( $ids as $id ) {
				$path          = self::ancestors( $id, $categories );
				$depths[ $id ] = is_wp_error( $path ) ? 101 : count( $path );
			}
			usort(
				$ids,
				static function ( $a, $b ) use ( $depths ) {
					return ( $depths[ $a ] <=> $depths[ $b ] ) ?: ( $a <=> $b );
				}
			);
		}

		$reserved_endpoints = array_merge( array( 'embed', 'feed' ), $context['feeds'] );
		foreach ( $ids as $id ) {
			$r = $records[ $id ];
			if ( ! self::routable( $r, $kind ) ) {
				++$skipped;
				continue;
			}
			$path = 'category' === $kind ? self::ancestors( $id, $categories ) : ( $root ? self::ancestors( $root, $categories ) : array() );
			if ( is_wp_error( $path ) ) {
				$add_diagnostic( $id, $path->get_error_message() );
				continue;
			}
			$peers     = $groups[ self::slug_key( $r['slug'] ) ] ?? array();
			$duplicate = count( $peers ) > 1 && $id !== $peers[0];
			if ( self::valid_slug( $r['slug'] ) && ! $duplicate ) {
				if ( in_array( self::slug_key( $r['slug'] ), $reserved_endpoints, true ) ) {
					$add_diagnostic( $id, __( 'This slug matches a reserved feed or embed endpoint. Review its routing manually; no automatic rename is proposed.', 'category-manager-maintenance-suite-for-woocommerce' ) );
				}
				continue;
			}
			++$eligible;
			if ( count( $rows ) >= self::REVIEW_LIMIT ) {
				continue;
			}
			if ( 'category' === $kind && array_intersect( array_keys( $rows ), array_diff( array_keys( $path ), array( $id ) ) ) ) {
				$add_diagnostic( $id, __( 'An ancestor has a proposed repair. Check this category again after that repair.', 'category-manager-maintenance-suite-for-woocommerce' ) );
				continue;
			}
			$object = self::object( $id, $kind );
			if ( is_wp_error( $object ) ) {
				$add_diagnostic( $id, $object->get_error_message() );
				continue;
			}
			if ( self::record( $object, $kind ) !== $r ) {
				$add_diagnostic( $id, __( 'This record changed during the scan. Create a fresh preview.', 'category-manager-maintenance-suite-for-woocommerce' ) );
				continue;
			}
			if ( 'product' === $kind ) {
				global $wpdb;
				$wpdb->last_error = '';
				$assigned         = wp_get_object_terms( $id, 'product_cat', array( 'fields' => 'ids' ) );
				if ( $wpdb->last_error || is_wp_error( $assigned ) || ! is_array( $assigned ) ) {
					$add_diagnostic( $id, __( 'Product assignments could not be read.', 'category-manager-maintenance-suite-for-woocommerce' ) );
					continue;
				}
				$bad_path = false;
				foreach ( $assigned as $category_id ) {
					$extra_path = self::ancestors( (int) $category_id, $categories );
					if ( is_wp_error( $extra_path ) ) {
						$bad_path = true;
						break;
					}
					$path += $extra_path;
				}
				if ( $bad_path ) {
					$add_diagnostic( $id, __( 'An assigned category has an invalid path. Review it manually.', 'category-manager-maintenance-suite-for-woocommerce' ) );
					continue;
				}
			}
			$slug = self::proposal( $r, $object, $kind, $occupied );
			if ( is_wp_error( $slug ) ) {
				$add_diagnostic( $id, $slug->get_error_message() );
				continue;
			}
			$before  = self::url( $object, $kind, true );
			$changed = clone $object;
			if ( 'product' === $kind ) {
				$changed->post_name = $slug;
			} else {
				$changed->slug = $slug;
			}
			$after = self::url( $changed, $kind );
			if ( is_wp_error( $before ) || is_wp_error( $after ) || ( $before === $after && ! empty( $context['options']['permalink_structure'] ) && ! ( 'product' === $kind && self::plain_product_url( $before, $object ) ) ) ) {
				$add_diagnostic( $id, __( 'The proposed URL cannot be verified independently of custom routing. Review it manually.', 'category-manager-maintenance-suite-for-woocommerce' ) );
				continue;
			}
			$descendants = 'category' === $kind ? array_values( array_diff( self::category_scope( $id, $categories, $children_map ), array( $id ) ) ) : array();
			sort( $descendants, SORT_NUMERIC );
			$guards = array_values( array_unique( array_merge( array( $id ), $peers ) ) );
			foreach ( $guards as $guard ) {
				$expected[ $guard ] = $records[ $guard ];
			}
			$expected_categories                    += $path;
			$rows[ $id ]                             = array(
				'id'               => $id,
				'name'             => $r['name'],
				'before_slug'      => $r['slug'],
				'after_slug'       => $slug,
				'before_url'       => $before,
				'after_url'        => $after,
				'reason'           => $duplicate ? 'duplicate' : 'invalid',
				'guards'           => $guards,
				'category_guards'  => array_keys( $path ),
				'descendants'      => $descendants,
				'descendant_count' => count( $descendants ),
			);
			$occupied[ self::slug_key( $slug ) ] = array( $id );
		}

		$review = array(
			'kind'       => $kind,
			'scope'      => $root,
			'rows'       => $rows,
			'expected'   => $expected,
			'categories' => $expected_categories,
			'context'    => $context,
			'consumed'   => false,
		);
		$token  = $rows ? WDG_CMS_Operation::create_review( 'permalink_' . $kind, $review ) : '';
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		return array(
			'task'                  => self::task( $kind ),
			'scope_total'           => count( $ids ),
			'affected'              => count( $rows ),
			'remaining_candidates'  => max( 0, $eligible - count( $rows ) ),
			'samples'               => array_map(
				static function ( $r ) {
					return $r['name'] . ' (#' . $r['id'] . '): ' . $r['before_slug'] . ' → ' . $r['after_slug'];
				},
				array_values( $rows )
			),
			'rows'                  => array_values( $rows ),
			'diagnostics'           => $diagnostics,
			'diagnostic_count'      => $diagnostic_count,
			'skipped_nonpublic'     => $skipped,
			'token'                 => $token,
			'requires_confirmation' => true,
			'policy'                => __( 'Published products (then lowest ID) keep each duplicate slug. Later duplicates receive unique slugs, even when their hierarchical URLs differ. Category repairs can also change descendant URLs. Draft and pending product slugs are not repaired. This checks stored routes, not HTTP availability.', 'category-manager-maintenance-suite-for-woocommerce' ),
		);
	}

	private static function guard_row( $row, $review, $records, $categories, $scope_set, $slug_index, $children_map ) {
		if ( ! isset( $scope_set[ $row['id'] ] ) ) {
			return self::error( __( 'The reviewed scope changed. Create a fresh preview.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		foreach ( $row['guards'] as $id ) {
			if ( ! isset( $records[ $id ], $review['expected'][ $id ] ) || $records[ $id ] !== $review['expected'][ $id ] ) {
				return self::error( __( 'A reviewed record or duplicate changed. Create a fresh preview.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
		}
		foreach ( $row['category_guards'] as $id ) {
			if ( ! isset( $categories[ $id ], $review['categories'][ $id ] ) || $categories[ $id ] !== $review['categories'][ $id ] ) {
				return self::error( __( 'A reviewed category path changed. Create a fresh preview.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
		}
		if ( 'category' === $review['kind'] ) {
			$descendants = array_values( array_diff( self::category_scope( $row['id'], $categories, $children_map ), array( $row['id'] ) ) );
			sort( $descendants, SORT_NUMERIC );
			if ( $descendants !== $row['descendants'] ) {
				return self::error( __( 'The affected descendant URLs changed. Create a fresh preview.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
		}
		$after_key = self::slug_key( $row['after_slug'] );
		if ( ! empty( $slug_index[ $after_key ] ) ) {
			foreach ( array_keys( $slug_index[ $after_key ] ) as $owner_id ) {
				if ( (int) $owner_id !== (int) $row['id'] ) {
					return self::error( __( 'The proposed slug is now in use. Create a fresh preview.', 'category-manager-maintenance-suite-for-woocommerce' ) );
				}
			}
		}
		return true;
	}

	public static function mutate( $action, $kind = 'category' ) {
		$key   = self::key( $kind );
		$state = get_option( $key, null );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw value is type-checked and sanitized immediately below; the caller verifies the maintenance nonce and capability.
		$raw_job    = isset( $_POST['job'] ) ? wp_unslash( $_POST['job'] ) : '';
		$generation = is_scalar( $raw_job ) ? sanitize_text_field( (string) $raw_job ) : '';

		if ( ( is_array( $state ) && $generation !== ( $state['job'] ?? '' ) ) || ( ! is_array( $state ) && '' !== $generation ) ) {
			return self::error( __( 'The maintenance job changed. Refresh its status before continuing.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		if ( 'reset' === $action ) {
			delete_option( $key );
			return null === get_option( $key, null ) ? array( 'reset' => self::task( $kind ) ) : self::error( __( 'Reset could not be saved.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}

		$review_token = '';
		if ( 'start' === $action ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw value is type-checked and sanitized immediately below; the caller verifies the maintenance nonce and capability.
			$raw_confirm = isset( $_POST['confirm'] ) ? wp_unslash( $_POST['confirm'] ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw value is type-checked and sanitized immediately below; the caller verifies the maintenance nonce and capability.
			$raw_token = isset( $_POST['review_token'] ) ? wp_unslash( $_POST['review_token'] ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw value is type-checked and sanitized immediately below; the caller verifies the maintenance nonce and capability.
			$raw_scope = isset( $_POST['scope_root'] ) ? wp_unslash( $_POST['scope_root'] ) : null;

			$confirm_val  = is_scalar( $raw_confirm ) ? sanitize_text_field( (string) $raw_confirm ) : '';
			$review_token = is_string( $raw_token ) ? sanitize_text_field( $raw_token ) : '';
			$scope_str    = is_scalar( $raw_scope ) ? sanitize_text_field( (string) $raw_scope ) : null;

			if ( '1' !== $confirm_val || '' === $review_token ) {
				return self::error( __( 'Preview the exact permalink repairs and confirm them before starting.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
			$review = WDG_CMS_Operation::review( 'permalink_' . $kind, $review_token );
			if ( is_wp_error( $review ) ) {
				return $review;
			}
			if ( ! empty( $review['consumed'] ) || $review['kind'] !== $kind || null === $scope_str || (string) $review['scope'] !== $scope_str ) {
				return self::error( __( 'The preview scope changed or was already used. Create a fresh preview.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
			$state = array(
				'task'       => self::task( $kind ),
				'job'        => wp_generate_uuid4(),
				'scope_root' => $review['scope'],
				'review'     => $review,
				'queue'      => array_keys( $review['rows'] ),
				'total'      => count( $review['rows'] ),
				'processed'  => 0,
				'changed'    => 0,
				'status'     => 'running',
				'errors'     => array(),
				'started'    => current_time( 'mysql' ),
			);
		} elseif ( ! is_array( $state ) || ! isset( $state['review'] ) ) {
			return self::error( __( 'No compatible job found. Reset and start the task again.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}

		$review = $state['review'];
		if ( $review['user'] !== get_current_user_id() || $review['expires'] < time() ) {
			return self::error( __( 'The preview expired or belongs to another user. Please preview again.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		$context = self::context();
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		if ( $review['context'] !== $context ) {
			return self::error( __( 'Permalink settings changed. Create a fresh preview.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		$categories = self::snapshot( 'category' );
		if ( is_wp_error( $categories ) ) {
			return $categories;
		}
		$children_map = self::build_children_map( $categories );
		$records      = 'product' === $kind ? self::snapshot( $kind ) : $categories;
		if ( is_wp_error( $records ) ) {
			return $records;
		}
		$scope_ids = self::scope( $kind, (int) $review['scope'], $records, $categories, $children_map );
		if ( is_wp_error( $scope_ids ) ) {
			return $scope_ids;
		}
		$scope_set  = array_fill_keys( $scope_ids, true );
		$slug_index = self::build_slug_index( $records );

		if ( 'start' === $action ) {
			foreach ( $review['rows'] as $row ) {
				$valid = self::guard_row( $row, $review, $records, $categories, $scope_set, $slug_index, $children_map );
				if ( is_wp_error( $valid ) ) {
					return $valid;
				}
			}
			$consumed             = $review;
			$consumed['consumed'] = true;
			if ( ! WDG_CMS_Operation::save_review( 'permalink_' . $kind, $review_token, $consumed ) ) {
				return self::error( __( 'Could not save the preview. Please try again.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
		} elseif ( 'running' === $state['status'] ) {
			$deadline = microtime( true ) + 8.0;
			$count    = 0;
			WDG_CMS_Tree_Service::suspend_invalidation();
			try {
				while ( $state['queue'] && $count < self::STEP_LIMIT && microtime( true ) < $deadline ) {
					$id    = (int) $state['queue'][0];
					$row   = $review['rows'][ $id ];
					$valid = self::guard_row( $row, $review, $records, $categories, $scope_set, $slug_index, $children_map );
					if ( is_wp_error( $valid ) ) {
						$state['errors'][] = $valid->get_error_message();
						break;
					}
					$object = self::object( $id, $kind );
					$before = is_wp_error( $object ) ? $object : self::url( $object, $kind, true );
					if ( is_wp_error( $before ) || $before !== $row['before_url'] || self::record( $object, $kind ) !== $records[ $id ] ) {
						$state['errors'][] = __( 'The current URL or record changed. Create a fresh preview.', 'category-manager-maintenance-suite-for-woocommerce' );
						break;
					}
					global $wpdb;
					$wpdb->last_error = '';
					$unique           = 'product' === $kind
						? wp_unique_post_slug( $row['after_slug'], $id, $records[ $id ]['status'], 'product', $records[ $id ]['parent'] )
						: wp_unique_term_slug( $row['after_slug'], $object );
					if ( $wpdb->last_error || $unique !== $row['after_slug'] ) {
						$state['errors'][] = __( 'The proposed slug is now in use. Create a fresh preview.', 'category-manager-maintenance-suite-for-woocommerce' );
						break;
					}
					$wpdb->last_error = '';
					$result           = 'product' === $kind
						? wp_update_post( array( 'ID' => $id, 'post_name' => $row['after_slug'] ), true )
						: wp_update_term( $id, 'product_cat', array( 'slug' => $row['after_slug'] ) );
					$write_error      = $wpdb->last_error;
					$actual           = self::object( $id, $kind );
					$actual_url       = is_wp_error( $actual ) ? $actual : self::url( $actual, $kind );
					$actual_record    = is_wp_error( $actual ) ? null : self::record( $actual, $kind );

					$protected_changed = false;
					if ( 'product' === $kind && ! is_wp_error( $actual ) ) {
						foreach ( array( 'post_content', 'post_excerpt' ) as $field ) {
							if ( (string) ( $actual->$field ?? '' ) !== (string) ( $object->$field ?? '' ) ) {
								$protected_changed = true;
								break;
							}
						}
					} elseif ( 'category' === $kind && ! is_wp_error( $actual ) ) {
						if ( (string) ( $actual->description ?? '' ) !== (string) ( $object->description ?? '' ) ) {
							$protected_changed = true;
						}
					}
					$protected_fields = 'product' === $kind
						? array( 'name', 'status', 'type', 'parent', 'date', 'date_gmt' )
						: array( 'name', 'parent', 'tt_id' );
					foreach ( $protected_fields as $field ) {
						if ( ! $actual_record || $actual_record[ $field ] !== $records[ $id ][ $field ] ) {
							$protected_changed = true;
							break;
						}
					}
					if ( is_wp_error( $result ) || ! $result || $write_error || ! $actual_record || $actual_record['slug'] !== $row['after_slug'] || is_wp_error( $actual_url ) || $actual_url !== $row['after_url'] || $protected_changed ) {
						$state['errors'][] = __( 'The permalink change could not be verified. Partial changes are possible; review this record before retrying.', 'category-manager-maintenance-suite-for-woocommerce' );
						break;
					}

					// Incrementally maintain $slug_index in O(1).
					$old_slug_key = self::slug_key( $records[ $id ]['slug'] );
					unset( $slug_index[ $old_slug_key ][ $id ] );
					if ( empty( $slug_index[ $old_slug_key ] ) ) {
						unset( $slug_index[ $old_slug_key ] );
					}
					$slug_index[ self::slug_key( $actual_record['slug'] ) ][ $id ] = true;

					$records[ $id ]            = $actual_record;
					$review['expected'][ $id ] = $actual_record;
					if ( 'category' === $kind ) {
						$categories[ $id ]           = $actual_record;
						$review['categories'][ $id ] = $actual_record;
					}
					array_shift( $state['queue'] );
					++$state['processed'];
					++$state['changed'];
					++$count;
				}
			} finally {
				WDG_CMS_Tree_Service::resume_invalidation( $count > 0 );
			}
			if ( $state['errors'] ) {
				$state['status'] = 'failed';
			} elseif ( ! $state['queue'] ) {
				$state['status']   = 'done';
				$state['finished'] = current_time( 'mysql' );
			}
		}

		$state['review'] = $review;
		update_option( $key, $state, false );
		if ( get_option( $key, null ) !== $state ) {
			return self::error( __( 'Progress could not be saved. Stop and review the job.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		if ( 'done' === $state['status'] ) {
			update_option( 'wdg_cms_mt_lastrun_' . self::task( $kind ), current_time( 'mysql' ), false );
		}
		unset( $state['review'] );
		$state['remaining'] = count( $state['queue'] );
		unset( $state['queue'] );
		return $state;
	}
}
