<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Plugin;

use Magento\Framework\App\PageCache\IdentifierInterface;
use Magento\Store\Api\StoreCookieManagerInterface;
use Magento\Store\Model\StoreManagerInterface;

class StoreCache
{
    public function __construct(
        private readonly StoreCookieManagerInterface $cookies,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /** A shared domain can receive a store cookie before the matching vary cookie exists. */
    public function afterGetValue(IdentifierInterface $subject, string $result): string
    {
        if (!$this->cookies->getStoreCodeFromCookie()) {
            return $result;
        }
        // Use only the resolved numeric scope. An arbitrary cookie must never create unlimited keys.
        return $result . '_store_' . (int)$this->stores->getStore()->getId();
    }
}
