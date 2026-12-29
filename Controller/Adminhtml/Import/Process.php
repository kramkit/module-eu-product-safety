<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Controller\Adminhtml\Import;

use KramKit\EuProductSafety\Model\Import\Import;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Process extends Access implements HttpPostActionInterface
{
    protected const MUTATES = true;

    public function __construct(
        Context $context,
        private readonly Import $import,
        private readonly JsonFactory $results,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $request = $this->getRequest();
        $ajax = $request->getPost('response') === 'json';
        $params = [];
        $data = [];
        try {
            $params['id'] = $this->positiveId($request->getPost('id'));
            $phase = $request->getPost('phase');
            if (!in_array($phase, ['preview', 'stage', 'retry'], true)) {
                throw new LocalizedException(__('Choose preview, stage or retry.'));
            }
            if ($phase === 'stage' && $request->getPost('confirm') !== '1') {
                throw new LocalizedException(__('Confirm that the previewed assignments should be staged as drafts.'));
            }
            $actor = (int)$this->_auth->getUser()->getId();
            $job = $phase === 'retry'
                ? $this->import->retry($params['id'], $actor)
                : $this->import->process($params['id'], $actor, $phase === 'stage');
            $data = [
                'status' => $job['status'],
                'previewed' => max(0, (int)$job['preview_cursor'] - 1),
                'verified' => max(0, (int)($job['settings']['verification_cursor'] ?? 0) - 1),
                'total' => (int)$job['row_count'],
                'staged' => $job['staged_rows'],
            ];
        } catch (LocalizedException $error) {
            $data = ['error' => $error->getMessage()];
        } catch (\Throwable $error) {
            $this->logger->error('Product safety import step failed.', ['job_id' => $params['id'] ?? 0, 'exception' => $error]);
            $data = ['error' => (string)__('This step could not finish. Reload the job and resume from its saved progress.')];
        }
        if ($ajax) {
            return $this->results->create()->setData($data);
        }
        if (isset($data['error'])) {
            $this->messageManager->addErrorMessage($data['error']);
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index', $params);
    }
}
