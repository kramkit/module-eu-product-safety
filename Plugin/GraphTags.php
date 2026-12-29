<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Plugin;

use KramKit\EuProductSafety\Model\CacheTags;
use Magento\CatalogGraphQl\Model\Resolver\Product\Identity;

class GraphTags
{
    /** Tag even an empty response so first publications and policy changes invalidate the query. */
    public function afterGetIdentities(Identity $subject, array $result, array $resolvedData): array
    {
        $result[] = CacheTags::ALL;
        foreach ($resolvedData['items'] ?? [] as $item) {
            $result[] = CacheTags::ALL . '_' . (int)$item['entity_id'];
        }
        return array_values(array_unique($result));
    }
}
