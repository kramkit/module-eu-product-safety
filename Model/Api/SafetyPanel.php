<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Api;

use KramKit\EuProductSafety\Api\Data\SafetyPanelInterface;

/** Project a panel from the shared publication reader onto the REST data contract. */
class SafetyPanel implements SafetyPanelInterface
{
    public function __construct(private readonly array $panel)
    {
    }

    public function getIdentifier(): string
    {
        return $this->panel['identifier'];
    }

    public function getProductType(): string
    {
        return $this->panel['product_type'];
    }

    public function getManufacturerName(): string
    {
        return $this->panel['manufacturer_name'];
    }

    public function getManufacturerAddress(): string
    {
        return $this->panel['manufacturer_address'];
    }

    public function getManufacturerCountry(): string
    {
        return $this->panel['manufacturer_country'];
    }

    public function getManufacturerEmail(): string
    {
        return $this->panel['manufacturer_email'];
    }

    public function getResponsibleName(): ?string
    {
        return $this->panel['responsible_name'] ?? null;
    }

    public function getResponsibleAddress(): ?string
    {
        return $this->panel['responsible_address'] ?? null;
    }

    public function getResponsibleCountry(): ?string
    {
        return $this->panel['responsible_country'] ?? null;
    }

    public function getResponsibleEmail(): ?string
    {
        return $this->panel['responsible_email'] ?? null;
    }

    public function getWarnings(): string
    {
        return $this->panel['warnings'];
    }

    public function getPictogram(): string
    {
        return $this->panel['pictogram'];
    }

    public function getDocuments(): array
    {
        return array_map(
            static fn (array $document) => new SafetyDocument($document['label'], $document['url']),
            $this->panel['documents']
        );
    }
}
