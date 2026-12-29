<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Monitor;

use KramKit\EuProductSafety\Model\Coverage;
use KramKit\EuProductSafety\Model\Inventory;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\DateTime;

/** One active checkpoint per store. No transactions are held between pages. */
class Runner
{
    private const PAGE = 500;

    public function __construct(
        private readonly Reports $reports,
        private readonly Changes $changes,
        private readonly Scope $scope,
        private readonly Inventory $inventory,
        private readonly Coverage $coverage,
        private readonly DateTime $clock
    ) {
    }

    /** Repeated starts return the current checkpoint. Only a completed run can become a baseline. */
    public function start(int $storeId, string $origin, ?int $actor = null): array
    {
        $db = $this->reports->db();
        $db->beginTransaction();
        try {
            $this->reports->lockStore($storeId);
            $run = $this->reports->latest($storeId, true);
            if (!$run) {
                $context = $this->context($storeId);
                if (!$context['active']) {
                    throw new LocalizedException(__('Choose an active store view to start a safety audit.'));
                }
                $previous = $this->reports->latest($storeId);
                $id = $this->reports->create([
                    'store_id' => $storeId,
                    'active_store' => $storeId,
                    'baseline_id' => $previous['run_id'] ?? null,
                    'origin' => $origin,
                    'actor_id' => $actor,
                    'phase' => 'scan',
                    'ceiling' => $this->reports->ceiling($context['website']),
                    'summary' => $this->changes->emptySummary(),
                    'context' => $context,
                ]);
                $run = $this->reports->get($storeId, $id);
            }
            $db->commit();
            return $run;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /** Process a bounded number of pages. The caller can resume from the last committed page after a failure. */
    public function advance(int $storeId, int $runId, int $steps = 1): array
    {
        do {
            $run = $this->checkpoint($storeId, $runId, false);
        } while ($run['active_store'] && --$steps > 0);
        return $run;
    }

    /** A delayed stop request cannot cancel a newer run. */
    public function stop(int $storeId, int $runId): array
    {
        return $this->checkpoint($storeId, $runId, true);
    }

    /** Persist the findings and cursor together, including pages with no visible products. */
    private function checkpoint(int $storeId, int $runId, bool $stop): array
    {
        $db = $this->reports->db();
        $db->beginTransaction();
        try {
            $run = $this->reports->get($storeId, $runId, true);
            if ($run['active_store']) {
                $items = [];
                if ($stop || $this->context($storeId) !== $run['context']) {
                    $this->finish($run, $stop ? 'stopped' : 'stale');
                } elseif ($run['phase'] === 'scan') {
                    $items = $this->scan($run);
                } else {
                    $items = $this->departures($run);
                }
                $this->reports->save($run, $items);
            }
            $db->commit();
            return $run;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /** Respect the initial high-water mark even during a catalog import. */
    private function scan(array &$run): array
    {
        $storeId = (int)$run['store_id'];
        $batch = $this->inventory->batches($storeId, (int)$run['cursor_id'], 'all', self::PAGE, (int)$run['ceiling']);
        $items = [];
        if ($batch->valid()) {
            $page = $batch->current();
            $run['cursor_id'] = $batch->key();
            $items = $this->changes->compare(
                $run,
                $this->coverage->page($storeId, $page, substr($run['started_at'], 0, 10)),
                $this->reports->previous((int)$run['baseline_id'], array_keys($page)),
                $run['summary']
            );
        }
        if (!$batch->valid() || $run['cursor_id'] >= $run['ceiling']) {
            if ($run['baseline_id']) {
                $run['phase'] = 'diff';
                $run['cursor_id'] = 0;
            } else {
                $this->finish($run, 'done');
            }
        }
        return $items;
    }

    /** Walk prior findings by ID so widespread removals do not require a single large join result. */
    private function departures(array &$run): array
    {
        $items = [];
        $rows = $this->reports->departures($run, self::PAGE * 2);
        foreach ($rows as $row) {
            $run['cursor_id'] = (int)$row['product_id'];
            if ($row['present'] === null && in_array($row['outcome'], ['open', 'excluded'], true)) {
                $items[] = $this->changes->departed((int)$run['run_id'], $row);
                ++$run['summary']['left'];
            }
        }
        if (count($rows) < self::PAGE * 2) {
            $this->finish($run, 'done');
        }
        return $items;
    }

    /** Release the store slot at the same time as the final page is committed. */
    private function finish(array &$run, string $phase): void
    {
        $run['active_store'] = null;
        $run['ended_at'] = $this->clock->gmtDate();
        $run['phase'] = $phase;
    }

    /** Store the effective policy rather than a configuration scope identifier. */
    private function context(int $storeId): array
    {
        $store = $this->scope->store($storeId);
        return [
            'website' => (int)$store->getWebsiteId(),
            'active' => (bool)$store->getIsActive(),
            'locale' => $this->scope->locale($storeId),
            'enabled' => $this->scope->enabled($storeId),
            'policy' => $this->scope->policy($storeId),
        ];
    }
}
