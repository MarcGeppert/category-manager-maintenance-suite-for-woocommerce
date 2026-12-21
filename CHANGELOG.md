# Category Manager & Maintenance Suite — changes from 1.0.0 to 1.1.0

## 1.0.0 — initial build

Introduced the four-tab workspace: tree explorer, category-image audit/bulk swap, scoped batch maintenance and queued deletion. Maintenance originally included removal of product assignments from non-leaf categories.

## 1.0.1 — reviewed scope and verified writes

- Bound deletion to the reviewed scope and rejected stale state.
- Protected product transfers, merge boundaries, rescue targets and thumbnail updates against invalid targets, taxonomy mismatches and failed reads/writes.
- Added job-generation checks and locking so an older browser action could not silently control a replacement job.
- Improved progress handling and cancelled queued work when the relevant functionality or plugin was removed.

## 1.0.2 — recheck identity during maintenance

- Rechecked accepted scopes and category identities before destructive steps.
- Reported failed and partially completed operations rather than treating them as successful.
- Used term-taxonomy IDs correctly when recounting categories.
- Required older incompatible maintenance jobs to be reset and started again.

## 1.0.3 — verify deletion and bound the former cleanup

- Checked uncached database state before marking queued category deletion complete.
- Limited the former non-leaf assignment cleanup to bounded assignment batches with deadline checks and resumable progress.

That non-leaf cleanup improvement belongs to the historical release. The action was subsequently removed in 1.1.0 at the owner's request.

## 1.1.0 — performance and catalogue usability

- Moved the workspace to Tools / Werkzeuge and fixed blue-on-blue selected-category text.
- Added compact tree caching, relevant invalidation and bounded page-local reads. Product-list data loading was reduced to a small number of batched reads.
- Expanded image search to category name, partial category path, attachment filename/title and alt text. Optimized the assigned-image lookup and added a result-limit notice.
- Removed the non-leaf assignment-removal task and retired its saved job state.
- Added separate category and product permalink checks with exact before/after slugs and URLs, reviewed scope and confirmation before applying repairs.
- Added checks for duplicate/malformed slugs, changed records/settings, occupied replacement slugs, malformed hierarchy, encoded dot segments and reserved endpoints.
- Preserved valid unique Unicode/encoded slugs; this repair mode is separate from the existing ASCII-normalization tool.
- Verified product status/content and category identity after repairs. Affected descendants and cases requiring manual routing review are reported.
- Added corresponding German translations and cleanup for new stored state.

Permalink previews are bounded to 100 proposed repairs; further candidates require a fresh preview. The lowest ID keeps a duplicate slug and later duplicates receive replacements, even when their hierarchical URLs differ. Draft/pending/trash products are excluded. This checks stored routes, not HTTP availability, and does not create category redirects automatically.

## Documentation delivery

Added the human guide and this history. Executable behavior remains the verified 1.1.0 build.
