<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Controller\Adminhtml\Library;

use InvalidArgumentException;
use KramKit\EuProductSafety\Model\Library\Library;
use KramKit\EuProductSafety\Model\Library\ProfileImpact;
use KramKit\EuProductSafety\Model\Library\References;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Update extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;
    public const RETRY_KEY = 'kramkit_safety_library_retry';

    public function __construct(
        Context $context,
        private readonly Library $library,
        private readonly ProfileImpact $impact,
        private readonly DataPersistorInterface $persistor,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    protected function _isAllowed()
    {
        return parent::_isAllowed()
            && ($this->getRequest()->getPost('decision') !== 'stage' || (
                $this->_authorization->isAllowed('KramKit_EuProductSafety::view')
                && $this->_authorization->isAllowed('KramKit_EuProductSafety::edit')
            ));
    }

    public function execute()
    {
        $request = $this->getRequest();
        $decision = $request->getPost('decision');
        $actorId = (int)$this->_auth->getUser()->getId();
        $params = [];
        $fields = null;
        try {
            $id = $this->number('id');
            $params = $id ? ['id' => $id] : [];
            if ($decision === 'save') {
                $itemId = $this->number('item_id');
                $expected = $this->number('version');
                $kind = $request->getPost('kind');
                $fields = $request->getPostValue('fields');
                if (!is_string($kind) || !in_array($kind, ['manufacturer', 'responsible', 'document'], true)
                    || !is_array($fields) || (($itemId === 0) !== ($id === 0))
                ) {
                    throw new LocalizedException(__('Check the library version fields.'));
                }
                if ($id === 0) {
                    $params = ['kind' => $kind, 'new' => 1];
                } else {
                    $previous = $this->library->version($id);
                    if ((int)$previous['item_id'] !== $itemId || (int)$previous['version'] !== $expected) {
                        throw new LocalizedException(__('Reload the library entry before adding a version.'));
                    }
                }
                $id = $this->library->saveVersion($kind, $itemId, $expected, $fields, $actorId);
                $params = ['id' => $id];
                $this->messageManager->addSuccessMessage(__('Library version saved.'));
            } else {
                if (!$id || !is_string($decision) || $request->getPost('confirm') !== '1') {
                    throw new LocalizedException(__('Confirm the library decision before continuing.'));
                }
                $this->decide($decision, $id, $actorId);
            }
        } catch (LocalizedException | InvalidArgumentException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
            if (is_array($fields)) {
                $text = array_filter($fields, 'is_string');
                if (count($text) <= 9 && strlen(implode('', $text)) <= 20000 && mb_check_encoding($text, 'UTF-8')) {
                    $this->persistor->set(self::RETRY_KEY, ['id' => $id, 'kind' => $kind, 'fields' => $text]);
                }
            }
        } catch (\Throwable $error) {
            $this->logger->error('Product safety library decision failed.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('The library decision failed. Reload the entry and try again.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index', $params);
    }

    private function decide(string $decision, int $id, int $actorId): void
    {
        $request = $this->getRequest();
        switch ($decision) {
            case 'approve':
                $this->library->approveDocument($id, $actorId);
                $this->messageManager->addSuccessMessage(__('Document version approved.'));
                break;
            case 'revoke':
                $reason = $request->getPost('reason');
                if (!is_string($reason)) {
                    throw new LocalizedException(__('Enter a revocation reason.'));
                }
                $this->library->revokeDocument($id, $actorId, $reason);
                $this->messageManager->addSuccessMessage(__('Document version revoked.'));
                break;
            case 'stage':
                $selected = $request->getPostValue('selected');
                if (!is_array($selected)) {
                    throw new LocalizedException(__('Select profiles from the impact preview.'));
                }
                $count = $this->impact->stage($id, $selected, $actorId);
                $this->messageManager->addSuccessMessage(__('Saved %1 profile draft(s) for review.', $count));
                break;
            default:
                throw new LocalizedException(__('Choose a valid library decision.'));
        }
    }

    private function number(string $field): int
    {
        $value = $this->getRequest()->getPost($field);
        if (!is_string($value) || (!References::isId($value) && $value !== '0')) {
            throw new LocalizedException(__('Reload the library entry and try again.'));
        }
        return (int)$value;
    }
}
