<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Controller\Adminhtml\Monitor;

use KramKit\EuProductSafety\Model\Monitor\Runner;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;

class Update extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_EuProductSafety::audits';

    public function __construct(Context $context, private readonly Runner $runner)
    {
        parent::__construct($context);
    }

    /** A run operator must also be able to see coverage. */
    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE);
    }

    /** Advance at most two pages in an interactive request. */
    public function execute()
    {
        $data = $this->getRequest()->getPostValue();
        $params = [];
        try {
            $action = $data['operation'] ?? null;
            $store = filter_var($data['store_id'] ?? null, FILTER_VALIDATE_INT);
            $id = filter_var($data['run_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$store || $store < 1 || !in_array($action, ['start', 'resume', 'stop'], true)
                || ($action !== 'start' && (!$id || $id < 1))
            ) {
                throw new LocalizedException(__('Check the store, operation and audit ID.'));
            }
            $params['store_id'] = $store;
            if ($action === 'start') {
                $run = $this->runner->start($store, 'admin', (int)$this->_auth->getUser()->getId());
                $id = (int)$run['run_id'];
            }
            if ($action === 'stop') {
                $this->runner->stop($store, $id);
            } else {
                $this->runner->advance($store, $id, 2);
            }
            $params['run_id'] = $id;
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Throwable $e) {
            $this->messageManager->addExceptionMessage($e, __('Audit paused. Resume from the last saved page.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index', $params);
    }
}
