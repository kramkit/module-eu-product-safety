<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Controller\Adminhtml\Queue;

use KramKit\EuProductSafety\Model\Exclusions;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;

class Exclude extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_EuProductSafety::exclusions';

    public function __construct(Context $context, private readonly Exclusions $exclusions)
    {
        parent::__construct($context);
    }

    /** Restrict the review to administrators who can also see its evidence. */
    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE);
    }

    /** Save a dated decision without changing any publication. */
    public function execute()
    {
        $data = $this->getRequest()->getPostValue();
        $params = [];
        try {
            foreach (['store_id', 'product_id', 'revision', 'sku', 'reason', 'until'] as $field) {
                if (!is_string($data[$field] ?? null)) {
                    throw new LocalizedException(__('Check the exclusion fields.'));
                }
            }
            $params = ['store_id' => (int)$data['store_id'], '_query' => ['sku' => $data['sku']]];
            $this->exclusions->save(
                (int)$data['store_id'],
                (int)$data['product_id'],
                $data['sku'],
                (int)$data['revision'],
                (int)$this->_auth->getUser()->getId(),
                $data['reason'],
                $data['until']
            );
            $this->messageManager->addSuccessMessage(__('Review recorded. Product availability is unchanged.'));
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        } catch (\Throwable $e) {
            $this->messageManager->addExceptionMessage($e, __('Could not save the review. Reload and try again.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index', $params);
    }
}
