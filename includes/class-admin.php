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
			__( 'Category Manager Suite', 'wdg-category-manager-suite' ),
			__( 'Category Suite', 'wdg-category-manager-suite' ),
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
		add_settings_error( 'wdg_cms', 'saved', __( 'Settings saved.', 'wdg-category-manager-suite' ), 'updated' );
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
					'loading'            => __( 'Loading…', 'wdg-category-manager-suite' ),
					'errorGeneric'       => __( 'Request failed. Please reload and try again.', 'wdg-category-manager-suite' ),
					'cancel'             => __( 'Cancel', 'wdg-category-manager-suite' ),
					'close'              => __( 'Close', 'wdg-category-manager-suite' ),
					'apply'              => __( 'Apply', 'wdg-category-manager-suite' ),
					'confirm'            => __( 'Confirm', 'wdg-category-manager-suite' ),
					'statusPublish'      => __( 'Published', 'wdg-category-manager-suite' ),
					'statusDraft'        => __( 'Draft', 'wdg-category-manager-suite' ),
					'statusPending'      => __( 'Pending', 'wdg-category-manager-suite' ),
					'statusPrivate'      => __( 'Private', 'wdg-category-manager-suite' ),
					'searchPlaceholder'  => __( 'Search category by name, path, or #ID…', 'wdg-category-manager-suite' ),
					'noMatches'          => __( 'No matching categories found.', 'wdg-category-manager-suite' ),
					'selectedLabel'      => __( 'Selected:', 'wdg-category-manager-suite' ),
					'allCategoriesScope' => __( 'All Categories (Global)', 'wdg-category-manager-suite' ),
					// Explorer labels.
					'openShop'           => __( 'Open in storefront (new tab)', 'wdg-category-manager-suite' ),
					'directPub'          => __( 'Direct (published)', 'wdg-category-manager-suite' ),
					'directDraft'        => __( 'Direct (draft)', 'wdg-category-manager-suite' ),
					'recPub'             => __( 'Recursive (published)', 'wdg-category-manager-suite' ),
					'recDraft'           => __( 'Recursive (draft)', 'wdg-category-manager-suite' ),
					'subcatsRec'         => __( 'Subcategories (rec.)', 'wdg-category-manager-suite' ),
					'subcategories'      => __( 'Subcategories', 'wdg-category-manager-suite' ),
					'selectSubcatsHint'  => __( 'Select rows to delete, merge, or move multiple subcategories', 'wdg-category-manager-suite' ),
					'selectedSubcats'    => __( 'Action on selected subcategories:', 'wdg-category-manager-suite' ),
					'noSubcats'          => __( 'No subcategories', 'wdg-category-manager-suite' ),
					'colSubcat'          => __( 'Subcategory', 'wdg-category-manager-suite' ),
					'colPath'            => __( 'Path', 'wdg-category-manager-suite' ),
					'colPub'             => __( 'Pub.', 'wdg-category-manager-suite' ),
					'colDraft'           => __( 'Draft', 'wdg-category-manager-suite' ),
					'colId'              => __( 'ID', 'wdg-category-manager-suite' ),
					'openBtn'            => __( 'Open', 'wdg-category-manager-suite' ),
					'deleteBtn'          => __( 'Delete…', 'wdg-category-manager-suite' ),
					'mergeBtn'           => __( 'Merge…', 'wdg-category-manager-suite' ),
					'moveBtn'            => __( 'Move…', 'wdg-category-manager-suite' ),
					'clearSelection'     => __( 'Clear selection', 'wdg-category-manager-suite' ),
					'thisCatHeader'      => __( 'Actions for this category:', 'wdg-category-manager-suite' ),
					'selectionLockNote'  => __( 'Subcategory selection is active — click "Clear selection" first to act on this parent category.', 'wdg-category-manager-suite' ),
					'showProducts'       => __( 'Show Products', 'wdg-category-manager-suite' ),
					'renameBtn'          => __( 'Rename / Edit Slug…', 'wdg-category-manager-suite' ),
					'deleteThisBtn'      => __( 'Delete Category…', 'wdg-category-manager-suite' ),
					'mergeThisBtn'       => __( 'Merge Category…', 'wdg-category-manager-suite' ),
					'moveThisBtn'        => __( 'Move Category…', 'wdg-category-manager-suite' ),
					'createChildBtn'     => __( 'New Subcategory…', 'wdg-category-manager-suite' ),
					'productsHeading'    => __( 'Products in this Category', 'wdg-category-manager-suite' ),
					'selectedProducts'   => __( 'Action on selected products:', 'wdg-category-manager-suite' ),
					'moveProducts'       => __( 'Move to Category…', 'wdg-category-manager-suite' ),
					'addProducts'        => __( 'Also Assign to Category…', 'wdg-category-manager-suite' ),
					'unlinkProducts'     => __( 'Unlink from Category…', 'wdg-category-manager-suite' ),
					'perPage'            => __( 'Per page:', 'wdg-category-manager-suite' ),
					/* translators: 1: Current page number, 2: Total pages, 3: Total matching products. */
					'pageOf'             => __( 'Page %1$d / %2$d (%3$d)', 'wdg-category-manager-suite' ),
					'colTitle'           => __( 'Title', 'wdg-category-manager-suite' ),
					'colSku'             => __( 'SKU', 'wdg-category-manager-suite' ),
					'colStatus'          => __( 'Status', 'wdg-category-manager-suite' ),
					'noProducts'         => __( 'No directly assigned products', 'wdg-category-manager-suite' ),
					'createTitle'        => __( 'Create New Subcategory', 'wdg-category-manager-suite' ),
					'nameLabel'          => __( 'Category Name', 'wdg-category-manager-suite' ),
					'slugLabel'          => __( 'Slug (optional)', 'wdg-category-manager-suite' ),
					'renameTitle'        => __( 'Rename Category / Edit Slug', 'wdg-category-manager-suite' ),
					'saveChanges'        => __( 'Save Changes', 'wdg-category-manager-suite' ),
					'deleteConfirmTitle' => __( 'Confirm Category Deletion', 'wdg-category-manager-suite' ),
					/* translators: 1: Number of categories to delete, 2: Number of products that would lose all categories. */
					'deleteSummary'      => __( '%1$d category(s) will be deleted · %2$d product(s) would lose all categories.', 'wdg-category-manager-suite' ),
					'deleteReassignHint' => __( 'Optional: assign orphaned products to a target category (leave empty for none):', 'wdg-category-manager-suite' ),
					'deleteForever'      => __( 'Delete Permanently', 'wdg-category-manager-suite' ),
					'deletingProgress'   => __( 'Deleting…', 'wdg-category-manager-suite' ),
					/* translators: 1: Deleted category count, 2: Remaining category count. */
					'deletedStats'       => __( 'Deleted: %1$d · Remaining: %2$d', 'wdg-category-manager-suite' ),
					/* translators: %d: Number of descendant categories included in deletion. */
					'deleteSubcatsNote'  => __( 'includes %d subcategory(s) — will also be deleted', 'wdg-category-manager-suite' ),
					/* translators: %d: Number of categories that could not be deleted. */
					'deleteStopped'      => __( 'Stopped: %d category(s) could not be deleted.', 'wdg-category-manager-suite' ),
					'mergeChooseTitle'   => __( 'Merge Categories', 'wdg-category-manager-suite' ),
					'mergeChooseDesc'    => __( 'Choose the surviving target category (all others will be merged into it and deleted):', 'wdg-category-manager-suite' ),
					'searchOtherCat'     => __( '— Search another category —', 'wdg-category-manager-suite' ),
					'continueBtn'        => __( 'Continue', 'wdg-category-manager-suite' ),
					'mergeConfirmTitle'  => __( 'Confirm Merge', 'wdg-category-manager-suite' ),
					'mergeTargetLabel'   => __( 'Target:', 'wdg-category-manager-suite' ),
					/* translators: %d: Number of product-category assignments to move. */
					'mergeWarn'          => __( '%d product assignment(s) will be moved into the target. Source categories will then be deleted and their subcategories reparented.', 'wdg-category-manager-suite' ),
					'mergingProgress'    => __( 'Merging categories…', 'wdg-category-manager-suite' ),
					'moveTitle'          => __( 'Move Category', 'wdg-category-manager-suite' ),
					/* translators: %d: Number of selected categories to move. */
					'moveManyTitle'      => __( 'Move %d Category(s)', 'wdg-category-manager-suite' ),
					'moveTopLevel'       => __( 'Move to top level (no parent)', 'wdg-category-manager-suite' ),
					'unlinkTitle'        => __( 'Unlink Products from Category?', 'wdg-category-manager-suite' ),
					/* translators: %d: Number of products to unlink from this category. */
					'unlinkDesc'         => __( '%d product(s) will be unlinked from this category. Products themselves remain published.', 'wdg-category-manager-suite' ),
					/* translators: %1$d: Number of products unlinked from the category. */
					'unlinkedResult'     => __( 'Unlinked %1$d product(s).', 'wdg-category-manager-suite' ),
					/* translators: %d: Number of products left without a category. */
					'orphanedSuffix'     => __( '(%d now have no category)', 'wdg-category-manager-suite' ),
					/* translators: %d: Number of products whose assignments were updated. */
					'movedProductsOk'    => __( 'Updated %d product(s).', 'wdg-category-manager-suite' ),
					'selectTargetErr'    => __( 'Please select a target category.', 'wdg-category-manager-suite' ),
					'recounting'         => __( 'Recounting categories & refreshing cache…', 'wdg-category-manager-suite' ),
					// Thumbnails labels.
					'noThumbsFound'      => __( 'No category thumbnails found.', 'wdg-category-manager-suite' ),
					'brokenImg'          => __( 'Broken image', 'wdg-category-manager-suite' ),
					/* translators: %d: Media attachment ID. */
					'imageIdLabel'       => __( 'Image ID #%d', 'wdg-category-manager-suite' ),
					/* translators: %d: Number of categories using the image. */
					'usedByCount'        => __( '%d category(s) use this image.', 'wdg-category-manager-suite' ),
					'replaceSelected'    => __( 'Replace Image on Selected…', 'wdg-category-manager-suite' ),
					'removeSelected'     => __( 'Remove Image from Selected…', 'wdg-category-manager-suite' ),
					'selectAll'          => __( 'Select all', 'wdg-category-manager-suite' ),
					/* translators: %d: Number of search matches. */
					'matchesFound'       => __( '%d matches', 'wdg-category-manager-suite' ),
					'searchLimit'        => __( 'Showing the first 500 matches. Refine your search to see fewer results.', 'wdg-category-manager-suite' ),
					'applyImageSelected' => __( 'Assign Image to Selected…', 'wdg-category-manager-suite' ),
					/* translators: %d: Number of selected items. */
					'selectedCount'      => __( '%d selected', 'wdg-category-manager-suite' ),
					'chooseImage'        => __( 'Select Category Image', 'wdg-category-manager-suite' ),
					'confirmThumbSwap'   => __( 'Confirm Bulk Thumbnail Update', 'wdg-category-manager-suite' ),
					'confirmThumbRemove' => __( 'Confirm Bulk Thumbnail Removal', 'wdg-category-manager-suite' ),
					/* translators: %d: Number of categories receiving the replacement image. */
					'thumbSwapWarn'      => __( 'This image will be assigned to %d category(s).', 'wdg-category-manager-suite' ),
					/* translators: %d: Number of categories whose thumbnail will be removed. */
					'thumbRemoveWarn'    => __( 'The thumbnail will be removed from %d category(s).', 'wdg-category-manager-suite' ),
					/* translators: %d: Number of categories whose thumbnail was updated. */
					'thumbsUpdated'      => __( 'Updated %d category(s).', 'wdg-category-manager-suite' ),
					// Maintenance labels.
					'permalinkApplyLabel' => __( 'Apply previewed repairs', 'wdg-category-manager-suite' ),
					'permalinkPreviewFirst' => __( 'Create a preview for the current scope first.', 'wdg-category-manager-suite' ),
					'permalinkConfirm' => __( 'Apply only the repairs shown in this preview? Existing URLs may change, including descendant category URLs. This tool does not create category redirects.', 'wdg-category-manager-suite' ),
					/* translators: %s: Formatted number of additional repair candidates. */
					'permalinkRemaining' => __( '%s additional candidates require a fresh preview after this batch.', 'wdg-category-manager-suite' ),
					/* translators: %s: Formatted number of products excluded by publication status. */
					'permalinkSkipped' => __( '%s draft, pending, auto-draft, or trashed products were left unchanged.', 'wdg-category-manager-suite' ),
					'permalinkOldUrl' => __( 'Current URL:', 'wdg-category-manager-suite' ),
					'permalinkNewUrl' => __( 'Proposed URL:', 'wdg-category-manager-suite' ),
					/* translators: %s: Formatted number of descendant categories affected by the URL change. */
					'permalinkDescendants' => __( 'This also affects the URLs of %s descendant categories.', 'wdg-category-manager-suite' ),
					/* translators: %s: Formatted number of issues requiring manual review. */
					'permalinkDiagnostics' => __( '%s issues require review; they will not be automatically repaired.', 'wdg-category-manager-suite' ),
					/* translators: 1: Number of proposed repairs, 2: Total records in the selected scope. */
					'permalinkPreviewResult' => __( 'Preview: %1$d of %2$d records in scope would be repaired.', 'wdg-category-manager-suite' ),
					/* translators: 1: Number of affected categories, 2: Total categories in scope. */
					'previewResult'      => __( 'Dry Run: %1$d of %2$d categories in scope would be affected.', 'wdg-category-manager-suite' ),
					'previewNone'        => __( 'Dry Run: 0 categories in scope would be changed.', 'wdg-category-manager-suite' ),
					/* translators: %s: Display name of the maintenance task. */
					'maintStartConfirm'  => __( 'Start task "%s" now?', 'wdg-category-manager-suite' ),
					'maintResetConfirm'  => __( 'Reset saved progress for this task? Already completed changes remain intact.', 'wdg-category-manager-suite' ),
					'maintDone'          => __( 'Completed.', 'wdg-category-manager-suite' ),
					'maintPaused'        => __( '(paused)', 'wdg-category-manager-suite' ),
					/* translators: 1: Processed item count, 2: Total item count, 3: Changed item count. */
					'maintStatLine'      => __( 'Processed: %1$d/%2$d · Changed: %3$d', 'wdg-category-manager-suite' ),
					'maintResetOk'       => __( 'Progress reset.', 'wdg-category-manager-suite' ),
					/* translators: %d: HTTP response status code. */
					'maintServerErr'     => __( 'Server error (%d). Progress is saved — click Resume to continue.', 'wdg-category-manager-suite' ),
				),
			)
		);
	}

	/**
	 * Render the unified Category Suite workspace.
	 */
	public static function render_page() {
		if ( ! wdg_cms_user_can_manage() ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'wdg-category-manager-suite' ), 403 );
		}
		WDG_CMS_Maintenance::cleanup_retired_options();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selector.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'explorer';
		$tabs = array(
			'explorer'    => __( 'Tree Explorer', 'wdg-category-manager-suite' ),
			'thumbnails'  => __( 'Thumbnails & Bulk Swap', 'wdg-category-manager-suite' ),
			'maintenance' => __( 'Batch Maintenance', 'wdg-category-manager-suite' ),
			'queue'       => __( 'Safe Delete Queue', 'wdg-category-manager-suite' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'explorer';
		}

		$base_url = admin_url( 'tools.php?page=wdg-category-suite' );
		?>
		<div class="wrap wdg-cms-wrap">
			<h1><?php esc_html_e( 'Category Manager & Maintenance Suite', 'wdg-category-manager-suite' ); ?></h1>
			<?php settings_errors( 'wdg_cms' ); ?>
			<div id="wdg-cms-toast" class="wdg-cms-toast" role="status" aria-live="polite" hidden></div>

			<nav class="nav-tab-wrapper wp-clearfix" aria-label="<?php esc_attr_e( 'Category Suite Modules', 'wdg-category-manager-suite' ); ?>">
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
					esc_html__( 'Developed by %s · Professional WooCommerce catalog management.', 'wdg-category-manager-suite' ),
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
				<?php esc_html_e( 'Counts show published / draft products recursively. Blue labels indicate leaf categories. Hover over any product title to preview its thumbnail.', 'wdg-category-manager-suite' ); ?>
			</p>
			<div class="wdg-cms-toolbar-actions">
				<button type="button" class="button" id="wdg-exp-recount"><?php esc_html_e( 'Recount & Refresh Cache', 'wdg-category-manager-suite' ); ?></button>
			</div>
		</div>

		<div class="wdg-cms-explorer-grid">
			<div class="wdg-cms-left">
				<div class="wdg-cms-jump-wrap">
					<input type="search" id="wdg-exp-jump" class="regular-text" placeholder="<?php esc_attr_e( 'Jump to any category (name, path, or #ID)…', 'wdg-category-manager-suite' ); ?>" autocomplete="off" />
					<div id="wdg-exp-jump-results" class="wdg-cms-jump-results" hidden></div>
				</div>
				<div id="wdg-exp-tree" class="wdg-cms-tree"><?php esc_html_e( 'Loading…', 'wdg-category-manager-suite' ); ?></div>
			</div>
			<div class="wdg-cms-right" id="wdg-exp-detail">
				<p class="description"><?php esc_html_e( 'Select a category on the left or use the jump search above.', 'wdg-category-manager-suite' ); ?></p>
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
			<h2><?php esc_html_e( 'Find Category Images', 'wdg-category-manager-suite' ); ?></h2>
			<div class="wdg-cms-searchbar">
				<label class="screen-reader-text" for="wdg-th-mode"><?php esc_html_e( 'Search in', 'wdg-category-manager-suite' ); ?></label>
				<select id="wdg-th-mode">
					<option value="all"><?php esc_html_e( 'All fields', 'wdg-category-manager-suite' ); ?></option>
					<option value="name"><?php esc_html_e( 'Category name', 'wdg-category-manager-suite' ); ?></option>
					<option value="path"><?php esc_html_e( 'Category path', 'wdg-category-manager-suite' ); ?></option>
					<option value="image"><?php esc_html_e( 'Image filename or alt text', 'wdg-category-manager-suite' ); ?></option>
				</select>
				<input type="search" id="wdg-th-search" class="regular-text" placeholder="<?php esc_attr_e( 'Category name, partial path, image filename or alt text…', 'wdg-category-manager-suite' ); ?>" />
				<button type="button" class="button button-primary" id="wdg-th-searchbtn"><?php esc_html_e( 'Search', 'wdg-category-manager-suite' ); ?></button>
				<button type="button" class="button" id="wdg-th-missingbtn"><?php esc_html_e( 'Show Missing / Broken Thumbnails', 'wdg-category-manager-suite' ); ?></button>
				<span id="wdg-th-searchinfo" class="wdg-cms-muted"></span>
			</div>
			<div id="wdg-th-searchres" class="wdg-cms-searchres" hidden></div>
		</div>

		<div class="wdg-cms-card">
			<h2><?php esc_html_e( 'All Active Category Thumbnails (Most Reused First)', 'wdg-category-manager-suite' ); ?></h2>
			<div class="wdg-cms-toolbar">
				<label>
					<?php esc_html_e( 'Per page:', 'wdg-category-manager-suite' ); ?>
					<select id="wdg-th-per">
						<option value="24">24</option>
						<option value="48">48</option>
						<option value="96">96</option>
					</select>
				</label>
				<span id="wdg-th-pager"></span>
			</div>
			<div id="wdg-th-grid" class="wdg-cms-thumb-grid"><?php esc_html_e( 'Loading…', 'wdg-category-manager-suite' ); ?></div>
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
			<h2><?php esc_html_e( 'Scope Selection', 'wdg-category-manager-suite' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Choose all categories or one branch. Product checks include products assigned within that branch. Preview permalink repairs before applying them; healthy unique URLs are preserved.', 'wdg-category-manager-suite' ); ?>
			</p>
			<div class="wdg-cms-scope-bar">
				<div class="wdg-cms-picker-wrap">
					<input type="search" id="wdg-mt-scope-input" class="regular-text" placeholder="<?php esc_attr_e( 'Optional: search parent category to limit scope…', 'wdg-category-manager-suite' ); ?>" autocomplete="off" />
					<div id="wdg-mt-scope-drop" class="wdg-cms-jump-results" hidden></div>
				</div>
				<span id="wdg-mt-scope-badge" class="wdg-cms-scope-badge" data-root="0"><?php esc_html_e( 'Scope: All Categories (Global)', 'wdg-category-manager-suite' ); ?></span>
				<button type="button" class="button" id="wdg-mt-scope-clear" hidden><?php esc_html_e( 'Reset to All Categories', 'wdg-category-manager-suite' ); ?></button>
			</div>
		</div>

		<div id="wdg-mt-tasks">
			<?php foreach ( $defs as $key => $def ) : ?>
				<div class="wdg-cms-card wdg-mt-card" data-task="<?php echo esc_attr( $key ); ?>">
					<h2><?php echo esc_html( $def['title'] ); ?></h2>
					<p class="description"><?php echo esc_html( $def['desc'] ); ?></p>
					<div class="wdg-mt-last"><?php esc_html_e( 'Last completed:', 'wdg-category-manager-suite' ); ?> <span class="lr">—</span></div>
					<div class="wdg-cms-progwrap"><div class="wdg-cms-progbar"></div></div>
					<div class="wdg-mt-stat">—</div>
					<div class="wdg-mt-preview" hidden></div>
					<div class="wdg-mt-actions">
						<button type="button" class="button mt-preview"><?php esc_html_e( 'Preview (Dry Run)', 'wdg-category-manager-suite' ); ?></button>
						<button type="button" class="button button-primary mt-start" <?php disabled( in_array( $key, array( 'permalinks', 'product_permalinks' ), true ) ); ?>><?php echo esc_html( in_array( $key, array( 'permalinks', 'product_permalinks' ), true ) ? __( 'Apply previewed repairs', 'wdg-category-manager-suite' ) : __( 'Start', 'wdg-category-manager-suite' ) ); ?></button>
						<button type="button" class="button mt-resume" hidden><?php esc_html_e( 'Resume', 'wdg-category-manager-suite' ); ?></button>
						<button type="button" class="button mt-pause" hidden><?php esc_html_e( 'Pause', 'wdg-category-manager-suite' ); ?></button>
						<button type="button" class="button mt-reset" hidden><?php esc_html_e( 'Reset', 'wdg-category-manager-suite' ); ?></button>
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
			<h2><?php esc_html_e( 'Safe Delete Queue Settings', 'wdg-category-manager-suite' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( 'wdg_cms_settings_action', 'wdg_cms_settings_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Async Delete Interception', 'wdg-category-manager-suite' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="enable_delete_queue" value="1" <?php checked( $settings['enable_delete_queue'] ); ?> />
								<?php esc_html_e( 'Intercept single category deletions on Products → Categories and process them serially via Action Scheduler', 'wdg-category-manager-suite' ); ?>
							</label><br />
							<label>
								<input type="checkbox" name="delete_queue_css_fallback" value="1" <?php checked( $settings['delete_queue_css_fallback'] ); ?> />
								<?php esc_html_e( 'Hide direct storefront links to pending categories via lightweight inline CSS until deletion finishes', 'wdg-category-manager-suite' ); ?>
							</label>
						</td>
					</tr>
				</table>
				<p class="submit">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save Settings', 'wdg-category-manager-suite' ); ?></button>
				</p>
			</form>
		</div>

		<div class="wdg-cms-card">
			<h2><?php esc_html_e( 'Background Deletion Queue', 'wdg-category-manager-suite' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Products are never deleted. WordPress removes each queued category serially via Action Scheduler and promotes direct subcategories to their grandparent while immediately hiding pending categories from shoppers.', 'wdg-category-manager-suite' ); ?>
			</p>

			<?php if ( ! $has_as ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'WooCommerce Action Scheduler was not detected. Please verify WooCommerce is active.', 'wdg-category-manager-suite' ); ?></p></div>
			<?php endif; ?>

			<?php if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'WP-Cron is disabled: ensure your server cron triggers WordPress / Action Scheduler regularly.', 'wdg-category-manager-suite' ); ?></p></div>
			<?php endif; ?>

			<div class="wdg-cms-queue-actions">
				<?php self::render_queue_button( 0, 'wake', __( 'Trigger Background Run', 'wdg-category-manager-suite' ), 'button-primary' ); ?>
				<?php self::render_queue_button( 0, 'clear_done', __( 'Clear Completed History', 'wdg-category-manager-suite' ), '' ); ?>
			</div>

			<?php if ( empty( $jobs ) ) : ?>
				<p class="description"><?php esc_html_e( 'The deletion queue is currently empty.', 'wdg-category-manager-suite' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Category', 'wdg-category-manager-suite' ); ?></th>
							<th><?php esc_html_e( 'Status', 'wdg-category-manager-suite' ); ?></th>
							<th><?php esc_html_e( 'Attempts', 'wdg-category-manager-suite' ); ?></th>
							<th><?php esc_html_e( 'Last Updated (UTC)', 'wdg-category-manager-suite' ); ?></th>
							<th><?php esc_html_e( 'Details / Action', 'wdg-category-manager-suite' ); ?></th>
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
										self::render_queue_button( (int) $j['id'], 'cancel', __( 'Cancel & Restore Visibility', 'wdg-category-manager-suite' ), '' );
									}
									if ( 'failed' === $j['status'] ) {
										self::render_queue_button( (int) $j['id'], 'retry', __( 'Retry After Review', 'wdg-category-manager-suite' ), '' );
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
