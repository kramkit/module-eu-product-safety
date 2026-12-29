<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Api\ProductSafety;
use KramKit\EuProductSafety\Model\Reader;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RestProductSafetyTest extends TestCase
{
    public function testUsesOneScopedLookupAndOneSharedReaderBatchInExactRequestOrder(): void
    {
        $first = $this->product(4, 'KIT,A+B');
        $second = $this->product(6, 'LAMP/bleu');
        $unpublished = $this->product(8, 'NEW');
        $differentCase = $this->product(9, 'CASE');
        $collection = $this->collection(
            ['LAMP/bleu', 'NEW', 'KIT,A+B', 'case', 'missing'],
            [$first, $unpublished, $second, $differentCase]
        );
        $reader = $this->createMock(Reader::class);
        $reader->expects(self::once())->method('groups')
            ->with(['KIT,A+B' => $first, 'NEW' => $unpublished, 'LAMP/bleu' => $second], 5)
            ->willReturn([
                4 => ['panel' => null, 'components' => [41 => ['name' => 'Blue', 'panel' => ['identifier' => '0001']]]],
                6 => ['panel' => ['identifier' => '0002'], 'components' => []],
            ]);

        $result = $this->service($reader, $collection)->getList(['LAMP/bleu', 'NEW', 'KIT,A+B', 'case', 'LAMP/bleu', 'missing']);

        self::assertSame('LAMP/bleu', $result[0]->getSku());
        self::assertSame('0002', $result[0]->getPanel()?->getIdentifier());
        self::assertSame([], $result[0]->getComponents());
        self::assertSame('KIT,A+B', $result[1]->getSku());
        self::assertNull($result[1]->getPanel());
        self::assertSame('Blue', $result[1]->getComponents()[0]->getName());
        self::assertSame('0001', $result[1]->getComponents()[0]->getPanel()->getIdentifier());
        self::assertCount(2, $result);
    }

    public function testSingleLookupReportsUnavailableWhenThereIsNoPublishedSafety(): void
    {
        $product = $this->product(4, 'LAMP/RED');
        $reader = $this->createMock(Reader::class);
        $reader->expects(self::once())->method('groups')->with(['LAMP/RED' => $product], 5)->willReturn([]);

        $this->expectException(NoSuchEntityException::class);
        $this->service($reader, $this->collection(['LAMP/RED'], [$product]))->get('LAMP/RED');
    }

    public function testBatchWithoutAnyEligibleProductSkipsReadingPublications(): void
    {
        $reader = $this->createMock(Reader::class);
        $reader->expects(self::never())->method('groups');

        self::assertSame([], $this->service($reader, $this->collection(['HIDDEN'], []))->getList(['HIDDEN']));
    }

    #[DataProvider('invalidSkuLists')]
    public function testRejectsInvalidListBeforeCatalogLookup(mixed $skus): void
    {
        $reader = $this->createMock(Reader::class);
        $reader->expects(self::never())->method('groups');

        $this->expectException(InputException::class);
        $this->service($reader)->getList($skus);
    }

    public static function invalidSkuLists(): array
    {
        return [
            'scalar' => ['comma,separated'],
            'associative' => [['a' => 'SKU']],
            'sparse' => [[1 => 'SKU']],
            'nested' => [[['SKU']]],
            'empty list' => [[]],
            'over limit' => [array_fill(0, 51, 'SKU')],
            'blank SKU' => [[' ']],
            'nontext SKU' => [[123]],
            'invalid encoding' => [["\xff"]],
            'control characters' => [["A\nB"]],
            'long SKU' => [[str_repeat('é', 65)]],
        ];
    }

    #[DataProvider('invalidScopes')]
    public function testRejectsAbsentOrInvalidStoreScope(string $path, ?array $store): void
    {
        $reader = $this->createMock(Reader::class);
        $reader->expects(self::never())->method('groups');

        $this->expectException(InputException::class);
        $this->service($reader, path: $path, store: $store)->getList(['SKU']);
    }

    public static function invalidScopes(): array
    {
        return [
            'implicit default' => ['/rest/V1/kramkit/product-safety/products', null],
            'all stores' => ['/rest/all/V1/kramkit/product-safety/products', null],
            'admin' => ['/rest/admin/V1/kramkit/product-safety/products', null],
            'different resolved store' => ['/rest/de_de/V1/kramkit/product-safety/products', [5, 'fr_fr', 2, true]],
            'inactive store' => ['/rest/fr_fr/V1/kramkit/product-safety/products', [5, 'fr_fr', 2, false]],
            'store ID zero' => ['/rest/fr_fr/V1/kramkit/product-safety/products', [0, 'fr_fr', 2, true]],
            'website ID zero' => ['/rest/fr_fr/V1/kramkit/product-safety/products', [5, 'fr_fr', 0, true]],
        ];
    }

    private function product(int $id, string $sku): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn($id);
        $product->method('getData')->willReturnMap([['sku', null, $sku]]);
        return $product;
    }

    private function collection(array $skus, array $items): Collection
    {
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())->method('setStoreId')->with(5)->willReturnSelf();
        $collection->expects(self::once())->method('addWebsiteFilter')->with([2])->willReturnSelf();
        $collection->expects(self::once())->method('addAttributeToSelect')
            ->with(['name', 'image', 'status', 'visibility'])->willReturnSelf();
        $filters = [];
        $collection->expects(self::exactly(3))->method('addAttributeToFilter')->willReturnCallback(
            static function (string $attribute, mixed $condition) use (&$filters, $collection): Collection {
                $filters[$attribute] = $condition;
                return $collection;
            }
        );
        $collection->expects(self::once())->method('getIterator')->willReturnCallback(
            static function () use (&$filters, $skus, $items): \ArrayIterator {
                self::assertSame(['sku' => ['in' => $skus], 'status' => 1, 'visibility' => ['in' => [2, 3, 4]]], $filters);
                return new \ArrayIterator($items);
            }
        );
        return $collection;
    }

    private function service(
        Reader $reader,
        ?Collection $collection = null,
        string $path = '/rest/fr_fr/V1/kramkit/product-safety/products',
        ?array $store = [5, 'fr_fr', 2, true]
    ): ProductSafety {
        $request = $this->createMock(Http::class);
        $request->expects(self::once())->method('getOriginalPathInfo')->willReturn($path);
        $request->expects(self::never())->method('getParam');
        $manager = $this->createMock(StoreManagerInterface::class);
        if ($store) {
            $resolved = $this->createStub(StoreInterface::class);
            $resolved->method('getId')->willReturn($store[0]);
            $resolved->method('getCode')->willReturn($store[1]);
            $resolved->method('getWebsiteId')->willReturn($store[2]);
            $resolved->method('getIsActive')->willReturn($store[3]);
            $manager->expects(self::once())->method('getStore')->with()->willReturn($resolved);
        } else {
            $manager->expects(self::never())->method('getStore');
        }
        $collections = $this->createMock(CollectionFactory::class);
        if ($collection) {
            $collections->expects(self::once())->method('create')->willReturn($collection);
        } else {
            $collections->expects(self::never())->method('create');
        }
        return new ProductSafety($request, $manager, $collections, $reader);
    }
}
