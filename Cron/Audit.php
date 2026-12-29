<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Cron;

use KramKit\EuProductSafety\Model\Monitor\Reports;
use KramKit\EuProductSafety\Model\Monitor\Runner;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Psr\Log\LoggerInterface;

class Audit
{
    public function __construct(
        private readonly Scope $scope,
        private readonly Reports $reports,
        private readonly Runner $runner,
        private readonly DateTime $clock,
        private readonly LoggerInterface $logger
    ) {
    }

    /** Leave CLI checkpoints under operator control. A failure in one store cannot prevent another store's audit. */
    public function execute(): void
    {
        foreach ($this->scope->stores() as $store) {
            $id = (int)$store->getId();
            try {
                $this->reports->prune($id);
                if ($store->getIsActive()) {
                    $this->process($id);
                }
            } catch (\Throwable $error) {
                $this->logger->error('Safety audit paused for store {store}.', ['store' => $id, 'exception' => $error]);
            }
        }
    }

    /** Continue explicitly requested Admin runs even if recurring scans are disabled. */
    private function process(int $id): void
    {
        $hours = $this->scope->interval($id);
        $run = $this->reports->latest($id, true);
        if (!$run && $hours) {
            $last = $this->reports->latest($id);
            if (!$last || strtotime($last['ended_at'] . ' UTC') + $hours * 3600 <= $this->clock->gmtTimestamp()) {
                $run = $this->runner->start($id, 'cron');
            }
        }
        if ($run && ($run['origin'] === 'admin' || ($run['origin'] === 'cron' && $hours))) {
            $this->runner->advance($id, (int)$run['run_id'], 10);
        }
    }
}
