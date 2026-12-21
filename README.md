# Category Manager & Maintenance Suite for WooCommerce

**Version 1.2.2 · Webdesign Geppert**

## What is this plugin?

A catalogue-management workspace that brings category browsing, category images, maintenance and queued deletion together in one place.

It is intended for work across a category tree or a selected branch: finding a problem, understanding its scope and applying the appropriate change.

## Who is this for?

- Catalogue managers maintaining hundreds or thousands of product categories.
- Shops dealing with imported categories, repeated placeholder images or inconsistent category structures.
- Agencies performing controlled cleanup and ongoing WooCommerce catalogue maintenance.

## What does it do?

**Category Explorer:** Browse a collapsible tree, search by name/path/ID, inspect product counts and open paginated product lists. Rename, create, move or merge categories; add, move or unlink product assignments. Compact cached tree data reduces repeated loading work, and selected categories have readable highlighting.

**Images & Bulk Swap:** See which categories share an image. Search by category name, partial path, image filename/title or alt text, and find missing/broken category images. Preview a replacement or removal for the selected categories before applying it.

**Batch Maintenance:** Work across all categories or a selected branch. Refresh counts/hooks, collapse eligible single-child chains, remove empty categories, normalize slugs, or preview category and product permalink repairs. Progress is processed in batches and can be resumed where supported.

**Deletion Queue:** Review and queue category deletion, hide queued categories through supported storefront paths and process work in background batches. Version checks detect category or assignment changes that happened after the reviewed state.

## What benefits does it bring exactly?

| Everyday problem | Practical benefit |
|---|---|
| Reorganization requires repeatedly opening separate category edit pages. | The explorer puts structure, product counts and common actions together. |
| The same placeholder image is assigned to many categories. | Find its users and replace selected assignments in one reviewed operation. |
| An import leaves duplicate or malformed slugs. | See proposed repairs with current and proposed URLs before approving them. |
| A maintenance request is too large to finish comfortably at once. | Bounded batches retain progress and report failures for review. |
| Another editor changes a category after an operation was reviewed. | Stale-state checks stop supported operations from silently applying the old plan. |

For example, an editor can search a product-line branch, inspect its category images and review permalink issues without running maintenance across the entire shop.

## Where do I use it?

Open **Tools / Werkzeuge → Category Suite**. The German interface contains **Kategorie-Explorer**, **Bilder & Massentausch**, **Batch-Wartung** and **Löschwarteschlange**.

Permalink repair covers category slugs and eligible published, private or scheduled products; draft/pending/trash products are excluded. It checks stored slugs and generated routes, not whether every URL responds successfully over HTTP. Repairs require a current preview and confirmation. Category slug changes can affect descendant URLs, and this tool does not create category redirects automatically.

The former maintenance action that removed products from non-leaf categories has been removed. Category deletion and unlinking do not delete the product records themselves. Already completed changes are not globally rolled back when a later batch fails, so a backup remains useful before structural maintenance. Background deletion also depends on the site's scheduler running.

**Requirements:** WordPress 6.2+, PHP 7.4+ and WooCommerce. English and formal German interfaces are included.


## Release and support

Version 1.2.2 aligns the package and translations with its WordPress.org submission name.

[Report an issue](https://github.com/MarcGeppert/category-manager-maintenance-suite-for-woocommerce/issues). Do not post passwords or customer data.

Licensed under GPL-2.0-or-later; see [LICENSE](LICENSE). WordPress.org contributor: [geppert](https://profiles.wordpress.org/geppert/).

## Updating an older GitHub installation

Deactivate the old `wdg-category-manager-suite` copy before activating this package. Its folder is now `category-manager-maintenance-suite-for-woocommerce`. Never activate both copies together. Internal settings, database identifiers and hooks are preserved; keep the previous ZIP for rollback.
