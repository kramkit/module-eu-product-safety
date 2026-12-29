<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Cron;

use KramKit\EuProductSafety\Model\Digest\Delivery;
use KramKit\EuProductSafety\Model\Scope;
use Psr\Log\LoggerInterface;

class Digest
{
    public function __construct(
        private readonly Scope $scope,
        private readonly Delivery $delivery,
        private readonly LoggerInterface $logger
    ) {
    }

    /** Isolate errors per store without writing recipient or transport details to logs. */
    public function execute(): void
    {
        foreach ($this->scope->stores() as $store) {
            $id = (int)$store->getId();
            try {
                $this->delivery->process($id, (bool)$store->getIsActive());
            } catch (\Throwable) {
                $this->logger->error('Safety audit digest processing paused for store {store}.', ['store' => $id]);
            }
        }
    }
}
