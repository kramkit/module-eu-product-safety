<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;

class Catalog
{
    /**
     * @param CollectionFactory $collections
     * @param ResourceConnection $resource
     * @param Inventory $inventory
     * @param Scope $scope
     */
    public function __construct(
        private readonly CollectionFactory $collections,
        private readonly ResourceConnection $resource,
        private readonly Inventory $inventory,
        private readonly Scope $scope
    ) {
    }

    /**
     * Constrain catalog reads to the selected website and evaluate store-specific values.
     *
     * @param int $storeId
     */
    private function collection(int $storeId): Collection
    {
        $store = $this->scope->store($storeId);
        return $this->collections->create()->setStoreId($storeId)
            ->addWebsiteFilter([(int)$store->getWebsiteId()])
            ->addAttributeToSelect(['name', 'image', 'status', 'visibility']);
    }

    /**
     * Match exact SKUs even on case-insensitive databases and preserve the input order.
     *
     * @param int $storeId
     * @param array $items
     */
    public function resolve(
        int $storeId,
        array $items,
        array $modes = [],
        bool $readCategories = false
    ): array {
        if (!$items) {
            return [];
        }
        $found = [];
        $products = $this->collection($storeId)->addAttributeToFilter('sku', ['in' => array_column($items, 'sku')]);
        if ($modes) {
            $products->addAttributeToSelect(array_keys($modes));
        }
        if ($readCategories) {
            $products->load()->addCategoryIds();
        }
        foreach ($products as $product) {
            $row = $this->identity($product);
            if ($readCategories) {
                $row['categories'] = array_map('strval', $product->getCategoryIds());
            }
            foreach ($modes as $code => $mode) {
                $value = (string)$product->getData($code);
                $row['attributes'][$code] = $mode === 'multiselect' ? explode(',', $value) : [$value];
            }
            $found[$product->getData('sku')] = $row;
        }
        $products->clear();
        $hidden = array_filter($found, static fn ($row) => !$row['visible'] && $row['type'] === 'simple');
        if ($hidden) {
            $linked = $this->linked($storeId, array_column($hidden, 'id'));
            foreach ($hidden as $sku => $identity) {
                if (isset($linked[$identity['id']])) {
                    $found[$sku]['linked'] = true;
                }
            }
        }
        foreach ($items as &$row) {
            $row += $found[$row['sku']] ?? ['id' => 0];
        }
        return $items;
    }

    /**
     * Advance by entity ID without an expensive count or increasing offsets.
     *
     * @param int $storeId
     * @param string|null $sku
     */
    public function pages(int $storeId, ?string $sku): \Generator
    {
        if ($sku !== null) {
            $product = $this->resolve($storeId, [['sku' => $sku]])[0];
            if ($product['id'] && $product['enabled'] && ($product['visible'] || !empty($product['linked']))) {
                yield [$product['id'] => $product];
            }
            return;
        }
        yield from $this->inventory->scan($storeId, 0, 'all', 1250);
    }

    /**
     * Capture the product data used during review and subsequent drift checks.
     *
     * @param Product $product
     */
    public function identity(Product $product): array
    {
        return [
            'id' => (int)$product->getId(),
            'sku' => (string)$product->getData('sku'),
            'name' => (string)$product->getName(),
            'type' => (string)$product->getTypeId(),
            'image' => (string)$product->getData('image'),
            'enabled' => (int)$product->getStatus() === Status::STATUS_ENABLED,
            'visible' => (int)$product->getVisibility() > Visibility::VISIBILITY_NOT_VISIBLE,
        ];
    }

    /**
     * Permit individually hidden components only through a visible parent in this website.
     *
     * @param int $storeId
     * @param array $ids
     */
    private function linked(int $storeId, array $ids): array
    {
        $db = $this->resource->getConnection();
        $pairs = $db->fetchAll($db->select()->from($this->resource->getTableName('catalog_product_relation'))
            ->where('child_id IN (?)', $ids));
        if (!$pairs) {
            return [];
        }
        $parents = $this->collection($storeId)
            ->addAttributeToFilter('entity_id', ['in' => array_column($pairs, 'parent_id')])
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToFilter('visibility', ['in' => [2, 3, 4]])
            ->addAttributeToFilter('type_id', ['in' => ['configurable', 'bundle']]);
        $allowed = array_flip($parents->getAllIds());
        $result = [];
        foreach ($pairs as $pair) {
            if (isset($allowed[$pair['parent_id']])) {
                $result[$pair['child_id']] = true;
            }
        }
        return $result;
    }

    /**
     * Load only enabled children assigned to the requested website, grouped by parent.
     *
     * @param int $storeId
     * @param array $parents
     */
    public function children(int $storeId, array $parents): array
    {
        if (!$parents) {
            return [];
        }
        $db = $this->resource->getConnection();
        $pairs = $db->fetchAll($db->select()->from($this->resource->getTableName('catalog_product_relation'))
            ->where('parent_id IN (?)', $parents));
        if (!$pairs) {
            return [];
        }
        $children = $this->collection($storeId)
            ->addAttributeToFilter('entity_id', ['in' => array_unique(array_column($pairs, 'child_id'))])
            ->addAttributeToFilter('status', Status::STATUS_ENABLED);
        $identities = [];
        foreach ($children as $product) {
            $identities[$product->getId()] = $this->identity($product) + ['linked' => true];
        }
        $result = [];
        foreach ($pairs as $pair) {
            $id = $pair['child_id'];
            if (isset($identities[$id])) {
                $result[$pair['parent_id']][$id] = $identities[$id];
            }
        }
        return $result;
    }

    /**
     * Associate the store's actual configurable values or bundle selection IDs with child panels.
     *
     * @param int $id
     * @param string $type
     */
    public function selections(int $id, string $type): array
    {
        $db = $this->resource->getConnection();
        $map = [];
        if ($type === 'bundle') {
            $query = $db->select()->from($this->resource->getTableName('catalog_product_bundle_selection'),
                ['selection_id', 'product_id'])->where('parent_product_id = ?', $id);
            foreach ($db->fetchAll($query) as $row) {
                $map[$row['product_id']][] = (string)$row['selection_id'];
            }
        } elseif ($type === 'configurable') {
            $query = $db->select()->from(['s' => $this->resource->getTableName('catalog_product_super_link')],
                ['product_id'])->joinInner(
                    ['a' => $this->resource->getTableName('catalog_product_super_attribute')],
                    'a.product_id = s.parent_id',
                    ['attribute_id']
                )->joinInner(
                    ['v' => $this->resource->getTableName('catalog_product_entity_int')],
                    'v.entity_id = s.product_id AND v.attribute_id = a.attribute_id AND v.store_id = 0',
                    ['value']
                )->where('s.parent_id = ?', $id);
            foreach ($db->fetchAll($query) as $row) {
                $map[$row['product_id']][$row['attribute_id']] = (string)$row['value'];
            }
        }
        return $map;
    }

    /**
     * Filter in SQL before pagination. An exact search may also locate a hidden component.
     *
     * @param int $storeId
     * @param string $sku
     * @param string $filter
     * @param int $cursor
     */
    public function window(int $storeId, string $sku, string $filter, int $cursor): array
    {
        if ($sku !== '') {
            $row = $this->resolve($storeId, [['sku' => $sku]])[0];
            return $row['id'] ? [$row['id'] => $row] : [];
        }
        $page = [];
        foreach ($this->inventory->scan($storeId, $cursor, $filter, 100) as $rows) {
            $page += $rows;
            if (count($page) >= 51) {
                break;
            }
        }
        return array_slice($page, 0, 51, true);
    }
}
