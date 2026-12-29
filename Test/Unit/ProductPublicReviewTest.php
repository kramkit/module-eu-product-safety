<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Catalog;
use KramKit\EuProductSafety\Model\Coverage;
use KramKit\EuProductSafety\Model\Reader;
use KramKit\EuProductSafety\Model\Scope;
use KramKit\EuProductSafety\Ui\ProductReview;
use Magento\Backend\Model\UrlInterface;
use Magento\Catalog\Model\Locator\LocatorInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Escaper;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class ProductPublicReviewTest extends TestCase
{
    public function testReviewShowsOnlyTheExactStorePublishedProjection(): void
    {
        $sku = 'Éclairage/5 + 20?';
        $product = $this->product($sku);
        $identity = ['id' => 11, 'sku' => $sku, 'enabled' => true, 'visible' => true];
        $locator = $this->locator($product, 5);
        $scope = $this->createMock(Scope::class);
        $scope->expects(self::once())->method('locale')->with(5)->willReturn('fr_BE');
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('resolve')->with(5, [['sku' => $sku]])->willReturn([$identity]);
        $coverage = $this->createMock(Coverage::class);
        $coverage->expects(self::once())->method('page')->with(5, [11 => $identity])->willReturn([
            11 => [
                'profile' => 34, 'revision' => 7, 'issues' => ['review_components'], 'excluded' => false,
                'components' => ['L/021 & 4'], 'exception' => ['reason' => 'Internal note'],
            ],
        ]);
        $coverage->method('message')->willReturn('Review linked products');
        $reader = $this->createMock(Reader::class);
        $reader->expects(self::once())->method('groups')->with([$product], 5)->willReturn([
            11 => [
                'panel' => ['identifier' => '00011', 'warnings' => 'Garder au sec <test>', 'pictogram' => 'dry',
                    'documents' => [['label' => 'Mode d’emploi', 'url' => 'https://example.test/private']]],
                'components' => [13 => ['name' => 'Éclairage <variante>', 'panel' => [
                    'identifier' => '00013', 'warnings' => 'Usage extérieur', 'pictogram' => '', 'documents' => [],
                ]]],
            ],
        ]);

        $viewModel = $this->viewModel(true, $locator, $catalog, $coverage, $reader, $scope);
        $block = new DataObject(['view_model' => $viewModel]);
        $escaper = new Escaper();
        ob_start();
        try {
            require dirname(__DIR__, 2) . '/view/adminhtml/templates/product-review.phtml';
            $html = (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertStringContainsString('Profile #34 · Revision 7', $html);
        self::assertStringContainsString('Review linked products', $html);
        self::assertStringContainsString('L/021 &amp; 4', $html);
        self::assertStringContainsString('Garder au sec &lt;test&gt;', $html);
        self::assertStringContainsString('Éclairage &lt;variante&gt;', $html);
        self::assertStringContainsString('Mode d’emploi', $html);
        self::assertStringNotContainsString('https://example.test/private', $html);
        self::assertStringNotContainsString('Internal note', $html);
    }

    public function testSelectingAnUnassignedWebsiteDoesNotReadPublishedData(): void
    {
        $sku = 'Lampe/11';
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('resolve')->with(5, [['sku' => $sku]])
            ->willReturn([['id' => 0, 'sku' => $sku]]);
        $coverage = $this->createMock(Coverage::class);
        $coverage->expects(self::never())->method('page');
        $reader = $this->createMock(Reader::class);
        $reader->expects(self::never())->method('groups');

        $viewModel = $this->viewModel(true, $this->locator($this->product($sku), 5), $catalog, $coverage, $reader);
        $data = $viewModel->review();
        self::assertSame('This product is outside the website for the selected store view.', (string)$data['message']);
        self::assertArrayNotHasKey('entries', $data);
    }

    public function testDefaultValuesRequiresExplicitStoreEvenInSingleStoreMode(): void
    {
        $locator = $this->locator($this->product('Lampe/11'), 0);
        $locator->method('getWebsiteIds')->willReturn(['7']);
        $scope = $this->createStub(Scope::class);
        $scope->method('stores')->willReturn([$this->store(5, 7), $this->store(6, 8)]);
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::never())->method('resolve');
        $coverage = $this->createMock(Coverage::class);
        $coverage->expects(self::never())->method('page');
        $reader = $this->createMock(Reader::class);
        $reader->expects(self::never())->method('groups');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('isSingleStoreMode')->willReturn(true);
        $urls = $this->createMock(UrlInterface::class);
        $urls->expects(self::once())->method('getUrl')->with('catalog/product/edit', ['id' => 11, 'store' => 5])
            ->willReturn('https://admin.example.test/catalog/product/edit/id/11/store/5/');

        $data = $this->viewModel(true, $locator, $catalog, $coverage, $reader, $scope, $stores, $urls)->review();
        self::assertSame(
            [['label' => 'Store 5', 'url' => 'https://admin.example.test/catalog/product/edit/id/11/store/5/']],
            $data['links']
        );
        self::assertArrayNotHasKey('entries', $data);
    }

    public function testDeniedReviewDoesNotReadTheProductOrSafetyData(): void
    {
        $locator = $this->createMock(LocatorInterface::class);
        $locator->expects(self::never())->method('getProduct');
        $locator->expects(self::never())->method('getStore');
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::never())->method('resolve');
        $coverage = $this->createMock(Coverage::class);
        $coverage->expects(self::never())->method('page');
        $reader = $this->createMock(Reader::class);
        $reader->expects(self::never())->method('groups');

        self::assertSame([], $this->viewModel(false, $locator, $catalog, $coverage, $reader)->review());
    }

    private function viewModel(
        bool $allowed,
        LocatorInterface $locator,
        Catalog $catalog,
        Coverage $coverage,
        Reader $reader,
        ?Scope $scope = null,
        ?StoreManagerInterface $stores = null,
        ?UrlInterface $urls = null
    ): ProductReview {
        $access = $this->createMock(AuthorizationInterface::class);
        $access->expects(self::once())->method('isAllowed')
            ->with('KramKit_EuProductSafety::view')->willReturn($allowed);
        return new ProductReview(
            $access,
            $locator,
            $scope ?? $this->createStub(Scope::class),
            $catalog,
            $coverage,
            $reader,
            $stores ?? $this->createStub(StoreManagerInterface::class),
            $urls ?? $this->createStub(UrlInterface::class)
        );
    }

    private function locator(Product $product, int $storeId): LocatorInterface
    {
        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('getProduct')->willReturn($product);
        $locator->method('getStore')->willReturn($this->store($storeId, 7));
        return $locator;
    }

    private function store(int $id, int $websiteId): StoreInterface
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn($id);
        $store->method('getName')->willReturn('Store ' . $id);
        $store->method('getWebsiteId')->willReturn($websiteId);
        $store->method('getIsActive')->willReturn(1);
        return $store;
    }

    private function product(string $sku): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn('11');
        $product->method('getData')->willReturnMap([['sku', null, $sku]]);
        return $product;
    }
}
