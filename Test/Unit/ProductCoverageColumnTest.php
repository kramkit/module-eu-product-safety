<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Catalog;
use KramKit\EuProductSafety\Model\Coverage;
use KramKit\EuProductSafety\Model\Scope;
use KramKit\EuProductSafety\Ui\Component\Listing\Columns\ProductCoverage;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponent\Processor;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\TestCase;

class ProductCoverageColumnTest extends TestCase
{
    public function testGridResolvesExactSkusInOneStoreScopedBatch(): void
    {
        $sku = 'Lampe/ÉU + 01?';
        $keys = [11 => ['sku' => $sku], 22 => ['sku' => '00022'], 33 => ['sku' => 'X'], 44 => ['sku' => 'Y']];
        $products = [
            11 => ['id' => 11] + $keys[11],
            22 => ['id' => 22] + $keys[22],
            33 => ['id' => 33] + $keys[33],
        ];
        $store = $this->createStub(StoreInterface::class);
        $store->method('getIsActive')->willReturn(1);
        $scope = $this->createMock(Scope::class);
        $scope->expects(self::once())->method('store')->with(5)->willReturn($store);
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('resolve')->with(5, $keys)
            ->willReturn($products + [44 => ['id' => 99] + $keys[44]]);
        $coverage = $this->createMock(Coverage::class);
        $coverage->expects(self::once())->method('page')->with(5, $products)->willReturn([
            11 => ['profile' => 7, 'issues' => ['review_catalog_change'], 'excluded' => false],
            22 => ['profile' => null, 'issues' => ['unpublished'], 'excluded' => false],
            33 => ['profile' => 9, 'issues' => ['review_components'], 'excluded' => true],
        ]);

        $column = $this->column('5', true, $scope, $catalog, $coverage);
        $items = [];
        foreach ($keys as $id => $key) {
            $items[] = ['entity_id' => (string)$id, 'actions' => ['edit' => ['label' => 'Edit']]] + $key;
        }
        $source = ['data' => ['items' => $items, 'totalRecords' => 2041]];
        $rendered = $column->prepareDataSource($source);

        self::assertSame(2041, $rendered['data']['totalRecords']);
        self::assertSame(
            ['Needs review (1)', 'No published profile', 'Excluded from review', 'Outside this website'],
            array_column($rendered['data']['items'], 'kramkit_safety_coverage')
        );
        self::assertSame($sku, $rendered['data']['items'][0]['sku']);
        self::assertSame($items[0]['actions'], $rendered['data']['items'][0]['actions']);
    }

    public function testAllStoreViewsDoesNotReadAnyCoverage(): void
    {
        $scope = $this->createMock(Scope::class);
        $scope->expects(self::never())->method('store');
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::never())->method('resolve');
        $coverage = $this->createMock(Coverage::class);
        $coverage->expects(self::never())->method('page');

        $column = $this->column('0', true, $scope, $catalog, $coverage);
        $source = ['data' => ['items' => [['entity_id' => '11', 'sku' => 'A/11']]]];
        $rendered = $column->prepareDataSource($source);
        self::assertSame('Select a store view', $rendered['data']['items'][0]['kramkit_safety_coverage']);
    }

    public function testGridPermissionDisablesTheComponentAndDoesNotReadCoverage(): void
    {
        $scope = $this->createMock(Scope::class);
        $scope->expects(self::never())->method('store');
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::never())->method('resolve');
        $coverage = $this->createMock(Coverage::class);
        $coverage->expects(self::never())->method('page');

        $column = $this->column('5', false, $scope, $catalog, $coverage);
        $column->prepare();
        $source = ['data' => ['items' => [['entity_id' => '11', 'sku' => 'A/11']]]];
        self::assertTrue($column->getConfiguration()['componentDisabled']);
        self::assertSame($source, $column->prepareDataSource($source));
    }

    private function column(
        string $storeId,
        bool $allowed,
        Scope $scope,
        Catalog $catalog,
        Coverage $coverage
    ): ProductCoverage {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getFilterParam')->willReturnMap([['store_id', null, $storeId]]);
        $context->method('getProcessor')->willReturn(new Processor());
        $authorization = $this->createMock(AuthorizationInterface::class);
        $authorization->expects(self::atLeastOnce())->method('isAllowed')
            ->with('KramKit_EuProductSafety::view')->willReturn($allowed);
        return new ProductCoverage(
            $context,
            $this->createStub(UiComponentFactory::class),
            $authorization,
            $scope,
            $catalog,
            $coverage,
            data: ['name' => 'kramkit_safety_coverage', 'config' => ['sortable' => false]]
        );
    }
}
