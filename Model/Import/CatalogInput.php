<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Import;

use KramKit\EuProductSafety\Model\Inventory;
use KramKit\EuProductSafety\Model\ProfileInput;
use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Config;
use Magento\Framework\Exception\LocalizedException;

/** Capture the same bounded input as a CSV without writing an intermediate file. */
class CatalogInput
{
    public function __construct(
        private readonly Config $config,
        private readonly Inventory $inventory,
        private readonly ProfileInput $input
    ) {
    }

    /** Never substitute an internal SKU or product name for a missing public identifier. */
    public function capture(int $storeId, string $attribute, string $prefix): array
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,59}$/D', $attribute)
            || mb_strlen($prefix) > 64 || !mb_check_encoding($prefix, 'UTF-8') || preg_match('/\p{Cc}/u', $prefix)
        ) {
            throw new LocalizedException(__('Check the identifier attribute and SKU prefix.'));
        }
        $field = $this->config->getAttribute(Product::ENTITY, $attribute);
        if (!$field->getId() || !$field->getIsUserDefined() || $field->getFrontendInput() !== 'text'
            || $field->getBackendType() !== 'varchar' || $field->getBackendModel()
        ) {
            throw new LocalizedException(__('Choose a plain custom text attribute containing public product IDs.'));
        }
        $hash = hash_init('sha256');
        $rows = [];
        $pages = $this->inventory->batches($storeId, 0, 'all', 1000, null, (int)$field->getId(), $prefix);
        foreach ($pages as $page) {
            foreach ($page as $product) {
                if (count($rows) >= 10000) {
                    throw new LocalizedException(__('More than 10,000 products match. Narrow the SKU prefix or use CSV.'));
                }
                $sku = $product['sku'];
                $identifier = $product['public_id'];
                $issue = null;
                $pair = Csv::pair($sku, $identifier);
                hash_update($hash, $pair . "\n");
                try {
                    [$item] = $this->input->items($pair);
                    if ($item['sku'] !== $sku || $item['identifier'] !== $identifier) {
                        $issue = 'invalid_sku_or_identifier';
                    }
                } catch (\InvalidArgumentException) {
                    $issue = 'invalid_sku_or_identifier';
                }
                $rows[] = [
                    'row_number' => count($rows) + 2,
                    'sku' => $sku,
                    'identifier' => $issue ? '' : $identifier,
                    'sku_key' => hash('sha256', mb_convert_case($sku, MB_CASE_FOLD, 'UTF-8')),
                    'issue' => $issue,
                ];
            }
        }
        if (!$rows) {
            throw new LocalizedException(__('No enabled, visible products match this store and SKU prefix.'));
        }
        return ['digest' => hash_final($hash), 'rows' => $rows];
    }
}
