<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Plugin;

use Magento\Backend\Model\UrlInterface;
use Magento\Catalog\Ui\Component\Listing\Columns\ProductActions;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\View\Element\UiComponent\Control\ButtonProviderInterface;

class ProductLinks implements ButtonProviderInterface
{
    public function __construct(
        private readonly AuthorizationInterface $access,
        private readonly RequestInterface $request,
        private readonly UrlInterface $urls
    ) {
    }

    /** Open the same store review from the saved product or the grid action menu. */
    public function getButtonData(): array
    {
        $id = (int)$this->request->getParam('id');
        if (!$id || !$this->access->isAllowed('KramKit_EuProductSafety::view')) {
            return [];
        }
        return [
            'label' => __('Safety coverage'),
            'class' => 'secondary',
            'on_click' => 'setLocation(' . json_encode($this->url($id, (int)$this->request->getParam('store'))) . ')',
            'sort_order' => 45,
        ];
    }

    /** Retain the native Edit action and any actions added by other extensions. */
    public function afterPrepareDataSource(ProductActions $subject, array $result): array
    {
        if (isset($result['data']['items']) && $this->access->isAllowed('KramKit_EuProductSafety::view')) {
            $storeId = (int)$subject->getContext()->getFilterParam('store_id');
            foreach ($result['data']['items'] as &$row) {
                $row[$subject->getData('name')]['safety'] = [
                    'href' => $this->url((int)$row['entity_id'], $storeId),
                    'label' => __('Safety coverage'),
                    'ariaLabel' => __('Safety information for %1', $row['sku'] ?? ''),
                ];
            }
        }
        return $result;
    }

    /** Use numeric product identifiers so slashes in SKUs do not change the route. */
    private function url(int $id, int $storeId): string
    {
        return $this->urls->getUrl('kramkit_safety/queue/index', ['store_id' => $storeId, 'product_id' => $id]);
    }
}
