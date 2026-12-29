<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Ui;

use KramKit\EuProductSafety\Model\Catalog;
use KramKit\EuProductSafety\Model\Coverage;
use KramKit\EuProductSafety\Model\Reader;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Backend\Model\UrlInterface;
use Magento\Catalog\Model\Locator\LocatorInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;

class ProductReview implements ArgumentInterface
{
    /**
     * @param AuthorizationInterface $access
     * @param LocatorInterface $locator
     * @param Scope $scope
     * @param Catalog $catalog
     * @param Coverage $coverage
     * @param Reader $reader
     * @param StoreManagerInterface $stores
     * @param UrlInterface $urls
     */
    public function __construct(
        private readonly AuthorizationInterface $access,
        private readonly LocatorInterface $locator,
        private readonly Scope $scope,
        private readonly Catalog $catalog,
        private readonly Coverage $coverage,
        private readonly Reader $reader,
        private readonly StoreManagerInterface $stores,
        private readonly UrlInterface $urls
    ) {
    }

    /**
     * Report the selected store's saved coverage and currently eligible public content.
     *
     * @return array
     */
    public function review(): array
    {
        if (!$this->access->isAllowed('KramKit_EuProductSafety::view')) {
            return [];
        }
        $product = $this->locator->getProduct();
        if (!$product instanceof Product || !(int)$product->getId()) {
            return [];
        }

        $store = $this->locator->getStore();
        $storeId = (int)$store->getId();
        if (!$storeId) {
            return $this->chooseStore((int)$product->getId());
        }
        if (!$store->getIsActive()) {
            return ['message' => __('The selected store view is inactive.')];
        }

        $id = (int)$product->getId();
        $identity = $this->catalog->resolve($storeId, [['sku' => (string)$product->getData('sku')]])[0];
        if ($identity['id'] !== $id) {
            return ['message' => __('This product is outside the website for the selected store view.')];
        }

        $row = $this->coverage->page($storeId, [$id => $identity])[$id];
        $entries = [];
        if ($identity['enabled'] && ($identity['visible'] || !empty($identity['linked']))) {
            $group = $this->reader->groups([$product], $storeId)[$id] ?? [];
            if (!empty($group['panel'])) {
                $entries[] = ['name' => __('This product'), 'panel' => $this->previewPanel($group['panel'])];
            }
            foreach ($group['components'] ?? [] as $component) {
                $entries[] = ['name' => $component['name'], 'panel' => $this->previewPanel($component['panel'])];
            }
        }

        return [
            'store' => $store->getName(),
            'locale' => $this->scope->locale($storeId),
            'profile' => $row['profile'],
            'revision' => $row['revision'],
            'issues' => array_map([$this->coverage, 'message'], $row['issues']),
            'excluded' => $row['excluded'],
            'components' => $row['components'],
            'entries' => $entries,
        ];
    }

    /**
     * Provide explicit store links when single-store mode hides the scope switcher.
     *
     * @param int $productId
     * @return array
     */
    private function chooseStore(int $productId): array
    {
        $links = [];
        if ($this->stores->isSingleStoreMode()) {
            $websites = array_map('intval', $this->locator->getWebsiteIds());
            foreach ($this->scope->stores() as $store) {
                if (in_array((int)$store->getWebsiteId(), $websites, true)) {
                    $links[] = [
                        'label' => $store->getName(),
                        'url' => $this->urls->getUrl('catalog/product/edit', [
                            'id' => $productId, 'store' => (int)$store->getId(),
                        ]),
                    ];
                }
            }
        }
        return ['message' => __('Choose a store view to review its current safety information.'), 'links' => $links];
    }

    /**
     * Keep the eligible document labels for the read-only preview.
     *
     * @param array $panel
     * @return array
     */
    private function previewPanel(array $panel): array
    {
        $panel['documents'] = array_column($panel['documents'], 'label');
        return $panel;
    }
}
