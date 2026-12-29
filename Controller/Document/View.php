<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Controller\Document;

use KramKit\EuProductSafety\Model\Library\Library;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Store\Model\StoreManagerInterface;

class View implements HttpGetActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly RawFactory $raw,
        private readonly RedirectFactory $redirect,
        private readonly StoreManagerInterface $stores,
        private readonly Scope $scope,
        private readonly Library $library
    ) {
    }

    public function execute(): ResultInterface
    {
        $id = $this->request->getParam('id');
        $store = $this->stores->getStore();
        $storeId = (int)$store->getId();
        $url = null;
        if (is_string($id) && $storeId > 0 && $store->isActive() && $this->scope->enabled($storeId)) {
            $url = $this->library->publicDestination($id, $storeId, $this->scope->locale($storeId));
        }
        $result = $url === null
            ? $this->raw->create()->setHttpResponseCode(404)->setContents('')
            : $this->redirect->create()->setHttpResponseCode(302)->setUrl($url);
        return $result->setHeader('Cache-Control', 'private, no-store', true)
            ->setHeader('Referrer-Policy', 'no-referrer', true);
    }
}
