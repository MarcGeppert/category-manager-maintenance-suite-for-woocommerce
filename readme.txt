=== Category Manager & Maintenance Suite for WooCommerce ===
Contributors: geppert
Tags: woocommerce, categories, category manager, bulk edit, maintenance
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Manage WooCommerce category trees, images, product assignments, permalink repairs, and reviewed deletion queues from one workspace.

== Description ==

Managing hundreds or thousands of WooCommerce product categories inside WordPress's default paginated table is slow and error-prone.

**Category Manager & Maintenance Suite for WooCommerce** unifies four specialized catalog tools inside one clean tabbed workspace (**Tools → Category Suite**):

1. **Fast Category Tree Explorer:**
   * Two-pane collapsible category tree with instant server-side jump search (`Name`, `Path`, or `#ID`) and transient-cached direct & recursive Published/Draft counts.
   * Paginated product browser with hover thumbnails and bulk **Move / Add / Unlink** actions.
   * Inline **Rename / Edit Slug**, **Create Subcategory**, **Move Single or Multiple Categories** (cycle-safe), **Chunked Multi-Delete** (leaves-first with optional orphan reassignment), **Chunked Merge**, and scoped **Recount & Refresh Cache**.
2. **Thumbnail Audit & Bulk Swap:**
   * Paginated visual grid of every thumbnail used across `product_cat`, sorted by usage count so duplicate placeholder images stand out immediately.
   * Search categories by name, partial path, image filename or alt text OR filter **Missing / Broken Thumbnails** in one click, then bulk-assign or bulk-remove images via the WordPress Media Library with confirmation preview.
3. **Resumable Batch Maintenance Tools (with Dry-Run Preview & Scope Selector):**
   * Run across **All Categories** or restrict to a single parent branch — preview exact affected categories first with **Preview (Dry Run)** before changing anything.
   * 6 pause/resume-safe batch tools: **Refresh Term Hooks** (after SQL/CSV imports), **Collapse Single-Child Chains**, **Multi-Pass Delete Empty Categories** (protects your default WooCommerce category), **Normalize UTF-8 Slugs** (umlauts & accents), **Check & Repair Category Permalinks**, and **Check & Repair Product Permalinks**.
4. **Async Safe Delete Queue (WooCommerce Action Scheduler):**
   * Optionally intercepts single category deletions (plus adds a **Queue for Safe Delete** bulk action), hides queued categories immediately from shoppers, purges supported page caches (WP Rocket, LiteSpeed, W3TC, WP Super Cache, SG Optimizer, WP Fastest Cache), and processes native `wp_delete_term()` serially via Action Scheduler to prevent timeouts on large catalogs.

Built with full WooCommerce HPOS compatibility and complete English + formal German (`Sie`) translations.

Developed by Marc Geppert at [Webdesign Geppert](https://webdesign-geppert.de/).

== Installation ==

1. Upload `category-manager-maintenance-suite-for-woocommerce` to `/wp-content/plugins/` or install via **Plugins → Add New**.
2. Activate the plugin (requires WooCommerce).
3. Open **Tools → Category Suite** to access all four modules.

== Frequently Asked Questions ==

= How do I replace an older GitHub build? =
Deactivate the older `wdg-category-manager-suite` copy before activating this package. The folder is now `category-manager-maintenance-suite-for-woocommerce`. Do not activate both copies together. Existing settings and database identifiers are preserved.


= Are products ever deleted by the Delete Queue, Unlink, or Maintenance tools? =
No. None of the category maintenance or deletion tools delete WooCommerce products — they only manage categories and category assignments.

= Does this work on stores with 10,000+ categories? =
Yes. Tree counts are computed via 2 grouped SQL queries cached in a transient, batch operations suspend redundant cache invalidations until completion, merges and deletes run in chunked time-budgeted batches, and single category deletes can be processed asynchronously via Action Scheduler.

= How does permalink repair work? =
Permalink repair requires an exact preview and confirmation before applying any changes. It checks stored category and published/private/scheduled product routes (prioritizing published products when resolving duplicate slugs), not HTTP availability. Draft and pending products are skipped. Category changes can affect descendant URLs. Custom routing or invalid hierarchy may require manual review; no automatic redirects are created.

== Changelog ==

= 1.2.2 =
* Align the plugin folder, text domain and translations with the WordPress.org display name.
* Verify compatibility with WordPress 7.2.
* Rename the GitHub repository to match the WordPress.org slug.


= 1.2.1 =
* Prepare WordPress.org submission metadata, correct the contributor account, include the GPL license, and tidy release documentation. Preserve the 1.2.0 feature fixes.

= 1.2.0 =
* **Performance & Scalability:** Added batch-suspended tree invalidation across Explorer, Maintenance, Permalink Repair, and Delete Queue to eliminate write amplification during bulk operations; defaulted compact tree reads to skip loading category descriptions unless needed; eliminated O(N²) loops in Permalink Repair and Explorer multi-delete; replaced the missing-thumbnail audit N+1 loop with a single SQL query; added an autoloaded active-queue flag for zero storefront SQL queries when the delete queue is empty.
* **Data Integrity & Reliability:** Prioritized published products over future/private products when resolving duplicate product slugs; detected double-encoded (`%25xx`) slugs and cleanly truncated long Unicode slugs on character boundaries; fixed `term_taxonomy_id` recount calls and `wp_remove_object_terms()` verification in Explorer; added catalogue locking to Explorer merges; ordered multi-delete and empty-category cleanup leaves-first; refreshed full promoted-child identities during single-child chain collapse; fixed the Delete Queue "Retry After Review" deadlock by re-snapshotting verified category state.
* **UI, i18n & Standards:** Added guaranteed Close buttons on Delete/Merge progress modals, improved Explorer badge contrast and branch refresh behavior, moved textdomain loading to `init`, localized queue status pills, product status badges, and runtime error messages across complete English and formal German (`Sie`) translations, and brought all direct queries and input handling into WordPress.org Plugin Check compliance.

= 1.1.0 =
* Move the workspace to Tools; improve selected-row contrast and cache category reads. Search category images by name, partial path, filename or alt text. Replace non-leaf product unlinking with reviewed category and product permalink repairs.

= 1.0.3 =
* Verify queued category deletion against uncached database state, and resume large nonleaf cleanup in bounded batches within the request time budget.

= 1.0.2 =
* Recheck accepted maintenance scopes and category identity, report failed and partial operations, and recount using taxonomy IDs. Existing maintenance jobs must be reset and started again.

= 1.0.1 =
* Protect reviewed deletion scopes, transfers, thumbnail changes and maintenance jobs against stale state and failed writes; cancel queued work on removal.

= 1.0.0 =
* Initial public release by Marc Geppert (Webdesign Geppert).
* Unified 4-tab workspace: Tree Explorer, Thumbnail Audit & Bulk Swap, Resumable Batch Maintenance with Dry-Run Preview & Scope Picker, and Async Safe Delete Queue.
* Complete English and formal German (`de_DE` / `de_DE_formal`) translations.
