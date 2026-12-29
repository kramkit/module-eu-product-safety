<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Api\ProductSafetyInterface;
use KramKit\EuProductSafety\Model\Api\ProductSafetyResult;
use KramKit\EuProductSafety\Model\Api\SafetyComponent;
use KramKit\EuProductSafety\Model\Api\SafetyPanel;
use Magento\Framework\Api\AttributeTypeResolverInterface;
use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Cache\FrontendInterface;
use Magento\Framework\ObjectManager\ConfigInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Reflection\CustomAttributesProcessor;
use Magento\Framework\Reflection\DataObjectProcessor;
use Magento\Framework\Reflection\ExtensionAttributesProcessor;
use Magento\Framework\Reflection\FieldNamer;
use Magento\Framework\Reflection\MethodsMap;
use Magento\Framework\Reflection\TypeCaster;
use Magento\Framework\Reflection\TypeProcessor;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Webapi\CustomAttributeTypeLocatorInterface;
use Magento\Framework\Webapi\ServiceInputProcessor;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use Magento\Framework\Webapi\ServiceTypeToEntityTypeMap;
use Magento\Framework\Webapi\Validator\IOLimit\DefaultPageSizeSetter;
use Magento\Framework\Webapi\Validator\ServiceInputValidatorInterface;
use PHPUnit\Framework\TestCase;

class RestContractTest extends TestCase
{
    public function testMagentoDeserializesQuerySkuValuesWithoutCoercingTheBatch(): void
    {
        $type = new TypeProcessor();
        $methods = $this->methodsMap($type);
        $processor = new ServiceInputProcessor(
            $type,
            $this->createStub(ObjectManagerInterface::class),
            $this->createStub(AttributeValueFactory::class),
            $this->createStub(CustomAttributeTypeLocatorInterface::class),
            $methods,
            $this->createStub(ServiceTypeToEntityTypeMap::class),
            $this->createStub(ConfigInterface::class),
            [],
            $this->createStub(ServiceInputValidatorInterface::class),
            20,
            $this->createStub(DefaultPageSizeSetter::class)
        );
        parse_str('sku=LAMP%2FBLEU&storeId=9', $single);
        parse_str('skus%5B%5D=LAMP%2FBLEU&skus%5B%5D=KIT%2CA%2BB&skus%5B%5D%5B%5D=nested&storeId=9', $batch);

        self::assertSame(['LAMP/BLEU'], $processor->process(ProductSafetyInterface::class, 'get', $single));
        self::assertSame(
            [['LAMP/BLEU', 'KIT,A+B', ['nested']]],
            $processor->process(ProductSafetyInterface::class, 'getList', $batch)
        );
        $paramType = $methods->getMethodParams(ProductSafetyInterface::class, 'getList')[0][MethodsMap::METHOD_META_TYPE];
        $registeredType = $type->register($paramType);
        self::assertSame([], $type->getTypeData($registeredType)['parameters']);
    }

    public function testMagentoSerializesOnlyThePublicFieldsOnBothRoutes(): void
    {
        $type = new TypeProcessor();
        $methods = $this->methodsMap($type);
        $objects = new DataObjectProcessor(
            $methods,
            new TypeCaster(new Json()),
            new FieldNamer(),
            $this->createStub(CustomAttributesProcessor::class),
            $this->createStub(ExtensionAttributesProcessor::class)
        );
        $processor = new ServiceOutputProcessor($objects, $methods, $type);
        $panel = [
            'identifier' => '0007',
            'product_type' => 'Desk lamp',
            'manufacturer_name' => 'Example Lighting',
            'manufacturer_address' => '12 Rue des Fleurs, 75001 Paris',
            'manufacturer_country' => 'FR',
            'manufacturer_email' => 'safety@lighting.example.com',
            'warnings' => "Éteindre après usage.\nGarder au sec.",
            'pictogram' => 'dry',
            'documents' => [['label' => 'Instructions', 'url' => 'https://shop.example.com/safety/document/7']],
        ];
        $data = $panel + ['source_digest' => 'private-digest', 'actor_id' => 20, 'status' => 'published'];
        $data['documents'][0]['private_url'] = 'https://files.example.com/private/7';
        $dto = new SafetyPanel($data);
        $single = new ProductSafetyResult('LAMP/BLEU', $dto, []);
        $parent = new ProductSafetyResult('LAMP', null, [new SafetyComponent('Blue', $dto)]);
        $expectedSingle = ['sku' => 'LAMP/BLEU', 'panel' => $panel, 'components' => []];
        $expectedParent = ['sku' => 'LAMP', 'components' => [['name' => 'Blue', 'panel' => $panel]]];

        self::assertSame($expectedSingle, $processor->process($single, ProductSafetyInterface::class, 'get'));
        self::assertSame(
            [$expectedSingle, $expectedParent],
            $processor->process([$single, $parent], ProductSafetyInterface::class, 'getList')
        );
    }

    private function methodsMap(TypeProcessor $type): MethodsMap
    {
        $cache = $this->createStub(FrontendInterface::class);
        $cache->method('load')->willReturn(false);
        $map = new MethodsMap($cache, $type, $this->createStub(AttributeTypeResolverInterface::class), new FieldNamer());
        $serializer = new \ReflectionProperty(MethodsMap::class, 'serializer');
        $serializer->setValue($map, new Json());
        return $map;
    }
}
