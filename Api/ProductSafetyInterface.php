<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Api;

/**
 * Read published offer safety for the storefront store view specified in the REST URL.
 *
 * @api
 */
interface ProductSafetyInterface
{
    /**
     * Retrieve safety information for an exact storefront SKU.
     *
     * @param string $sku
     * @return \KramKit\EuProductSafety\Api\Data\ProductSafetyInterface
     */
    public function get(string $sku): Data\ProductSafetyInterface;

    /**
     * Retrieve available safety information for up to 50 exact storefront SKUs in input order.
     *
     * @param UnstructuredArray $skus A query array of SKU strings. Magento passes the entries without coercion.
     * @return \KramKit\EuProductSafety\Api\Data\ProductSafetyInterface[]
     */
    public function getList($skus): array;
}
