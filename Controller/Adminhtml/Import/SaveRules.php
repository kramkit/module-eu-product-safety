<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Controller\Adminhtml\Import;

use KramKit\EuProductSafety\Model\Import\RuleSets;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class SaveRules extends Access implements HttpPostActionInterface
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
        $params = [];
        $request = $this->getRequest();
        try {
            $jobId = $this->positiveId($request->getPost('job_id'));
            $params = ['id' => $jobId];
            $id = $this->positiveId($request->getPost('rule_set'), true);
            $expected = 0;
            if ($id) {
                $params = ['rule_set' => $id, 'candidate' => $jobId];
                $expected = $this->positiveId($request->getPost('expected_revision'));
            }
            $name = $request->getPost('name', '');
            $comment = $request->getPost('comment');
            if (!is_string($name) || !is_string($comment)) {
                throw new LocalizedException(__('Check the rule set name and revision comment.'));
            }
            $params = $this->ruleSets->save(
                (int)$this->_auth->getUser()->getId(),
                $jobId,
                $id,
                $expected,
                $name,
                $comment
            );
            $this->messageManager->addSuccessMessage(__('Assignment rule set revision %1 saved.', $params['revision']));
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Saving an assignment rule set failed.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('The assignment rule set could not be saved.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index', $params);
    }
}
