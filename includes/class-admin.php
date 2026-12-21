<?php
/**
 * Unified Tabbed WP-Admin Workspace for Category Manager & Maintenance Suite.
 *
 * Registers Tools -> Category Suite with 4 integrated tabs:
 * Explorer, Thumbnails, Batch Maintenance, and Async Delete Queue.
 *
 * Copyright (C) 2026 Marc Geppert (Webdesign Geppert)
 *
 * @package WdgCategoryManagerSuite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WDG_CMS_Admin {

	/**
	 * Register submenu, settings save handler, and scoped assets.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 55 );
		add_action( 'admin_init', array( __CLASS__, 'handle_settings_submit' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/**
	 * Register Tools -> Category Suite submenu.
	 */
	public static function register_menu() {
		add_submenu_page(
			'tools.php',
			__( 'Category Manager Suite', 'category-manager-maintenance-suite-for-woocommerce' ),
			__( 'Category Suite', 'category-manager-maintenance-suite-for-woocommerce' ),
			'manage_woocommerce',
			'wdg-category-suite',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Save Delete Queue settings form.
	 */
	public static function handle_settings_submit() {
		if ( empty( $_POST['wdg_cms_settings_nonce'] ) || ! wdg_cms_user_can_manage() ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST['wdg_cms_settings_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'wdg_cms_settings_action' ) ) {
			return;
		}
		$new = array(
			'enable_delete_queue'       => ! empty( $_POST['enable_delete_queue'] ),
			'delete_queue_css_fallback' => ! empty( $_POST['delete_queue_css_fallback'] ),
		);
		update_option( WDG_CMS_OPTION_KEY, $new, false );
		add_settings_error( 'wdg_cms', 'saved', __( 'Settings saved.', 'category-manager-maintenance-suite-for-woocommerce' ), 'updated' );
	}

	/**
	 * Enqueue assets strictly on our Tools -> Category Suite screen.
	 *
	 * @param string $hook Current admin screen hook.
	 */
	public static function enqueue_assets( $hook ) {
		if ( false === strpos( (string) $hook, 'wdg-category-suite' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selector.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'explorer';
		if ( 'thumbnails' === $tab ) {
			wp_enqueue_media();
		}

		wp_enqueue_style( 'wdg-cms-admin', WDG_CMS_URL . 'assets/admin.css', array(), WDG_CMS_VERSION );
		wp_enqueue_script( 'wdg-cms-admin', WDG_CMS_URL . 'assets/admin.js', array( 'jquery' ), WDG_CMS_VERSION, true );
		wp_localize_script(
			'wdg-cms-admin',
			'wdgCmsConfig',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'wdg_cms_nonce' ),
				'tab'     => $tab,
				'i18n'    => array(
					'loading'            => __( 'Loading…', 'category-manager-maintenance-suite-for-woocommerce' ),
					'errorGeneric'       => __( 'Request failed. Please reload and try again.', 'category-manager-maintenance-suite-for-woocommerce' ),
					'cancel'             => __( 'Cancel', 'category-manager-maintenance-suite-for-woocommerce' ),
					'close'              => __( 'Close', 'category-manager-maintenance-suite-for-woocommerce' ),
					'apply'              => __( 'Apply', 'category-manager-maintenance-suite-for-woocommerce' ),
					'confirm'            => __( 'Confirm', 'category-manager-maintenance-suite-for-woocommerce' ),
					'statusPublish'      => __( 'Published', 'category-manager-maintenance-suite-for-woocommerce' ),
					'statusDraft'        => __( 'Draft', 'category-manager-maintenance-suite-for-woocommerce' ),
					'statusPending'      => __( 'Pending', 'category-manager-maintenance-suite-for-woocommerce' ),
					'statusPrivate'      => __( 'Private', 'category-manager-maintenance-suite-for-woocommerce' ),
					'searchPlaceholder'  => __( 'Search category by name, path, or #ID…', 'category-manager-maintenance-suite-for-woocommerce' ),
					'noMatches'          => __( 'No matching categories found.', 'category-manager-maintenance-suite-for-woocommerce' ),
					'selectedLabel'      => __( 'Selected:', 'category-manager-maintenance-suite-for-woocommerce' ),
					'allCategoriesScope' => __( 'All Categories (Global)', 'category-manager-maintenance-suite-for-woocommerce' ),
					// Explorer labels.
					'openShop'           => __( 'Open in storefront (new tab)', 'category-manager-maintenance-suite-for-woocommerce' ),
					'directPub'          => __( 'Direct (published)', 'category-manager-maintenance-suite-for-woocommerce' ),
					'directDraft'        => __( 'Direct (draft)', 'category-manager-maintenance-suite-for-woocommerce' ),
					'recPub'             => __( 'Recursive (published)', 'category-manager-maintenance-suite-for-woocommerce' ),
					'recDraft'           => __( 'Recursive (draft)', 'category-manager-maintenance-suite-for-woocommerce' ),
					'subcatsRec'         => __( 'Subcategories (rec.)', 'category-manager-maintenance-suite-for-woocommerce' ),
					'subcategories'      => __( 'Subcategories', 'category-manager-maintenance-suite-for-woocommerce' ),
					'selectSubcatsHint'  => __( 'Select rows to delete, merge, or move multiple subcategories', 'category-manager-maintenance-suite-for-woocommerce' ),
					'selectedSubcats'    => __( 'Action on selected subcategories:', 'category-manager-maintenance-suite-for-woocommerce' ),
					'noSubcats'          => __( 'No subcategories', 'category-manager-maintenance-suite-for-woocommerce' ),
					'colSubcat'          => __( 'Subcategory', 'category-manager-maintenance-suite-for-woocommerce' ),
					'colPath'            => __( 'Path', 'category-manager-maintenance-suite-for-woocommerce' ),
					'colPub'             => __( 'Pub.', 'category-manager-maintenance-suite-for-woocommerce' ),
					'colDraft'           => __( 'Draft', 'category-manager-maintenance-suite-for-woocommerce' ),
					'colId'              => __( 'ID', 'category-manager-maintenance-suite-for-woocommerce' ),
					'openBtn'            => __( 'Open', 'category-manager-maintenance-suite-for-woocommerce' ),
					'deleteBtn'          => __( 'Delete…', 'category-manager-maintenance-suite-for-woocommerce' ),
					'mergeBtn'           => __( 'Merge…', 'category-manager-maintenance-suite-for-woocommerce' ),
					'moveBtn'            => __( 'Move…', 'category-manager-maintenance-suite-for-woocommerce' ),
					'clearSelection'     => __( 'Clear selection', 'category-manager-maintenance-suite-for-woocommerce' ),
					'thisCatHeader'      => __( 'Actions for this category:', 'category-manager-maintenance-suite-for-woocommerce' ),
					'selectionLockNote'  => __( 'Subcategory selection is active — click "Clear selection" first to act on this parent category.', 'category-manager-maintenance-suite-for-woocommerce' ),
					'showProducts'       => __( 'Show Products', 'category-manager-maintenance-suite-for-woocommerce' ),
					'renameBtn'          => __( 'Rename / Edit Slug…', 'category-manager-maintenance-suite-for-woocommerce' ),
					'deleteThisBtn'      => __( 'Delete Category…', 'category-manager-maintenance-suite-for-woocommerce' ),
					'mergeThisBtn'       => __( 'Merge Category…', 'category-manager-maintenance-suite-for-woocommerce' ),
					'moveThisBtn'        => __( 'Move Category…', 'category-manager-maintenance-suite-for-woocommerce' ),
					'createChildBtn'     => __( 'New Subcategory…', 'category-manager-maintenance-suite-for-woocommerce' ),
					'productsHeading'    => __( 'Products in this Category', 'category-manager-maintenance-suite-for-woocommerce' ),
					'selectedProducts'   => __( 'Action on selected products:', 'category-manager-maintenance-suite-for-woocommerce' ),
					'moveProducts'       => __( 'Move to Category…', 'category-manager-maintenance-suite-for-woocommerce' ),
					'addProducts'        => __( 'Also Assign to Category…', 'category-manager-maintenance-suite-for-woocommerce' ),
					'unlinkProducts'     => __( 'Unlink from Category…', 'category-manager-maintenance-suite-for-woocommerce' ),
					'perPage'            => __( 'Per page:', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: 1: Current page number, 2: Total pages, 3: Total matching products. */
					'pageOf'             => __( 'Page %1$d / %2$d (%3$d)', 'category-manager-maintenance-suite-for-woocommerce' ),
					'colTitle'           => __( 'Title', 'category-manager-maintenance-suite-for-woocommerce' ),
					'colSku'             => __( 'SKU', 'category-manager-maintenance-suite-for-woocommerce' ),
					'colStatus'          => __( 'Status', 'category-manager-maintenance-suite-for-woocommerce' ),
					'noProducts'         => __( 'No directly assigned products', 'category-manager-maintenance-suite-for-woocommerce' ),
					'createTitle'        => __( 'Create New Subcategory', 'category-manager-maintenance-suite-for-woocommerce' ),
					'nameLabel'          => __( 'Category Name', 'category-manager-maintenance-suite-for-woocommerce' ),
					'slugLabel'          => __( 'Slug (optional)', 'category-manager-maintenance-suite-for-woocommerce' ),
					'renameTitle'        => __( 'Rename Category / Edit Slug', 'category-manager-maintenance-suite-for-woocommerce' ),
					'saveChanges'        => __( 'Save Changes', 'category-manager-maintenance-suite-for-woocommerce' ),
					'deleteConfirmTitle' => __( 'Confirm Category Deletion', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: 1: Number of categories to delete, 2: Number of products that would lose all categories. */
					'deleteSummary'      => __( '%1$d category(s) will be deleted · %2$d product(s) would lose all categories.', 'category-manager-maintenance-suite-for-woocommerce' ),
					'deleteReassignHint' => __( 'Optional: assign orphaned products to a target category (leave empty for none):', 'category-manager-maintenance-suite-for-woocommerce' ),
					'deleteForever'      => __( 'Delete Permanently', 'category-manager-maintenance-suite-for-woocommerce' ),
					'deletingProgress'   => __( 'Deleting…', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: 1: Deleted category count, 2: Remaining category count. */
					'deletedStats'       => __( 'Deleted: %1$d · Remaining: %2$d', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %d: Number of descendant categories included in deletion. */
					'deleteSubcatsNote'  => __( 'includes %d subcategory(s) — will also be deleted', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %d: Number of categories that could not be deleted. */
					'deleteStopped'      => __( 'Stopped: %d category(s) could not be deleted.', 'category-manager-maintenance-suite-for-woocommerce' ),
					'mergeChooseTitle'   => __( 'Merge Categories', 'category-manager-maintenance-suite-for-woocommerce' ),
					'mergeChooseDesc'    => __( 'Choose the surviving target category (all others will be merged into it and deleted):', 'category-manager-maintenance-suite-for-woocommerce' ),
					'searchOtherCat'     => __( '— Search another category —', 'category-manager-maintenance-suite-for-woocommerce' ),
					'continueBtn'        => __( 'Continue', 'category-manager-maintenance-suite-for-woocommerce' ),
					'mergeConfirmTitle'  => __( 'Confirm Merge', 'category-manager-maintenance-suite-for-woocommerce' ),
					'mergeTargetLabel'   => __( 'Target:', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %d: Number of product-category assignments to move. */
					'mergeWarn'          => __( '%d product assignment(s) will be moved into the target. Source categories will then be deleted and their subcategories reparented.', 'category-manager-maintenance-suite-for-woocommerce' ),
					'mergingProgress'    => __( 'Merging categories…', 'category-manager-maintenance-suite-for-woocommerce' ),
					'moveTitle'          => __( 'Move Category', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %d: Number of selected categories to move. */
					'moveManyTitle'      => __( 'Move %d Category(s)', 'category-manager-maintenance-suite-for-woocommerce' ),
					'moveTopLevel'       => __( 'Move to top level (no parent)', 'category-manager-maintenance-suite-for-woocommerce' ),
					'unlinkTitle'        => __( 'Unlink Products from Category?', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %d: Number of products to unlink from this category. */
					'unlinkDesc'         => __( '%d product(s) will be unlinked from this category. Products themselves remain published.', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %1$d: Number of products unlinked from the category. */
					'unlinkedResult'     => __( 'Unlinked %1$d product(s).', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %d: Number of products left without a category. */
					'orphanedSuffix'     => __( '(%d now have no category)', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %d: Number of products whose assignments were updated. */
					'movedProductsOk'    => __( 'Updated %d product(s).', 'category-manager-maintenance-suite-for-woocommerce' ),
					'selectTargetErr'    => __( 'Please select a target category.', 'category-manager-maintenance-suite-for-woocommerce' ),
					'recounting'         => __( 'Recounting categories & refreshing cache…', 'category-manager-maintenance-suite-for-woocommerce' ),
					// Thumbnails labels.
					'noThumbsFound'      => __( 'No category thumbnails found.', 'category-manager-maintenance-suite-for-woocommerce' ),
					'brokenImg'          => __( 'Broken image', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %d: Media attachment ID. */
					'imageIdLabel'       => __( 'Image ID #%d', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %d: Number of categories using the image. */
					'usedByCount'        => __( '%d category(s) use this image.', 'category-manager-maintenance-suite-for-woocommerce' ),
					'replaceSelected'    => __( 'Replace Image on Selected…', 'category-manager-maintenance-suite-for-woocommerce' ),
					'removeSelected'     => __( 'Remove Image from Selected…', 'category-manager-maintenance-suite-for-woocommerce' ),
					'selectAll'          => __( 'Select all', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %d: Number of search matches. */
					'matchesFound'       => __( '%d matches', 'category-manager-maintenance-suite-for-woocommerce' ),
					'searchLimit'        => __( 'Showing the first 500 matches. Refine your search to see fewer results.', 'category-manager-maintenance-suite-for-woocommerce' ),
					'applyImageSelected' => __( 'Assign Image to Selected…', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %d: Number of selected items. */
					'selectedCount'      => __( '%d selected', 'category-manager-maintenance-suite-for-woocommerce' ),
					'chooseImage'        => __( 'Select Category Image', 'category-manager-maintenance-suite-for-woocommerce' ),
					'confirmThumbSwap'   => __( 'Confirm Bulk Thumbnail Update', 'category-manager-maintenance-suite-for-woocommerce' ),
					'confirmThumbRemove' => __( 'Confirm Bulk Thumbnail Removal', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %d: Number of categories receiving the replacement image. */
					'thumbSwapWarn'      => __( 'This image will be assigned to %d category(s).', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %d: Number of categories whose thumbnail will be removed. */
					'thumbRemoveWarn'    => __( 'The thumbnail will be removed from %d category(s).', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %d: Number of categories whose thumbnail was updated. */
					'thumbsUpdated'      => __( 'Updated %d category(s).', 'category-manager-maintenance-suite-for-woocommerce' ),
					// Maintenance labels.
					'permalinkApplyLabel' => __( 'Apply previewed repairs', 'category-manager-maintenance-suite-for-woocommerce' ),
					'permalinkPreviewFirst' => __( 'Create a preview for the current scope first.', 'category-manager-maintenance-suite-for-woocommerce' ),
					'permalinkConfirm' => __( 'Apply only the repairs shown in this preview? Existing URLs may change, including descendant category URLs. This tool does not create category redirects.', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %s: Formatted number of additional repair candidates. */
					'permalinkRemaining' => __( '%s additional candidates require a fresh preview after this batch.', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %s: Formatted number of products excluded by publication status. */
					'permalinkSkipped' => __( '%s draft, pending, auto-draft, or trashed products were left unchanged.', 'category-manager-maintenance-suite-for-woocommerce' ),
					'permalinkOldUrl' => __( 'Current URL:', 'category-manager-maintenance-suite-for-woocommerce' ),
					'permalinkNewUrl' => __( 'Proposed URL:', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %s: Formatted number of descendant categories affected by the URL change. */
					'permalinkDescendants' => __( 'This also affects the URLs of %s descendant categories.', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %s: Formatted number of issues requiring manual review. */
					'permalinkDiagnostics' => __( '%s issues require review; they will not be automatically repaired.', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: 1: Number of proposed repairs, 2: Total records in the selected scope. */
					'permalinkPreviewResult' => __( 'Preview: %1$d of %2$d records in scope would be repaired.', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: 1: Number of affected categories, 2: Total categories in scope. */
					'previewResult'      => __( 'Dry Run: %1$d of %2$d categories in scope would be affected.', 'category-manager-maintenance-suite-for-woocommerce' ),
					'previewNone'        => __( 'Dry Run: 0 categories in scope would be changed.', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %s: Display name of the maintenance task. */
					'maintStartConfirm'  => __( 'Start task "%s" now?', 'category-manager-maintenance-suite-for-woocommerce' ),
					'maintResetConfirm'  => __( 'Reset saved progress for this task? Already completed changes remain intact.', 'category-manager-maintenance-suite-for-woocommerce' ),
					'maintDone'          => __( 'Completed.', 'category-manager-maintenance-suite-for-woocommerce' ),
					'maintPaused'        => __( '(paused)', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: 1: Processed item count, 2: Total item count, 3: Changed item count. */
					'maintStatLine'      => __( 'Processed: %1$d/%2$d · Changed: %3$d', 'category-manager-maintenance-suite-for-woocommerce' ),
					'maintResetOk'       => __( 'Progress reset.', 'category-manager-maintenance-suite-for-woocommerce' ),
					/* translators: %d: HTTP response status code. */
					'maintServerErr'     => __( 'Server error (%d). Progress is saved — click Resume to continue.', 'category-manager-maintenance-suite-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Render the unified Category Suite workspace.
	 */
	public static function render_page() {
		if ( ! wdg_cms_user_can_manage() ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'category-manager-maintenance-suite-for-woocommerce' ), 403 );
		}
		WDG_CMS_Maintenance::cleanup_retired_options();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selector.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'explorer';
		$tabs = array(
			'explorer'    => __( 'Tree Explorer', 'category-manager-maintenance-suite-for-woocommerce' ),
			'thumbnails'  => __( 'Thumbnails & Bulk Swap', 'category-manager-maintenance-suite-for-woocommerce' ),
			'maintenance' => __( 'Batch Maintenance', 'category-manager-maintenance-suite-for-woocommerce' ),
			'queue'       => __( 'Safe Delete Queue', 'category-manager-maintenance-suite-for-woocommerce' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'explorer';
		}

		$base_url = admin_url( 'tools.php?page=wdg-category-suite' );
		?>
		<div class="wrap wdg-cms-wrap">
			<h1><?php esc_html_e( 'Category Manager & Maintenance Suite', 'category-manager-maintenance-suite-for-woocommerce' ); ?></h1>
			<?php settings_errors( 'wdg_cms' ); ?>
			<div id="wdg-cms-toast" class="wdg-cms-toast" role="status" aria-live="polite" hidden></div>

			<nav class="nav-tab-wrapper wp-clearfix" aria-label="<?php esc_attr_e( 'Category Suite Modules', 'category-manager-maintenance-suite-for-woocommerce' ); ?>">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a href="<?php echo esc_url( add_query_arg( 'tab', $key, $base_url ) ); ?>" class="nav-tab <?php echo ( $key === $tab ) ? 'nav-tab-active' : ''; ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="wdg-cms-panel">
				<?php
				if ( 'explorer' === $tab ) {
					self::render_tab_explorer();
				} elseif ( 'thumbnails' === $tab ) {
					self::render_tab_thumbnails();
				} elseif ( 'maintenance' === $tab ) {
					self::render_tab_maintenance();
				} else {
					self::render_tab_queue();
				}
				?>
			</div>

			<p class="wdg-cms-footer">
				<?php
				printf(
					/* translators: %s: link to Webdesign Geppert */
					esc_html__( 'Developed by %s · Professional WooCommerce catalog management.', 'category-manager-maintenance-suite-for-woocommerce' ),
					'<a href="https://webdesign-geppert.de/" target="_blank" rel="noopener noreferrer">Webdesign Geppert</a>'
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Tab 1: Category Tree Explorer.
	 */
	private static function render_tab_explorer() {
		?>
		<div class="wdg-cms-toolbar">
			<p class="description">
				<?php esc_html_e( 'Counts show published / draft products recursively. Blue labels indicate leaf categories. Hover over any product title to preview its thumbnail.', 'category-manager-maintenance-suite-for-woocommerce' ); ?>
			</p>
			<div class="wdg-cms-toolbar-actions">
				<button type="button" class="button" id="wdg-exp-recount"><?php esc_html_e( 'Recount & Refresh Cache', 'category-manager-maintenance-suite-for-woocommerce' ); ?></button>
			</div>
		</div>

		<div class="wdg-cms-explorer-grid">
			<div class="wdg-cms-left">
				<div class="wdg-cms-jump-wrap">
					<input type="search" id="wdg-exp-jump" class="regular-text" placeholder="<?php esc_attr_e( 'Jump to any category (name, path, or #ID)…', 'category-manager-maintenance-suite-for-woocommerce' ); ?>" autocomplete="off" />
					<div id="wdg-exp-jump-results" class="wdg-cms-jump-results" hidden></div>
				</div>
				<div id="wdg-exp-tree" class="wdg-cms-tree"><?php esc_html_e( 'Loading…', 'category-manager-maintenance-suite-for-woocommerce' ); ?></div>
			</div>
			<div class="wdg-cms-right" id="wdg-exp-detail">
				<p class="description"><?php esc_html_e( 'Select a category on the left or use the jump search above.', 'category-manager-maintenance-suite-for-woocommerce' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Tab 2: Thumbnail Audit & Bulk Swap.
	 */
	private static function render_tab_thumbnails() {
		?>
		<div class="wdg-cms-card">
			<h2><?php esc_html_e( 'Find Category Images', 'category-manager-maintenance-suite-for-woocommerce' ); ?></h2>
			<div class="wdg-cms-searchbar">
				<label class="screen-reader-text" for="wdg-th-mode"><?php esc_html_e( 'Search in', 'category-manager-maintenance-suite-for-woocommerce' ); ?></label>
				<select id="wdg-th-mode">
					<option value="all"><?php esc_html_e( 'All fields', 'category-manager-maintenance-suite-for-woocommerce' ); ?></option>
					<option value="name"><?php esc_html_e( 'Category name', 'category-manager-maintenance-suite-for-woocommerce' ); ?></option>
					<option value="path"><?php esc_html_e( 'Category path', 'category-manager-maintenance-suite-for-woocommerce' ); ?></option>
					<option value="image"><?php esc_html_e( 'Image filename or alt text', 'category-manager-maintenance-suite-for-woocommerce' ); ?></option>
				</select>
				<input type="search" id="wdg-th-search" class="regular-text" placeholder="<?php esc_attr_e( 'Category name, partial path, image filename or alt text…', 'category-manager-maintenance-suite-for-woocommerce' ); ?>" />
				<button type="button" class="button button-primary" id="wdg-th-searchbtn"><?php esc_html_e( 'Search', 'category-manager-maintenance-suite-for-woocommerce' ); ?></button>
				<button type="button" class="button" id="wdg-th-missingbtn"><?php esc_html_e( 'Show Missing / Broken Thumbnails', 'category-manager-maintenance-suite-for-woocommerce' ); ?></button>
				<span id="wdg-th-searchinfo" class="wdg-cms-muted"></span>
			</div>
			<div id="wdg-th-searchres" class="wdg-cms-searchres" hidden></div>
		</div>

		<div class="wdg-cms-card">
			<h2><?php esc_html_e( 'All Active Category Thumbnails (Most Reused First)', 'category-manager-maintenance-suite-for-woocommerce' ); ?></h2>
			<div class="wdg-cms-toolbar">
				<label>
					<?php esc_html_e( 'Per page:', 'category-manager-maintenance-suite-for-woocommerce' ); ?>
					<select id="wdg-th-per">
						<option value="24">24</option>
						<option value="48">48</option>
						<option value="96">96</option>
					</select>
				</label>
				<span id="wdg-th-pager"></span>
			</div>
			<div id="wdg-th-grid" class="wdg-cms-thumb-grid"><?php esc_html_e( 'Loading…', 'category-manager-maintenance-suite-for-woocommerce' ); ?></div>
			<div id="wdg-th-detail" class="wdg-cms-thumb-detail" hidden></div>
		</div>
		<?php
	}

	/**
	 * Tab 3: Resumable Batch Maintenance Tools with Scope Root & Dry-Run Preview.
	 */
	private static function render_tab_maintenance() {
		$defs = WDG_CMS_Maintenance::get_definitions();
		?>
		<div class="wdg-cms-card">
			<h2><?php esc_html_e( 'Scope Selection', 'category-manager-maintenance-suite-for-woocommerce' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Choose all categories or one branch. Product checks include products assigned within that branch. Preview permalink repairs before applying them; healthy unique URLs are preserved.', 'category-manager-maintenance-suite-for-woocommerce' ); ?>
			</p>
			<div class="wdg-cms-scope-bar">
				<div class="wdg-cms-picker-wrap">
					<input type="search" id="wdg-mt-scope-input" class="regular-text" placeholder="<?php esc_attr_e( 'Optional: search parent category to limit scope…', 'category-manager-maintenance-suite-for-woocommerce' ); ?>" autocomplete="off" />
					<div id="wdg-mt-scope-drop" class="wdg-cms-jump-results" hidden></div>
				</div>
				<span id="wdg-mt-scope-badge" class="wdg-cms-scope-badge" data-root="0"><?php esc_html_e( 'Scope: All Categories (Global)', 'category-manager-maintenance-suite-for-woocommerce' ); ?></span>
				<button type="button" class="button" id="wdg-mt-scope-clear" hidden><?php esc_html_e( 'Reset to All Categories', 'category-manager-maintenance-suite-for-woocommerce' ); ?></button>
			</div>
		</div>

		<div id="wdg-mt-tasks">
			<?php foreach ( $defs as $key => $def ) : ?>
				<div class="wdg-cms-card wdg-mt-card" data-task="<?php echo esc_attr( $key ); ?>">
					<h2><?php echo esc_html( $def['title'] ); ?></h2>
					<p class="description"><?php echo esc_html( $def['desc'] ); ?></p>
					<div class="wdg-mt-last"><?php esc_html_e( 'Last completed:', 'category-manager-maintenance-suite-for-woocommerce' ); ?> <span class="lr">—</span></div>
					<div class="wdg-cms-progwrap"><div class="wdg-cms-progbar"></div></div>
					<div class="wdg-mt-stat">—</div>
					<div class="wdg-mt-preview" hidden></div>
					<div class="wdg-mt-actions">
						<button type="button" class="button mt-preview"><?php esc_html_e( 'Preview (Dry Run)', 'category-manager-maintenance-suite-for-woocommerce' ); ?></button>
						<button type="button" class="button button-primary mt-start" <?php disabled( in_array( $key, array( 'permalinks', 'product_permalinks' ), true ) ); ?>><?php echo esc_html( in_array( $key, array( 'permalinks', 'product_permalinks' ), true ) ? __( 'Apply previewed repairs', 'category-manager-maintenance-suite-for-woocommerce' ) : __( 'Start', 'category-manager-maintenance-suite-for-woocommerce' ) ); ?></button>
						<button type="button" class="button mt-resume" hidden><?php esc_html_e( 'Resume', 'category-manager-maintenance-suite-for-woocommerce' ); ?></button>
						<button type="button" class="button mt-pause" hidden><?php esc_html_e( 'Pause', 'category-manager-maintenance-suite-for-woocommerce' ); ?></button>
						<button type="button" class="button mt-reset" hidden><?php esc_html_e( 'Reset', 'category-manager-maintenance-suite-for-woocommerce' ); ?></button>
					</div>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Tab 4: Async Safe Delete Queue + Settings.
	 */
	private static function render_tab_queue() {
		$settings = wdg_cms_get_settings();
		$jobs     = WDG_CMS_Delete_Queue::jobs();
		$has_as   = function_exists( 'as_schedule_single_action' );
		?>
		<div class="wdg-cms-card">
			<h2><?php esc_html_e( 'Safe Delete Queue Settings', 'category-manager-maintenance-suite-for-woocommerce' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( 'wdg_cms_settings_action', 'wdg_cms_settings_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Async Delete Interception', 'category-manager-maintenance-suite-for-woocommerce' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="enable_delete_queue" value="1" <?php checked( $settings['enable_delete_queue'] ); ?> />
								<?php esc_html_e( 'Intercept single category deletions on Products → Categories and process them serially via Action Scheduler', 'category-manager-maintenance-suite-for-woocommerce' ); ?>
							</label><br />
							<label>
								<input type="checkbox" name="delete_queue_css_fallback" value="1" <?php checked( $settings['delete_queue_css_fallback'] ); ?> />
								<?php esc_html_e( 'Hide direct storefront links to pending categories via lightweight inline CSS until deletion finishes', 'category-manager-maintenance-suite-for-woocommerce' ); ?>
							</label>
						</td>
					</tr>
				</table>
				<p class="submit">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save Settings', 'category-manager-maintenance-suite-for-woocommerce' ); ?></button>
				</p>
			</form>
		</div>

		<div class="wdg-cms-card">
			<h2><?php esc_html_e( 'Background Deletion Queue', 'category-manager-maintenance-suite-for-woocommerce' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Products are never deleted. WordPress removes each queued category serially via Action Scheduler and promotes direct subcategories to their grandparent while immediately hiding pending categories from shoppers.', 'category-manager-maintenance-suite-for-woocommerce' ); ?>
			</p>

			<?php if ( ! $has_as ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'WooCommerce Action Scheduler was not detected. Please verify WooCommerce is active.', 'category-manager-maintenance-suite-for-woocommerce' ); ?></p></div>
			<?php endif; ?>

			<?php if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'WP-Cron is disabled: ensure your server cron triggers WordPress / Action Scheduler regularly.', 'category-manager-maintenance-suite-for-woocommerce' ); ?></p></div>
			<?php endif; ?>

			<div class="wdg-cms-queue-actions">
				<?php self::render_queue_button( 0, 'wake', __( 'Trigger Background Run', 'category-manager-maintenance-suite-for-woocommerce' ), 'button-primary' ); ?>
				<?php self::render_queue_button( 0, 'clear_done', __( 'Clear Completed History', 'category-manager-maintenance-suite-for-woocommerce' ), '' ); ?>
			</div>

			<?php if ( empty( $jobs ) ) : ?>
				<p class="description"><?php esc_html_e( 'The deletion queue is currently empty.', 'category-manager-maintenance-suite-for-woocommerce' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Category', 'category-manager-maintenance-suite-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Status', 'category-manager-maintenance-suite-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Attempts', 'category-manager-maintenance-suite-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Last Updated (UTC)', 'category-manager-maintenance-suite-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Details / Action', 'category-manager-maintenance-suite-for-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( array_slice( $jobs, 0, 200 ) as $j ) : ?>
							<tr>
								<td><strong><?php echo esc_html( $j['name'] ); ?></strong> <span class="wdg-cms-muted">#<?php echo (int) $j['id']; ?></span></td>
								<td><span class="wdg-cms-status-pill is-<?php echo esc_attr( sanitize_html_class( (string) $j['status'] ) ); ?>"><?php echo esc_html( WDG_CMS_Delete_Queue::status_label( (string) $j['status'] ) ); ?></span></td>
								<td><?php echo (int) $j['attempts']; ?></td>
								<td><?php echo esc_html( gmdate( 'Y-m-d H:i:s', (int) $j['updated'] ) ); ?></td>
								<td>
									<?php if ( ! empty( $j['error'] ) ) : ?>
										<div class="wdg-cms-error-text"><?php echo esc_html( (string) $j['error'] ); ?></div>
									<?php elseif ( ! empty( $j['review_note'] ) ) : ?>
										<div class="wdg-cms-muted"><?php echo esc_html( (string) $j['review_note'] ); ?></div>
									<?php endif; ?>
									<?php
									if ( 'failed' === $j['status'] || ( 'pending' === $j['status'] && 0 === (int) $j['attempts'] ) ) {
										self::render_queue_button( (int) $j['id'], 'cancel', __( 'Cancel & Restore Visibility', 'category-manager-maintenance-suite-for-woocommerce' ), '' );
									}
									if ( 'failed' === $j['status'] ) {
										self::render_queue_button( (int) $j['id'], 'retry', __( 'Retry After Review', 'category-manager-maintenance-suite-for-woocommerce' ), '' );
									}
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render a single CSRF-protected POST control button for the Delete Queue tab.
	 *
	 * @param int    $id    Term ID (0 for global actions).
	 * @param string $op    Operation key.
	 * @param string $label Button text.
	 * @param string $extra Extra CSS class.
	 */
	private static function render_queue_button( $id, $op, $label, $extra ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wdg-cms-inline-form">';
		echo '<input type="hidden" name="action" value="wdg_cms_dq_control" />';
		echo '<input type="hidden" name="id" value="' . esc_attr( (string) (int) $id ) . '" />';
		echo '<input type="hidden" name="operation" value="' . esc_attr( $op ) . '" />';
		wp_nonce_field( 'wdg_cms_dq_control' );
		echo '<button type="submit" class="button ' . esc_attr( $extra ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}
}
