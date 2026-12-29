<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Digest;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\DateTime;

class Records
{
    public const MAX_ATTEMPTS = 3;

    private const BATCH = 10;
    private const RETRY_SECONDS = 900;
    private const HANDOFF_SECONDS = 1800;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Settings $settings,
        private readonly DateTime $clock
    ) {
    }

    /** Load a bounded batch of comparisons ready for preparation or recovery. */
    public function due(int $storeId): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchAll(
            $db->select()->from($this->table(), [
                'run_id', 'summary', 'digest_status', 'digest_authorization', 'digest_attempts',
            ])->where('store_id = ?', $storeId)
                ->where('phase = ?', 'done')
                ->where('baseline_id IS NOT NULL')
                ->where('digest_status IN (?)', ['pending', 'dispatching'])
                ->where('digest_due_at <= ?', $this->clock->gmtDate())
                ->order('run_id ASC')
                ->limit(self::BATCH)
        );
    }

    /** Reserve one preparation attempt. A delayed worker loses the claim when its lease is renewed. */
    public function reserve(int $storeId, array $run): bool
    {
        return $this->update($storeId, $run, [
            'digest_attempts' => (int)$run['digest_attempts'] + 1,
            'digest_due_at' => $this->clock->gmtDate(null, $this->clock->gmtTimestamp() + self::RETRY_SECONDS),
            'digest_updated_at' => $this->clock->gmtDate(),
            'digest_reason' => null,
        ]);
    }

    /** Recheck authorization and store activity in the same transaction as the irreversible claim. */
    public function claim(int $storeId, array $run): bool
    {
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            $active = $db->fetchOne(
                $db->select()->from($this->resource->getTableName('store'), ['is_active'])
                    ->where('store_id = ?', $storeId)->forUpdate()
            );
            $current = $this->settings->authorization($storeId, true);
            if (!$active || !$current || !hash_equals($run['digest_authorization'], $current['fingerprint'])) {
                $this->finish($storeId, $run, 'cancelled', $active ? 'authorization_changed' : 'store_inactive');
                $db->commit();
                return false;
            }
            $claimed = $this->update($storeId, $run, [
                'digest_status' => 'dispatching',
                'digest_due_at' => $this->clock->gmtDate(null, $this->clock->gmtTimestamp() + self::HANDOFF_SECONDS),
                'digest_updated_at' => $this->clock->gmtDate(),
            ]);
            $db->commit();
            return $claimed;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    /** Record a retryable preparation failure without releasing the backoff. */
    public function retry(int $storeId, array $run): void
    {
        $this->update($storeId, $run, [
            'digest_reason' => 'preparation_failed',
            'digest_updated_at' => $this->clock->gmtDate(),
        ]);
    }

    /** Record a terminal state and discard the no-longer-needed authorization fingerprint. */
    public function finish(int $storeId, array $run, string $status, ?string $reason = null): void
    {
        $this->update($storeId, $run, [
            'digest_status' => $status,
            'digest_authorization' => null,
            'digest_due_at' => null,
            'digest_updated_at' => $this->clock->gmtDate(),
            'digest_reason' => $reason,
        ]);
    }

    private function update(int $storeId, array $run, array $data): bool
    {
        return $this->resource->getConnection()->update($this->table(), $data, [
            'run_id = ?' => $run['run_id'],
            'store_id = ?' => $storeId,
            'phase = ?' => 'done',
            'baseline_id IS NOT NULL',
            'digest_status = ?' => $run['digest_status'],
            'digest_attempts = ?' => $run['digest_attempts'],
        ]) === 1;
    }

    private function table(): string
    {
        return $this->resource->getTableName('kramkit_safety_run');
    }
}
