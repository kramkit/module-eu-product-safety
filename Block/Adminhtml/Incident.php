<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Block\Adminhtml;

use KramKit\EuProductSafety\Controller\Adminhtml\Incident\Update;
use KramKit\EuProductSafety\Model\Incident\Impact;
use KramKit\EuProductSafety\Model\Incident\Records;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\StoreManagerInterface;

class Incident extends Template
{
    public function __construct(
        Context $context,
        private readonly Records $records,
        private readonly Impact $impact,
        private readonly StoreManagerInterface $stores,
        private readonly Json $json,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function view(): array
    {
        $request = $this->getRequest();
        $id = $this->number('id');
        $page = max(1, min(100000, $this->number('p')));
        $canManage = $this->_authorization->isAllowed(Update::ADMIN_RESOURCE);
        $stores = [];
        foreach ($this->stores->getStores() as $store) {
            $stores[(int)$store->getId()] = $store->getName() . ' (' . $store->getCode() . ')';
        }
        $view = ['stores' => $stores, 'page' => $page, 'can_manage' => $canManage];
        if (!$id) {
            if ($this->number('new') === 1 && $canManage) {
                return $view + ['new' => true];
            }
            return $view + ['cases' => $this->records->listing($page)];
        }
        try {
            $head = $this->records->head($id);
            $locale = $request->getParam('locale');
            if (!in_array($locale, $head['scope']['locales'], true)) {
                $locale = $head['scope']['locales'][0];
            }
            $impact = $this->impact->inspect($head);
            $itemId = $this->number('item');
            $eventPage = max(1, min(100000, $this->number('history')));
            $notices = $this->records->notices($id);
            return $view + [
                'head' => $head,
                'scope_editable' => $canManage && $head['status'] === 'open' && !$this->records->assessments($id) && !$notices,
                'items' => array_slice($impact['rows'], ($page - 1) * Records::PAGE_SIZE, Records::PAGE_SIZE + 1, true),
                'item_id' => $itemId,
                'selected' => $impact['rows'][$itemId] ?? null,
                'summary' => $impact['summary'],
                'overflow' => $impact['overflow'],
                'evidence' => $this->records->evidence($id),
                'events' => $this->records->events($id, $eventPage),
                'history_page' => $eventPage,
                'notices' => $notices,
                'locale' => $locale,
            ];
        } catch (LocalizedException $error) {
            return $view + ['error' => $error->getMessage()];
        }
    }

    public function scopeText(array $products): string
    {
        $lines = [];
        foreach ($products as $product) {
            $lines[] = $product['sku'] . ($product['lots'] ? ' | ' . implode(', ', $product['lots']) : '');
        }
        return implode("\n", $lines);
    }

    public function lots(string $stored): string
    {
        return implode(', ', $this->json->unserialize($stored));
    }

    private function number(string $key): int
    {
        $value = $this->getRequest()->getParam($key, 0);
        return is_scalar($value) && preg_match('/^[0-9]{1,10}$/D', (string)$value)
            ? (int)$value
            : 0;
    }
}
