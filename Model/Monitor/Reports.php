<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Monitor;

use KramKit\EuProductSafety\Model\Digest\Settings;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;

class Reports
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Json $json,
        private readonly Settings $digestSettings
    ) {
    }

    /** All operations in one checkpoint use the same connection. */
    public function db(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    /** Resolve only module-owned tables. */
    private function table(string $suffix): string
    {
        return $this->resource->getTableName('kramkit_safety_' . $suffix);
    }

    /** Serialize creation per store, including the selection of the preceding complete run. */
    public function lockStore(int $storeId): void
    {
        $query = $this->db()->select()->from($this->resource->getTableName('store'), ['store_id'])
            ->where('store_id = ?', $storeId)->forUpdate();
        if (!$this->db()->fetchOne($query)) {
            throw new LocalizedException(__('Choose an available storefront store view.'));
        }
    }

    /** Capture an upper bound so a large ongoing import cannot prolong a scan indefinitely. */
    public function ceiling(int $website): int
    {
        $query = $this->db()->select()->from($this->resource->getTableName('catalog_product_website'), ['product_id'])
            ->where('website_id = ?', $website)->order('product_id DESC')->limit(1);
        return (int)$this->db()->fetchOne($query);
    }

    /** Get the active audit or latest completed baseline for one store. */
    public function latest(int $storeId, bool $active = false): ?array
    {
        $query = $this->db()->select()->from($this->table('run'))->where('store_id = ?', $storeId);
        if ($active) {
            $query->where('active_store = ?', $storeId);
        } else {
            $query->where('phase = ?', 'done');
        }
        $row = $this->db()->fetchRow($query->order('run_id DESC')->limit(1));
        return $row ? $this->decode($row) : null;
    }

    /** List the latest runs for the selected store only. */
    public function recent(int $storeId): array
    {
        $query = $this->db()->select()->from($this->table('run'))
            ->where('store_id = ?', $storeId)->where('phase != ?', 'purging')->order('run_id DESC')->limit(12);
        return array_map([$this, 'decode'], $this->db()->fetchAll($query));
    }

    /** Resolve a run using both scope and ID, with an optional checkpoint lock. */
    public function get(int $storeId, int $runId, bool $lock = false): array
    {
        $query = $this->db()->select()->from($this->table('run'))->where('run_id = ?', $runId)
            ->where('store_id = ?', $storeId)->where('phase != ?', 'purging')->forUpdate($lock);
        $row = $this->db()->fetchRow($query);
        if (!$row) {
            throw new LocalizedException(__('This audit is unavailable in the selected store view.'));
        }
        return $this->decode($row);
    }

    /** Rehydrate only module-generated values. */
    private function decode(array $row): array
    {
        unset($row['digest_authorization']);
        foreach (['context', 'summary'] as $key) {
            $row[$key] = $this->json->unserialize($row[$key]);
        }
        return $row;
    }

    /** Create the first resumable checkpoint. */
    public function create(array $data): int
    {
        foreach (['context', 'summary'] as $key) {
            $data[$key] = $this->json->serialize($data[$key]);
        }
        $this->db()->insert($this->table('run'), $data);
        return (int)$this->db()->lastInsertId($this->table('run'));
    }

    /** Record a whole page and its next cursor in the caller's transaction. */
    public function save(array $run, array $items): void
    {
        foreach (array_chunk($items, 100) as $rows) {
            $this->db()->insertMultiple($this->table('result'), $rows);
        }
        $data = [
            'cursor_id' => $run['cursor_id'],
            'phase' => $run['phase'],
            'active_store' => $run['active_store'],
            'ended_at' => $run['ended_at'],
            'summary' => $this->json->serialize($run['summary']),
        ];
        if ($run['phase'] === 'done' && $run['baseline_id']) {
            $authorization = $this->digestSettings->authorization((int)$run['store_id']);
            if ($authorization) {
                $data += [
                    'digest_status' => 'pending',
                    'digest_authorization' => $authorization['fingerprint'],
                    'digest_due_at' => $run['ended_at'],
                    'digest_updated_at' => $run['ended_at'],
                ];
            }
        }
        $this->db()->update($this->table('run'), $data, ['run_id = ?' => $run['run_id']]);
    }

    /** Compare only products that had unresolved findings or an exclusion in the baseline. */
    public function previous(int $baseline, array $ids): array
    {
        if (!$baseline || !$ids) {
            return [];
        }
        $query = $this->db()->select()->from($this->table('result'))
            ->where('run_id = ?', $baseline)->where('product_id IN (?)', $ids)
            ->where('outcome IN (?)', ['open', 'excluded']);
        return array_column($this->db()->fetchAll($query), null, 'product_id');
    }

    /** Walk a bounded baseline window. Missing rows in the current run have left the monitored scope. */
    public function departures(array $run, int $limit): array
    {
        $table = $this->table('result');
        $query = $this->db()->select()->from(['b' => $table], ['product_id', 'sku', 'issues', 'outcome'])
            ->joinLeft(
                ['c' => $table],
                'c.run_id = ' . (int)$run['run_id'] . ' AND c.product_id = b.product_id',
                ['present' => 'product_id']
            )->where('b.run_id = ?', $run['baseline_id'])->where('b.product_id > ?', $run['cursor_id'])
            ->order('b.product_id ASC')->limit($limit);
        return $this->db()->fetchAll($query);
    }

    /** Filter saved evidence without consulting current catalog or publishing state. */
    public function rows(int $runId, array $filters, int $cursor, int $limit): array
    {
        $filter = $filters['filter'] ?? 'open';
        $issue = $filters['issue'] ?? '';
        $sku = $filters['sku'] ?? '';
        if (!in_array($filter, Changes::FILTERS, true) || !is_string($issue) || !is_string($sku)
            || strlen($issue) > 128 || mb_strlen($sku) > 64
            || ($issue !== '' && !preg_match('/^[a-zA-Z0-9_]+$/D', $issue))
        ) {
            throw new LocalizedException(__('Check the selected audit filters.'));
        }
        $query = $this->db()->select()->from($this->table('result'))
            ->where('run_id = ?', $runId)->where('product_id > ?', $cursor)
            ->order('product_id ASC')->limit($limit);
        if ($filter === 'open' || $filter === 'excluded') {
            $query->where('outcome = ?', $filter);
        } elseif ($filter !== 'all') {
            $query->where('transition = ?', $filter);
        }
        if ($issue !== '') {
            $query->where('FIND_IN_SET(?, issues) > 0', $issue);
        }
        if ($sku !== '') {
            $query->where('sku = ?', $sku)->where('CAST(sku AS BINARY) = ?', $sku);
        }
        return $this->db()->fetchAll($query);
    }

    /** Keep recent runs and allow in-progress mail handoffs up to one day before pruning their reports. */
    public function prune(int $storeId): void
    {
        $db = $this->db();
        $table = $this->table('run');
        $query = $db->select()->from($table, ['run_id'])->where('store_id = ?', $storeId)
            ->where('phase = ?', 'purging')->order('run_id ASC')->limit(1);
        $id = (int)$db->fetchOne($query);
        if (!$id) {
            foreach ([5 => ['done'], 2 => ['stopped', 'stale']] as $keep => $phases) {
                $query = $db->select()->from($table, ['run_id'])->where('store_id = ?', $storeId)
                    ->where('phase IN (?)', $phases)->order('run_id DESC')->limit(1, $keep);
                if ($phases === ['done']) {
                    $cutoff = (int)$db->fetchOne((clone $query)->limit(1, $keep - 1));
                    $query->where('run_id < ?', $cutoff)->limit(1, 0)->where(
                        "digest_status IS NULL OR digest_status NOT IN ('pending', 'dispatching')"
                        . ' OR ended_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)'
                    );
                }
                $id = (int)$db->fetchOne($query);
                if ($id) {
                    $db->update($table, ['phase' => 'purging'], ['run_id = ?' => $id, 'phase IN (?)' => $phases]);
                    break;
                }
            }
        }
        if (!$id) {
            return;
        }
        $result = $this->table('result');
        $ids = $db->fetchCol($db->select()->from($result, ['product_id'])->where('run_id = ?', $id)->limit(5000));
        if ($ids) {
            $db->delete($result, ['run_id = ?' => $id, 'product_id IN (?)' => $ids]);
        }
        if (count($ids) < 5000) {
            $db->delete($table, ['run_id = ?' => $id, 'phase = ?' => 'purging']);
        }
    }
}
