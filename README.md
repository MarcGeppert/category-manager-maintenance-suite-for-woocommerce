# Category Manager & Maintenance Suite for WooCommerce

Read the [plain-language plugin guide](PLUGIN-GUIDE.md) and [version history](CHANGELOG.md).

**Author:** Marc Geppert — [Webdesign Geppert](https://webdesign-geppert.de/)  
**License:** GPL-2.0-or-later  
**Requires:** WordPress 6.2+, PHP 7.4+, WooCommerce

All-in-one WooCommerce catalog management workspace (**Tools → Category Suite**) combining four modular tools engineered for large catalogs:

1. **Category Tree Explorer** — Cached O(1) direct & recursive counts, server-side jump search, inline rename/slug edit, chunked merge & leaves-first delete, and paginated product browser with hover thumbnails.
2. **Thumbnail Audit & Bulk Swap** — Visual usage-count grid, category name/path and image filename/alt search, missing/broken thumbnail finder, and 1-click bulk assign/remove via WP Media Library.
3. **Resumable Batch Maintenance** — Configurable scope root, **Dry-Run Preview**, pause/resume progress, UTF-8 slug transliteration, single-child chain collapse, multi-pass empty pruning, and reviewed category/product permalink repair.
4. **Async Safe Delete Queue** — Action Scheduler background deletion with immediate storefront hiding, MySQL advisory lock, crash recovery, and multi-cache invalidation.

## Review and recovery behavior

- Explorer deletion and thumbnail changes require a saved preview token belonging to the current user. Previews expire after one hour. Deletion retains exactly the reviewed category IDs and checks term details, children and assignments before each batch; a changed catalogue requires a fresh preview. Rescue categories must be outside the accepted deletion set.
- Product moves and merges verify the target assignment before unlinking the source. Failed reads, assignments or child moves preserve the source and report errors. Merging from the protected default category continues until all its assignments have moved; the default category itself remains.
- Maintenance remembers its original category IDs. Missing or invalid roots never select the whole catalogue. Task generations and a database lock prevent overlapping steps, restarts or resets from replacing another job's progress. Pause stops the browser from requesting the next batch; an already running batch may finish. Older saved jobs must be reset before use.
- Protected or failed deletion candidates are reported without blocking unrelated candidates. Review failures and refresh the preview before retrying them. A lost response can resume the same saved preview; uncertain progress that could not be saved requires a fresh preview.
- Disabling or deactivating the delete queue cancels pending callbacks and pending job records. Re-enabling it does not restart cancelled work. Uninstall cancels callbacks before removing the queue table and waits for an active queue worker to release its lock.
- Queued deletions also check their saved term, children and assignment version. Changed categories and legacy jobs require cancellation and a fresh review; failed jobs can be cancelled to restore visibility. Retrying preserves the original accepted version.

Operations use native WordPress taxonomy and metadata APIs. Database locks serialize participating suite operations; they do not make concurrent edits from other plugins or WordPress administration transactional. Review/read-back checks detect conflicts at the checked boundaries. No automatic rollback of already completed partial batches is attempted.


## 1.1.0

Move the workspace to Tools; improve selected-row contrast and cache category reads. Search category images by name, partial path, filename or alt text. Replace non-leaf product unlinking with reviewed category and product permalink repairs.

Permalink repair requires an exact preview and confirmation. It checks stored category and published/private/scheduled product routes, not HTTP availability. Draft/pending products are skipped. Category changes can affect descendant URLs. Custom routing or invalid hierarchy may require manual review; no automatic redirect is promised.

## Download and installation

Download the plugin ZIP from [GitHub Releases](https://github.com/MarcGeppert/wdg-category-manager-suite/releases). In WordPress, open **Plugins → Add New → Upload Plugin**, select the ZIP, install it, and activate it. See [the plugin guide](PLUGIN-GUIDE.md) for requirements and use.

## Support and publishing status

Report reproducible problems or feature requests through [GitHub Issues](https://github.com/MarcGeppert/wdg-category-manager-suite/issues). Include your WordPress, PHP, WooCommerce (if applicable), and plugin versions. Do not include passwords, access tokens, or customer data.

WordPress.org author: [geppert](https://profiles.wordpress.org/geppert/). This repository does not imply WordPress.org directory approval. GitHub releases alone do not enable automatic updates in WordPress.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE) for the GNU GPL version 2 text; the plugin may be used under version 2 or any later version.
