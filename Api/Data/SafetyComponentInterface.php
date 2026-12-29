<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Api\Data;

interface SafetyComponentInterface
{
    /** @return string */
    public function getName(): string;

    /** @return \KramKit\EuProductSafety\Api\Data\SafetyPanelInterface */
    public function getPanel(): SafetyPanelInterface;
}
