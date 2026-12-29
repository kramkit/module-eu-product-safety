<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Controller\Adminhtml\Monitor;

use KramKit\EuProductSafety\Model\Monitor\DownloadFactory;
use KramKit\EuProductSafety\Model\Monitor\Export as Csv;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem\Driver\File;

class Export extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_EuProductSafety::export';

    public function __construct(
        Context $context,
        private readonly Csv $csv,
        private readonly File $files,
        private readonly DownloadFactory $downloads
    ) {
        parent::__construct($context);
    }

    /** Require both coverage access and the separate export permission. */
    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE);
    }

    /** Validate all pages before sending headers. PHP removes spilled temporary data on close. */
    public function execute()
    {
        $request = $this->getRequest();
        $store = (int)$request->getParam('store_id');
        $id = (int)$request->getParam('run_id');
        $filters = array_intersect_key($request->getParams(), array_flip(['filter', 'issue', 'sku']));
        $stream = null;
        try {
            $stream = $this->files->fileOpen('php://temp/maxmemory:2097152', 'w+b');
            $bytes = 0;
            foreach ($this->csv->chunks($store, $id, $filters) as $chunk) {
                $bytes += $this->files->fileWrite($stream, $chunk);
            }
            $this->files->fileSeek($stream, 0);
            return $this->downloads->create()->attach($stream, $id, $bytes);
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Throwable $e) {
            $this->messageManager->addExceptionMessage($e, __('Could not export this audit. Check the filters.'));
        }
        if (is_resource($stream)) {
            $this->files->fileClose($stream);
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index', ['store_id' => $store]);
    }
}
