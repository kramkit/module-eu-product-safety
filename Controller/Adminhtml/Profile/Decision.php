<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Controller\Adminhtml\Profile;

use KramKit\EuProductSafety\Model\Records;
use KramKit\EuProductSafety\Model\Workflow;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

abstract class Decision extends Action implements HttpPostActionInterface
{
    protected const ACTION = '';

    /**
     * @param Context $context
     * @param Records $records
     * @param Workflow $workflow
     * @param DataPersistorInterface $persistor
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly Records $records,
        private readonly Workflow $workflow,
        private readonly DataPersistorInterface $persistor,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Require access to profile evidence as well as the requested decision.
     */
    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE);
    }

    /**
     * Process a form-key protected decision under the signed-in administrator.
     */
    public function execute()
    {
        $request = $this->getRequest();
        $id = 0;
        $draft = static::ACTION === 'draft';
        $fields = [];
        $revision = -1;
        $saved = false;
        try {
            $id = $this->number('profile_id');
            $revision = $this->number('revision');
            if (!$draft && $request->getPost('confirm') !== '1') {
                throw new LocalizedException(__('Confirm the effect on the listed products before continuing.'));
            }
            $fields = $draft ? $request->getPostValue('fields') : [];
            if (!is_array($fields)) {
                throw new LocalizedException(__('Check the profile fields and try again.'));
            }
            if (is_array($fields['document_refs'] ?? null)) {
                if (array_filter($fields['document_refs'], 'is_string') !== $fields['document_refs']) {
                    throw new LocalizedException(__('Select valid document versions.'));
                }
                $fields['document_refs'] = implode(',', $fields['document_refs']);
            }
            $restore = static::ACTION === 'restore';
            if ($restore) {
                $origin = $this->records->revision($id, $this->number('restore_revision'));
                $fields = $origin['snapshot']['fields'];
            }
            $id = $this->workflow->apply(
                $restore ? 'draft' : static::ACTION,
                $id,
                $revision,
                (int)$this->_auth->getUser()->getId(),
                $draft && !$id ? $this->number('store_id') : 0,
                $fields
            );
            $saved = true;
            $this->messageManager->addSuccessMessage(match (static::ACTION) {
                'restore' => __('Revision copied into a new draft. Review current products and contacts.'),
                'draft' => __('Draft saved. Published information is unchanged.'),
                'publish' => __('Safety information published. Verify the store view and product pages.'),
                'remove' => __('Safety information removed. Product availability is unchanged.'),
            });
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\InvalidArgumentException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->error('Product safety decision failed.', ['profile_id' => $id, 'exception' => $e]);
            $this->messageManager->addErrorMessage(__('Save failed. Reload the profile and try again.'));
        }
        if ($draft && !$saved && is_array($fields)) {
            $text = array_filter($fields, 'is_string');
            if (count($text) <= 21 && strlen(implode('', $text)) <= 131072 && mb_check_encoding($text, 'UTF-8')) {
                $this->persistor->set('kramkit_safety_retry', [
                    'id' => $id,
                    'revision' => $revision,
                    'fields' => $text,
                    'store' => (int)$request->getPost('store_id'),
                ]);
            }
        }
        $params = $id ? ['id' => $id] : ['new' => 1];
        return $this->resultRedirectFactory->create()->setPath('*/*/index', $params);
    }

    /**
     * Require an explicit decimal form field so missing identifiers cannot create a draft.
     *
     * @param string $field
     */
    private function number(string $field): int
    {
        $value = $this->getRequest()->getPost($field);
        if (!is_string($value) || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', $value)) {
            throw new LocalizedException(__('Reload the profile and try again.'));
        }
        return (int)$value;
    }
}
