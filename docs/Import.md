# Import safety drafts

Use **Catalog → Safety Imports** to map catalog SKUs and public product identifiers to saved safety profiles. Each job uses one store view and pins the template revisions it previews. It copies the templates' safety fields and evidence references into new drafts and replaces the product list with the imported assignments. A draft can group up to 250 products that share a winning rule. Admin review and publication remain separate decisions.

You need **View Safety Profiles and Catalog Coverage** and **Preview and Stage Safety Imports** to open jobs and download issues. Add **Edit Safety Drafts** to create, process and stage jobs. Existing imports are visible to authorized operators across store views. Use only operational references and product data suitable for storage in Magento.

## Build assignments without a file

1. Choose the target store view, then **Read from this catalog**. Select a **Public ID attribute** that is safe to show to shoppers. This must be a plain, user-defined Magento text field with varchar storage and no custom backend. The module never fills missing public IDs from internal SKUs.
2. Optionally enter a case-sensitive SKU prefix. The catalog source uses enabled, individually visible products on the store website. An empty result or a selection over 10,000 products stops the request. Narrow the prefix or split the input into CSV files. Use CSV for individually hidden components with eligible parents.
3. Choose **Build rules visually**. For each rule, choose a template profile ID, priority from 0 to 10,000 and source reference. The profile field suggests up to 500 recent profiles across stores, filtered to the selected store. You can enter any valid ID in that view.
4. Set **All conditions** for an intersection or **Any condition** for alternatives. Choose the SKU, parent SKU, category ID, a product attribute or all products in the current view. Add up to ten conditions per rule and up to 50 rules. A rule for all products makes a useful fallback at priority zero. Enter the stored option ID for a select or multiselect, preserving leading zeros.
5. **Keep published assignments** is selected by default on a new Admin preview. It keeps the published owner for that SKU out of new draft groups. Clear it to block the whole job on an existing assignment. Neither mode updates a published profile. Unpublished drafts remain independent and require normal review.
6. Select **Create preview job** and **Continue preview**. Open **Overlaps** to see products matching several rules. Expand **Matching rules** to inspect the matching conditions, priorities and sources. Check **Kept publications**, **Assigned** and **Issues** before confirming draft creation. If everything is already published, the job finishes without creating drafts.
7. Use **Reuse these rules in a new preview** to start from an earlier job. The form restores the store view, the catalog attribute and SKU prefix or the CSV column names. The new preview reads current template revisions. For CSV, choose the file again. The visual editor and switching sources require Admin JavaScript. CSV input with one template or raw JSON remains available without it.

For example, use a category rule for workshop tools with priority 20. Add a rule at 40 with **All conditions** for that category and a specific supplier line. Both apply to the supplier's products. The second wins, while the first remains visible in the explanation. A tie at 40 requires a decision.

## Prepare and preview a file

1. Create or identify a saved safety profile in the target store view. Its saved revision supplies the contacts, product type, warnings and source.
2. Prepare a comma-separated UTF-8 file with one unique nonempty header per column. Use the exact header names in the mapping fields. The two selected columns must differ. Save the identifiers as text if they contain leading zeros.
3. Select the target store view, the CSV and either a template profile ID or the rule list. Choose **Create preview job**, then **Continue preview**.
4. Inspect row assignments, their winning rules and the pinned template links. Download the issue CSV if there are blockers. The download can show issues as a preview runs. Wait for the preview to finish for the full report.
5. Correct any blocking inputs and create another job from the revised source. If you corrected the catalog and the job has zero staged rows, choose **Restart preview** to recheck the same input. When the preview is ready, confirm the displayed assignments and choose **Stage drafts**. Open the resulting draft links and review each profile before any publication.

This example maps **article_code** to SKU and **public_model** to identifier. Unmapped fields are ignored.

```csv
public_model,article_code,internal_note
000214,FRAME-01,Legacy code
"Édition, chêne",FRAME-02,New model
```

Files may start with a UTF-8 BOM. Use LF or CRLF line endings and one physical line per record. Quote fields containing commas with double quotes, and represent a quote within a field with two double quotes. Empty rows, malformed CSV, invalid or missing values and unexpected column counts are issues. Use up to 10,000 data rows, 100 columns, 64 KiB per physical line and 16 MiB in total. Server upload and POST limits may be lower. SKU lookup uses exact case after trimming boundary whitespace. Duplicate detection folds case across the whole job and reports every matching row. Different SKUs may share a public identifier.

Catalog issues include SKUs missing from the selected website, products that fail the existing safety catalog checks, and existing assignments when preservation is off. To update an existing published assignment, use that profile's draft editor so the profile can retain ownership. The import stores only the mapped product values and job settings. The issues CSV replaces leading spreadsheet formula operators with a quoted text value where needed.

