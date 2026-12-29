# Safety Library

Open **Catalog → Safety Library** to maintain manufacturers, EU responsible persons, and safety documents. A library entry has a permanent identity and one or more content versions. A saved profile pins a specific version ID. Review history retains the address, email, and other publication fields captured in the profile revision.

## Maintain reusable contacts

1. Select **Manufacturers** or **EU responsible persons** and create an entry. Enter an internal label, the full contact, and a private evidence reference.
2. In the Safety Profiles editor, choose the saved contact version for the appropriate role. Review the resulting contact, product assignments, warnings, and store view before publishing the profile.
3. When a supplier's details change, open the latest library version and choose **Add version**. Enter the revised contact details.
4. Review **Profile impact preview** for the new version. It lists profiles that reference this entry in their latest or published revision. Open the linked pinned versions to compare their details. Make sure to review all preview pages.
5. Select the profiles to update and choose **Apply to drafts**. The action appends a draft only to the selected profiles on the current page. If any selected profile has changed since preview, the page's entire update is rejected.
6. Open each new draft, review the changes, and publish when ready. Existing live offers keep their published contact details until publication or removal.

A profile whose published revision pins a version but whose latest revision has moved to another entry appears in the preview. Open that profile separately if its draft requires a change.

## Review and publish documents

1. Add a safety document version with a shopper-facing label, a private evidence reference, and a version-specific HTTPS URL. Choose the exact store view and its current locale.
2. Choose **Staff only** for internal reference or **Storefront after approval and publication** for shopper access. Use a durable external URL. Magento accepts DNS-style HTTPS destinations on port 443 and excludes user information, URL query parameters, fragments, IP literals, and local-only hostname forms. Review the destination and its contents manually before approving. The module performs no server-side download or network verification.
3. Open the pending version. Verify the destination, language, store view, and policy, then approve the exact version.
4. Select an approved version in a profile for the same store view and locale. Up to ten distinct documents can be pinned. Save and publish the profile through the normal review workflow. A later document version needs its own approval and profile publication. The impact preview and **Apply to drafts** are available when updating documents on multiple profiles.

A storefront document link resolves through Magento. The link checks the current store and locale, panel setting, approved storefront policy, and a live published assignment before redirecting. Staff-only and pending versions do not have a shopper link. Disablement, removal of the last live assignment in that store, or revocation makes the route return HTTP 404. Keep access restrictions at your document host for confidential material. Recipients who already know a provider's external URL can use any access granted by that provider.

To withdraw a published document, open its exact approved version, enter the revocation reason, and confirm. The access route stops redirecting immediately. A cache invalidation request removes stale links from Magento product pages. The underlying pin remains visible in the profile history. A revoked pin blocks subsequent profile publication until the version is removed or replaced with another approved version. Adjacent safety information remains available.

Grant **Maintain Safety Library** to staff who need to create versions or approve and revoke documents. Viewing profile impact additionally requires **View Safety Profiles and Catalog Coverage**. Applying selected changes to drafts also requires **Edit Safety Drafts**. Publishing the resulting profile requires its ordinary publication permission.

## Synthetic acceptance scenarios

Use an isolated Magento instance with the module schema installed, the panel enabled on one storefront, and at least two visible simple SKUs with names and base images. Use two separate profiles so stale selection and atomicity can be observed. For documents, use an HTTPS test origin you control. Inspect the redirect with redirects disabled when using a synthetic URL such as `https://docs.example.com/fixture/instructions-v1.pdf`.

| Scenario | Expected result |
| --- | --- |
| Create manufacturer V1 with a Unicode name and multiline address, publish two profiles that pin it, then save V2 with a changed address | Both product pages show the V1 address. V2 preview lists both profile heads and live pins. |
| Select both profiles, change one profile independently, then submit the old preview | The action reports a stale profile. Neither selected profile gets an additional draft from the failed request. |
| Apply V2 to a fresh preview for one profile | Only the selected profile gets a draft. Its latest snapshot pins V2 and its live revision remains at V1 until separately published. |
| Save a public document in one store locale and refer to it before approval or from another store | Review blocks publication. Requests to the document route return 404. |
| Approve and publish a same-scope document with storefront policy | The shopper sees its label and a local link. A signed-out request receives a 302 to the reviewed URL and a no-store response. A sibling store or disabled panel receives 404. |
| Approve a staff-only document and publish a same-scope profile with that pin | The pin is visible to staff. The public panel omits it and its direct module route returns 404. |
| Revoke the published storefront version after warming the product page | The old Magento link returns 404 even if a previous page still contains it. After cache refresh the link is absent. The product still displays its approved warning and contacts. |

Use the following services in an isolated Magento integration fixture.

- `Library::saveVersion($kind, $itemId, $expected, $fields, $actorId)` returns the pinned version ID. A new entry uses `0, 0`. An update uses `item_id` and `version` from `Library::version($previousVersionId)`.
- Manufacturer and responsible person fields are `label`, `name`, `address`, `country`, `email`, and `source`. Document fields are `label`, `url`, `source`, `store_id`, and `policy` (`public` or `staff`). The document locale comes from the store view.
- `Library::approveDocument($versionId, $actorId)` and `Library::revokeDocument($versionId, $actorId, $reason)` record separate decisions.
- Profile fields `manufacturer_ref` and `responsible_ref` are decimal strings. `document_refs` is a comma-separated string of pinned version IDs. Save and publish via the normal profile workflow.
- `ProfileImpact::preview($newVersionId, $page)` returns each candidate profile's current `revision`, `live_revision`, and version pins. `ProfileImpact::stage($newVersionId, [$profileId => $expectedRevision], $actorId)` returns the draft count. Compare the latest and live revision pointers and inspect the captured fields with the profile records service.
