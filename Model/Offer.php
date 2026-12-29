<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model;

/** The only fields that may cross from a private review into the storefront read model. */
class Offer
{
    private const PUBLIC_FIELDS = [
        'manufacturer_name', 'manufacturer_address', 'manufacturer_country', 'manufacturer_email',
        'responsible_name', 'responsible_address', 'responsible_country', 'responsible_email',
        'product_type', 'warnings', 'pictogram'
    ];

    /**
     * Select safe public content and retain the catalog values used to detect later changes.
     *
     * @param array $snapshot
     * @param array $product
     */
    public function project(array $snapshot, array $product): array
    {
        return [
            'locale' => $snapshot['locale'],
            'type' => $product['type'],
            'document_refs' => $snapshot['fields']['document_refs'] ?? '',
            'languages' => $snapshot['fields']['languages'] ?? '',
            'source_store' => (int)($snapshot['fields']['source_store'] ?? 0),
            'source_digest' => $snapshot['sources'][$product['id']] ?? '',
            'sku' => $product['sku'],
            'name' => $product['name'],
            'image' => $product['image'],
            'panel' => ['identifier' => $product['identifier']]
                + array_intersect_key($snapshot['fields'], array_flip(self::PUBLIC_FIELDS)),
        ];
    }

    /**
     * Identify unsupported or incomplete catalog records before publication.
     *
     * @param array $product
     */
    public function productIssues(array $product): array
    {
        if (!$product['id']) {
            return ['sku_not_on_website'];
        }
        $issues = [];
        if (!in_array($product['type'], ['simple', 'configurable', 'bundle'], true)) {
            $issues[] = 'unsupported_product_type';
        }
        if (!$product['enabled'] || (!$product['visible'] && empty($product['linked']))) {
            $issues[] = 'disabled_or_hidden';
        }
        if (trim($product['name']) === '') {
            $issues[] = 'missing_name';
        }
        if (in_array(trim($product['image']), ['', 'no_selection'], true)) {
            $issues[] = 'missing_base_image';
        }
        return $issues;
    }

    /**
     * Flag catalog changes for review even when a published warning can still be displayed.
     *
     * @param array $product
     * @param array|null $offer
     * @param string $locale
     * @param bool $enabled
     */
    public function audit(array $product, ?array $offer, string $locale, bool $enabled): array
    {
        $issues = $this->productIssues($product);
        if (!$enabled) {
            $issues[] = 'panel_disabled';
        }
        if (!$offer) {
            $issues[] = 'unpublished';
            return $issues;
        }
        if (($offer['type'] ?? 'simple') !== $product['type']) {
            $issues[] = 'type_changed';
        }
        if ($offer['sku'] !== $product['sku']) {
            $issues[] = 'sku_changed';
        }
        if ($offer['locale'] !== $locale) {
            $issues[] = 'locale_changed';
        }
        if ($offer['name'] !== $product['name'] || $offer['image'] !== $product['image']) {
            $issues[] = 'review_catalog_change';
        }
        return $issues;
    }

    /**
     * Withhold mismatched identities and locales while preserving warnings on gallery edits.
     *
     * @param array $product
     * @param array $offer
     * @param string $locale
     */
    public function panel(array $product, array $offer, string $locale): array
    {
        if ($product['type'] !== ($offer['type'] ?? 'simple')
            || $product['sku'] !== $offer['sku'] || $offer['locale'] !== $locale
        ) {
            return [];
        }
        return array_intersect_key($offer['panel'], array_flip([...self::PUBLIC_FIELDS, 'identifier']));
    }

    /**
     * Translate catalog issue codes for the review screen.
     *
     * @param string $code
     */
    public function message(string $code): string
    {
        return (string)match ($code) {
            'sku_not_on_website' => __('Check the exact SKU and its website assignment.'),
            'unsupported_product_type' => __('Use a simple, configurable or bundle product.'),
            'disabled_or_hidden' => __('Enable the product and check its visibility or parent link.'),
            'missing_name' => __('Enter a product name.'),
            'missing_base_image' => __('Assign a base image in this store view.'),
            default => __('Check the product in the catalog.'),
        };
    }
}
