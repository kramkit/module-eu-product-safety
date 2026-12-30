# Change history

## 1.3.0 · 2026-12-30

- Publish the runtime from `v1.3.0-rc.1`. The candidate entry below records the assignment and revision history changes.
- Verified Composer installation, publication validation and the signed-out safety panel on the isolated Magento profile in the [installation guide](README.md). The optional marketplace adapter is versioned separately.

## 1.3.0-rc.1 · 2026-12-30

- Public release candidate for evaluation in an isolated Magento store. Review the platform dependency advisories with security checks enabled before installation.
- Save clean catalog and CSV previews as named rule sets in the original store. Compare revisions and proposed changes, inspect authors and comments, and restore an earlier definition as a new revision.
- Launch a fresh preview from a recorded revision. Recheck the store and locale, pin current templates and keep the source revision visible. Concurrent edits require a fresh review.
- Added two rule history tables and batched publication revision lookups for the optional marketplace adapter.

## 1.2.0 · 2026-12-29

- Added a visual rule builder with all and any conditions, reusable job definitions and a catalog source for approved public ID attributes.
- Recorded matching conditions, overlaps and preserved publications. Imports can skip assigned products and always stage separate drafts. Rechecks include identifier, assignment and condition changes.
- Combined catalog reads, checked duplicates once per input and saved preview counters with each 500-row checkpoint. Draft groups remain limited to 250 products.
- Added opt-in comparison emails with per-store authorization, bounded preparation retries, a single transport handoff and visible status.
- Added live selection feedback and an accessible option to read every component warning without changing product choices.
- Added columns to the import and audit tables. Upgrade with Magento setup. The optional feed adapter has its own 1.2.0 archive.

## 1.1.0 · 2026-12-29

- Added resumable store audits, opt-in scheduling, comparison with the last completed run, exact SKU and reason filters, and separate CSV permission.
- Added the monitor command with machine-readable outcomes for catalog import checks. Exclusions and departures are separate from fixes.
- Added coverage to the native product grid and a read-only saved-product review in the editor.
- Added authenticated single and batch REST reads of published store-specific safety information.
- Batched document validation and increased the read-only CLI scan size. Saved audit checkpoints remain limited to 500 product IDs.
- Improved selection updates for configurable products and bundles, keyboard activation, narrow layouts and translated storefront messages.
- Added two audit tables. Run Magento setup on upgrade. Recurring audits are off by default.

## 1.0.0 · 2026-12-29

- Added catalog coverage, product actions, dated scope reviews and historical draft restoration.
- Added versioned contacts and documents, impact previews and guarded document links.
- Added resumable CSV mapping, conflict detection, CLI processing and draft staging.
- Added configurable and bundle components, destination language checks, source tracking, symbols and ten storefront dictionaries.
- Added shared product, category, search and batched GraphQL output with store and cache isolation.
- Added restricted incident drills, lot assessments, remedy tracking, multilingual draft approval and closed-case cleanup.
- Preserved the original store, profile, publication and history tables. The optional offline feed adapter ships separately.

## 0.1.0-alpha.1 · 2026-12-29

- Added store-specific safety profiles, a two-column product list, separate editing and publication permissions, review history and explicit removal.
- Added contact, catalog and warning checks with a preview of the affected products.
- Added a cacheable Luma product page panel and a read-only store audit with JSON lines.
- Limited the pilot to individually visible simple products. Storefront display starts disabled.
