<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model;

use KramKit\EuProductSafety\Model\Library\Library;
use KramKit\EuProductSafety\Model\Library\References;
use Magento\Catalog\Model\Product;
use Magento\Framework\View\Element\Block\ArgumentInterface;

/** Shared read path for catalog pages and GraphQL. Never expose a snapshot or a private library location. */
class Reader implements ArgumentInterface
{
    public function __construct(
        private readonly Scope $scope,
        private readonly Catalog $catalog,
        private readonly Records $records,
        private readonly Offer $offer,
        private readonly Library $library
    ) {
    }

    /** Look up only the exact product, without inheriting from a parent or another store. */
    public function read(Product $product, int $storeId): array
    {
        return $this->groups([$product], $storeId, false)[$product->getId()]['panel'] ?? [];
    }

    /**
     * Load product panels in a single offer lookup and apply document access in bulk.
     *
     * @param iterable<Product> $products
     * @param int $storeId
     * @param bool $includeChildren
     */
    public function groups(iterable $products, int $storeId, bool $includeChildren = true): array
    {
        if (!$this->scope->enabled($storeId)) {
            return [];
        }
        $roots = $parents = [];
        foreach ($products as $product) {
            $id = (int)$product->getId();
            $roots[$id] = $this->catalog->identity($product);
            if ($includeChildren && in_array($roots[$id]['type'], ['bundle', 'configurable'], true)) {
                $parents[] = $id;
            }
        }
        $children = $this->catalog->children($storeId, $parents);
        $all = $roots;
        foreach ($children as $items) {
            $all += $items;
        }
        $locale = $this->scope->locale($storeId);
        $panels = $references = $ids = $groups = [];
        foreach ($this->records->offers($storeId, array_keys($all)) as $id => $row) {
            $content = $row['content'];
            $panel = $this->offer->panel($all[$id], $content, $locale);
            if ($panel) {
                $panels[$id] = $panel + ['pictogram' => '', 'documents' => []];
                $references[$id] = References::documentIds($content['document_refs'] ?? '');
                foreach ($references[$id] as $ref) {
                    $ids[$ref] = $ref;
                }
            }
        }
        if ($ids) {
            $documents = $this->library->publicDocuments(array_values($ids), $storeId, $locale);
            foreach ($references as $id => $refs) {
                foreach ($refs as $ref) {
                    if (isset($documents[$ref])) {
                        $panels[$id]['documents'][] = $documents[$ref];
                    }
                }
            }
        }
        foreach ($roots as $id => $root) {
            $group = ['panel' => $panels[$id] ?? null, 'components' => []];
            foreach ($children[$id] ?? [] as $childId => $child) {
                if (isset($panels[$childId])) {
                    $group['components'][$childId] = ['name' => $child['name'], 'panel' => $panels[$childId]];
                }
            }
            if ($group['panel'] || $group['components']) {
                $groups[$id] = $group;
            }
        }
        return $groups;
    }

    /** Keep option keys out of the public API. Only the product form needs them. */
    public function detail(Product $product, int $storeId): array
    {
        $id = (int)$product->getId();
        $group = $this->groups([$product], $storeId)[$id] ?? [];
        if (!empty($group['components'])) {
            $map = $this->catalog->selections($id, (string)$product->getTypeId());
            foreach ($group['components'] as $childId => &$component) {
                $component['options'] = $map[$childId] ?? [];
            }
        }
        return $group;
    }
}
