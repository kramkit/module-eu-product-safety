<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Api;

use KramKit\EuProductSafety\Api\Data\SafetyComponentInterface;
use KramKit\EuProductSafety\Api\Data\SafetyPanelInterface;

class SafetyComponent implements SafetyComponentInterface
{
    public function __construct(
        private readonly string $name,
        private readonly SafetyPanelInterface $panel
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getPanel(): SafetyPanelInterface
    {
        return $this->panel;
    }
}
