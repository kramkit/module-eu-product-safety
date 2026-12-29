# Read published product safety with REST

Grant the Magento integration **Read Published Product Safety via API** (`KramKit_EuProductSafety::api`). Authenticate as that integration using your store's Magento REST authentication setup. Use the active store view code in the URL, for example `/rest/en_us/V1/`. Use the specific code even when querying the default storefront.

## Read one SKU

Send the exact, case-sensitive SKU in the `sku` query parameter. URL encoding preserves characters such as slash, comma, and plus in the SKU.

```sh
curl --get 'https://shop.example.com/rest/en_us/V1/kramkit/product-safety/product' \
  --header "Authorization: Bearer ${MAGENTO_ACCESS_TOKEN}" \
  --data-urlencode 'sku=LAMP/BLUE'
```

Use a signed Magento OAuth 1.0a request where standalone integration access tokens are disabled.

```json
{
  "sku": "LAMP/BLUE",
  "panel": {
    "identifier": "LAMP-BLUE-001",
    "product_type": "Desk lamp",
    "manufacturer_name": "Example Lighting",
    "manufacturer_address": "12 Rue des Fleurs, 75001 Paris",
    "manufacturer_country": "FR",
    "manufacturer_email": "safety@lighting.example.com",
    "warnings": "Use in a dry place.",
    "pictogram": "dry",
    "documents": [
      {
        "label": "Instructions",
        "url": "https://shop.example.com/en_us/kramkit_safety_document/document/view/id/7/"
      }
    ]
  },
  "components": []
}
```

## Read a batch

Magento's generated Swagger view can omit this array parameter. Use the repeated query keys below. The module validates each SKU and rejects scalar input.

Send between 1 and 50 entries as repeated `skus[]` query parameters. Each value represents one complete SKU, including any commas it contains.

```sh
curl --get 'https://shop.example.com/rest/en_us/V1/kramkit/product-safety/products' \
  --header "Authorization: Bearer ${MAGENTO_ACCESS_TOKEN}" \
  --data-urlencode 'skus%5B%5D=LAMP/BLUE' \
  --data-urlencode 'skus%5B%5D=KIT,A+B'
```

The batch returns a JSON array of the same product objects in the order of their first occurrence in the request. Use the returned `sku` to match your catalog entries. A batch with no available entries returns `[]`.

## Handle store scope and missing publications

The module reads currently published safety content for the URL's store view and locale on both routes. The product must be enabled, assigned to the store view's website, and visible individually. A product with no available content returns `404` on the single route and is omitted from a batch. This also applies when safety output is disabled for the store view. Invalid input returns `400`. Magento handles authentication and authorization errors and can reject unrecognized store codes before the endpoint runs.

A visible configurable product or bundle can contain `components` with their own `name` and `panel`. Match components by the public `panel.identifier`. When only components have published content, the product's `panel` field is omitted. A hidden component is eligible only within a visible parent. Responsible-person fields are optional.

Render merchant text as plain text, preserve line breaks, and keep warnings visible. Use approved document URLs as returned. Each link is checked again when opened. The [storefront and GraphQL guide](Channels.md) lists the pictogram values and their meanings.