## Assignment rules

For **Advanced JSON** and CLI imports, provide an array of up to 50 rules. A single condition takes a type and an exact string value. A group takes a mode and a list of simple conditions. Both take a positive integer profile ID, a priority from 0 to 10,000 and a source reference. For manufacturer and brand rules, set the optional Magento product attribute code with `attribute`. By default these types use the codes `manufacturer` and `brand`, respectively.

```json
[
  {"type":"store","value":"default","profile_id":12,"priority":0,"source":"General accessories file"},
  {"type":"category","value":"17","profile_id":12,"priority":10,"source":"Wall decor category list"},
  {"type":"brand","attribute":"brand_code","value":"6","profile_id":18,"priority":30,"source":"Brand safety sheet"},
  {"type":"manufacturer","value":"42","profile_id":18,"priority":40,"source":"Manufacturer safety file"},
  {"type":"parent","value":"FRAME-SET","profile_id":19,"priority":50,"source":"Frame range safety file"},
  {"type":"sku","value":"FRAME-02","profile_id":20,"priority":100,"source":"Frame 02 safety sheet"}
]
```

| Type | Matches |
| --- | --- |
| `sku` | The exact SKU from the input. |
| `parent` | An exact SKU of a direct parent on the same website. This selects a rule for the listed child. |
| `manufacturer`, `brand` | The product's effective attribute value for the selected store. Use exact text, an option ID for a select attribute, or one option ID for a multiselect attribute. Use a separate rule for each option. |
| `category` | A directly assigned category ID written as a decimal string. |
| `store` | The exact store view code for the job. Use a lower priority to make this a fallback. |

Use the following group as an additional entry alongside a low-priority fallback. The attribute names and values are illustrative.

```json
[
  {"type":"store","value":"default","profile_id":12,"priority":0,"source":"General range"},
  {"type":"group","mode":"all","conditions":[
    {"type":"attribute","attribute":"supplier_line","value":"Field"},
    {"type":"category","value":"17"}
  ],"profile_id":18,"priority":40,"source":"Field equipment manual"}
]
```

The highest matching priority wins. Two matches at that priority block the job and identify the competing rules, even if both rules point to the same template. An unmatched row also blocks the job. Kept publications bypass assignment conflicts. Rules only evaluate the input SKUs. Product eligibility and publication still use the safety profile workflow.

## Save, compare and reuse assignment rule sets

1. Finish a clean preview. Open **Save or update an assignment rule set** from the import. Enter a name and a revision comment to save its rules and product source settings as revision 1. Names are unique within a store view. The rule set keeps its store view and creator.
2. Open **Catalog → Safety Imports → Assignment rule sets** and select a set. Each revision records its author, time, comment and the import it was saved from or the earlier revision it restores. Open older revisions from the history. Use **Compare with revision** to see settings and ordered rules that changed.
3. Select **Create preview from revision** on the current or any earlier revision. Upload a new file with the saved headers for a CSV source. A catalog source reads the current products using the saved public ID attribute and SKU prefix. Each launch creates a fresh job with a link to the exact rule set revision. The new job uses current template profile revisions and runs the same checks as any import.
4. To change a definition, select **Edit a copy in a new preview**. Update the source or rules and complete the new preview. Open **Save or update an assignment rule set**, choose **Review changes for an existing rule set** and select the same-store set. Review the differences and save with a revision comment. This adds a revision to the set. The resulting revision records this reviewed import as its source.
5. To make an earlier definition current, open that revision and choose **Restore this definition**. Enter a comment and confirm the restore. The module copies the selected definition into a new revision. If someone saves a revision while your form is open, review the current revision before submitting again.

When both source jobs have complete decisions, the comparison also counts added and removed SKUs and changed and unchanged assignments. It lists up to five changed SKUs. It compares exact SKUs, template IDs, pinned template revisions and public identifiers, or the preserved publication signature. Catalog edits between previews can affect these counts. A restored definition has no source preview of its own. Create new previews to measure the current result. Copies of visual groups open in the visual editor. Older flat rules open in Advanced JSON to preserve their original format.

Rule sets save ordered rules, matching conditions, template IDs, priorities, rule sources, store and locale, and the published-assignment preservation setting. They also save the CSV headers or catalog attribute and SKU prefix. Product rows and CSV files belong to the import workflow. A saved definition can be reused after the catalog changes, provided the store view, locale, source and templates still meet import requirements. A fresh preview is required for staging even after a restore.

The import view permissions also allow operators to read rule sets, history and differences. Creating, restoring and launching revisions requires **Edit Safety Drafts** as well. Rule-set actions do not publish profiles or alter existing import results.

