<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Import;

use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Config;
use Magento\Framework\App\ResourceConnection;

class Choices
{
    public function __construct(
        private readonly Config $config,
        private readonly ResourceConnection $resource
    ) {
    }

    /** Resolve field and profile labels only on the authoring screen. Do not read product values. */
    public function options(): array
    {
        $db = $this->resource->getConnection();
        $select = $db->select()->from($this->resource->getTableName('eav_attribute'), [
            'attribute_code', 'frontend_label', 'frontend_input', 'backend_type', 'backend_model', 'is_user_defined',
        ])->where('entity_type_id = ?', (int)$this->config->getEntityType(Product::ENTITY)->getId())
            ->where('frontend_input IN (?)', ['text', 'select', 'multiselect'])
            ->where('is_user_defined = 1 OR attribute_code IN (?)', ['manufacturer', 'brand'])
            ->order(['frontend_label ASC', 'attribute_code ASC']);
        $fields = $identifiers = [];
        foreach ($db->fetchAll($select) as $field) {
            $code = $field['attribute_code'];
            $fields[$code] = (string)($field['frontend_label'] ?: $code) . ' (' . $code . ')';
            if ($field['frontend_input'] === 'text' && $field['backend_type'] === 'varchar'
                && !$field['backend_model'] && $field['is_user_defined']
            ) {
                $identifiers[$code] = $fields[$code];
            }
        }
        $profiles = $db->select()->from($this->resource->getTableName('kramkit_safety_profile'), [
            'profile_id', 'store_id', 'label', 'revision',
        ])->order('profile_id DESC')->limit(500);
        return ['fields' => $fields, 'identifiers' => $identifiers, 'profiles' => $db->fetchAll($profiles)];
    }
}
