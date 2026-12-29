<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Controller\Adminhtml\Import;

use KramKit\EuProductSafety\Model\Import\RuleSets;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class RestoreRules extends Access implements HttpPostActionInterface
{
    protected const MUTATES = true;

    public function __construct(
        Context $context,
        private readonly RuleSets $ruleSets,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $params = ['rule_sets' => 1];
        $request = $this->getRequest();
        try {
            $id = $this->positiveId($request->getPost('rule_set'));
            $source = $this->positiveId($request->getPost('revision'));
            $params = ['rule_set' => $id, 'revision' => $source];
            $comment = $request->getPost('comment');
            if (!is_string($comment)) {
                throw new LocalizedException(__('Enter a revision comment.'));
            }
            $params['revision'] = $this->ruleSets->restore(
                (int)$this->_auth->getUser()->getId(),
                $id,
                $source,
                $this->positiveId($request->getPost('expected_revision')),
                $comment
            );
            $this->messageManager->addSuccessMessage(__('Restored revision %1 as revision %2.', $source, $params['revision']));
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Restoring an assignment rule set failed.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('The assignment rule set could not be restored.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index', $params);
    }
}
