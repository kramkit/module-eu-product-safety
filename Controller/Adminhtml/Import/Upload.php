<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Controller\Adminhtml\Import;

use KramKit\EuProductSafety\Model\Import\Import;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Upload extends Access implements HttpPostActionInterface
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
        $params = [];
        try {
            $request = $this->getRequest();
            $catalog = $request->getPost('source_mode') === 'catalog';
            $attribute = $catalog ? $request->getPost('catalog_attribute') : '';
            $prefix = $catalog ? $request->getPost('sku_prefix', '') : '';
            if (!is_string($attribute) || !is_string($prefix) || ($catalog && $attribute === '')) {
                throw new LocalizedException(__('Choose the catalog attribute for public identifiers.'));
            }
            $skuColumn = $catalog ? 'sku' : $request->getPost('sku_column');
            $identifierColumn = $catalog ? $attribute : $request->getPost('identifier_column');
            $rules = $request->getPost('rules');
            if (!is_string($skuColumn) || !is_string($identifierColumn) || !is_string($rules)) {
                throw new LocalizedException(__('Enter the CSV column names and check the rule field.'));
            }
            $params['id'] = $this->import->create(
                (int)$this->_auth->getUser()->getId(),
                $this->positiveId($request->getPost('store_id')),
                $catalog ? '' : $this->uploadedCsv(),
                $skuColumn,
                $identifierColumn,
                $this->positiveId($request->getPost('template'), true),
                $rules,
                $request->getPost('preserve') === '1',
                $attribute,
                $prefix
            );
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Product safety import upload failed.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('The import could not be saved. Try the upload again.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index', $params);
    }
}
