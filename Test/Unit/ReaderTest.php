<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Catalog;
use KramKit\EuProductSafety\Model\Library\Library;
use KramKit\EuProductSafety\Model\Offer;
use KramKit\EuProductSafety\Model\Reader;
use KramKit\EuProductSafety\Model\Records;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Catalog\Model\Product;
use PHPUnit\Framework\TestCase;

class ReaderTest extends TestCase
{
    public function testBatchReturnsOnlyMatchingPanelsAndCurrentlyPublicDocuments(): void
    {
        $offer = new Offer();
        $parent = $this->product(11);
        $standalone = $this->product(21);
        $parentIdentity = self::identity(11, 'configurable');
        $standaloneIdentity = self::identity(21);
        $variant = self::identity(12);
        $renamedSku = self::identity(13);
        $otherLocale = self::identity(14);

        $catalog = $this->createMock(Catalog::class);
        $catalog->method('identity')->willReturnMap([[$parent, $parentIdentity], [$standalone, $standaloneIdentity]]);
        $catalog->expects(self::once())->method('children')->with(5, [11])->willReturn([
            11 => [12 => $variant, 13 => $renamedSku, 14 => $otherLocale],
        ]);
        $catalog->expects(self::never())->method('selections');

        $records = $this->createMock(Records::class);
        $records->expects(self::once())->method('offers')->with(5, [11, 21, 12, 13, 14])->willReturn([
            11 => self::offerRow($offer, $parentIdentity, 'fr_FR', '8,9'),
            21 => self::offerRow($offer, $standaloneIdentity, 'fr_FR', '9,8'),
            12 => self::offerRow($offer, $variant, 'fr_FR', '9,10'),
            13 => self::offerRow($offer, ['sku' => 'OLD-13'] + $renamedSku, 'fr_FR', '98'),
            14 => self::offerRow($offer, $otherLocale, 'fr_BE', '99'),
        ]);

        $guide = ['label' => 'Guide', 'url' => 'https://shop.example.com/safety/document/9'];
        $instructions = ['label' => 'Instructions', 'url' => 'https://shop.example.com/safety/document/10'];
        $library = $this->createMock(Library::class);
        $library->expects(self::once())->method('publicDocuments')->with(['8', '9', '10'], 5, 'fr_FR')->willReturn([
            9 => $guide, 10 => $instructions,
        ]);

        $groups = (new Reader($this->scope(), $catalog, $records, $offer, $library))
            ->groups([$parent, $standalone], 5);

        self::assertSame([11, 21], array_keys($groups));
        self::assertSame([
            'identifier' => '0011', 'warnings' => 'Garder au sec.', 'pictogram' => '', 'documents' => [$guide],
        ], $groups[11]['panel']);
        self::assertSame([$guide], $groups[21]['panel']['documents']);
        self::assertSame([], $groups[21]['components']);
        self::assertSame([
            12 => ['name' => 'Lamp 12', 'panel' => [
                'identifier' => '0012', 'warnings' => 'Garder au sec.', 'pictogram' => '',
                'documents' => [$guide, $instructions],
            ]],
        ], $groups[11]['components']);
    }

    public function testExactProductReadDoesNotUseComponentOffers(): void
    {
        $parent = $this->product(11);
        $catalog = $this->createMock(Catalog::class);
        $catalog->method('identity')->with($parent)->willReturn(self::identity(11, 'configurable'));
        $catalog->expects(self::once())->method('children')->with(5, [])->willReturn([]);
        $records = $this->createMock(Records::class);
        $records->expects(self::once())->method('offers')->with(5, [11])->willReturn([]);
        $library = $this->createMock(Library::class);
        $library->expects(self::never())->method('publicDocuments');

        self::assertSame([], (new Reader($this->scope(), $catalog, $records, new Offer(), $library))->read($parent, 5));
    }

    public function testDisabledStoreDoesNotReadPublishedOffers(): void
    {
        $scope = $this->createMock(Scope::class);
        $scope->expects(self::once())->method('enabled')->with(5)->willReturn(false);
        $scope->expects(self::never())->method('locale');
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::never())->method('identity');
        $records = $this->createMock(Records::class);
        $records->expects(self::never())->method('offers');
        $library = $this->createMock(Library::class);
        $library->expects(self::never())->method('publicDocuments');

        self::assertSame([], (new Reader($scope, $catalog, $records, new Offer(), $library))
            ->groups([$this->product(11)], 5));
    }

    private function scope(): Scope
    {
        $scope = $this->createStub(Scope::class);
        $scope->method('enabled')->willReturn(true);
        $scope->method('locale')->willReturn('fr_FR');
        return $scope;
    }

    private function product(int $id): Product
    {
        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn($id);
        return $product;
    }

    private static function identity(int $id, string $type = 'simple'): array
    {
        return [
            'id' => $id, 'sku' => 'LAMP-' . $id, 'type' => $type, 'name' => 'Lamp ' . $id,
            'image' => '/lamp.jpg', 'identifier' => '00' . $id, 'enabled' => true, 'visible' => true,
        ];
    }

    private static function offerRow(Offer $offer, array $identity, string $locale, string $documents): array
    {
        return ['content' => $offer->project([
            'locale' => $locale,
            'fields' => ['warnings' => 'Garder au sec.', 'document_refs' => $documents, 'source' => 'Private note'],
        ], $identity)];
    }
}
