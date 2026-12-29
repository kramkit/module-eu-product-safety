<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Resolver;

use KramKit\EuProductSafety\Model\Reader;
use Magento\Catalog\Model\Product;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Query\Resolver\BatchResolverInterface;
use Magento\Framework\GraphQl\Query\Resolver\BatchResponse;
use Magento\Framework\GraphQl\Query\Resolver\ContextInterface;

class Safety implements BatchResolverInterface
{
    public function __construct(private readonly Reader $reader)
    {
    }

    /** Use the authenticated request's store, without accepting a scope override from the product. */
    public function resolve(ContextInterface $context, Field $field, array $requests): BatchResponse
    {
        $store = $context->getExtensionAttributes()->getStore();
        $products = [];
        foreach ($requests as $request) {
            $model = $request->getValue()['model'] ?? null;
            if ($model instanceof Product) {
                $products[$model->getId()] = $model;
            }
        }
        $result = $this->reader->groups($products, (int)$store->getId());
        $response = new BatchResponse();
        foreach ($requests as $request) {
            $model = $request->getValue()['model'] ?? null;
            $group = $model instanceof Product ? ($result[$model->getId()] ?? null) : null;
            if ($group) {
                $group['components'] = array_values($group['components']);
            }
            $response->addResponse($request, $group);
        }
        return $response;
    }
}
