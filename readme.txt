=== Category Manager & Maintenance Suite for WooCommerce ===
Contributors: geppert
Tags: woocommerce, categories, category manager, bulk edit, maintenance
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

All-in-one WooCommerce catalog management workspace: fast Tree Explorer, Thumbnail Audit & Bulk Swap, Batch Maintenance with Dry-Run Preview, and Async Safe Delete Queue.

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

1. Upload `wdg-category-manager-suite` to `/wp-content/plugins/` or install via **Plugins → Add New**.
2. Activate the plugin (requires WooCommerce).
3. Open **Tools → Category Suite** to access all four modules.

== Frequently Asked Questions ==

= Are products ever deleted by the Delete Queue, Unlink, or Maintenance tools? =
No. None of the category maintenance or deletion tools delete WooCommerce products — they only manage categories and category assignments.

= Does this work on stores with 10,000+ categories? =
Yes. Tree counts are computed via 2 grouped SQL queries cached in a transient, merges and deletes run in chunked time-budgeted batches, and single category deletes can be processed asynchronously via Action Scheduler.

== Changelog ==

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

Permalink repair requires an exact preview and confirmation. It checks stored category and published/private/scheduled product routes, not HTTP availability. Draft/pending products are skipped. Category changes can affect descendant URLs. Custom routing or invalid hierarchy may require manual review; no automatic redirect is promised.
