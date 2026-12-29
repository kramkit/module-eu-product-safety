<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model;

use Magento\Directory\Model\ResourceModel\Country\CollectionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\ScopeInterface;

class Scope
{
    /**
     * @param StoreRepositoryInterface $stores
     * @param ScopeConfigInterface $config
     * @param CollectionFactory $countries
     */
    public function __construct(
        private readonly StoreRepositoryInterface $stores,
        private readonly ScopeConfigInterface $config,
        private readonly CollectionFactory $countries
    ) {
    }

    /**
     * Reject the administrative scope before resolving a storefront.
     *
     * @param int $id
     */
    public function store(int $id): StoreInterface
    {
        if ($id < 1) {
            throw new LocalizedException(__('Choose a storefront store view.'));
        }
        return $this->stores->getById($id);
    }

    /**
     * List store views that can own a profile.
     */
    public function stores(): array
    {
        return array_filter($this->stores->getList(), static fn ($s) => (int)$s->getId() > 0);
    }

    /**
     * Read the effective panel setting including inherited configuration.
     *
     * @param int $storeId
     */
    public function enabled(int $storeId): bool
    {
        return $this->config->isSetFlag('kramkit_safety/general/enabled', ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Resolve the locale associated with a store-specific review.
     *
     * @param int $storeId
     */
    public function locale(int $storeId): string
    {
        return (string)$this->config->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Use the complete directory rather than limiting manufacturers to shipping destinations.
     */
    public function countries(): array
    {
        return $this->countries->create()->toOptionArray(false);
    }

    /**
     * Read the destinations covered by this store view.
     *
     * @param int $storeId
     */
    public function policy(int $storeId): string
    {
        return (string)$this->config->getValue('kramkit_safety/general/markets', ScopeInterface::SCOPE_STORE, $storeId);
    }

    /** Scheduled runs are opt-in per store. */
    public function interval(int $storeId): int
    {
        $hours = (int)$this->config->getValue('kramkit_safety/general/interval', ScopeInterface::SCOPE_STORE, $storeId);
        return in_array($hours, [1, 6, 24, 168], true) ? $hours : 0;
    }
}
