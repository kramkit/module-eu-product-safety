<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Api;

use KramKit\EuProductSafety\Api\Data\ProductSafetyInterface as ProductSafetyResultInterface;
use KramKit\EuProductSafety\Api\ProductSafetyInterface;
use KramKit\EuProductSafety\Model\Reader;
use Magento\Catalog\Model\Product\Attribute\Backend\Sku;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Webapi\Controller\PathProcessor;

class ProductSafety implements ProductSafetyInterface
{
    private const MAX_SKUS = 50;

    public function __construct(
        private readonly Http $request,
        private readonly StoreManagerInterface $stores,
        private readonly CollectionFactory $collections,
        private readonly Reader $reader
    ) {
    }

    public function get(string $sku): ProductSafetyResultInterface
    {
        return $this->getList([$sku])[0]
            ?? throw new NoSuchEntityException(__('Product safety information is unavailable.'));
    }

    public function getList(mixed $skus): array
    {
        $store = $this->store();
        $skus = $this->requestedSkus($skus);
        $requested = array_fill_keys($skus, true);
        $products = $this->collections->create()->setStoreId((int)$store->getId())
            ->addWebsiteFilter([(int)$store->getWebsiteId()])
            ->addAttributeToSelect(['name', 'image', 'status', 'visibility'])
            ->addAttributeToFilter('sku', ['in' => $skus])
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToFilter('visibility', ['in' => [
                Visibility::VISIBILITY_IN_CATALOG, Visibility::VISIBILITY_IN_SEARCH, Visibility::VISIBILITY_BOTH,
            ]]);
        $eligible = [];
        foreach ($products as $product) {
            $sku = (string)$product->getData('sku');
            if (isset($requested[$sku])) {
                $eligible[$sku] = $product;
            }
        }
        if (!$eligible) {
            return [];
        }

        $groups = $this->reader->groups($eligible, (int)$store->getId());
        $result = [];
        foreach ($skus as $sku) {
            $product = $eligible[$sku] ?? null;
            if (!$product || !isset($groups[$product->getId()])) {
                continue;
            }

            $group = $groups[$product->getId()];
            $components = [];
            foreach ($group['components'] as $component) {
                $components[] = new SafetyComponent($component['name'], new SafetyPanel($component['panel']));
            }
            $panel = $group['panel'] ? new SafetyPanel($group['panel']) : null;
            $result[] = new ProductSafetyResult($sku, $panel, $components);
        }
        return $result;
    }

    /** @return list<string> */
    private function requestedSkus(mixed $skus): array
    {
        if (!is_array($skus) || !array_is_list($skus) || !$skus || count($skus) > self::MAX_SKUS) {
            throw new InputException(__('Supply a list of 1 to %1 exact SKUs.', self::MAX_SKUS));
        }
        foreach ($skus as $sku) {
            if (!is_string($sku) || trim($sku) === '' || !mb_check_encoding($sku, 'UTF-8')
                || mb_strlen($sku, 'UTF-8') > Sku::SKU_MAX_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $sku)
            ) {
                throw new InputException(__('Each SKU must be valid text of 1 to %1 characters.', Sku::SKU_MAX_LENGTH));
            }
        }
        return array_values(array_unique($skus, SORT_STRING));
    }

    private function store(): StoreInterface
    {
        // The REST controller strips the store segment from its routing request before invoking the service.
        $path = explode('/', trim($this->request->getOriginalPathInfo(), '/'));
        $code = $path[1] ?? '';
        if (($path[0] ?? '') !== 'rest' || ($path[2] ?? '') !== 'V1'
            || in_array($code, ['', Store::ADMIN_CODE, PathProcessor::ALL_STORE_CODE], true)
        ) {
            throw new InputException(__('Include an active storefront store view code in the REST URL.'));
        }

        $store = $this->stores->getStore();
        if ($store->getCode() !== $code || (int)$store->getId() < 1 || (int)$store->getWebsiteId() < 1
            || !$store->getIsActive()
        ) {
            throw new InputException(__('Include an active storefront store view code in the REST URL.'));
        }
        return $store;
    }
}