## Job progress and replay

Preview and verification process up to 500 input rows per step. Each draft contains at most 250 products. Staging first rechecks all previewed assignments and then saves one draft group per step. The Admin resumes sequentially while the page is open. **Pause after this batch** lets the current transaction finish and reloads the job. With JavaScript disabled, each form submission advances one step.

A clean preview is required before staging. Rechecking all assignments before the first draft catches catalog or rule drift since preview. Each subsequent group rechecks its rows just before creating the draft. A change detected during staging blocks further writes. The resulting job shows any draft groups that already committed. Each profile write and its saved row progress share a transaction. A retry continues from the last committed group. Once a job is blocked, review any existing draft links and run a corrected import for the outstanding rows.

A new preview records all matching rules, including lower priorities. A change to the matching conditions, the selected public identifier or the published owner during review can block staging. Recreate the input after an identifier change. The captured set is fixed when the job is created. New catalog entries require a new preview. Jobs created before 1.2 retain their previous verification logic and may have no match details.

Outside a named rule-set launch, creating a job again with the same CSV bytes or captured SKU and ID pairs, store, source settings, preservation mode, rules and template revisions reopens the existing job. Resuming a completed job returns its saved result. An edited CSV or updated template revision produces a new job. Keep the original sources and retain the job as long as its assignment evidence is needed.

## Command line

Restrict shell access to trusted operators. Writes require an active administrator ID with view, import and draft editing permissions. The ID records the responsible administrator. It cannot authenticate the shell user.

Run from the Magento root. Supply an active Magento admin user ID for mutations. The CLI uses local Magento shell access and records this actor on created drafts. Replace the sample values with your store and profile.

```sh
php bin/magento kramkit:safety:import create --actor=1 --store=default \
  --csv=/tmp/safety-products.csv --template=12 \
  --sku-column=article_code --identifier-column=public_model

php bin/magento kramkit:safety:import preview 5 --actor=1 --all
php bin/magento kramkit:safety:import status 5
php bin/magento kramkit:safety:import issues 5 > /tmp/safety-issues.csv
php bin/magento kramkit:safety:import stage 5 --actor=1 --all
```

To read the store catalog, omit the CSV path and choose the public identifier field explicitly.

```sh
php bin/magento kramkit:safety:import create --actor=1 --store=default \
  --catalog-attribute=model_ref --sku-prefix=FIELD- --preserve-published \
  --rules=/tmp/safety-rules.json
```

CLI jobs keep the original strict behavior unless you pass `--preserve-published`. Use `--rules=/path/to/rules.json` in place of `--template` for a rule-based job. The default column headers are `sku` and `identifier`. Replace `5` with the returned `job_id`. Omit `--all` to process exactly one step. Use `retry 5 --actor=1` to restart a blocked preview with zero staged rows after correcting a catalog issue. Commands return JSON except for `issues`, which exports CSV. Exit 1 indicates a blocked job. Exit 2 indicates an invalid operation, value or state. Review the final status and counts before proceeding with manual draft review.

## Verify in an isolated catalog

- Use 10,000 eligible, unpublished products, one valid template in the same store, an exact SKU header and distinct identifiers. Run the preview in two invocations and finish staging. Expect 10,000 previewed and staged rows, 40 drafts, the source template unchanged and no additional published offers. Verify a draft contains the correct identifier for its SKU.
- Recreate and stage the same input. Confirm the original job ID and draft count. Repeat after interrupting staging between committed groups.
- Import a case-folded duplicate, unknown SKU and bad field count. Confirm the issues report identifies the original CSV records, and staging writes zero drafts. Try a missing column header and a template from a different store.
- Preview with parent, attribute, category and store rules using catalog fixtures. Confirm the shown winning sources, then add an equal-priority rule and confirm the selected rows become conflicts.
- For the Admin, use one view-only import role and one draft editor. Verify a read-only role sees assignments and the issue download, and only the editor can create or process a job. Pause the editor's run and confirm another eligible operator can resume it.

- Save a clean CSV preview as a rule set. Use non-default headers and confirm a reader can view the name, owner, comment and definition but cannot save, restore or launch.
- Edit a copy with a changed priority or source, run a clean preview and save revision 2. Verify the before and after values, then restore revision 1 as revision 3. Confirm revisions 1 and 2 still open and the latest definition matches revision 1.
- Launch revisions 1 and 3 with the same CSV and confirm both job IDs are new and their links identify the selected revisions. Resave a template and relaunch revision 1. Confirm the job pins the current template revision and keeps its saved rule set revision link.
- Try a stale save or restore form after another operator appends a revision and confirm it is rejected. Attempt to save a job as a new revision of a set from a different store view and confirm no revision is created.
