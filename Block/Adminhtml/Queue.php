<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Block\Adminhtml;

use KramKit\EuProductSafety\Model\Catalog;
use KramKit\EuProductSafety\Model\Coverage;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Catalog\Api\ProductRepositoryInterface;

class Queue extends Template
{
    public function __construct(
        Context $context,
        private readonly Catalog $catalog,
        private readonly Coverage $coverage,
        private readonly Scope $scope,
        private readonly ProductRepositoryInterface $repository,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /** Resolve a single bounded page. Exact SKU searches can also locate a hidden child. */
    public function results(): array
    {
        $request = $this->getRequest();
        $stores = [];
        foreach ($this->scope->stores() as $store) {
            $stores[(int)$store->getId()] = $store->getName() . ' · ' . $store->getCode();
        }
        $storeId = (int)$request->getParam('store_id');
        $storeId = isset($stores[$storeId]) ? $storeId : (int)array_key_first($stores);
        $filters = [
            'all' => __('All visible products'),
            'missing' => __('No publication'),
            'published' => __('Has publication'),
            'exceptions' => __('Exclusion reviews'),
        ];
        $filter = $request->getParam('filter');
        $filter = is_string($filter) && isset($filters[$filter]) ? $filter : 'all';
        $sku = $request->getParam('sku');
        $sku = is_string($sku) ? trim($sku) : '';
        $productId = (int)$request->getParam('product_id');
        if ($productId > 0) {
            $sku = (string)$this->repository->getById($productId)->getData('sku');
        }
        $cursor = max(0, (int)$request->getParam('cursor'));
        $page = $this->catalog->window($storeId, $sku, $filter, $cursor);
        $items = array_slice($page, 0, 50, true);
        $rows = $this->coverage->page($storeId, $items);
        $review = $excluded = 0;
        foreach ($rows as &$row) {
            $row['issues'] = array_map([$this->coverage, 'message'], $row['issues']);
            $excluded += (int)$row['excluded'];
            $review += (int)($row['issues'] && !$row['excluded']);
        }
        return [
            'stores' => $stores, 'store' => $storeId, 'filters' => $filters, 'filter' => $filter,
            'sku' => $sku, 'cursor' => $cursor, 'next' => count($page) > 50 ? array_key_last($items) : 0,
            'items' => $rows, 'review' => $review, 'excluded' => $excluded,
            'canEdit' => $this->_authorization->isAllowed('KramKit_EuProductSafety::edit'),
            'canExclude' => $this->_authorization->isAllowed('KramKit_EuProductSafety::exclusions'),
            'canCatalog' => $this->_authorization->isAllowed('Magento_Catalog::products'),
        ];
    }
}
