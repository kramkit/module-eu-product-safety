<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Import;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\ResourceModel\Product;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Exception\LocalizedException;

class CatalogFacts
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly MetadataPool $metadata,
        private readonly Product $product
    ) {
    }

    public function attributeModes(array $rules): array
    {
        $modes = [];
        foreach (array_unique(array_column(Rules::conditions($rules), 'attribute')) as $code) {
            $attribute = $this->product->getAttribute($code);
            $mode = $attribute ? $attribute->getFrontendInput() : null;
            if (!in_array($mode, ['text', 'select', 'multiselect'], true)) {
                throw new LocalizedException(__('Use a text, select or multiselect product attribute for %1.', $code));
            }
            $modes[$code] = $mode;
        }
        return $modes;
    }

    /** Parent relations are needed only for rules that reference a parent SKU. */
    public function parents(array $ids, int $websiteId): array
    {
        $facts = [];
        if ($ids) {
            $db = $this->resource->getConnection();
            $linkField = $db->quoteIdentifier($this->metadata->getMetadata(ProductInterface::class)->getLinkField());
            $query = $db->select()->from(
                ['r' => $this->resource->getTableName('catalog_product_relation')],
                ['child_id']
            )->joinInner(
                ['p' => $this->resource->getTableName('catalog_product_entity')],
                'p.' . $linkField . ' = r.parent_id',
                ['sku']
            )->joinInner(
                ['w' => $this->resource->getTableName('catalog_product_website')],
                'p.entity_id = w.product_id',
                []
            )->where('r.child_id IN (?)', $ids)->where('w.website_id = ?', $websiteId);
            foreach ($db->fetchAll($query) as $row) {
                $facts[(int)$row['child_id']]['parents'][] = $row['sku'];
            }
        }
        return $facts;
    }
}
