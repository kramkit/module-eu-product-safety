<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Api\Data;

interface ProductSafetyInterface
{
    /** @return string */
    public function getSku(): string;

    /** @return \KramKit\EuProductSafety\Api\Data\SafetyPanelInterface|null */
    public function getPanel(): ?SafetyPanelInterface;

    /** @return \KramKit\EuProductSafety\Api\Data\SafetyComponentInterface[] */
    public function getComponents(): array;
}
