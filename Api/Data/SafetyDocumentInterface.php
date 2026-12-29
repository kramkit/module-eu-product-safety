<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Api\Data;

interface SafetyDocumentInterface
{
    /** @return string */
    public function getLabel(): string;

    /** @return string */
    public function getUrl(): string;
}
