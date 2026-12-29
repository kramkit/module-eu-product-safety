<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Controller\Adminhtml\Incident;

use KramKit\EuProductSafety\Model\Incident\Input;
use KramKit\EuProductSafety\Model\Incident\Workflow;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Update extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_EuProductSafety::manage_incidents';

    public function __construct(
        Context $context,
        private readonly Workflow $workflow,
        private readonly Input $input,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE);
    }

    public function execute()
    {
        $request = $this->getRequest();
        $id = 0;
        $params = [];
        try {
            $id = $this->input->id($request->getPost('case_id'), true);
            $params = $id ? ['id' => $id] : ['new' => 1];
            $revision = $this->input->id($request->getPost('revision'), true);
            $action = $this->input->text($request->getPost('decision_action'), 24);
            $fields = $request->getPostValue('fields', []);
            if (!is_array($fields)) {
                throw new LocalizedException(__('Check the case fields and try again.'));
            }
            $id = $this->workflow->apply($action, $id, $revision, (int)$this->_auth->getUser()->getId(), $fields);
            $params = ['id' => $id];
            if (in_array($action, ['assess', 'clear_assessment', 'remedy'], true)) {
                $params['item'] = $this->input->id($fields['item_id']);
            }
            if (in_array($action, ['notice', 'approve', 'revoke'], true)) {
                $params['locale'] = $fields['locale'];
            }
            if ($action === 'purge') {
                $params = [];
            }
            $this->messageManager->addSuccessMessage(
                $action === 'purge' ? __('Case and local evidence references deleted.') : __('Case decision saved.')
            );
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Product safety incident decision failed.', [
                'case_id' => $id,
                'error_type' => get_class($error),
            ]);
            $this->messageManager->addErrorMessage(__('Save failed. Reload the case and try again.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index', $params);
    }
}
