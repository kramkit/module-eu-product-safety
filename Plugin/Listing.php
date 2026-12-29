<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Plugin;

use KramKit\EuProductSafety\Model\CacheTags;
use Magento\Catalog\Block\Product\ListProduct;
use Magento\Catalog\Model\ResourceModel\Product\Collection;

class Listing
{
    public function __construct(private readonly Preview $preview)
    {
    }

    /** Bind only a loaded storefront collection to this request, after pagination. */
    public function afterGetLoadedProductCollection(ListProduct $subject, Collection $collection): Collection
    {
        if ($collection->isLoaded()) {
            $this->preview->preload($collection);
        }
        return $collection;
    }

    /** Invalidate lists containing products with no published safety profile yet. */
    public function afterGetIdentities(ListProduct $subject, array $result): array
    {
        $result[] = CacheTags::ALL;
        foreach ($result as $tag) {
            if (preg_match('/^cat_p_([0-9]+)$/D', (string)$tag, $match)) {
                $result[] = CacheTags::ALL . '_' . $match[1];
            }
        }
        return $result;
    }
}
