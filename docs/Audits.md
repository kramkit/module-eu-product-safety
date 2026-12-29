# Compare saved safety audits

Open **Catalog → Safety Audits**. Choose one active store view, click **View audits**, then **Start audit**. The first completed run records a baseline. After a publication or catalog import, start another run. Select **New** to investigate products that now need review or **Fixed** to verify earlier work. Open a saved profile revision for the evidence available at audit time. **Check live SKU** looks up the current catalog by the observed SKU. Check the identity if a SKU has since been reassigned.

An audit checks enabled, individually visible products assigned to that store's website. A visible parent can flag linked components that need attention. Use [live coverage](../README.md) to inspect an individual hidden component. An audit does not check stock or saleability, publish a profile, edit a product, block a sale or certify legal compliance.

## Read the results

Checked products are divided into **No findings**, **Needs review** and **Excluded**. A product can have several findings. Reason counts include open products only. Select a reason to see the affected products. A saved run contains details for findings, exclusions and transitions. A continuously clear product contributes to the totals only.

| Filter | Interpretation |
| --- | --- |
| First observation | A finding or exclusion in the first completed run. |
| New | Now open without a prior open finding, including a product returning from exclusion. |
| Changed | Still open or still excluded, with a different SKU, issue set, affected components or exclusion end date. |
| Fixed | Previously open and now checked with no findings. |
| Newly excluded | Now covered by an exclusion. This is a scope decision. |
| Clear after exclusion | Previously excluded and now checked with no findings. |
| Left scope | A previously open or excluded product is outside the current scan. Check website assignment, visibility and status. |
| Unchanged | An open or excluded item has the same tracked evidence as before. |

Products are compared by Magento product ID in the same store view. A newly created product with a reused SKU has a separate identity. A different revision with the same findings is not itself a change in coverage. Results reflect the catalog as each page was read. Run again after concurrent edits. A change of policy between two finished runs can explain movement even when products stayed the same.

Choose **Export filtered CSV** to download all matching saved rows across pages. The default exports open findings. Choose **All saved rows** to include fixes and departures. The file contains SKU, product ID, dates, issue codes, affected component SKUs, profile and revision references. Private review notes and contact fields are excluded. Spreadsheet operators in text fields receive an apostrophe prefix. Keep downloaded files within your organization's access and retention rules.

## Schedule and access

In **Stores → Configuration → KramKit → EU Product Safety**, set **Scheduled Coverage Audits** to hourly, every six hours, daily or weekly. The default is off. Magento cron checks every five minutes. The interval counts from the most recent completed audit in that store. A manual audit also resets this interval. Enable [comparison email digests](Digests.md) separately. After a comparison, open the audit to check its delivery status.

- **View Safety Profiles and Catalog Coverage** allows reading reports.
- **Run and Stop Coverage Audits** also requires view access. An Admin request advances up to two pages. Cron continues an Admin run even when recurring checks are off.
- **Export Coverage Findings** also requires view access. API access is [separate](Rest.md).

Only one run can be active per store. Starting again continues that run. Cron advances up to ten pages per store per invocation. Turning the schedule off pauses a scheduled run. Resume it manually, turn scheduling back on or stop the run to release its slot. CLI runs stay under operator control. Stopping a scheduled run does not disable future scheduling.

Each scan page checkpoints up to 500 website product IDs, including pages with no visible products. The comparison phase checks up to 1,000 previous rows per page. The initial highest product ID bounds the scan. Exclusions are evaluated on its UTC start date. A change to the effective website, locale, panel setting or destination policy during a run invalidates it at the next checkpoint using the new settings. Start again. Only a completed run is eligible as a baseline or for export.

Cron gradually removes older records, targeting five completed runs and two interrupted runs per store. Cleanup is limited to 5,000 detail rows per store per invocation. Allow disk space for temporary overlap. An older baseline may disappear from history while its comparison remains readable in a newer run.

## Command line

Use the store code. Run IDs below are examples. Read the actual ID from the returned JSON. A plain start or resume advances one page.

```sh
php bin/magento kramkit:safety:monitor default start
php bin/magento kramkit:safety:monitor default status
php bin/magento kramkit:safety:monitor default resume 41 --all
php bin/magento kramkit:safety:monitor default start --all --fail-on=new
php bin/magento kramkit:safety:monitor default status 42 --fail-on=open
php bin/magento kramkit:safety:monitor default csv 42 --filter=new > new-findings.csv
php bin/magento kramkit:safety:monitor default csv 42 --filter=all --sku='PRO/02'
php bin/magento kramkit:safety:monitor default csv 42 --issue=review_documents
php bin/magento kramkit:safety:monitor default stop 43
```

CSV filters are `open`, `new`, `changed`, `fixed`, `excluded`, `deferred`, `left`, `restored`, `unchanged`, `initial` and `all`. The issue filter matches current issue codes. Keep a redirected export only after the command succeeds.

For automated checks, record the baseline before the import. After the import, run a new full audit with `--fail-on=new` or use `--fail-on=open` to count every open product. **New** counts products entering review. Use **Changed** separately for a new issue on an already open product. A gated command returns JSON with a decision and the following exit codes.

| Exit | Meaning |
| --- | --- |
| 0 | The selected count is zero. |
| 3 | The selected count is positive. |
| 4 | No finished result is available or the new-finding check lacks a baseline. |
| Other nonzero | Investigate an invalid request, interruption or execution error. |

Use the gate with `status`, `start --all` or `resume --all`. Without an ID, status selects the active run or latest completed run. Pin a specific ID when verifying a particular import. For a read-only JSON-lines scan without history, use [the audit command](../README.md).
