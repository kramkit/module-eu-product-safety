<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Digest;

use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Framework\Mail\TransportInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Mailer
{
    private const COUNTS = [
        'checked', 'clear', 'open', 'excluded', 'new', 'changed', 'fixed', 'deferred', 'restored', 'left', 'unchanged',
    ];

    public function __construct(
        private readonly TransportBuilderFactory $builders,
        private readonly ScopeConfigInterface $config,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /** Restrict template variables to the fixed set of aggregate counts. */
    public function variables(array $summary): array
    {
        $counts = [];
        foreach (self::COUNTS as $name) {
            $count = $summary[$name] ?? 0;
            $counts[$name] = is_int($count) ? max(0, $count) : 0;
        }
        return $counts;
    }

    /** Build the native transport without initiating a handoff. */
    public function prepare(int $storeId, #[\SensitiveParameter] string $recipient, array $summary): TransportInterface
    {
        if ($this->config->isSetFlag('system/smtp/disable', ScopeInterface::SCOPE_STORE, $storeId)) {
            throw new \RuntimeException('Magento email is disabled.');
        }
        return $this->builders->create()
            ->setTemplateIdentifier('kramkit_safety_audit_digest')
            ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
            ->setTemplateVars($this->variables($summary))
            ->setFromByScope('general', $storeId)
            ->addTo($recipient)
            ->getTransport();
    }

    /** Magento's transport checks the current store when deciding whether to send. */
    public function handoff(int $storeId, TransportInterface $transport): void
    {
        $original = $this->stores->getStore()->getId();
        $this->stores->setCurrentStore($storeId);
        try {
            $transport->sendMessage();
        } finally {
            $this->stores->setCurrentStore($original);
        }
    }
}
