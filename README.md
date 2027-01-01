# KramKit EU Product Safety

> [Guided demo](https://kramkit.com/extensions/eu-product-safety/#demo) · [Screenshots](https://kramkit.com/extensions/eu-product-safety/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/eu-product-safety/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=eu-product-safety)

**1.3.0 · Magento Open Source**

Review products in one store view, publish their safety information together and keep the last approved version visible while editing. Start in **Catalog → Safety Coverage** to see missing publications, follow links to unfinished variants or open an exact SKU from the product grid. Customers see the product type, their product's identifier, applicable warnings, the manufacturer and any EU responsible person. An administrator can trace the saved source, author and affected SKUs.

This extension helps merchants prepare product-page information for [Article 19 of Regulation (EU) 2023/988](https://eur-lex.europa.eu/eli/reg/2023/988/2026-05-29). It checks data completeness. It cannot determine legal scope, validate a mandate, judge product safety or certify compliance. It does not stop sales, change product availability, submit reports or perform recalls. Optional internal comparison emails contain aggregate counts.

## Install and upgrade

Tested locally with Magento Open Source 2.4.9, PHP 8.4, MySQL 8.4, Luma and Hyvä Default 1.5.7. See [composer.json](composer.json) for dependency constraints. Test your own configuration in staging before deployment. The catalog reader uses Open Source product IDs. Adobe Commerce content staging and third-party quick views require separate compatibility work.

The Composer acceptance profile used Magento Open Source 2.4.8-p5, PHP 8.4.29, `magento/magento-jwt-framework:2.0.3`, and Adobe Community Edition July, August, September and revised October 2026 security patches plus VULN-39341. Follow Adobe's [patch verification guidance](https://experienceleague.adobe.com/en/docs/experience-cloud-kcs/kbarticles/ka-50927) and [separate hotfix instructions](https://experienceleague.adobe.com/en/docs/commerce-knowledge-base/kb/announcements/commerce-apsb26-146). Keep Composer security checks enabled. This test verified the missing-image and stale-approval checks, reviewed publication and the public warning, manufacturer and identifier. Assess legal and product safety obligations separately.

On this configured profile run `composer require kramkit/module-eu-product-safety:1.3.0` from the Magento root. For an archive installation, extract it to `app/code/KramKit/EuProductSafety` so that `registration.php` sits directly inside it. Install one copy and run the commands below from the Magento root.

```sh
php bin/magento module:enable KramKit_EuProductSafety
php bin/magento setup:upgrade
php bin/magento setup:db:status
php bin/magento setup:di:compile
php bin/magento setup:static-content:deploy -f en_US
php bin/magento cache:clean
```

For an upgrade, back up the database, code and configuration together. Replace only this package, then run the setup and deployment steps above for all active locales. The 0.1.0-alpha.1 profile, publication and revision tables are preserved. Existing records keep their saved contacts. New library links and language decisions require a new draft. To roll back an installation, stop writes and restore matching database, configuration and code backups together. To correct a profile, use the history workflow below. Rebuild configuration and event metadata after installing or refreshing code. On an isolated fixture only, if existing metadata is still stale, flush the fixture's dedicated caches. Avoid flushing shared cache storage. Verify panel visibility on a repeated request after installation, any configuration change or an external cache purge.

Version 1.1 adds two tables for saved audits and their findings. Existing publications and history stay in place. Review the new permissions for running audits, downloading CSV and reading public fields through REST. Recurring audits start disabled. A first completed run establishes the baseline.

Version 1.2 adds import decisions and email delivery metadata. Run setup before resuming imports. Existing 1.1 jobs retain their saved checks. Create a new preview to use grouped rules and full decision evidence. Existing audits never trigger retroactive messages. [Comparison emails](docs/Digests.md) require explicit settings on the individual store view.

Version 1.3 adds two tables for [named assignment rule sets and their history](docs/Import.md). Existing jobs remain available. Save a clean preview as revision 1 to start tracking it. Each launch opens a fresh preview with current template revisions. Restoring an older definition creates a new revision without rewriting history.

The optional EU Product Safety Feed 1.3 package adds direct seller checks for Allegro and eBay and a separately confirmed update path for eligible Allegro safety fields. Install the adapter after the Magento store exists. The main module does not need seller credentials.

For Hyvä, install and enable the theme's required dependencies including the base layout reset. Check the [theme acceptance steps](docs/Channels.md) after static deployment.

## Publish the first profile

1. In **Catalog → EU Product Safety**, choose **New profile** and select one store view. This scope stays fixed. Use a separate profile for each language or store.
2. Choose an internal label and a shopper-facing product type, such as **Framed print**. Do not use Magento's technical type as the customer description.
3. Paste one exact SKU and one public identifier per line, without a header. Enter up to 250 distinct SKUs. Use double quotes around a field containing commas. Escape a quote by doubling it. A model can be shared. Leading zeros are preserved.

```csv
PRINT-01,000203
PRINT-02,"Frame 8, oak"
```

4. Enter the manufacturer name, complete postal address, establishment country and contact email. When the manufacturer is outside the EU, complete the EU responsible person's details. An optional responsible person must also be complete. Check the role and authority yourself. The EU-27 test uses [EU member countries](https://european-union.europa.eu/principles-countries-history/eu-countries_en). Special territories and alternative electronic contact formats require separate review.
5. Choose **Show warnings** and enter the reviewed text for this market, or **No warnings apply** and record the reason. Record a source reference in either case. Keep credentials, private documents and personal case details out of these fields. Text is displayed literally. HTML is escaped.
6. Choose **Save draft and review**. Check any issues, image references, product names, new assignments, changes and removals. Correct a draft and save again. The review checks website membership, exact SKU, supported type, enabled status, individual visibility or eligible parent assignment, name and assigned base image. It cannot check whether the actual picture is appropriate or even loads. Inspect the live product page and gallery in the test store.
7. Confirm the scope and choose **Publish saved revision**. This operation uses the saved values. Unsaved form edits do not participate. A new draft, changed product identity, locale change, conflicting assignment or failed validation stops publication of the entire batch. A profile can own many products. Each product has at most one published profile per store.
8. Under **Stores → Configuration → KramKit → EU Product Safety**, enable **Show Published Safety Information** in the intended store view. The default is **No**. A published revision can exist while output is disabled. Verify the exact product URL and the other store views as a signed-out shopper.

An administrator with profile access sees the latest 50 decisions and can open a saved revision. To reuse an older revision, open it from history, confirm the replacement of the working draft and choose **Restore as new draft**. The latest draft and the published revision can differ. To correct the live content, save and review another draft. To take the panel down, expand **Remove published information**, check the affected published SKUs and confirm. Existing drafts remain available for editing. Save another draft before republishing. Never use panel removal to manage a product recall.

## Catalog operations

- **Safety Coverage** shows up to 50 results per page and counts that page only. A search by exact SKU overrides the publication filter and can find a hidden component. Check the store selector when entering from All Store Views. Product edit and grid actions open the same review.
- **[Safety Audits](docs/Audits.md)** saves store-wide results, compares changes, exports filtered findings and provides an optional schedule and CLI exit codes for import checks.
- **[Catalog → Products](docs/ProductReview.md)** shows coverage in the selected store view. The editor displays saved findings and the eligible public information for that product.
- **[Read-only REST](docs/Rest.md)** returns the published storefront fields for one SKU or a batch of up to 50, subject to an integration permission and an explicit store view.
- **Exclusions** require a reason and an inclusive UTC end date. The review is scoped to a product, its current SKU and one store. Findings remain visible. A changed SKU or expiration returns the item to review. A subsequent decision replaces the current exclusion. Keep original legal scope evidence in your records.
- **[Safety Library](docs/Library.md)** maintains reusable parties and pinned documents. Review the impact of a replacement, stage selected drafts, then approve their publication. Only approved storefront documents for the current locale and store are linked. Protect the actual files at the origin.
- **[Safety Imports](docs/Import.md)** reads a catalog attribute or CSV, combines visual rules, explains overlaps and stages resumable drafts. Preserve published assignments when filling gaps. A matching priority tie blocks the job. No import publishes by itself.
- **[Safety Incidents](docs/Incidents.md)** supports internal case review, lot evidence, order impact, remedies and approved notice drafts. It provides no sending or regulator submission channel.

## Markets and storefronts

Use **Destination Language Requirements** to record a policy for a store. Enter one line per EU destination, such as `FR=fr` or `BE=fr+nl`. These are configuration examples, not national legal guidance. Enter reviewed language codes such as `fr,nl` only after verifying the content. The merchant supplies all warning translations. A translated draft may point to another store's original published warning. Changes to its text, identifier, symbol or locale require review. An existing translation stays visible until explicitly replaced or removed.

Assign simple products, configurable parents, bundle parents and their eligible simple children separately. No parent text is copied to fill a missing child. Before selection the product page shows every published component with its label. A partial choice retains matching options. Clearing a choice restores the alternatives. Warnings remain readable without JavaScript. The optional visual cues supplement written instructions. They do not replace prescribed symbols or labeling.

Category and search cards show warnings and an expandable **View safety details** section on themes that call Magento's product details renderer. See [Channel setup](docs/Channels.md) for cache isolation, GraphQL and optional marketplace integrations. The storefront has German, French, Dutch, Italian, Spanish, European Portuguese, Polish, Czech, Slovak and Hungarian interface dictionaries. Check terminology in each target market before rollout.

## Access and data handling

- Assign **View Safety Profiles and Catalog Coverage** only to staff who may see internal evidence across all stores. Add **Edit Safety Drafts** or **Publish and Remove Safety Information** as appropriate. The configuration permission is separate. The same administrator may hold both action permissions. A two-person rule is not enforced.
- Contacts, rationale, internal references, product metadata, revisions, administrator IDs and timestamps are stored in the Magento database. History is append-only through the module interface. It is not tamper-proof. Review retention before removing a store view. Some records are deleted by database cascades. Product deletion removes its active assignment. Plan backups and retention before deleting a view or disabling a module with declarative tables.
- The shared reader projects a public panel from published records. Drafts, source notes, language declarations and internal document references stay private. There is no language or parent fallback. A changed SKU or locale suppresses a mismatched panel. Changing a name or image flags a review while preserving warnings. A store view may serve several destinations, so verify required languages independently.
- Panel changes invalidate the affected product page tags. Admin changes to panel visibility and store locale invalidate tagged panels. Clear full-page and edge caches explicitly after out-of-band configuration changes. Test external proxies separately.

## Audit the catalog

From the Magento root, replace `default` with an active store view code.

```sh
php bin/magento kramkit:safety:audit default
php bin/magento kramkit:safety:audit default --issues-only
php bin/magento kramkit:safety:audit default --sku=PRINT-01
```

The command checks enabled visible products assigned to the website in batches of up to 1,250 IDs. Its JSON lines contain issues, the profile and published revision, the exclusion decision and linked SKUs with unresolved findings. An exact SKU can also check an eligible linked child. The last line contains totals. With `--issues-only`, current exclusions and rows with no findings are omitted from the detail lines.

| Result | Meaning |
| --- | --- |
| Exit 0 | At least one matching product and no unresolved, unexcluded findings. |
| Exit 1 | One or more products need review. Inspect command errors separately if there is no summary. |
| Exit 2 | Invalid or inactive store, or no matching visible product. |
| `unpublished`, `panel_disabled` | Publish the reviewed profile or enable the panel in the correct scope. |
| `missing_base_image`, `missing_name` | Fix the catalog and verify the page. |
| `unsupported_product_type` | Use a separate review process for this product. |
| `sku_changed`, `locale_changed` | Reconcile identity and language, then save and publish a new reviewed version. |
| `review_catalog_change` | Compare the updated name or image with the original evidence. |
| `review_documents` | Check the pinned document approval and scope. |
| `review_components` | Inspect the listed component SKUs separately. |
| `translation_outdated`, `language_missing_*` | Review the current original warning and required destination languages. |
| `review_exclusion` | Recheck the product identity, scope and date. |

## Limits and verification

The supported workflows cover store-specific offers for simple, configurable and bundle products. Review grouped products, marketplace seller obligations, external feeds, custom product renderers, actual images, buyer geography and physical labeling separately. Merchant approval remains necessary for live use.

Run the unit suite from a Magento development installation with its test dependencies available. Compile dependency injection first so Magento has generated the response and mail transport factories used by the tests.

```sh
MODULE=app/code/KramKit/EuProductSafety
vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap "$MODULE/Test/bootstrap.php" "$MODULE/Test/Unit"
```

With Node.js installed, run the storefront selection tests from the module directory.

```sh
node --test Test/Frontend/options.test.js
```

For a manual regression, warm the product URL before publishing, check the first publication, open a second draft, confirm that a missing identifier stops the whole batch, then publish a correction and remove the panel. Recheck the warmed URL after each step. Repeat in a second store view. Verify that a stale tab cannot replace a newer decision and that a store locale change cannot expose the previous language.

[Change history](CHANGELOG.md) · [License](LICENSE)
