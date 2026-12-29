<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Block;

use KramKit\EuProductSafety\Model\CacheTags;
use Magento\Catalog\Block\Product\View\Description;
use Magento\Framework\DataObject\IdentityInterface;

class Panel extends Description implements IdentityInterface
{
    /**
     * Resolve the current store view and return only its public panel fields.
     */
    public function group(): array
    {
        $product = $this->getProduct();
        return $product ? $this->getViewModel()->detail($product, (int)$this->_storeManager->getStore()->getId()) : [];
    }

    /**
     * Tag empty panels too, so a first publication replaces previously cached pages.
     */
    public function getIdentities(): array
    {
        return [CacheTags::ALL, CacheTags::ALL . '_' . (int)$this->getProduct()?->getId()];
    }
}
