<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Block\Adminhtml;

use KramKit\EuProductSafety\Model\Library\Library;
use KramKit\EuProductSafety\Model\ProfileInput;
use KramKit\EuProductSafety\Model\Records;
use KramKit\EuProductSafety\Model\Review;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\Exception\LocalizedException;

class Workspace extends Template
{
    /**
     * @param Context $context
     * @param Records $records
     * @param Review $review
     * @param Library $library
     * @param ProfileInput $input
     * @param Scope $scope
     * @param DataPersistorInterface $persistor
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Records $records,
        private readonly Review $review,
        private readonly Library $library,
        private readonly ProfileInput $input,
        private readonly Scope $scope,
        private readonly DataPersistorInterface $persistor,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Check the action independently of access to the review screen.
     *
     * @param string $permission
     */
    public function can(string $permission): bool
    {
        return $this->_authorization->isAllowed('KramKit_EuProductSafety::' . $permission);
    }

    /**
     * Load one page of profiles or an exact revision with its review context.
     */
    public function dataForPage(): array
    {
        $request = $this->getRequest();
        $stores = [];
        foreach ($this->scope->stores() as $store) {
            $storeId = (int)$store->getId();
            $stores[$storeId] = [
                'label' => $store->getName() . ' / ' . $store->getCode() . ' · ' . $this->scope->locale($storeId),
                'enabled' => $this->scope->enabled($storeId),
            ];
        }
        $id = (int)$request->getParam('id');
        if (!$id && (!$request->getParam('new') || !$this->can('edit'))) {
            $page = max(1, min(100000, (int)$request->getParam('p', 1)));
            return ['stores' => $stores, 'profiles' => $this->records->listing($page), 'page' => $page];
        }
        try {
            $head = $id ? $this->records->profile($id) : ['profile_id' => 0, 'revision' => 0, 'store_id' => 0];
            $revision = (int)$request->getParam('version') ?: (int)$head['revision'];
            $row = $id ? $this->records->revision($id, $revision) : null;
            $snapshot = $row['snapshot'] ?? ['fields' => $this->input->normalize([]), 'products' => []];
            $snapshot['fields'] = $this->input->normalize($snapshot['fields']);
            $sku = $request->getParam('sku');
            if (!$id && is_string($sku) && $sku !== '') {
                $snapshot['fields']['items'] = '"' . str_replace('"', '""', $sku) . '",';
            }
            $current = $id && $revision === (int)$head['revision'];
            $retry = $this->persistor->get('kramkit_safety_retry');
            $this->persistor->clear('kramkit_safety_retry');
            if (!$this->can('edit') || ($retry['id'] ?? null) !== $id || $retry['revision'] !== $revision) {
                $retry = null;
            }
            $preset = (int)($retry['store'] ?? $request->getParam('store_id'));
            $storeId = $id ? (int)$head['store_id'] : (isset($stores[$preset]) ? $preset : 0);
            $fields = ($retry['fields'] ?? []) + $snapshot['fields'];
            try {
                $documents = $this->library->documentChoices(
                    $storeId,
                    $storeId ? $this->scope->locale($storeId) : '',
                    $fields['document_refs']
                );
            } catch (\InvalidArgumentException) {
                $documents = $this->library->documentChoices($storeId, $storeId ? $this->scope->locale($storeId) : '');
            }
            $live = (int)($head['live_revision'] ?? 0);
            return [
                'stores' => $stores,
                'head' => $head,
                'preset' => $storeId,
                'policy' => $storeId ? $this->scope->policy($storeId) : '',
                'choices' => [
                    'manufacturer_ref' => $this->library->contactChoices('manufacturer', $fields['manufacturer_ref']),
                    'responsible_ref' => $this->library->contactChoices('responsible', $fields['responsible_ref']),
                    'document_refs' => $documents,
                    'source_store' => array_map(static fn ($store) => $store['label'], $stores),
                    'pictogram' => [
                        'warning' => __('Caution'),
                        'manual' => __('Read the instructions'),
                        'dry' => __('Keep dry'),
                        'heat' => __('Keep away from heat'),
                    ],
                ],
                'revision' => $revision,
                'current' => $current,
                'retry' => $retry,
                'snapshot' => $snapshot,
                'live' => $live ? $this->records->revision($id, $live)['snapshot'] : null,
                'review' => $current ? $this->review->inspect($head, $snapshot) : null,
                'draft' => ($row['action'] ?? '') === 'draft',
                'countries' => $this->scope->countries(),
                'history' => $id ? $this->records->history($id) : [],
            ];
        } catch (LocalizedException $error) {
            return ['error' => $error->getMessage()];
        }
    }

    /**
     * Translate stored decision codes for the review history.
     *
     * @param string $action
     */
    public function actionLabel(string $action): string
    {
        return (string)match ($action) {
            'draft' => __('Draft saved'),
            'publish' => __('Published'),
            'remove' => __('Removed'),
        };
    }
}
