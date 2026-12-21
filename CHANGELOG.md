# Category Manager & Maintenance Suite — Changelog

## 1.2.2 — WordPress.org naming and compatibility

- Align the folder, main file, translation domain and language filenames with `category-manager-maintenance-suite-for-woocommerce`.
- Rename the GitHub repository to the same slug while retaining its history.
- Verify WordPress 7.2 compatibility; preserve internal settings, table names and hooks.


## 1.2.1 — WordPress.org submission preparation

Prepare WordPress.org submission metadata, correct the contributor account, include the GPL license, and tidy release documentation. Preserve the 1.2.0 feature fixes.

## 1.2.0

### Performance & Scalability
- Added ref-counted batch-suspended invalidation (`suspend_invalidation()` / `resume_invalidation()`) to `WDG_CMS_Tree_Service` and applied it across Explorer, Maintenance, Permalink Repair, and Delete Queue loops so caches flush once per batch instead of per item.
- Changed `WDG_CMS_Tree_Service::get_data()` to default `$include_descriptions = false` so tree browsing, thumbnail audits, and previews avoid loading category descriptions into memory unnecessarily.
- Stopped invalidating the thumbnail map cache on unrelated product saves; thumbnail cache now clears only on thumbnail metadata updates and `delete_product_cat`.
- Fixed tree search sorting so matches are ranked and sorted before slicing rather than truncated in database ID order.
- Eliminated $O(N^2)$ scans in `WDG_CMS_Permalink_Repair` by building `$slug_index` and `$children_map` once per request, and dropped unused `tt.description` from bulk snapshots.
- Replaced the N+1 missing-thumbnail audit loop with a single SQL query (`LEFT JOIN` against `wp_posts` and `_wp_attached_file`), primed attachment caches for paginated thumbnail grids and search results, and computed category paths lazily.
- Added an autoloaded active-queue option flag (`wdg_cms_queue_has_active`) so storefront requests execute zero SQL queries when the delete queue is empty.
- Deferred `schedule()` and `purge_cache()` in bulk delete-queue enqueueing to run once after the loop, and scheduled the 120s worker watchdog only when pending or running jobs remain.
- Moved retired `nonleaf` option cleanup out of every-request `init()` into a one-time lazy cleanup on the suite workspace.

### Data Integrity & Reliability
- Caught `Throwable` around `WDG_CMS_Tree_Service::get_data()` across Explorer, Thumbnails, and Maintenance so transient DB read failures return localized JSON errors instead of HTTP 500.
- Prioritized live `publish` products over `future` and `private` products when choosing which duplicate product keeps its slug.
- Rejected double-encoded slugs (`%25xx`) in permalink validation and cleanly truncated long Unicode slugs on character boundaries instead of falling back to generic `product-{id}` / `category-{id}` slugs.
- Fixed Explorer `ajax_prod_unlink()` and `ajax_prod_move()` to pass `term_taxonomy_id` to `wp_update_term_count_now()`, verify `true === wp_remove_object_terms()`, and verify `product` post types.
- Added `catalogue` locking and uncached deletion verification to Explorer `ajax_merge()`.
- Ordered Explorer multi-delete and Maintenance empty-category cleanup leaves-first (deepest descendants first), validated batch-local `term_version()` entries with single-per-batch checkpointing, excluded WooCommerce's protected default category from false stale-state failures, optimized orphan-product lookup via an indexed semi-join, and added a time budget for orphan transfers.
- Refreshed the full promoted child identity (including slug) in single-child chain collapse (`do_collapse()`), and aligned dry-run previews for empty and collapse tasks with execution checks.
- Fixed the Delete Queue "Retry After Review" deadlock by re-snapshotting the current verified category state when an administrator explicitly retries a failed job.
- Validated `wp_attachment_is_image()` on thumbnail bulk swaps and handled whitespace cleanly in assigned-image searches.

### Admin UI, i18n & Standards
- Added guaranteed Close buttons on Explorer Delete and Merge progress modals on error or stop.
- Fixed Explorer `refreshBranch()` badge preservation and expanded toggle icon, merge branch refresh target, recount button re-enabling via `.always()`, thumbnail search result refresh after swaps, thumbnail card request-ticket ordering, permalink Apply button re-enabling on transient errors, and maintenance error text persistence.
- Improved selected-row badge contrast in `assets/admin.css`.
- Moved `load_plugin_textdomain()` to `init`, localized Delete Queue status pills, Explorer product status badges, uninstall lock messages, and tree-service runtime errors across English and formal German (`de_DE` / `de_DE_formal`).
- Added full WordPress.org Plugin Check (`phpcs`) compliance for all direct `$wpdb` calls and input unslashing/sanitization.

## 1.1.0

- Moved the workspace to **Tools → Category Suite** and improved selected-row contrast in the Explorer tree.
- Added compact tree caching, targeted invalidation, and batched product-list reads.
- Expanded thumbnail search to category name, partial category path, attachment filename/title, and alt text with a result-limit notice.
- Replaced non-leaf product unlinking with separate category and product permalink repair tools featuring exact before/after slug and URL previews and explicit confirmation.
- Added checks for duplicate/malformed slugs, changed records/settings, occupied replacement slugs, malformed hierarchy, encoded dot segments, and reserved endpoints while preserving valid unique Unicode slugs.
- Added complete formal German translations for all new workflows.

## 1.0.3

- Checked uncached database state before marking queued category deletion complete.
- Bounded batch processing with deadline checks and resumable progress.

## 1.0.2

- Rechecked accepted scopes and category identities before destructive maintenance steps.
- Reported failed and partially completed operations explicitly.
- Used `term_taxonomy_id` when recounting categories.

## 1.0.1

- Bound deletion and thumbnail operations to expiring, user-bound preview tokens and rejected stale state.
- Protected product transfers, merge boundaries, and rescue targets against invalid targets and failed reads/writes.
- Added job-generation checks and database locking to serialize concurrent operations.
- Cancelled pending queue work on disable or deactivation.

## 1.0.0

- Initial public release by Marc Geppert (Webdesign Geppert).
- Unified 4-tab workspace: Tree Explorer, Thumbnail Audit & Bulk Swap, Resumable Batch Maintenance with Dry-Run Preview & Scope Picker, and Async Safe Delete Queue.
- Complete English and formal German (`de_DE` / `de_DE_formal`) translations.
