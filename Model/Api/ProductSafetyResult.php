<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Api;

use KramKit\EuProductSafety\Api\Data\ProductSafetyInterface;
use KramKit\EuProductSafety\Api\Data\SafetyPanelInterface;

class ProductSafetyResult implements ProductSafetyInterface
{
    /** @param SafetyComponent[] $components */
    public function __construct(
        private readonly string $sku,
        private readonly ?SafetyPanelInterface $panel,
        private readonly array $components
    ) {
    }

    public function getSku(): string
    {
        return $this->sku;
    }

    public function getPanel(): ?SafetyPanelInterface
    {
        return $this->panel;
    }

    public function getComponents(): array
    {
        return $this->components;
    }
}
