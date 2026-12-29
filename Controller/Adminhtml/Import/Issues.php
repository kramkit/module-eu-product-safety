<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Controller\Adminhtml\Import;

use KramKit\EuProductSafety\Model\Import\Jobs;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Exception\LocalizedException;

class Issues extends Access implements HttpGetActionInterface
{
    public function __construct(Context $context, private readonly Jobs $jobs, private readonly RawFactory $results)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        try {
            $id = $this->positiveId($this->getRequest()->getParam('id'));
            $this->jobs->job($id);
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
            return $this->resultRedirectFactory->create()->setPath('*/*/index');
        }
        $stream = fopen('php://temp', 'w+b');
        try {
            $this->jobs->writeIssues($id, $stream);
            rewind($stream);
            return $this->results->create()
                ->setHeader('Content-Type', 'text/csv; charset=UTF-8', true)
                ->setHeader('Content-Disposition', 'attachment; filename="safety-import-' . $id . '-issues.csv"', true)
                ->setHeader('Cache-Control', 'no-store', true)
                ->setContents(stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
    }
}
