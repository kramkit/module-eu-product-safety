<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Plugin;

use KramKit\EuProductSafety\Model\Reader;
use Magento\Catalog\Block\Product\AbstractProduct;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Framework\View\Element\Template;
use Magento\Store\Model\StoreManagerInterface;

class Preview
{
    private array $groups = [];

    public function __construct(
        private readonly Reader $reader,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /** Limit output to the products of an actual category or search list. */
    public function preload(Collection $products): void
    {
        $storeId = (int)$this->stores->getStore()->getId();
        $this->groups[$storeId] = $this->reader->groups($products, $storeId) + ($this->groups[$storeId] ?? []);
    }

    /** Keep the warning visible while allowing detailed contacts to expand in place. */
    public function afterGetProductDetailsHtml(AbstractProduct $subject, $result, Product $product): string
    {
        $storeId = (int)$this->stores->getStore()->getId();
        $group = $this->groups[$storeId][$product->getId()] ?? null;
        if (!$group) {
            return (string)$result;
        }
        $block = $subject->getLayout()->createBlock(Template::class);
        return $result . $block->setData('group', $group)
            ->setData('product_name', (string)$product->getName())
            ->setData('compact', true)
            ->setTemplate('KramKit_EuProductSafety::panel.phtml')->toHtml();
    }
}
