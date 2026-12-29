<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Eav\Model\Config;
use Magento\Framework\App\ResourceConnection;

/** Keyset scan of the Magento Open Source product tables. Never count or hydrate the remaining catalog. */
class Inventory
{
    public function __construct(
        private readonly Config $attributes,
        private readonly ResourceConnection $resource,
        private readonly Scope $scope
    ) {
    }

    /** Scan website membership first, then resolve only the four attributes needed for coverage. */
    public function scan(int $storeId, int $cursor = 0, string $filter = 'all', int $size = 500): \Generator
    {
        foreach ($this->batches($storeId, $cursor, $filter, $size) as $page) {
            if ($page) {
                yield $page;
            }
        }
    }

    /** Checkpoint even a batch of entirely disabled or individually hidden products. */
    public function batches(
        int $storeId,
        int $cursor,
        string $filter,
        int $size,
        ?int $ceiling = null,
        ?int $identifierAttribute = null,
        string $skuPrefix = ''
    ): \Generator {
        $website = (int)$this->scope->store($storeId)->getWebsiteId();
        $db = $this->resource->getConnection();
        $select = $db->select()->from(['w' => $this->resource->getTableName('catalog_product_website')], [])
            ->joinInner(
                ['p' => $this->resource->getTableName('catalog_product_entity')],
                'p.entity_id = w.product_id',
                ['id' => 'entity_id', 'sku', 'type' => 'type_id']
            )->where('w.website_id = ?', $website)->order('w.product_id ASC')->limit($size);
        if ($filter === 'missing' || $filter === 'published' || $filter === 'exceptions') {
            $suffix = $filter === 'exceptions' ? 'exception' : 'offer';
            $select->joinLeft(
                ['s' => $this->resource->getTableName('kramkit_safety_' . $suffix)],
                's.product_id = w.product_id AND s.store_id = ' . $storeId,
                []
            )->where($filter === 'missing' ? 's.product_id IS NULL' : 's.product_id IS NOT NULL');
        }
        if ($ceiling !== null) {
            $select->where('w.product_id <= ?', $ceiling);
        }
        if ($skuPrefix !== '') {
            $select->where('p.sku LIKE ?', addcslashes($skuPrefix, '\\\\%_') . '%')
                ->where('LEFT(BINARY p.sku, ' . strlen($skuPrefix) . ') = ?', $skuPrefix);
        }
        $fields = [];
        foreach (['int' => ['status', 'visibility'], 'varchar' => ['name', 'image']] as $backend => $codes) {
            foreach ($codes as $code) {
                $fields[$backend][(int)$this->attributes->getAttribute(Product::ENTITY, $code)->getId()] = $code;
            }
        }
        if ($identifierAttribute !== null) {
            $fields['varchar'][$identifierAttribute] = 'public_id';
        }
        do {
            $query = clone $select;
            $rows = $db->fetchAssoc($query->where('w.product_id > ?', $cursor));
            if (!$rows) {
                break;
            }
            $cursor = (int)array_key_last($rows);
            $ids = array_keys($rows);
            foreach ($fields as $backend => $map) {
                $values = $db->select()->from(
                    $this->resource->getTableName('catalog_product_entity_' . $backend),
                    ['entity_id', 'attribute_id', 'value']
                )->where('entity_id IN (?)', $ids)
                    ->where('attribute_id IN (?)', array_keys($map))
                    ->where('store_id IN (?)', [0, $storeId])->order('store_id ASC');
                foreach ($db->fetchAll($values) as $value) {
                    $rows[$value['entity_id']][$map[$value['attribute_id']]] = $value['value'];
                }
            }
            $page = [];
            foreach ($rows as $id => $row) {
                if ((int)($row['status'] ?? 0) !== Status::STATUS_ENABLED
                    || (int)($row['visibility'] ?? 0) <= Visibility::VISIBILITY_NOT_VISIBLE
                ) {
                    continue;
                }
                $page[$id] = [
                    'id' => (int)$id, 'sku' => (string)$row['sku'], 'name' => (string)($row['name'] ?? ''),
                    'type' => (string)$row['type'], 'image' => (string)($row['image'] ?? ''),
                    'enabled' => true, 'visible' => true,
                ];
                if ($identifierAttribute !== null) {
                    $page[$id]['public_id'] = (string)($row['public_id'] ?? '');
                }
            }
            yield $cursor => $page;
        } while (count($rows) === $size);
    }
}
