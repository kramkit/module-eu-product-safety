<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\DateTime;

class Exclusions
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly DateTime $clock,
        private readonly Catalog $catalog
    ) {
    }

    public function rows(int $storeId, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll($db->select()->from($this->resource->getTableName('kramkit_safety_exception'))
            ->where('store_id = ?', $storeId)->where('product_id IN (?)', $ids));
        return array_column($rows, null, 'product_id');
    }

    public function today(): string
    {
        return $this->clock->gmtDate('Y-m-d');
    }

    public function save(
        int $storeId,
        int $productId,
        string $sku,
        int $expected,
        int $actorId,
        string $reason,
        string $until
    ): void {
        $product = $this->catalog->resolve($storeId, [['sku' => $sku]])[0];
        $until = trim($until);
        $reason = trim($reason);
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $until, new \DateTimeZone('UTC'));
        if ($actorId <= 0 || $productId <= 0 || $product['id'] !== $productId) {
            throw new LocalizedException(__('Check the product and store view again.'));
        }
        if (!$day || $day->format('Y-m-d') !== $until || $until < $this->today()
            || $reason === '' || mb_strlen($reason) > 500
        ) {
            throw new LocalizedException(__('Enter a reason and an expiry date on or after today in UTC.'));
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_safety_exception');
        $row = [
            'store_id' => $storeId, 'product_id' => $productId, 'sku' => $sku, 'revision' => $expected + 1,
            'actor_id' => $actorId, 'reason' => $reason, 'until_date' => $until,
        ];
        if ($expected === 0) {
            $db->insert($table, $row);
        } elseif (!$db->update($table, $row, [
            'store_id = ?' => $storeId, 'product_id = ?' => $productId, 'revision = ?' => $expected,
        ])) {
            throw new LocalizedException(__('The review changed. Reload the product.'));
        }
    }
}
