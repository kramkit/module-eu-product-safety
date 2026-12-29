<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Block\Adminhtml;

use KramKit\EuProductSafety\Controller\Adminhtml\Library\Update;
use KramKit\EuProductSafety\Model\Library\Library as LibraryModel;
use KramKit\EuProductSafety\Model\Library\ProfileImpact;
use KramKit\EuProductSafety\Model\Library\References;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\Exception\LocalizedException;

class Library extends Template
{
    public function __construct(
        Context $context,
        private readonly LibraryModel $library,
        private readonly ProfileImpact $impact,
        private readonly Scope $scope,
        private readonly DataPersistorInterface $persistor,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function dataForPage(): array
    {
        $request = $this->getRequest();
        $type = $request->getParam('kind');
        $kind = is_string($type) && isset($this->types()[$type]) ? $type : 'manufacturer';
        $versionId = $request->getParam('id', '');
        $id = is_string($versionId) && References::isId($versionId) ? (int)$versionId : 0;
        $page = $this->page('p');

        if (!$id && $request->getParam('new') !== '1') {
            return ['kind' => $kind, 'rows' => $this->library->listing($kind, $page), 'page' => $page];
        }

        try {
            $row = $id ? $this->library->version($id) : null;
            $kind = $row['kind'] ?? $kind;
            $stores = [];
            foreach ($this->scope->stores() as $store) {
                $storeId = (int)$store->getId();
                $stores[$storeId] = (string)__('%1 / %2 · %3',
                    $store->getName(), $store->getCode(), $this->scope->locale($storeId)
                );
            }
            $retry = $this->persistor->get(Update::RETRY_KEY);
            $this->persistor->clear(Update::RETRY_KEY);
            $impactPage = $this->page('impact_page');
            $canView = $this->_authorization->isAllowed('KramKit_EuProductSafety::view');
            return [
                'kind' => $kind,
                'version' => $row,
                'page' => $page,
                'impact_page' => $impactPage,
                'stores' => $stores,
                'countries' => $kind !== 'document' ? $this->scope->countries() : [],
                'history' => $id ? $this->library->history((int)$row['item_id'], $page) : [],
                'impact' => $id && $canView ? $this->impact->preview($id, $impactPage) : null,
                'can_stage' => $canView && $this->_authorization->isAllowed('KramKit_EuProductSafety::edit'),
                'retry' => ($retry['id'] ?? null) === $id && ($retry['kind'] ?? null) === $kind
                    ? $retry['fields'] : null,
            ];
        } catch (LocalizedException $error) {
            return ['kind' => $kind, 'error' => $error->getMessage()];
        }
    }

    public function types(): array
    {
        return [
            'manufacturer' => __('Manufacturers'),
            'responsible' => __('EU responsible persons'),
            'document' => __('Safety documents'),
        ];
    }

    public function statusLabel(string $status): string
    {
        return $this->library->statusLabel($status);
    }

    public function policyLabel(string $policy): string
    {
        return (string)($policy === 'public' ? __('Storefront') : __('Staff only'));
    }

    private function page(string $key): int
    {
        $value = $this->getRequest()->getParam($key, '1');
        return is_string($value) && References::isId($value) ? min((int)$value, 100000) : 1;
    }
}
