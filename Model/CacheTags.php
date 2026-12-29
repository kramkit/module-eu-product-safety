<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model;

use Magento\Framework\DataObject\IdentityInterface;

class CacheTags implements IdentityInterface
{
    public const ALL = 'kk_safety';

    /**
     * @param array $ids
     */
    public function __construct(private readonly array $ids = [])
    {
    }

    /**
     * Use a global tag for configuration changes and product tags for individual publications.
     */
    public function getIdentities(): array
    {
        return $this->ids
            ? array_map(static fn ($id) => self::ALL . '_' . (int)$id, $this->ids)
            : [self::ALL];
    }
}
