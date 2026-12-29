<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Controller\Adminhtml\Monitor;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_EuProductSafety::view';

    /**
     * @param Context $context
     * @param PageFactory $pages
     */
    public function __construct(Context $context, private readonly PageFactory $pages)
    {
        parent::__construct($context);
    }

    /**
     * Render the safety profile workspace within Catalog.
     */
    public function execute()
    {
        $page = $this->pages->create();
        $page->setActiveMenu('KramKit_EuProductSafety::monitor');
        $page->getConfig()->getTitle()->prepend(__('Safety Audits'));
        return $page;
    }
}
