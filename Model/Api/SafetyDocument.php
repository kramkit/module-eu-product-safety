<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Api;

use KramKit\EuProductSafety\Api\Data\SafetyDocumentInterface;

class SafetyDocument implements SafetyDocumentInterface
{
    public function __construct(
        private readonly string $label,
        private readonly string $url
    ) {
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getUrl(): string
    {
        return $this->url;
    }
}
