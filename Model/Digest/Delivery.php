<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Digest;

use Magento\Framework\Serialize\Serializer\Json;

class Delivery
{
    public function __construct(
        private readonly Records $records,
        private readonly Settings $settings,
        private readonly Mailer $mailer,
        private readonly Json $json
    ) {
    }

    /** Process due comparisons for a store view with bounded preparation attempts. */
    public function process(int $storeId, bool $active): void
    {
        foreach ($this->records->due($storeId) as $run) {
            $this->deliver($storeId, $active, $run);
        }
    }

    private function deliver(int $storeId, bool $active, array $run): void
    {
        if ($run['digest_status'] === 'dispatching') {
            $this->records->finish($storeId, $run, 'uncertain', 'handoff_interrupted');
            return;
        }
        if (!$active) {
            $this->records->finish($storeId, $run, 'cancelled', 'store_inactive');
            return;
        }
        $authorization = $this->settings->authorization($storeId);
        if (!$authorization || !hash_equals($run['digest_authorization'], $authorization['fingerprint'])) {
            $this->records->finish($storeId, $run, 'cancelled', 'authorization_changed');
            return;
        }
        if ((int)$run['digest_attempts'] >= Records::MAX_ATTEMPTS) {
            $this->records->finish($storeId, $run, 'failed', 'preparation_failed');
            return;
        }
        if (!$this->records->reserve($storeId, $run)) {
            return;
        }
        $run['digest_attempts'] = (int)$run['digest_attempts'] + 1;
        try {
            $transport = $this->mailer->prepare(
                $storeId,
                $authorization['recipient'],
                $this->json->unserialize($run['summary'])
            );
        } catch (\Throwable) {
            if ($run['digest_attempts'] >= Records::MAX_ATTEMPTS) {
                $this->records->finish($storeId, $run, 'failed', 'preparation_failed');
            } else {
                $this->records->retry($storeId, $run);
            }
            return;
        }
        if (!$this->records->claim($storeId, $run)) {
            return;
        }
        $run['digest_status'] = 'dispatching';
        try {
            $this->mailer->handoff($storeId, $transport);
        } catch (\Throwable) {
            $this->records->finish($storeId, $run, 'uncertain', 'handoff_failed');
            return;
        }
        $this->records->finish($storeId, $run, 'sent');
    }
}
