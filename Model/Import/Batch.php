<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Import;

use KramKit\EuProductSafety\Model\Catalog;
use KramKit\EuProductSafety\Model\Offer;
use KramKit\EuProductSafety\Model\Records;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Api\Data\StoreInterface;

class Batch
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly Offer $offer,
        private readonly Records $records,
        private readonly CatalogFacts $facts,
        private readonly Rules $rules,
        private readonly Json $json
    ) {
    }

    public function check(StoreInterface $store, array $rules, array $rows, array $settings = []): array
    {
        $items = $productsBySku = [];
        foreach ($rows as $row) {
            if ($row['issue'] === null) {
                $items[] = ['sku' => $row['sku'], 'identifier' => $row['identifier']];
            }
        }
        $storeId = (int)$store->getId();
        $types = array_column(Rules::conditions($rules), 'type');
        $modes = $this->facts->attributeModes($rules);
        $identifierCode = $settings['catalog_attribute'] ?? null;
        if ($identifierCode !== null) {
            $modes[$identifierCode] = 'text';
        }
        $products = $this->catalog->resolve(
            $storeId,
            $items,
            $modes,
            in_array('category', $types, true)
        );
        $ids = array_values(array_filter(array_column($products, 'id')));
        $facts = in_array('parent', $types, true)
            ? $this->facts->parents($ids, (int)$store->getWebsiteId()) : [];
        $published = $this->records->offers($storeId, $ids);
        foreach ($products as $product) {
            $productsBySku[$product['sku']] = $product;
        }
        foreach ($rows as &$row) {
            $row['match_trace'] = $row['preserved_profile_id'] = null;
            $row['rule_position'] = $row['signature'] = null;
            if ($row['issue'] !== null) {
                continue;
            }
            $product = $productsBySku[$row['sku']];
            $id = $product['id'];
            $context = $product + ($facts[$id] ?? []) + ['categories' => [], 'parents' => [], 'attributes' => []];
            $decision = $this->rules->evaluate($rules, $context, (string)$store->getCode());
            $matching = $decision['winners'];
            if ($id) {
                $row['match_trace'] = $this->json->serialize($decision['trace']);
            }
            // Do not persist raw custom attribute values or unrelated category memberships.
            unset($product['attributes'], $product['categories']);
            if (isset($published[$id]) && !empty($settings['preserve'])) {
                $owner = (int)$published[$id]['profile_id'];
                $row['preserved_profile_id'] = $owner;
                $row['signature'] = hash('sha256', $this->json->serialize([
                    'preserved', $id, $product['sku'], $owner, (int)$published[$id]['revision'],
                ]));
                continue;
            }
            if ($identifierCode !== null && $id && (
                ($context['attributes'][$identifierCode][0] ?? '') !== $row['identifier'] || !$product['visible']
            )) {
                $row['issue'] = 'catalog_identifier_or_visibility_changed';
                continue;
            }
            $issues = $this->offer->productIssues($product);
            if ($issues) {
                $row['issue'] = mb_substr(implode(', ', $issues), 0, 255, 'UTF-8');
                continue;
            }
            if (isset($published[$id])) {
                $row['issue'] = 'already_published: ' . (int)$published[$id]['profile_id'];
                continue;
            }
            if (count($matching) !== 1) {
                $row['issue'] = !$matching ? 'no_matching_rule' : 'rule_conflict: ' . implode(', ', array_map(
                    static fn (int $position): int => $position + 1,
                    $matching
                ));
                continue;
            }
            $row['rule_position'] = $matching[0];
            $evidence = [$product, $matching[0]];
            if (!empty($settings['trace'])) {
                $evidence[] = $decision['trace'];
            }
            $row['signature'] = hash('sha256', $this->json->serialize($evidence));
        }
        unset($row);
        return $rows;
    }
}
