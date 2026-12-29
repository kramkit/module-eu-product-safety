<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model;

use KramKit\EuProductSafety\Model\Library\Library;

class Coverage
{
    public function __construct(
        private readonly Scope $scope,
        private readonly Catalog $catalog,
        private readonly Records $records,
        private readonly Offer $offer,
        private readonly Markets $markets,
        private readonly Review $review,
        private readonly Library $library,
        private readonly Exclusions $exclusions
    ) {
    }

    /** Read current values in batches. A reviewed exclusion never removes findings or changes a public offer. */
    public function page(int $storeId, array $products, ?string $reviewDay = null): array
    {
        $parents = array_filter($products, static fn ($p) => in_array($p['type'], ['bundle', 'configurable'], true));
        $children = $this->catalog->children($storeId, array_keys($parents));
        $all = $products;
        foreach ($children as $group) {
            $all += $group;
        }
        $offers = $this->records->offers($storeId, array_keys($all));
        $exceptions = $this->exclusions->rows($storeId, array_keys($all));
        $sourceGroups = [];
        foreach ($offers as $id => $row) {
            $source = (int)($row['content']['source_store'] ?? 0);
            if ($source) {
                $sourceGroups[$source][$id] = $all[$id];
            }
        }
        $digests = [];
        foreach ($sourceGroups as $source => $items) {
            $digests += $this->review->sources($source, $items);
        }
        $enabled = $this->scope->enabled($storeId);
        $locale = $this->scope->locale($storeId);
        $policy = $this->scope->policy($storeId);
        $today = $reviewDay ?? $this->exclusions->today();
        $references = [];
        foreach ($offers as $entry) {
            $refs = $entry['content']['document_refs'] ?? '';
            if ($refs !== '') {
                $references[$refs] = $refs;
            }
        }
        $documentIssues = $references
            ? $this->library->checkSets(array_values($references), $storeId, $locale) : [];
        $languageIssues = $result = [];
        foreach ($all as $id => $product) {
            $entry = $offers[$id] ?? null;
            $content = $entry['content'] ?? null;
            $issues = $this->offer->audit($product, $content, $locale, $enabled);
            if ($content) {
                $languages = $content['languages'] ?? '';
                $languageIssues[$languages] ??= $this->markets->gaps($policy, $languages);
                array_push($issues, ...$languageIssues[$languages]);
                $refs = $content['document_refs'] ?? '';
                if ($refs !== '' && ($documentIssues[$refs] ?? true)) {
                    $issues[] = 'review_documents';
                }
                if (!empty($content['source_store'])
                    && (empty($digests[$id]) || $digests[$id] !== ($content['source_digest'] ?? ''))
                ) {
                    $issues[] = 'translation_outdated';
                }
            }
            $exception = $exceptions[$id] ?? null;
            $excluded = $exception && $exception['sku'] === $product['sku'] && $exception['until_date'] >= $today;
            if ($exception && !$excluded) {
                $issues[] = 'review_exclusion';
            }
            $result[$id] = [
                'product' => $product, 'issues' => $issues, 'excluded' => $excluded, 'exception' => $exception,
                'profile' => $entry ? (int)$entry['profile_id'] : null,
                'revision' => $entry ? (int)$entry['revision'] : null,
                'components' => [],
            ];
        }
        foreach ($parents as $id => $product) {
            if (empty($children[$id])) {
                $result[$id]['issues'][] = 'no_available_components';
            }
            foreach ($children[$id] ?? [] as $childId => $child) {
                if ($result[$childId]['issues'] && !$result[$childId]['excluded']) {
                    $result[$id]['components'][] = $child['sku'];
                }
            }
            if ($result[$id]['components']) {
                $result[$id]['issues'][] = 'review_components';
            }
        }
        return array_intersect_key($result, $products);
    }

    public function message(string $code): string
    {
        return (string)match ($code) {
            'panel_disabled' => __('Display is off'),
            'unpublished' => __('No published profile'),
            'sku_changed', 'type_changed' => __('Product identity changed'),
            'locale_changed' => __('Store language changed'),
            'review_catalog_change' => __('Review name or photo'),
            'review_documents' => __('Review document access'),
            'translation_outdated' => __('Source warning changed or unavailable'),
            'review_exclusion' => __('Exclusion expired or SKU changed'),
            'review_components' => __('Review linked products'),
            'no_available_components' => __('No enabled components on this website'),
            'invalid_destination_policy', 'invalid_languages' => __('Check language policy'),
            default => str_starts_with($code, 'language_missing_')
                ? __('Missing reviewed language %1', str_replace('_', ' / ', substr($code, 17)))
                : $this->offer->message($code),
        };
    }
}
