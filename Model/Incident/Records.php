<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Incident;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;

class Records
{
    public const PAGE_SIZE = 25;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Json $json
    ) {
    }

    public function db(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    public function table(string $suffix = ''): string
    {
        return $this->resource->getTableName('kramkit_safety_case' . $suffix);
    }

    public function listing(int $page): array
    {
        return $this->db()->fetchAll($this->db()->select()->from($this->table(), [
            'case_id', 'title', 'mode', 'status', 'store_id', 'revision',
        ])->order('case_id DESC')->limit(self::PAGE_SIZE + 1, ($page - 1) * self::PAGE_SIZE));
    }

    public function head(int $id, bool $lock = false): array
    {
        $select = $this->db()->select()->from($this->table())->where('case_id = ?', $id);
        if ($lock) {
            $select->forUpdate(true);
        }
        $row = $this->db()->fetchRow($select);
        if (!$row) {
            throw new LocalizedException(__('This incident case could not be found.'));
        }
        $row['scope'] = $this->json->unserialize($row['scope']);
        return $row;
    }

    public function create(array $data): int
    {
        $db = $this->db();
        $db->insert($this->table(), ['status' => 'open', 'revision' => 1] + $data);
        return (int)$db->lastInsertId();
    }

    public function update(int $id, array $data): void
    {
        $this->db()->update($this->table(), $data, ['case_id = ?' => $id]);
    }

    public function delete(int $id): void
    {
        $this->db()->delete($this->table(), ['case_id = ?' => $id]);
    }

    public function events(int $id, int $page): array
    {
        return $this->db()->fetchAll($this->db()->select()->from($this->table('_event'))
            ->where('case_id = ?', $id)->order('revision DESC')
            ->limit(self::PAGE_SIZE + 1, ($page - 1) * self::PAGE_SIZE));
    }

    public function record(int $id, int $revision, int $actor, string $action, string $detail = ''): void
    {
        $this->db()->insert($this->table('_event'), [
            'case_id' => $id,
            'revision' => $revision,
            'actor_id' => $actor,
            'action' => $action,
            'detail' => $detail,
        ]);
    }

    public function evidence(int $id): array
    {
        return $this->db()->fetchAssoc($this->db()->select()->from($this->table('_evidence'), [
            'evidence_id', 'kind', 'reference',
        ])->where('case_id = ?', $id)->order('evidence_id DESC'));
    }

    public function addEvidence(int $id, string $kind, string $reference): int
    {
        $db = $this->db();
        $db->insert($this->table('_evidence'), ['case_id' => $id, 'kind' => $kind, 'reference' => $reference]);
        return (int)$db->lastInsertId();
    }

    public function assessments(int $id): array
    {
        return $this->db()->fetchAssoc($this->db()->select()->from($this->table('_item'), [
            'item_id', 'order_id', 'product_id', 'sku', 'evidence_id', 'decision',
            'affected_qty', 'lots', 'remedy', 'remedy_type', 'remedy_evidence_id',
        ])->where('case_id = ?', $id)->order('item_id ASC'));
    }

    public function saveAssessment(int $id, int $itemId, array $data): void
    {
        $this->db()->insertOnDuplicate($this->table('_item'), ['case_id' => $id, 'item_id' => $itemId] + $data, array_keys($data));
    }

    public function clearAssessment(int $id, int $itemId): void
    {
        $this->db()->delete($this->table('_item'), ['case_id = ?' => $id, 'item_id = ?' => $itemId]);
    }

    public function saveRemedy(int $id, int $itemId, array $data): void
    {
        $this->db()->update($this->table('_item'), $data, ['case_id = ?' => $id, 'item_id = ?' => $itemId]);
    }

    public function notices(int $id): array
    {
        $notices = $this->db()->fetchAssoc($this->db()->select()->from($this->table('_notice'), [
            'locale', 'author_id', 'approval_revision', 'image_evidence_id', 'content',
        ])->where('case_id = ?', $id));
        foreach ($notices as &$notice) {
            $notice['content'] = $this->json->unserialize($notice['content']);
        }
        return $notices;
    }

    public function saveNotice(int $id, string $locale, array $data): void
    {
        $this->db()->insertOnDuplicate($this->table('_notice'), ['case_id' => $id, 'locale' => $locale] + $data, array_keys($data));
    }

    public function setApproval(int $id, string $locale, ?int $revision): void
    {
        $this->db()->update($this->table('_notice'), ['approval_revision' => $revision], [
            'case_id = ?' => $id, 'locale = ?' => $locale,
        ]);
    }

    public function salesRows(array $head, string $nextDay, int $limit): array
    {
        $db = $this->resource->getConnection('sales');
        $productIds = array_column($head['scope']['products'], 'product_id');
        return $db->fetchAssoc($db->select()->from(
            ['item' => $this->resource->getTableName('sales_order_item', 'sales')],
            ['item_id', 'order_id', 'product_id', 'parent_item_id', 'sku', 'qty_ordered']
        )->joinInner(
            ['sales' => $this->resource->getTableName('sales_order', 'sales')],
            'sales.entity_id = item.order_id',
            ['order_date' => 'created_at', 'order_state' => 'state']
        )->where('sales.store_id = ?', (int)$head['store_id'])
            ->where('sales.created_at >= ?', $head['from_date'] . ' 00:00:00')
            ->where('sales.created_at < ?', $nextDay . ' 00:00:00')
            ->where('item.product_id IN (?)', $productIds)
            ->where('item.qty_ordered > 0')
            ->order('item.item_id ASC')->limit($limit));
    }
}
