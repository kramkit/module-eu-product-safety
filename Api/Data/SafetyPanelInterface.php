<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Api\Data;

interface SafetyPanelInterface
{
    /** @return string */
    public function getIdentifier(): string;

    /** @return string */
    public function getProductType(): string;

    /** @return string */
    public function getManufacturerName(): string;

    /** @return string */
    public function getManufacturerAddress(): string;

    /** @return string */
    public function getManufacturerCountry(): string;

    /** @return string */
    public function getManufacturerEmail(): string;

    /** @return string|null */
    public function getResponsibleName(): ?string;

    /** @return string|null */
    public function getResponsibleAddress(): ?string;

    /** @return string|null */
    public function getResponsibleCountry(): ?string;

    /** @return string|null */
    public function getResponsibleEmail(): ?string;

    /** @return string */
    public function getWarnings(): string;

    /** @return string */
    public function getPictogram(): string;

    /** @return \KramKit\EuProductSafety\Api\Data\SafetyDocumentInterface[] */
    public function getDocuments(): array;
}
