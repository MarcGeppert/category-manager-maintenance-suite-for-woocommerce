<?php
/** Request serialization and expiring, user-bound review records. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class WDG_CMS_Operation {
	private static $locks = array();

	public static function lock( $scope ) {
		global $wpdb;
		$name = 'wdg_cms_' . md5( DB_NAME . ':' . $wpdb->prefix . ':' . $scope );
		// Reject re-entry too: callbacks must not restart a task inside its active batch.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( isset( self::$locks[ $name ] ) || '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) ) {
			return new WP_Error( 'busy', __( 'Another operation is running. Please retry after it finishes.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		self::$locks[ $name ] = true;
		register_shutdown_function( array( __CLASS__, 'unlock' ), $name );
		return $name;
	}

	public static function unlock( $name ) {
		global $wpdb;
		if ( isset( self::$locks[ $name ] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			unset( self::$locks[ $name ] );
		}
	}

	public static function respond( $result ) {
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'msg' => $result->get_error_message() ) );
		}
		wp_send_json_success( $result );
	}

	public static function create_review( $kind, $data ) {
		$token = wp_generate_uuid4();
		$data['user'] = get_current_user_id();
		$data['expires'] = time() + HOUR_IN_SECONDS;
		if ( ! set_transient( 'wdg_cms_review_' . $kind . '_' . $token, $data, HOUR_IN_SECONDS ) ) {
			return new WP_Error( 'storage', __( 'Could not save the preview. Please try again.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		return $token;
	}

	public static function review( $kind, $token ) {
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9-]{36}$/D', $token ) ) {
			return new WP_Error( 'review', __( 'Please create a fresh preview before applying changes.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		$data = get_transient( 'wdg_cms_review_' . $kind . '_' . $token );
		if ( ! is_array( $data ) || $data['user'] !== get_current_user_id() || $data['expires'] < time() ) {
			return new WP_Error( 'review', __( 'The preview expired or belongs to another user. Please preview again.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		return $data;
	}

	public static function save_review( $kind, $token, $data ) {
		$key = 'wdg_cms_review_' . $kind . '_' . $token;
		set_transient( $key, $data, max( 1, $data['expires'] - time() ) );
		return get_transient( $key ) === $data;
	}

	/** Native APIs can return [] on SQL failure; inspect the error before another query. */
	public static function objects_in_term( $id ) {
		global $wpdb;
		$wpdb->last_error = '';
		$objects = get_objects_in_term( $id, 'product_cat' );
		if ( $wpdb->last_error || is_wp_error( $objects ) || ! is_array( $objects ) ) {
			return new WP_Error( 'read', __( 'Category assignments or children could not be read.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		return array_map( 'intval', $objects );
	}

	public static function child_ids( $id ) {
		global $wpdb;
		$wpdb->last_error = '';
		// WP_Term_Query can cache [] after a failed SELECT. Keep safety reads out of that cache.
		$children = get_terms( array( 'taxonomy' => 'product_cat', 'parent' => $id, 'hide_empty' => false, 'fields' => 'ids', 'cache_results' => false ) );
		if ( $wpdb->last_error || is_wp_error( $children ) || ! is_array( $children ) ) {
			return new WP_Error( 'read', __( 'Category assignments or children could not be read.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		return array_map( 'intval', $children );
	}

	/** Native, uncached identity/assignment reads. Never treat a read error as empty. */
	public static function term_version( $id ) {
		global $wpdb;
		clean_term_cache( array( $id ), 'product_cat' );
		$wpdb->last_error = '';
		$term = get_term( $id, 'product_cat' );
		if ( $wpdb->last_error || ! $term || is_wp_error( $term ) ) {
			return new WP_Error( 'term', __( 'A selected category is missing or could not be read.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		$objects = self::objects_in_term( $id );
		if ( is_wp_error( $objects ) ) { return $objects; }
		$children = self::child_ids( $id );
		if ( is_wp_error( $children ) ) { return $children; }
		sort( $objects, SORT_NUMERIC );
		sort( $children, SORT_NUMERIC );
		return array( 'name' => $term->name, 'slug' => $term->slug, 'description' => (string) ( $term->description ?? '' ), 'parent' => (int) $term->parent, 'taxonomy_id' => (int) $term->term_taxonomy_id, 'objects' => $objects, 'children' => $children );
	}

	/** Add and verify target before even attempting to remove a source. */
	public static function transfer( $pid, $target, $source = 0 ) {
		$result = wp_set_object_terms( $pid, array( $target ), 'product_cat', true );
		if ( is_wp_error( $result ) || false === $result ) {
			return new WP_Error( 'assign', __( 'Target assignment failed; the source was preserved.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		$actual = wp_get_object_terms( $pid, 'product_cat', array( 'fields' => 'ids' ) );
		if ( is_wp_error( $actual ) || ! in_array( $target, array_map( 'intval', $actual ), true ) ) {
			return new WP_Error( 'verify', __( 'Target assignment could not be verified; the source was preserved.', 'category-manager-maintenance-suite-for-woocommerce' ) );
		}
		if ( $source > 0 && $source !== $target ) {
			$result = wp_remove_object_terms( $pid, array( $source ), 'product_cat' );
			if ( is_wp_error( $result ) || false === $result ) {
				return new WP_Error( 'remove', __( 'Source unlink failed. Both categories may remain assigned.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
			$actual = wp_get_object_terms( $pid, 'product_cat', array( 'fields' => 'ids' ) );
			if ( is_wp_error( $actual ) || in_array( $source, array_map( 'intval', $actual ), true ) || ! in_array( $target, array_map( 'intval', $actual ), true ) ) {
				return new WP_Error( 'verify', __( 'The transfer could not be verified. Please refresh before continuing.', 'category-manager-maintenance-suite-for-woocommerce' ) );
			}
		}
		return true;
	}
}
