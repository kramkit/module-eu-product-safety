<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Controller\Adminhtml\Import;

use KramKit\EuProductSafety\Model\Import\Import;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class LaunchRules extends Access implements HttpPostActionInterface
{
    protected const MUTATES = true;

    public function __construct(
        Context $context,
        private readonly Import $import,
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
            $revision = $this->positiveId($request->getPost('revision'));
            $params = ['rule_set' => $id, 'revision' => $revision];
            $params = ['id' => $this->import->launchRuleSet(
                (int)$this->_auth->getUser()->getId(),
                $id,
                $revision,
                $this->uploadedCsv(true)
            )];
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Launching an assignment rule set failed.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('The rule set preview could not be created.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index', $params);
    }
}
