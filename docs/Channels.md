# Storefront, headless and feed setup

## Before enabling the storefront

1. Assign a profile to the exact SKU and store view. Check the storefront product name, picture, public identifier and warning against the review evidence. For a configurable product or bundle, verify the parent and every eligible component separately.
2. Open the same product in a second store view. Confirm the second profile is shown or the section is absent. No source language is substituted for a missing translation.
3. Check a category and a search result. Warnings appear with the item. Expand **View safety details** for contacts and documents. The integration uses Magento's loaded product list and product details renderer. A theme that replaces these entry points or uses its own quick-view dialog needs separate integration.
4. On a configurable product page, use the keyboard to make a partial selection, complete it, change it and clear it. Include a product with swatches and an unavailable option. For a bundle, select and clear multiple components, including options outside the add-to-cart form that are associated with it. Each visible component keeps its own name and public identifier. Verify that all labeled warnings are available before selection and with JavaScript disabled. A parent panel covers the parent only.
5. With a selection that narrows the entries, activate **Show safety information for all options**, then **Show safety information for matching options**. Check that neither action changes the cart selection. If a selection has no matching published component, the panel reports that state and still offers access to all published options. On a custom theme, use the standard Magento fields and matching form or run a separate integration check to confirm that shoppers can reach the warnings.
6. Test on a narrow mobile screen and on desktop. Check that long warnings wrap, every symbol has visible text, focus is visible on the toggle and document links, and the links work. With the target screen reader, check the status after each selection and clear. A single matching entry reports its name. Multiple matches report their count. Check that focus stays on the current option during filtering and moves to a visible panel control if the focused item is hidden.

## Store and cache isolation

Prefer distinct hosts or URL paths for different storefronts. The built-in cache includes the resolved store ID for requests that carry a store selector cookie. Product publications and removals invalidate affected product IDs and their parents. Global changes to display, locale and document access invalidate the shared safety tag. Use Magento's configured full-page cache invalidation and confirm that downstream caches receive the purges.

A reverse proxy or CDN can answer before Magento resolves a store. On a shared host preserve Magento's store paths, query strings, store switching redirects, GraphQL Store header, cache ID and X-Magento-Vary behavior. If the only difference is a store cookie, forward such requests to Magento or add an allowlisted store discriminator to the proxy key. [Example fallback for Varnish](store-scope.vcl) covers a missing vary cookie. Insert it inside the existing vcl_recv handler, retain normal purge controls and validate the complete configuration before activation. A stale or mismatched vary cookie calls for a fresh store switch or stronger isolation by hostname or path. Purge existing cached objects after changing the key.

Check both cold and warm responses in each store. Republish a child warning and confirm the parent, category, search, component and API responses change on the first request after invalidation. A cache purge failure can be reported after the transaction commits. Inspect the published revision before retrying, then clear affected caches. For a custom CDN, provide equivalent purge handling.

## Read the current store through GraphQL

Send the normal Magento store view code in the Store header. This example uses public product fields and the same reader as the storefront.

```graphql
query Safety($sku: String!) {
  products(filter: {sku: {eq: $sku}}) {
    items {
      sku
      kramkit_product_safety {
        panel { ...SafetyFields }
        components { name panel { ...SafetyFields } }
      }
    }
  }
}
fragment SafetyFields on KramKitSafetyPanel {
  identifier
  product_type
  manufacturer_name
  manufacturer_address
  manufacturer_email
  manufacturer_country
  responsible_name
  responsible_address
  responsible_email
  responsible_country
  warnings
  pictogram
  documents { label url }
}
```

The safety object is null if output is disabled or no matching publication is available. Its panel may be null when only components have published data. A component name is for display. Match the public identifier to the reviewed product identity in the consuming catalog. Never identify a variant by its position in the array. Render all merchant text as plain text, keep newlines and provide a visible warning. Use document URLs exactly as returned. Display a localized text alternative for a symbol, using the same meanings as the storefront.

| Value | Meaning |
| --- | --- |
| warning | Caution |
| dry | Keep dry |
| manual | Read the instructions |
| heat | Keep away from heat |
| Empty string | No supplemental cue |

The schema excludes actor IDs, evidence, rationale, source digests, policy decisions, unpublished assignments, private document locations and case data. A guarded URL can stop future redirects after revocation. A public file already delivered or copied must be removed or restricted at its origin separately.

## Allegro, eBay and Product Feed

The optional KramKit EU Product Safety Feed 1.3 module requires this module at 1.3 or later in the 1.x series and KramKit Product Feed 2.6 or later in the 2.x series. Use its bundled guides for connection and approval settings. Pin the currently published revision, exact SKU, offer, seller, environment, store, marketplace and locale. Reapprove the mapping after publishing a new revision.

- Use `kramkit:safety:feed` for offline Allegro previews and comparisons of saved seller data.
- Use `kramkit:safety:direct check` for an authenticated read of an existing Allegro or eBay Inventory offer. Configure a separate connection for each destination. Store access tokens in the CLI environment.
- An eligible Allegro offer can receive reviewed contact references and plain-text safety information through a single-offer command. Plan the update, review its fields and explicitly confirm it. Observe the same command until its result and the independent offer read agree.
- For eBay, review the suggested regulatory fields in the system that manages the listing. The adapter leaves the full offer unchanged.

The adapter never creates contacts or offers, uploads documents, changes stock or pricing, or activates a listing. Test seller authorization and the exact published data in a sandbox before considering a production connection.
